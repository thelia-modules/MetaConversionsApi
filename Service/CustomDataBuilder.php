<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace MetaConversionsApi\Service;

use MetaConversionsApi\MetaConversionsApi;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Log\LoggerInterface;
use Thelia\Model\CartItem;
use Thelia\Model\Country;
use Thelia\Model\Currency;
use Thelia\Model\ModuleQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\Product;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The `custom_data` of ViewContent, AddToCart and Purchase: the same contents as the 2.x line (product reference, title,
 * description, unit price, quantity, delivery category for an order). Unit prices include taxes, like the value.
 */
final readonly class CustomDataBuilder
{
    public function __construct(
        private ?LoggerInterface $logger = null,
        private Settings $settings = new Settings(),
    ) {
    }

    public const HOME_DELIVERY = 'home_delivery';
    public const IN_STORE = 'in_store';
    public const CURBSIDE = 'curbside';

    /**
     * The value is the quantity added by this event, not the quantity the line reaches.
     *
     * @return array<string, mixed>
     */
    public function forAddedCartItem(CartItem $cartItem, float $addedQuantity, ?Currency $currency, string $locale, Country $taxCountry): array
    {
        $product = $cartItem->getProduct();
        $product->setLocale($locale);
        $unitPrice = round($cartItem->getRealTaxedPrice($taxCountry), 2);

        return $this->customData(
            [$this->content(
                $this->contentId((string) $product->getRef(), $cartItem->getProductSaleElementsId()),
                $product->getTitle(),
                $product->getDescription(),
                $unitPrice,
                $addedQuantity,
            )],
            $currency,
            $unitPrice * $addedQuantity,
        );
    }

    /**
     * A product page: the content identifier of AddToCart (the reference, or with the setting `reference_declination`
     * the reference and the id of the default sale element, the one whose price is read). The price (default sale element, with
     * taxes, promotional price when on sale) is left out when it cannot be read, the event is still worth sending.
     *
     * @return array<string, mixed>
     */
    public function forViewedProduct(Product $product, ?Currency $currency, Country $taxCountry): array
    {
        $reference = (string) $product->getRef();
        $contentId = $reference;
        $unitPrice = null;

        if (null !== $currency) {
            try {
                $saleElements = $product->getDefaultSaleElements();
                $contentId = $this->contentId($reference, $saleElements->getId());
                $prices = $saleElements->getPricesByCurrency($currency);
                $unitPrice = round((float) $product->getTaxedPrice($taxCountry, $saleElements->getPromo() ? $prices->getPromoPrice() : $prices->getPrice()), 2);
            } catch (\Throwable $throwable) {
                $this->logger?->debug(\sprintf('Meta Conversions API: price of product %s not read (%s: %s)', $reference, $throwable::class, $throwable->getMessage()));
                $unitPrice = null;
            }
        }

        $content = array_filter(['id' => $contentId, 'item_price' => $unitPrice], static fn (mixed $item): bool => null !== $item);

        return array_filter(
            [
                'content_type' => 'product',
                'content_ids' => [$contentId],
                'contents' => [$content],
                'currency' => null === $unitPrice ? null : strtolower((string) $currency?->getCode()),
                'value' => $unitPrice,
            ],
            static fn (mixed $item): bool => null !== $item,
        );
    }

    /**
     * The value is what the customer pays: products and postage with taxes, discount deducted.
     *
     * @return array<string, mixed>
     */
    public function forOrder(Order $order): array
    {
        $deliveryCategory = $this->deliveryCategory((int) $order->getDeliveryModuleId());
        $contents = [];
        $orderProducts = $order->getOrderProducts();
        $existingSaleElementIds = $this->existingSaleElementIds($orderProducts);

        foreach ($orderProducts as $orderProduct) {
            $isInPromo = 1 === (int) $orderProduct->getWasInPromo();
            $unitTax = 0.0;
            foreach ($orderProduct->getOrderProductTaxes() as $orderProductTax) {
                $unitTax += (float) ($isInPromo ? $orderProductTax->getPromoAmount() : $orderProductTax->getAmount());
            }

            $content = $this->content(
                $this->contentId(
                    (string) $orderProduct->getProductRef(),
                    isset($existingSaleElementIds[(int) $orderProduct->getProductSaleElementsId()]) ? $orderProduct->getProductSaleElementsId() : null,
                ),
                $orderProduct->getTitle(),
                $orderProduct->getDescription(),
                round((float) ($isInPromo ? $orderProduct->getPromoPrice() : $orderProduct->getPrice()), 2) + round($unitTax, 2),
                (float) $orderProduct->getQuantity(),
            );

            if (null !== $deliveryCategory) {
                $content['delivery_category'] = $deliveryCategory;
            }

            $contents[] = $content;
        }

        return $this->customData($contents, $order->getCurrency(), $order->getTotalAmount());
    }

    /**
     * The reference, followed by the sale element id with the setting `reference_declination` (the `id` column of the
     * Meta catalog); the reference alone when no sale element is known.
     */
    private function contentId(string $reference, ?int $saleElementId): string
    {
        if (null === $saleElementId || MetaConversionsApi::CONTENT_ID_REFERENCE_DECLINATION !== $this->settings->contentIdFormat()) {
            return $reference;
        }

        return $reference.'-'.$saleElementId;
    }

    /**
     * The sale elements of an order that still exist, read in one query for all its lines (the ids are the keys).
     *
     * @param iterable<OrderProduct> $orderProducts
     *
     * @return array<int, true>
     */
    private function existingSaleElementIds(iterable $orderProducts): array
    {
        if (MetaConversionsApi::CONTENT_ID_REFERENCE_DECLINATION !== $this->settings->contentIdFormat()) {
            return [];
        }

        $saleElementIds = [];
        foreach ($orderProducts as $orderProduct) {
            if (null !== $orderProduct->getProductSaleElementsId()) {
                $saleElementIds[] = (int) $orderProduct->getProductSaleElementsId();
            }
        }

        if ([] === $saleElementIds) {
            return [];
        }

        $existing = [];
        foreach (ProductSaleElementsQuery::create()->filterById(array_values(array_unique($saleElementIds)), Criteria::IN)->select(['Id'])->find() as $id) {
            $existing[(int) $id] = true;
        }

        return $existing;
    }

    /**
     * @param list<array<string, mixed>> $contents
     *
     * @return array<string, mixed>
     */
    private function customData(array $contents, ?Currency $currency, float $value): array
    {
        return array_filter(
            [
                'contents' => $contents,
                'currency' => null === $currency ? null : strtolower((string) $currency->getCode()),
                'value' => round($value, 2),
            ],
            static fn (mixed $item): bool => null !== $item,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function content(string $reference, ?string $title, ?string $description, float $unitPrice, float $quantity): array
    {
        return array_filter(
            [
                'id' => $reference,
                'title' => $title,
                'description' => $description,
                'item_price' => round($unitPrice, 2),
                'quantity' => $quantity == (int) $quantity ? (int) $quantity : $quantity,
            ],
            static fn (mixed $item): bool => null !== $item && '' !== $item,
        );
    }

    private function deliveryCategory(int $deliveryModuleId): ?string
    {
        $deliveryModule = ModuleQuery::create()->findPk($deliveryModuleId);
        if (null === $deliveryModule) {
            return null;
        }

        try {
            $instance = $deliveryModule->createInstance();
        } catch (\ReflectionException) {
            return null;
        }

        if (!method_exists($instance, 'getDeliveryMode')) {
            return null;
        }

        return match ($instance->getDeliveryMode()) {
            'delivery' => self::HOME_DELIVERY,
            'pickup' => self::IN_STORE,
            default => self::CURBSIDE,
        };
    }
}
