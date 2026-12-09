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

use MetaConversionsApi\Service\ConversionTracker;
use MetaConversionsApi\Service\PageRequest;
use MetaConversionsApi\Service\VisitorSnapshot;
use Symfony\Component\HttpFoundation\Request;
use Thelia\Core\Event\Cart\CartEvent;

final class EventSourceUrlTest extends ConversionTestCase
{
    public function testARequestOfALiveComponentSendsThePageOfTheVisitorFromTheReferer(): void
    {
        $request = $this->visitorRequest(path: '/_components/AddToCart/add');
        $request->headers->set('Referer', 'https://shop.test/product/helmet?color=red');
        $request->headers->set('Accept', 'application/vnd.live-component+html');

        $this->onRequest($request);
        $this->addToCart();

        self::assertSame('https://shop.test/product/helmet?color=red', $this->onlyQueuedEvent(ConversionTracker::ADD_TO_CART)->sourceUrl);
    }

    public function testAnXhrRequestSendsThePageOfTheVisitorFromTheReferer(): void
    {
        $request = $this->visitorRequest(path: '/cart/add');
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        $request->headers->set('Referer', 'https://shop.test/product/helmet');

        $this->onRequest($request);
        $this->addToCart();

        self::assertSame('https://shop.test/product/helmet', $this->onlyQueuedEvent(ConversionTracker::ADD_TO_CART)->sourceUrl);
    }

    public function testARefererOfAnotherHostIsIgnoredAndNoTechnicalAddressIsSent(): void
    {
        $request = $this->visitorRequest(path: '/_components/AddToCart/add');
        $request->headers->set('Referer', 'https://elsewhere.test/product/helmet');

        $this->onRequest($request);
        $this->addToCart();

        self::assertNull($this->onlyQueuedEvent(ConversionTracker::ADD_TO_CART)->sourceUrl);
    }

    public function testARefererOfAnotherPortOrAnotherSchemeIsIgnored(): void
    {
        $referers = [
            'port' => 'https://shop.test:8443/product/helmet',
            'scheme' => 'http://shop.test/product/helmet',
            'default port written out' => 'https://shop.test:443/product/helmet',
        ];

        foreach ($referers as $label => $referer) {
            $request = $this->visitorRequest(path: '/_components/AddToCart/add');
            $request->headers->set('Referer', $referer);

            $expected = 'default port written out' === $label ? $referer : null;
            self::assertSame($expected, VisitorSnapshot::fromRequest($request)->sourceUrl, $label);
        }
    }

    public function testAPurchaseFrozenByAComponentRequestWithoutRefererHasNoSourceUrl(): void
    {
        $order = $this->orderWithTwoProducts();
        $this->onRequest($this->visitorRequest(path: '/_components/Payment/choose'));
        $tracker = $this->tracker();

        $tracker->rememberVisitor($order);
        $tracker->trackPurchase($order);

        self::assertNull($this->onlyQueuedEvent(ConversionTracker::PURCHASE)->sourceUrl);
    }

    public function testAComponentRequestWithoutRefererSendsNoAddress(): void
    {
        $this->onRequest($this->visitorRequest(path: '/_components/AddToCart/add'));
        $this->addToCart();

        self::assertNull($this->onlyQueuedEvent(ConversionTracker::ADD_TO_CART)->sourceUrl);
    }

    public function testAFullPageKeepsItsOwnAddressWhateverTheReferer(): void
    {
        $request = $this->visitorRequest(path: '/checkout/delivery');
        $request->headers->set('Referer', 'https://shop.test/cart');
        $request->headers->set('Accept', 'text/html,application/xhtml+xml');

        $this->onRequest($request);
        $this->tracker()->trackInitiateCheckout();

        self::assertSame('https://shop.test/checkout/delivery', $this->onlyQueuedEvent(ConversionTracker::INITIATE_CHECKOUT)->sourceUrl);
    }

    public function testTheSnapshotFrozenOnAnOrderFollowsTheSameRule(): void
    {
        $component = $this->visitorRequest(path: '/_components/Payment/choose');
        $component->headers->set('Referer', 'https://shop.test/order/payment');
        self::assertSame('https://shop.test/order/payment', VisitorSnapshot::fromRequest($component)->sourceUrl);

        $foreign = $this->visitorRequest(path: '/_components/Payment/choose');
        $foreign->headers->set('Referer', 'https://elsewhere.test/order/payment');
        self::assertNull(VisitorSnapshot::fromRequest($foreign)->sourceUrl);

        self::assertSame('https://shop.test/order/invoice', VisitorSnapshot::fromRequest($this->visitorRequest(path: '/order/invoice'))->sourceUrl);
    }

    public function testWhatIsNotAFullPage(): void
    {
        self::assertFalse(PageRequest::isFullPage(Request::create('https://shop.test/_components/Cart/refresh')));
        self::assertFalse(PageRequest::isFullPage(Request::create('https://shop.test/api/front/products')));
        self::assertFalse(PageRequest::isFullPage(Request::create('https://shop.test/cart', server: ['HTTP_ACCEPT' => 'application/json'])));
        self::assertFalse(PageRequest::isFullPage(Request::create('https://shop.test/cart', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])));
        self::assertTrue(PageRequest::isFullPage(Request::create('https://shop.test/cart')));
    }

    private function addToCart(): void
    {
        $cart = $this->fixtures->cart();
        $cartItem = $this->fixtures->cartItem($cart, $this->product('HELMET-1', 'Helmet'), null, ['quantity' => 1.0, 'price' => '10.000000']);

        $event = new CartEvent($cart);
        $event->setCartItem($cartItem);
        $event->setQuantity(1);
        $this->listener()->onCartAddItem($event);
    }
}
