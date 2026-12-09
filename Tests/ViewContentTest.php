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
use MetaConversionsApi\EventListener\PixelEventIdPrivacyListener;
use MetaConversionsApi\Service\ConversionEvent;
use MetaConversionsApi\Service\ConversionTracker;
use MetaConversionsApi\Service\PixelEventIds;
use Monolog\Logger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Thelia\Core\SharedCache\SharedCacheMode;
use Thelia\Model\ConfigQuery;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ViewContentTest extends ConversionTestCase
{
    public function testAProductPageQueuesAViewContentWithTheIdentifierGivenToThePixel(): void
    {
        $product = $this->product('HELMET-1', 'Helmet');
        $request = $this->productPageRequest($product->getId());
        $this->onRequest($request);

        // The template runs first, while the page is rendered, then the response listener.
        $identifierOfThePixel = (new PixelEventIds($this->requestStack))->pull(ConversionTracker::VIEW_CONTENT);
        $this->respond($request);

        $viewContent = $this->onlyQueuedEvent(ConversionTracker::VIEW_CONTENT);
        self::assertNotNull($identifierOfThePixel);
        self::assertSame($identifierOfThePixel, $viewContent->eventId);
        self::assertSame('https://shop.test/product/helmet', $viewContent->sourceUrl);
        self::assertSame('product', $viewContent->customData['content_type']);
        self::assertSame(['HELMET-1'], $viewContent->customData['content_ids']);
        self::assertSame('HELMET-1', $viewContent->customData['contents'][0]['id']);
        self::assertSame(self::VISITOR_IP, $viewContent->userData['client_ip_address']);
        self::assertSame(1, $this->countEvents(ConversionTracker::PAGE_VIEW), 'PageView is still sent.');
    }

    public function testThePixelAndTheServerShareTheSameIdentifierWhateverTheOrder(): void
    {
        $product = $this->product('HELMET-1', 'Helmet');
        $request = $this->productPageRequest($product->getId());
        $this->onRequest($request);

        $this->respond($request);
        $identifierOfThePixel = (new PixelEventIds($this->requestStack))->pull(ConversionTracker::VIEW_CONTENT);

        self::assertSame($identifierOfThePixel, $this->onlyQueuedEvent(ConversionTracker::VIEW_CONTENT)->eventId);
    }

    public function testTheProductIdMayComeFromTheQueryString(): void
    {
        $product = $this->product('HELMET-1', 'Helmet');
        $request = $this->productPageRequest($product->getId(), asAttribute: false);
        $this->onRequest($request);
        $this->respond($request);

        self::assertSame(['HELMET-1'], $this->onlyQueuedEvent(ConversionTracker::VIEW_CONTENT)->customData['content_ids']);
    }

    public function testNothingIsSentWithoutTheConsentOfTheVisitor(): void
    {
        $product = $this->product('HELMET-1', 'Helmet');
        foreach ([false, null] as $consent) {
            $request = $this->productPageRequest($product->getId(), consent: $consent);
            $this->onRequest($request);
            $this->respond($request);
        }

        self::assertSame([], $this->queuedEventNames());
    }

    public function testNothingIsSentForARequestOfALiveComponent(): void
    {
        $product = $this->product('HELMET-1', 'Helmet');
        $request = $this->productPageRequest($product->getId(), path: '/_components/ProductSelector/select');
        $request->headers->set('Referer', 'https://shop.test/product/helmet');
        $this->onRequest($request);

        $this->respond($request);
        $this->tracker()->trackViewContent();

        self::assertSame([], $this->queuedEventNames());
    }

    public function testAPageThatIsNotAProductSendsNoViewContent(): void
    {
        $request = $this->visitorRequest(path: '/category/helmets');
        $request->attributes->set('_view', 'category');
        $request->attributes->set('category_id', 1);
        $this->onRequest($request);
        $this->respond($request);

        self::assertSame([ConversionTracker::PAGE_VIEW], $this->queuedEventNames());
    }

    public function testAnUnknownProductSendsNoViewContent(): void
    {
        $request = $this->productPageRequest(999999999);
        $this->onRequest($request);
        $this->respond($request);

        self::assertSame([ConversionTracker::PAGE_VIEW], $this->queuedEventNames());
    }

    public function testAPageThatAskedForTheIdentifierIsNeverSharedByTheCoreCache(): void
    {
        ConfigQuery::write(SharedCacheMode::CONFIG_KEY, SharedCacheMode::ENABLED->value);
        $kernel = self::$kernel;
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);
        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        // The compiled test container is never rebuilt: the module listener is added by hand (the module registers it by
        // autoconfiguration, like its other listeners); the listener of the core is the real one.
        $dispatcher->addSubscriber(new PixelEventIdPrivacyListener(new PixelEventIds($this->requestStack)));
        $product = $this->product('HELMET-1', 'Helmet');

        $serve = function (bool $templateAsksForTheIdentifier) use ($kernel, $dispatcher, $product): Response {
            $request = Request::create('https://shop.test/product/helmet');
            $request->attributes->set('_view', 'product');
            $request->attributes->set('product_id', $product->getId());
            $this->onRequest($request);
            if ($templateAsksForTheIdentifier) {
                (new PixelEventIds($this->requestStack))->pull(ConversionTracker::VIEW_CONTENT);
            }

            $response = new Response('<html></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
            $dispatcher->dispatch(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response), KernelEvents::RESPONSE);

            return $response;
        };

        try {
            $withoutIdentifier = $serve(false);
            self::assertTrue($withoutIdentifier->headers->hasCacheControlDirective('public'), 'Control: the core shares this page, so the test reaches its real decision.');

            $withIdentifier = $serve(true);
            self::assertFalse($withIdentifier->headers->hasCacheControlDirective('public'));
            self::assertTrue($withIdentifier->headers->hasCacheControlDirective('no-store'));
        } finally {
            ConfigQuery::write(SharedCacheMode::CONFIG_KEY, SharedCacheMode::DISABLED->value);
        }
    }

    private function productPageRequest(int $productId, ?bool $consent = true, string $path = '/product/helmet', bool $asAttribute = true): Request
    {
        $request = $this->visitorRequest($consent, $path);
        $request->attributes->set('_view', 'product');
        if ($asAttribute) {
            $request->attributes->set('product_id', $productId);
        } else {
            $request->query->set('product_id', (string) $productId);
        }

        return $request;
    }

    private function countEvents(string $name): int
    {
        return \count(array_filter($this->queue->events(), static fn (ConversionEvent $event): bool => $event->name === $name));
    }

    private function respond(Request $request): void
    {
        $kernel = self::$kernel;
        self::assertInstanceOf(HttpKernelInterface::class, $kernel);

        $response = new Response('<html></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        (new PageViewListener($this->tracker(), new Logger('test', [$this->logs])))->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
    }
}
