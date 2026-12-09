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

namespace MetaConversionsApi\EventListener;

use MetaConversionsApi\Service\PixelEventIds;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A page whose template asked for the identifier of a page event holds a value that belongs to one display: the
 * response must never be shared between visitors, or Meta would merge their pixel events. The core shared cache
 * decides on the response (KernelEvents::RESPONSE, priority -1026) and leaves a `no-store` response alone, so this
 * runs before it. A page that asked for no identifier is not touched.
 */
final readonly class PixelEventIdPrivacyListener implements EventSubscriberInterface
{
    public const PRIORITY = -16;

    public function __construct(
        private PixelEventIds $pixelEventIds,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onResponse', self::PRIORITY],
        ];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->pixelEventIds->hasPageEventId($event->getRequest())) {
            return;
        }

        $response = $event->getResponse();
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
    }
}
