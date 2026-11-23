<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\Controller\Storefront\RecentlyViewedController;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\GuestHistoryCookie;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The record and clear routes (R2, R4, resolved Q6): consent decides whether
 * anything is written; guests get the cookie, customers table rows.
 */
class RecentlyViewedControllerTest extends TestCase
{
    private const NOW = '2026-11-23 12:00:00';

    private StaticRecentlyViewedStore $store;

    private MockClock $clock;

    private RecentlyViewedController $controller;

    protected function setUp(): void
    {
        $this->store = new StaticRecentlyViewedStore();
        $this->clock = new MockClock(self::NOW, 'UTC');
        $this->controller = new RecentlyViewedController(new RecentlyViewedHistory($this->store, $this->clock));
    }

    public function testGuestWithoutConsentGetsNothingWritten(): void
    {
        $response = $this->controller->record(self::post(md5('a'), consent: false), Contexts::guest());

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([], $response->headers->getCookies());
        static::assertSame([], $this->store->writes);
    }

    public function testCustomerWithoutConsentGetsNothingWritten(): void
    {
        $response = $this->controller->record(self::post(md5('a'), consent: false), Contexts::customer('c1'));

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([], $response->headers->getCookies());
        static::assertSame([], $this->store->writes);
    }

    public function testGuestWithConsentGetsTheCookie(): void
    {
        $response = $this->controller->record(self::post(md5('a')), Contexts::guest());
        $cookie = self::historyCookie($response);
        static::assertNotNull($cookie);
        static::assertSame([md5('a')], GuestHistoryCookie::decode((string) $cookie->getValue(), $this->nowMs())->getProductIds());
        static::assertSame([], $this->store->writes, 'guests never write the table');

        // the next view is added in front of the cookie's list
        $this->clock->sleep(1);
        $response = $this->controller->record(self::post(md5('b'), history: (string) $cookie->getValue()), Contexts::guest());
        $cookie = self::historyCookie($response);
        static::assertNotNull($cookie);
        static::assertSame([md5('b'), md5('a')], GuestHistoryCookie::decode((string) $cookie->getValue(), $this->nowMs())->getProductIds());
    }

    public function testCustomerWithConsentGetsTableRows(): void
    {
        $customer = Contexts::customer('c1');
        foreach (['a', 'b', 'c'] as $name) {
            $response = $this->controller->record(self::post(md5($name)), $customer);
            static::assertSame([], $response->headers->getCookies(), 'customers get no cookie');
            $this->clock->sleep(0.001);
        }

        static::assertSame([md5('c'), md5('b'), md5('a')], array_keys($this->store->lists['c1']));
    }

    public function testGuestAccountCountsAsGuest(): void
    {
        $response = $this->controller->record(self::post(md5('a')), Contexts::customer('guestaccount', guestAccount: true));

        static::assertNotNull(self::historyCookie($response));
        static::assertSame([], $this->store->writes);
    }

    public function testUppercaseProductIdIsRecordedLowercase(): void
    {
        $response = $this->controller->record(self::post(strtoupper(md5('a'))), Contexts::customer('c1'));

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([md5('a')], array_keys($this->store->lists['c1']));
    }

    public function testCustomerViewWritesOnlyItsRow(): void
    {
        $this->controller->record(self::post(md5('a')), Contexts::customer('c1'));

        static::assertSame(['record:c1:' . md5('a')], $this->store->writes, 'one upserted row, no list replace');
    }

    public function testInvalidProductIdIsRejected(): void
    {
        static::assertSame(Response::HTTP_BAD_REQUEST, $this->controller->record(self::post('nope'), Contexts::guest())->getStatusCode());
        static::assertSame(Response::HTTP_BAD_REQUEST, $this->controller->record(new Request(cookies: [ConsentCookie::NAME => '1']), Contexts::guest())->getStatusCode());
    }

    public function testJsonBodyIsAccepted(): void
    {
        $request = Request::create('/mn-recommendations/recently-viewed', 'POST', [], [ConsentCookie::NAME => '1'], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['productId' => md5('a')], \JSON_THROW_ON_ERROR));

        static::assertNotNull(self::historyCookie($this->controller->record($request, Contexts::guest())));
    }

    public function testClearExpiresTheCookieAndDeletesTheCustomerRows(): void
    {
        $this->store->lists['c1'] = [md5('a') => $this->nowMs()];

        $response = $this->controller->clear(new Request(), Contexts::customer('c1'));

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        $cookie = self::historyCookie($response);
        static::assertNotNull($cookie);
        static::assertTrue($cookie->isCleared());
        static::assertArrayNotHasKey('c1', $this->store->lists);
    }

    public function testClearForAGuestOnlyExpiresTheCookie(): void
    {
        $response = $this->controller->clear(new Request(cookies: [GuestHistoryCookie::NAME => md5('a') . '.1']), Contexts::guest());

        static::assertTrue(self::historyCookie($response)?->isCleared());
        static::assertSame([], $this->store->writes);
    }

    public function testRoutesAreNotHttpCached(): void
    {
        $attributes = (new \ReflectionClass(RecentlyViewedController::class))->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
        static::assertCount(1, $attributes);
        $defaults = $attributes[0]->newInstance()->defaults;

        static::assertFalse($defaults['_httpCache']);
        static::assertTrue($defaults['XmlHttpRequest']);
        static::assertSame(['storefront'], $defaults['_routeScope']);
    }

    private static function post(string $productId, bool $consent = true, ?string $history = null): Request
    {
        $cookies = $consent ? [ConsentCookie::NAME => ConsentCookie::VALUE] : [];
        if ($history !== null) {
            $cookies[GuestHistoryCookie::NAME] = $history;
        }

        return new Request(request: ['productId' => $productId], cookies: $cookies);
    }



    private static function historyCookie(Response $response): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === GuestHistoryCookie::NAME) {
                return $cookie;
            }
        }

        return null;
    }

    private function nowMs(): int
    {
        $now = $this->clock->now();

        return $now->getTimestamp() * 1000 + (int) $now->format('v');
    }
}
