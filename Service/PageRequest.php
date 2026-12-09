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

/**
 * Tells a request for a full page of the shop from one made by the page itself (XHR, Turbo frame, live component,
 * API), and finds the page the visitor is on: the page address of a full page request, the `Referer` of the others
 * when it belongs to the same host, nothing rather than a technical address.
 */
final readonly class PageRequest
{
    /** Paths that never serve a page: API, live components and profiler (`/_…`). */
    private const IGNORED_PATH_PREFIXES = ['/api', '/_'];

    public static function isFullPage(Request $request): bool
    {
        if ($request->isXmlHttpRequest() || $request->headers->has('Turbo-Frame')) {
            return false;
        }

        foreach (self::IGNORED_PATH_PREFIXES as $prefix) {
            if (str_starts_with($request->getPathInfo(), $prefix)) {
                return false;
            }
        }

        $accept = (string) $request->headers->get('Accept', '');

        return '' === $accept || str_contains($accept, 'text/html') || str_contains($accept, '*/*');
    }

    public static function sourceUrl(Request $request): ?string
    {
        if (self::isFullPage($request)) {
            return $request->getUri();
        }

        $referer = trim((string) $request->headers->get('Referer', ''));
        $parts = parse_url($referer);
        if (false === $parts || !\in_array($parts['scheme'] ?? null, ['http', 'https'], true) || !isset($parts['host'])) {
            return null;
        }

        $scheme = $parts['scheme'];
        $defaultPort = 'https' === $scheme ? 443 : 80;

        $sameOrigin = $scheme === $request->getScheme()
            && 0 === strcasecmp($parts['host'], $request->getHost())
            && ($parts['port'] ?? $defaultPort) === $request->getPort();

        return $sameOrigin ? $referer : null;
    }
}
