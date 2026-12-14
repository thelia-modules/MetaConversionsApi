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
use MetaConversionsApi\Service\VisitorSnapshot;
use Symfony\Component\HttpFoundation\Request;

/**
 * A cookie or a parameter the visitor sends malformed (an array `name[]=x`, a product identifier that is not a whole
 * number) is ignored: it never interrupts the request.
 */
final class MalformedInputTest extends ConversionTestCase
{
    public function testABrowserCookieSentAsAnArrayIsIgnored(): void
    {
        $request = Request::create('https://shop.test/cart', 'GET', [], ['_fbp' => ['x']]);

        self::assertArrayNotHasKey('fbp', VisitorSnapshot::fromRequest($request)->userData());
    }

    public function testAConsentCookieSentAsAnArrayCountsAsNoConsent(): void
    {
        foreach (['axeptio_authorized_vendors', 'axeptio_cookies'] as $name) {
            $this->queue->reset();
            $this->onRequest(Request::create('https://shop.test/cart', 'GET', [], [$name => ['x']]));

            $this->tracker()->trackPageView();

            self::assertSame([], $this->queuedEventNames(), $name);
        }
    }

    public function testAProductIdParameterSentAsAnArrayQueuesNoViewContent(): void
    {
        $request = Request::create('https://shop.test/product?product_id[]=1', 'GET', [], ['axeptio_authorized_vendors' => ',facebook_pixel,']);
        $request->attributes->set('_view', 'product');
        $this->onRequest($request);

        $this->tracker()->trackViewContent();

        self::assertNotContains(ConversionTracker::VIEW_CONTENT, $this->queuedEventNames());
    }

    public function testAProductIdParameterThatIsNotAWholeNumberQueuesNoViewContent(): void
    {
        foreach (['abc', '', '1.5', '12abc'] as $value) {
            $this->queue->reset();
            $request = Request::create('https://shop.test/product', 'GET', ['product_id' => $value], ['axeptio_authorized_vendors' => ',facebook_pixel,']);
            $request->attributes->set('_view', 'product');
            $this->onRequest($request);

            $this->tracker()->trackViewContent();

            self::assertNotContains(ConversionTracker::VIEW_CONTENT, $this->queuedEventNames(), '"'.$value.'"');
        }
    }
}
