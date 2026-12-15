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

namespace MetaConversionsApi\Tests;

use MetaConversionsApi\EventListener\PageViewListener;
use MetaConversionsApi\MetaConversionsApi;
use MetaConversionsApi\Service\ConversionEvent;
use MetaConversionsApi\Service\ConversionTracker;
use MetaConversionsApi\Service\CustomDataBuilder;
use MetaConversionsApi\Service\Settings;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Propel\Runtime\Connection\ConnectionWrapper;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Thelia\Core\Event\Cart\CartEvent;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Model\Country;
use Thelia\Model\Order;
use Thelia\Model\OrderProduct;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;

/**
 * The shape of the product identifier sent to Meta: the reference (default) or the reference and the sale element id,
 * the `id` column of the catalog.
 */
final class ContentIdentifierTest extends ConversionTestCase
{
    protected function tearDown(): void
    {
        MetaConversionsApi::setConfigValue(MetaConversionsApi::META_TRACKER_CONTENT_ID_FORMAT, '');
        parent::tearDown();
    }

    public function testTheSettingIsTheReferenceByDefaultAndWhateverIsNotAKnownValue(): void
    {
        MetaConversionsApi::setConfigValue(MetaConversionsApi::META_TRACKER_CONTENT_ID_FORMAT, '');
        self::assertSame(MetaConversionsApi::CONTENT_ID_REFERENCE, (new Settings())->contentIdFormat());

        MetaConversionsApi::setConfigValue(MetaConversionsApi::META_TRACKER_CONTENT_ID_FORMAT, 'nonsense');
        self::assertSame(MetaConversionsApi::CONTENT_ID_REFERENCE, (new Settings())->contentIdFormat());

        $this->useDeclinationIdentifiers();
        self::assertSame(MetaConversionsApi::CONTENT_ID_REFERENCE_DECLINATION, (new Settings())->contentIdFormat());
    }

    public function testAddToCartKeepsTheReferenceByDefault(): void
    {
        MetaConversionsApi::setConfigValue(MetaConversionsApi::META_TRACKER_CONTENT_ID_FORMAT, '');

        $addToCart = $this->addToCart($this->product('HELMET-1', 'Helmet'));

        self::assertSame('HELMET-1', $addToCart->customData['contents'][0]['id']);
    }

    public function testAddToCartCarriesTheSaleElementOfTheCartLine(): void
    {
        $this->useDeclinationIdentifiers();
        $product = $this->product('HELMET-1', 'Helmet');

        $addToCart = $this->addToCart($product);

        self::assertSame('HELMET-1-'.$this->defaultSaleElementId($product), $addToCart->customData['contents'][0]['id']);
    }

    public function testViewContentKeepsTheReferenceByDefault(): void
    {
        MetaConversionsApi::setConfigValue(MetaConversionsApi::META_TRACKER_CONTENT_ID_FORMAT, '');

        $viewContent = $this->viewContent($this->product('HELMET-1', 'Helmet'));

        self::assertSame(['HELMET-1'], $viewContent->customData['content_ids']);
        self::assertSame('HELMET-1', $viewContent->customData['contents'][0]['id']);
    }

    public function testViewContentCarriesTheDefaultSaleElementWhosePriceIsRead(): void
    {
        $this->useDeclinationIdentifiers();
        $product = $this->product('HELMET-1', 'Helmet');

        $viewContent = $this->viewContent($product);

        $expected = 'HELMET-1-'.$this->defaultSaleElementId($product);
        self::assertSame('product', $viewContent->customData['content_type']);
        self::assertSame([$expected], $viewContent->customData['content_ids']);
        self::assertSame($expected, $viewContent->customData['contents'][0]['id']);
        self::assertArrayHasKey('item_price', $viewContent->customData['contents'][0]);
    }

    public function testViewContentFallsBackToTheReferenceWithoutADefaultSaleElement(): void
    {
        $this->useDeclinationIdentifiers();
        $productId = (int) $this->product('HELMET-1', 'Helmet')->getId();
        ProductSaleElementsQuery::create()->filterByProductId($productId)->delete($this->getPropelConnection());
        $product = ProductQuery::create()->findPk($productId);
        self::assertNotNull($product);

        $customData = (new CustomDataBuilder())->forViewedProduct($product, null, Country::getDefaultCountry());

        self::assertSame(['HELMET-1'], $customData['content_ids']);
        self::assertSame('HELMET-1', $customData['contents'][0]['id']);
    }

    public function testPurchaseKeepsTheReferenceByDefault(): void
    {
        MetaConversionsApi::setConfigValue(MetaConversionsApi::META_TRACKER_CONTENT_ID_FORMAT, '');
        $order = $this->orderWithTwoProducts();
        $this->giveSaleElement($order, 'HELMET-1');

        $purchase = $this->purchase($order);

        self::assertSame('HELMET-1', $purchase->customData['contents'][0]['id']);
    }

    public function testPurchaseCarriesTheSaleElementOfEachLine(): void
    {
        $this->useDeclinationIdentifiers();
        $order = $this->orderWithTwoProducts();
        $first = $this->giveSaleElement($order, 'HELMET-1');
        $secondOrderProduct = $this->addLine($order, 'GLOVES-1');

        $purchase = $this->purchase($order);

        self::assertSame('HELMET-1-'.$first, $purchase->customData['contents'][0]['id']);
        self::assertSame('GLOVES-1-'.$secondOrderProduct, $purchase->customData['contents'][1]['id']);
    }

