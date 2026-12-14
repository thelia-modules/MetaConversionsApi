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
use MetaConversionsApi\Service\PixelEventIds;
use Thelia\Core\Event\Order\OrderEvent;

/**
 * InitiateCheckout shares its identifier with the Meta pixel of the theme, as AddToCart does: only when the server
 * event is really queued.
 */
final class InitiateCheckoutEventIdTest extends ConversionTestCase
{
    public function testTheQueuedEventCarriesAnIdentifierTheThemeReadsOnce(): void
    {
        $this->onRequest($this->visitorRequest(path: '/order/delivery'));

        $this->listener()->onDeliveryAddressChosen();

        $event = $this->onlyQueuedEvent(ConversionTracker::INITIATE_CHECKOUT);
        self::assertNotNull($event->eventId);
        self::assertSame($event->eventId, $this->pixelEventId());
        self::assertNull($this->pixelEventId(), 'The identifier is handed to the pixel once.');
    }

    public function testASecondAddressInTheSameVisitSendsNothingAndLeavesNothingToRead(): void
    {
        $this->onRequest($this->visitorRequest());
        $listener = $this->listener();
        $listener->onDeliveryAddressChosen();
        $this->pixelEventId();
        $this->queue->drain();

        $listener->onDeliveryAddressChosen();

        self::assertSame([], $this->queuedEventNames());
        self::assertNull($this->pixelEventId());
    }

    public function testWithoutConsentNothingIsSentAndNothingIsRemembered(): void
    {
        foreach ([false, null] as $consent) {
            $this->onRequest($this->visitorRequest($consent));

            $this->listener()->onDeliveryAddressChosen();

            self::assertSame([], $this->queuedEventNames());
            self::assertNull($this->pixelEventId());
        }
    }

    public function testTheNextCheckoutAfterAnOrderGetsANewIdentifier(): void
    {
        $this->onRequest($this->visitorRequest());
        $listener = $this->listener();
        $listener->onDeliveryAddressChosen();
        $first = $this->onlyQueuedEvent(ConversionTracker::INITIATE_CHECKOUT)->eventId;
        $this->pixelEventId();
        $this->queue->drain();

        $listener->onOrderPlaced(new OrderEvent($this->fixtures->order()));
        $listener->onDeliveryAddressChosen();

        $second = $this->onlyQueuedEvent(ConversionTracker::INITIATE_CHECKOUT)->eventId;
        self::assertNotNull($second);
        self::assertNotSame($first, $second);
        self::assertSame($second, $this->pixelEventId());
    }

    private function pixelEventId(): ?string
    {
        return (new PixelEventIds($this->requestStack))->pull(ConversionTracker::INITIATE_CHECKOUT);
    }
}
