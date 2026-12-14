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
 * The `fbc` of an event: the Meta advertising click of the visitor, `fb.<subdomain index>.<creation time in
 * milliseconds>.<fbclid>`. Meta ignores a click older than 90 days and flags the event, so one is never sent.
 *
 * The cookie and the `fbclid` parameter both come from the visitor: the format is checked before anything is sent,
 * and the age is checked again at the moment of sending, since a value frozen on an order can expire in between.
 */
final readonly class FacebookClickId
{
    public const QUERY_PARAMETER = 'fbclid';

    /** Meta accepts a click for 90 days. */
    private const MAXIMUM_AGE_IN_SECONDS = 90 * 86400;

    /**
     * The cookie is written by the pixel in the browser, whose clock the server does not control: a few minutes of
     * drift are accepted, anything further in the future is forged or broken.
     */
    private const FUTURE_TOLERANCE_IN_SECONDS = 300;

    /**
     * Index 0 is the top-level domain, 1 the domain, 2 a subdomain. The optional last segment is the one added by the
     * Parameter Builder library of Meta; the value is case sensitive and sent as it is.
     */
    private const FORMAT = '/^fb\.[0-2]\.(?<created>\d{13})\.(?<click>[A-Za-z0-9_-]{1,255})(?:\.[A-Za-z0-9_-]{1,64})?$/D';

    /** Real identifiers are about a hundred characters; the bound keeps a forged value out of the payload. */
    private const CLICK_FORMAT = '/^[A-Za-z0-9_-]{1,255}$/D';

    /**
     * The value to send for this request, null when there is none worth sending. A `fbclid` in the address that the
     * cookie does not carry yet is a fresh click: Meta recommends building the value from it, so it is used.
     */
    public static function fromRequest(Request $request, int $now): ?string
    {
        $cookie = $request->cookies->all()[VisitorSnapshot::FACEBOOK_CLICK_COOKIE] ?? null;
        $cookie = \is_string($cookie) && self::isSendable(trim($cookie), $now) ? trim($cookie) : null;

        $parameter = $request->query->all()[self::QUERY_PARAMETER] ?? null;
        $click = \is_string($parameter) && 1 === preg_match(self::CLICK_FORMAT, $parameter) ? $parameter : null;

        if (null === $click || (null !== $cookie && self::clickOf($cookie) === $click)) {
            return $cookie;
        }

        return \sprintf('fb.1.%d.%s', $now * 1000, $click);
    }

    public static function isSendable(string $value, int $now): bool
    {
        if (1 !== preg_match(self::FORMAT, $value, $matches)) {
            return false;
        }

        $created = intdiv((int) $matches['created'], 1000);

        return $created <= $now + self::FUTURE_TOLERANCE_IN_SECONDS && $now - $created <= self::MAXIMUM_AGE_IN_SECONDS;
    }

    private static function clickOf(string $value): ?string
    {
        return 1 === preg_match(self::FORMAT, $value, $matches) ? $matches['click'] : null;
    }
}
