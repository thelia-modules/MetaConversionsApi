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
use MetaConversionsApi\Service\FacebookClickId;
use MetaConversionsApi\Service\VisitorSnapshot;
use MetaConversionsApi\Service\VisitorSnapshotStore;
use Symfony\Component\HttpFoundation\Request;

/**
 * The `fbc` of an event comes from the visitor: it is sent only when it is well formed and at most 90 days old, and
 * its absence never stops an event.
 */
final class FacebookClickIdTest extends ConversionTestCase
{
    private const DAY_IN_SECONDS = 86400;
    private const NOW = 1800000000;

    public function testACookieOf89DaysIsSent(): void
    {
        $cookie = $this->cookie(daysOld: 89);

        self::assertSame($cookie, $this->pageViewUserData($this->requestWith($cookie))['fbc'] ?? null);
    }

    public function testACookieOf91DaysIsNotSentAndThePageViewStillIs(): void
    {
        $userData = $this->pageViewUserData($this->requestWith($this->cookie(daysOld: 91)));

        self::assertArrayNotHasKey('fbc', $userData);
        self::assertSame(self::VISITOR_FBP, $userData['fbp'], 'The rest of the event is untouched.');
    }

    public function testAnAddToCartDoesNotSendAnExpiredCookieEither(): void
    {
        $this->onRequest($this->requestWith($this->cookie(daysOld: 120)));
        $cart = $this->fixtures->cart();
        $cartItem = $this->fixtures->cartItem($cart, $this->product('HELMET-1', 'Helmet'), null, ['quantity' => 1.0, 'price' => '10.000000']);

        $this->tracker()->trackAddToCart($cartItem, 1.0, null);

        self::assertArrayNotHasKey('fbc', $this->onlyQueuedEvent(ConversionTracker::ADD_TO_CART)->userData);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedCookies(): array
    {
        $recent = (time() - 60) * 1000;

        return [
            'wrong prefix' => ['xx.1.'.$recent.'.IwAR0abc'],
            'no prefix' => [$recent.'.IwAR0abc'],
            'subdomain index out of range' => ['fb.7.'.$recent.'.IwAR0abc'],
            'non numeric timestamp' => ['fb.1.yesterday.IwAR0abc'],
            'timestamp in seconds' => ['fb.1.'.(time() - 60).'.IwAR0abc'],
            'forbidden characters' => ['fb.1.'.$recent.'.IwAR0<script>'],
            'space in the click id' => ['fb.1.'.$recent.'.IwAR0 abc'],
            'click id too long' => ['fb.1.'.$recent.'.'.str_repeat('a', 256)],
            'empty click id' => ['fb.1.'.$recent.'.'],
            'sixth segment' => ['fb.1.'.$recent.'.IwAR0abc.ABcDEFGh.extra'],
            'forbidden character in the appendix' => ['fb.1.'.$recent.'.IwAR0abc.AB<c>'],
            'empty appendix' => ['fb.1.'.$recent.'.IwAR0abc.'],
            'appendix too long' => ['fb.1.'.$recent.'.IwAR0abc.'.str_repeat('a', 65)],
            'creation in the future' => ['fb.1.'.((time() + 3600) * 1000).'.IwAR0abc'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedCookies')]
    public function testAMalformedCookieIsNotSent(string $cookie): void
    {
        $userData = $this->pageViewUserData($this->requestWith($cookie));

        self::assertArrayNotHasKey('fbc', $userData);
        self::assertSame(self::VISITOR_FBP, $userData['fbp']);
    }

    public function testACookieAFewMinutesInTheFutureIsToleratedForClockDrift(): void
    {
        $cookie = 'fb.1.'.((time() + 120) * 1000).'.IwAR0abc';

        self::assertSame($cookie, $this->pageViewUserData($this->requestWith($cookie))['fbc'] ?? null);
    }

    public function testWithoutACookieAFbclidOfTheAddressBuildsIt(): void
    {
        $before = time();
        $userData = $this->pageViewUserData($this->requestWith(null, 'IwAR0-valid_Click123'));
        $after = time();

        self::assertMatchesRegularExpression('/^fb\.1\.(\d{13})\.IwAR0-valid_Click123$/', $userData['fbc'] ?? '');
        $createdSeconds = intdiv((int) explode('.', $userData['fbc'])[2], 1000);
        self::assertGreaterThanOrEqual($before, $createdSeconds);
        self::assertLessThanOrEqual($after, $createdSeconds);
    }

    public function testAnInvalidFbclidBuildsNothing(): void
    {
        foreach (['bad value', 'IwAR0<b>', str_repeat('a', 256), ''] as $fbclid) {
            self::assertArrayNotHasKey('fbc', $this->pageViewUserData($this->requestWith(null, $fbclid)), $fbclid);
        }

        $arrayParameter = Request::create('https://shop.test/?fbclid[]=IwAR0abc', 'GET', [], ['axeptio_authorized_vendors' => ',facebook_pixel,']);
        self::assertArrayNotHasKey('fbc', $this->pageViewUserData($arrayParameter));
    }

    public function testAnExpiredCookieIsReplacedByTheFbclidOfTheAddress(): void
    {
        $userData = $this->pageViewUserData($this->requestWith($this->cookie(daysOld: 120), 'IwAR0fresh'));

        self::assertStringEndsWith('.IwAR0fresh', $userData['fbc'] ?? '');
        self::assertGreaterThan((time() - 60) * 1000, (int) explode('.', $userData['fbc'])[2]);
    }

    public function testTheCookieOfTheSameClickKeepsItsOwnCreationTime(): void
    {
        $cookie = $this->cookie(daysOld: 10, click: 'IwAR0same');

        self::assertSame($cookie, $this->pageViewUserData($this->requestWith($cookie, 'IwAR0same'))['fbc'] ?? null);
    }

    public function testASnapshotSavedWithAValidValueIsNotSentOnceExpired(): void
    {
        $createdAt = time() - 89 * self::DAY_IN_SECONDS;
        $snapshot = VisitorSnapshot::fromRequest($this->requestWith('fb.1.'.($createdAt * 1000).'.IwAR0abc'));
        self::assertNotNull($snapshot->facebookClickId, 'Valid when the order is placed.');

        $stored = new VisitorSnapshotStore();
        $order = $this->orderWithTwoProducts();
        $stored->save((int) $order->getId(), $snapshot);
        $reloaded = $stored->find((int) $order->getId());
        self::assertNotNull($reloaded);

        self::assertArrayHasKey('fbc', $reloaded->userData($createdAt + 89 * self::DAY_IN_SECONDS + 3600));
        self::assertArrayNotHasKey('fbc', $reloaded->userData($createdAt + 91 * self::DAY_IN_SECONDS));
    }

    public function testPurchaseDoesNotSendAnExpiredSnapshotValueButIsSent(): void
    {
        $order = $this->orderWithTwoProducts();
        $expired = new VisitorSnapshot(self::VISITOR_IP, self::VISITOR_USER_AGENT, $this->cookie(daysOld: 95), self::VISITOR_FBP, 'https://shop.test/order/pay');
        (new VisitorSnapshotStore())->save((int) $order->getId(), $expired);

        $this->tracker()->trackPurchase($order);

        $userData = $this->onlyQueuedEvent(ConversionTracker::PURCHASE)->userData;
        self::assertArrayNotHasKey('fbc', $userData);
        self::assertSame(self::VISITOR_FBP, $userData['fbp']);
    }

    public function testPurchaseKeepsAValidSnapshotValue(): void
    {
        $order = $this->orderWithTwoProducts();
        $cookie = $this->cookie(daysOld: 5);
        (new VisitorSnapshotStore())->save((int) $order->getId(), new VisitorSnapshot(self::VISITOR_IP, self::VISITOR_USER_AGENT, $cookie, self::VISITOR_FBP, 'https://shop.test/order/pay'));

        $this->tracker()->trackPurchase($order);

        self::assertSame($cookie, $this->onlyQueuedEvent(ConversionTracker::PURCHASE)->userData['fbc'] ?? null);
    }

    public function testAnOrderPlacedOnAFbclidPageFreezesTheBuiltValue(): void
    {
        $order = $this->orderWithTwoProducts();
        $this->onRequest($this->requestWith(null, 'IwAR0order'));
        $tracker = $this->tracker();

        $tracker->rememberVisitor($order);
        $tracker->trackPurchase($order);

        self::assertStringEndsWith('.IwAR0order', $this->onlyQueuedEvent(ConversionTracker::PURCHASE)->userData['fbc'] ?? '');
    }

    public function testTheOfficialParameterBuilderExampleIsSentUnchanged(): void
    {
        $cookie = 'fb.1.'.((time() - 60) * 1000).'.AbCdEfGhIjKlMnOpQrStUvWxYz1234567890.ABcDEFGh';

        self::assertSame($cookie, $this->pageViewUserData($this->requestWith($cookie))['fbc'] ?? null);
    }

    public function testACookieWithAnAppendixOfTheSameClickKeepsItsDate(): void
    {
        $cookie = 'fb.1.'.((time() - 10 * self::DAY_IN_SECONDS) * 1000).'.IwAR0same.ABcDEFGh';

        self::assertSame($cookie, $this->pageViewUserData($this->requestWith($cookie, 'IwAR0same'))['fbc'] ?? null);
    }

    public function testACookieOfAnotherClickIsReplacedByTheFbclidOfTheAddress(): void
    {
        $userData = $this->pageViewUserData($this->requestWith($this->cookie(daysOld: 10, click: 'IwAR0old'), 'IwAR0new'));

        self::assertMatchesRegularExpression('/^fb\.1\.\d{13}\.IwAR0new$/', $userData['fbc'] ?? '');
    }

    public function testACookieReceivedAsAnArrayIsIgnored(): void
    {
        $request = Request::create('https://shop.test/cart', 'GET', [], ['_fbc' => [$this->cookie(daysOld: 1)], '_fbp' => self::VISITOR_FBP, 'axeptio_authorized_vendors' => ',facebook_pixel,']);

        self::assertArrayNotHasKey('fbc', $this->pageViewUserData($request));
    }

    public function testASnapshotReadBackWithAMalformedRecentValueDoesNotSendIt(): void
    {
        $order = $this->orderWithTwoProducts();
        $store = new VisitorSnapshotStore();
        $store->save((int) $order->getId(), new VisitorSnapshot(self::VISITOR_IP, self::VISITOR_USER_AGENT, 'fb.1.'.((time() - 60) * 1000).'.Iw<AR>', self::VISITOR_FBP, null));
        $reloaded = $store->find((int) $order->getId());
        self::assertNotNull($reloaded);

        self::assertArrayNotHasKey('fbc', $reloaded->userData(time()));
    }

    /**
     * @return array<string, array{int, bool}> creation time in seconds, expected
     */
    public static function boundaries(): array
    {
        return [
            '90 days exactly' => [self::NOW - 90 * 86400, true],
            '90 days and 1 second' => [self::NOW - 90 * 86400 - 1, false],
            '300 seconds in the future' => [self::NOW + 300, true],
            '301 seconds in the future' => [self::NOW + 301, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('boundaries')]
    public function testTheExactBoundsOfTheAgeCheck(int $createdAt, bool $expected): void
    {
        self::assertSame($expected, FacebookClickId::isSendable('fb.1.'.($createdAt * 1000).'.IwAR0abc', self::NOW));
    }

    public function testTheBuiltValueIsDatedFromTheGivenNowAndCarriesNoAppendix(): void
    {
        $request = Request::create('https://shop.test/?fbclid=IwAR0abc');

        self::assertSame('fb.1.'.(self::NOW * 1000).'.IwAR0abc', FacebookClickId::fromRequest($request, self::NOW));
    }

    private function cookie(int $daysOld, string $click = 'IwAR0abc'): string
    {
        return \sprintf('fb.1.%d.%s', (time() - $daysOld * self::DAY_IN_SECONDS) * 1000, $click);
    }

    private function requestWith(?string $cookie, ?string $fbclid = null): Request
    {
        $request = $this->visitorRequest();
        $request = Request::create(
            'https://shop.test/cart'.(null === $fbclid ? '' : '?'.http_build_query(['fbclid' => $fbclid])),
            'GET',
            [],
            $request->cookies->all() + (null === $cookie ? [] : ['_fbc' => $cookie]),
            [],
            ['REMOTE_ADDR' => self::VISITOR_IP, 'HTTP_USER_AGENT' => self::VISITOR_USER_AGENT],
        );

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function pageViewUserData(Request $request): array
    {
        $this->queue->reset();
        $this->onRequest($request);
        $this->tracker()->trackPageView();

        return $this->onlyQueuedEvent(ConversionTracker::PAGE_VIEW)->userData;
    }
}