    public function testPurchaseFallsBackToTheReferenceWhenTheSaleElementNoLongerExists(): void
    {
        $this->useDeclinationIdentifiers();
        $order = $this->orderWithTwoProducts();
        $kept = $this->giveSaleElement($order, 'HELMET-1');
        $deletedId = $this->addDeletedLine($order, 'GLOVES-1');
        self::assertNull(ProductSaleElementsQuery::create()->findPk($deletedId));

        $purchase = $this->purchase($order);

        self::assertSame('HELMET-1-'.$kept, $purchase->customData['contents'][0]['id']);
        self::assertSame('GLOVES-1', $purchase->customData['contents'][1]['id']);
    }

    public function testPurchaseReadsTheSaleElementsOfTheWholeOrderInOneQuery(): void
    {
        $this->useDeclinationIdentifiers();
        $order = $this->orderWithTwoProducts();
        $this->giveSaleElement($order, 'HELMET-1');
        $this->addLine($order, 'GLOVES-1');
        $this->addLine($order, 'BOOTS-1');
        $this->addLine($order, 'JACKET-1');
        $order = OrderQuery::create()->findPk($order->getId());

        $connection = $this->getPropelConnection();
        self::assertInstanceOf(ConnectionWrapper::class, $connection);
        $handler = new TestHandler();
        $connection->setLogger(new Logger('propel', [$handler]));
        $connection->useDebug(true);
        try {
            (new CustomDataBuilder())->forOrder($order);
        } finally {
            $connection->useDebug(false);
        }

        $saleElementQueries = array_filter(
            array_map(static fn (array|\Monolog\LogRecord $record): string => (string) ($record['message'] ?? $record->message), $handler->getRecords()),
            static fn (string $message): bool => str_contains($message, 'FROM product_sale_elements') || str_contains($message, 'FROM `product_sale_elements`'),
        );
        self::assertCount(1, $saleElementQueries, implode("\n", array_map(static fn ($r): string => (string) ($r->message ?? $r['message']), $handler->getRecords())));
    }

    private function useDeclinationIdentifiers(): void
    {
        MetaConversionsApi::setConfigValue(MetaConversionsApi::META_TRACKER_CONTENT_ID_FORMAT, MetaConversionsApi::CONTENT_ID_REFERENCE_DECLINATION);
    }

    private function defaultSaleElementId(Product $product): int
    {
        return (int) $product->getDefaultSaleElements()->getId();
    }

    private function addToCart(Product $product): ConversionEvent
    {
        $this->onRequest($this->visitorRequest(path: '/product/helmet'));
        $cart = $this->fixtures->cart();
        $cartItem = $this->fixtures->cartItem($cart, $product, null, ['quantity' => 1.0, 'price' => '10.000000']);
        $event = new CartEvent($cart);
        $event->setCartItem($cartItem);
        $event->setQuantity(1);
        $this->listener()->onCartAddItem($event);

        return $this->onlyQueuedEvent(ConversionTracker::ADD_TO_CART);
    }

    private function viewContent(Product $product): ConversionEvent
    {
        $request = $this->visitorRequest(path: '/product/helmet');
        $request->attributes->set('_view', 'product');
        $request->attributes->set('product_id', $product->getId());
        $this->onRequest($request);
        $kernel = self::$kernel;
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);
        (new PageViewListener($this->tracker(), new Logger('test', [$this->logs])))->onResponse(
            new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('<html></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8'])),
        );

        return $this->onlyQueuedEvent(ConversionTracker::VIEW_CONTENT);
    }

    private function purchase(Order $order): ConversionEvent
    {
        $order = OrderQuery::create()->findPk($order->getId()) ?? $order;
        $listener = $this->listener();
        $this->onRequest($this->visitorRequest(path: '/order/pay'));
        $listener->onOrderPlaced(new OrderEvent($order));
        $event = new OrderEvent($order);
        $event->setStatus((int) OrderStatusQuery::create()->findOneByCode(OrderStatus::CODE_PAID)?->getId());
        $listener->onOrderStatusUpdate($event);

        return $this->onlyQueuedEvent(ConversionTracker::PURCHASE);
    }

    /**
     * Links the first line of the order to the default sale element of a real product of that reference.
     */
    private function giveSaleElement(Order $order, string $reference): int
    {
        $saleElementId = $this->defaultSaleElementId($this->product($reference, $reference));
        $orderProduct = $order->getOrderProducts()->getFirst();
        self::assertInstanceOf(OrderProduct::class, $orderProduct);
        $orderProduct->setProductSaleElementsId($saleElementId)->save($this->getPropelConnection());

        return $saleElementId;
    }

    private function addLine(Order $order, string $reference): int
    {
        $saleElementId = $this->defaultSaleElementId($this->product($reference, $reference));
        $this->newLine($order, $reference, $saleElementId);

        return $saleElementId;
    }

    /**
     * A line whose sale element id points to nothing, as after the deletion of the sale element.
     */
    private function addDeletedLine(Order $order, string $reference): int
    {
        $deletedId = $this->defaultSaleElementId($this->product($reference, $reference)) + 900000;
        $this->newLine($order, $reference, $deletedId);

        return $deletedId;
    }

    private function newLine(Order $order, string $reference, int $saleElementId): void
    {
        $orderProduct = new OrderProduct();
        $orderProduct->setOrderId($order->getId());
        $orderProduct->setProductRef($reference);
        $orderProduct->setProductSaleElementsRef($reference.'-M');
        $orderProduct->setProductSaleElementsId($saleElementId);
        $orderProduct->setTitle($reference);
        $orderProduct->setQuantity(1.0);
        $orderProduct->setPrice('10.000000');
        $orderProduct->setPromoPrice('8.000000');
        $orderProduct->setWasNew(0);
        $orderProduct->setWasInPromo(0);
        $orderProduct->setVirtual(0);
        $orderProduct->setIsOffered(0);
        $orderProduct->save($this->getPropelConnection());
    }
}
