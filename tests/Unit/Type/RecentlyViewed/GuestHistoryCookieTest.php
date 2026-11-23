<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\Type\RecentlyViewed\GuestHistoryCookie;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * The guest cookie (R3, R4): format, validation, flags and lifetime.
 */
class GuestHistoryCookieTest extends TestCase
{
    private const NOW = 1_795_000_000_000;

    public function testRoundTrip(): void
    {
        $list = RecentlyViewedList::empty()
            ->record(md5('a'), self::NOW - 2000)
            ->record(md5('b'), self::NOW - 1000);

        $decoded = GuestHistoryCookie::decode(GuestHistoryCookie::encode($list), self::NOW);

        static::assertSame($list->getEntries(), $decoded->getEntries());
    }

    public function testInvalidEntriesAreIgnored(): void
    {
        $value = implode('_', [
            md5('a') . '.' . (self::NOW - 1000),
            'not-an-id.' . self::NOW,
            md5('b') . '.yesterday',
            md5('c'),
            strtoupper(md5('d')) . '.' . (self::NOW - 2000),
        ]);

        static::assertSame([md5('a'), md5('d')], GuestHistoryCookie::decode($value, self::NOW)->getProductIds());
    }

    public function testATwentyEntryCookieStaysSmall(): void
    {
        $list = RecentlyViewedList::empty();
        for ($i = 0; $i < 25; ++$i) {
            $list = $list->record(md5((string) $i), self::NOW + $i);
        }

        $cookie = GuestHistoryCookie::create($list, new Request(), self::NOW);

        static::assertLessThan(1000, \strlen((string) $cookie->getValue()));
        static::assertSame(20, GuestHistoryCookie::decode((string) $cookie->getValue(), self::NOW)->count());
    }

    public function testCookieFlagsAndThirtyDayLifetime(): void
    {
        $request = Request::create('https://shop.example/detail/1');
        $cookie = GuestHistoryCookie::create(RecentlyViewedList::empty()->record(md5('a'), self::NOW), $request, self::NOW);

        static::assertSame(GuestHistoryCookie::NAME, $cookie->getName());
        static::assertSame(intdiv(self::NOW, 1000) + 30 * 86_400, $cookie->getExpiresTime());
        static::assertTrue($cookie->isHttpOnly());
        static::assertTrue($cookie->isSecure());
        static::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
        static::assertSame('/', $cookie->getPath());
    }

    public function testEmptyListExpiresTheCookie(): void
    {
        $cookie = GuestHistoryCookie::create(RecentlyViewedList::empty(), new Request(), self::NOW);

        static::assertTrue($cookie->isCleared());
    }

    public function testReadsFromTheRequest(): void
    {
        $request = new Request(cookies: [GuestHistoryCookie::NAME => md5('a') . '.' . (self::NOW - 1)]);

        static::assertTrue(GuestHistoryCookie::has($request));
        static::assertSame([md5('a')], GuestHistoryCookie::read($request, self::NOW)->getProductIds());
        static::assertTrue(GuestHistoryCookie::read(new Request(), self::NOW)->isEmpty());
    }
}
