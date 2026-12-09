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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The identifier of the last server event of a kind, kept in the session until the theme hands it to the Meta pixel
 * (Twig: `meta_conversions_api_event_id('AddToCart')`), so that Meta counts the conversion once.
 */
final readonly class PixelEventIds
{
    public const SESSION_KEY = 'metaconversionsapi.pixel_event_ids';

    /** Events of a page display: the identifier lives in the request, the template needs it before the event is queued. */
    public const REQUEST_EVENTS = ['ViewContent'];

    private const REQUEST_ATTRIBUTE_PREFIX = '_meta_conversions_api_event_id.';

    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function remember(string $eventName, string $eventId): void
    {
        $session = $this->session();
        if (null === $session) {
            return;
        }

        $eventIds = $session->get(self::SESSION_KEY, []);
        $eventIds = \is_array($eventIds) ? $eventIds : [];
        $eventIds[$eventName] = $eventId;

        $session->set(self::SESSION_KEY, $eventIds);
    }

    /**
     * Read once: the identifier is removed so that the pixel never sends it twice.
     */
    public function pull(string $eventName): ?string
    {
        if (\in_array($eventName, self::REQUEST_EVENTS, true)) {
            return $this->pageEventId($eventName);
        }

        $session = $this->session();
        if (null === $session) {
            return null;
        }

        $eventIds = $session->get(self::SESSION_KEY, []);
        if (!\is_array($eventIds) || !\is_string($eventIds[$eventName] ?? null)) {
            return null;
        }

        $eventId = $eventIds[$eventName];
        unset($eventIds[$eventName]);
        $session->set(self::SESSION_KEY, $eventIds);

        return $eventId;
    }

    /**
     * The identifier of the event of this page display, the same for the template and the server event: created by
     * the first caller, null without a request.
     */
    public function pageEventId(string $eventName): ?string
    {
        $request = $this->requestStack->getMainRequest();
        if (null === $request) {
            return null;
        }

        $attribute = self::REQUEST_ATTRIBUTE_PREFIX.$eventName;
        if (!\is_string($request->attributes->get($attribute))) {
            $request->attributes->set($attribute, bin2hex(random_bytes(16)));
        }

        return $request->attributes->get($attribute);
    }

    /**
     * Whether the template of this request asked for the identifier of a page event.
     */
    public function hasPageEventId(Request $request): bool
    {
        foreach (self::REQUEST_EVENTS as $eventName) {
            if (\is_string($request->attributes->get(self::REQUEST_ATTRIBUTE_PREFIX.$eventName))) {
                return true;
            }
        }

        return false;
    }

    private function session(): ?SessionInterface
    {
        $request = $this->requestStack->getMainRequest();

        return null !== $request && $request->hasSession() ? $request->getSession() : null;
    }
}
