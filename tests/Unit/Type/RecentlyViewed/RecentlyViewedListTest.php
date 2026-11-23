<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use PHPUnit\Framework\TestCase;

/**
 * List maths of recently viewed (R1, R3, R5).
 */
class RecentlyViewedListTest extends TestCase
{
    private const NOW = 1_795_000_000_000;

    private const MINUTE = 60_000;

    private const DAY = 86_400_000;

    public function testViewsAreNewestFirst(): void
    {
        // R1: A, B, C viewed → C, B, A
        $list = RecentlyViewedList::empty()
            ->record(self::id('a'), self::NOW - 3 * self::MINUTE)
            ->record(self::id('b'), self::NOW - 2 * self::MINUTE)
            ->record(self::id('c'), self::NOW - self::MINUTE);

        static::assertSame([self::id('c'), self::id('b'), self::id('a')], $list->getProductIds());
    }

    public function testViewsInTheSameMillisecondKeepTheirOrder(): void
    {
        $list = RecentlyViewedList::empty()
            ->record(self::id('a'), self::NOW)
            ->record(self::id('b'), self::NOW)
            ->record(self::id('c'), self::NOW);

        static::assertSame([self::id('c'), self::id('b'), self::id('a')], $list->getProductIds());
    }

    public function testKeepsTheTwentyNewest(): void
    {
        // R3: 25 views → the 20 most recent
        $list = RecentlyViewedList::empty();
        for ($i = 1; $i <= 25; ++$i) {
            $list = $list->record(self::id('p' . $i), self::NOW - (25 - $i) * self::MINUTE);
        }

        $expected = [];
        for ($i = 25; $i >= 6; --$i) {
            $expected[] = self::id('p' . $i);
        }
        static::assertSame(RecentlyViewedList::MAX_ENTRIES, $list->count());
        static::assertSame($expected, $list->getProductIds());
    }

    public function testDropsEntriesOlderThanThirtyDays(): void
    {
        // R3: viewed 31 days ago → gone; 29 days ago → kept
        $list = RecentlyViewedList::fromEntries([
            self::id('old') => self::NOW - 31 * self::DAY,
            self::id('recent') => self::NOW - 29 * self::DAY,
        ], self::NOW);

        static::assertSame([self::id('recent')], $list->getProductIds());

        // an entry ages out when the list is next written
        static::assertSame([self::id('new')], $list->record(self::id('new'), self::NOW + 2 * self::DAY)->getProductIds());
    }

    public function testRepeatedViewMovesTheProductToTheFrontWithoutDuplicates(): void
    {
        // R3: viewed twice → once, at the position of its latest view
        $list = RecentlyViewedList::empty()
            ->record(self::id('a'), self::NOW - 3 * self::MINUTE)
            ->record(self::id('b'), self::NOW - 2 * self::MINUTE)
            ->record(self::id('c'), self::NOW - self::MINUTE)
            ->record(strtoupper(self::id('a')), self::NOW);

        static::assertSame([self::id('a'), self::id('c'), self::id('b')], $list->getProductIds());
        static::assertSame(self::NOW, $list->getEntries()[self::id('a')]);
    }

    public function testMergeOrdersByViewTime(): void
    {
        // R5: guest (X, Y) + customer (Y, Z) → X, Y, Z by view time
        $guest = RecentlyViewedList::fromEntries([
            self::id('x') => self::NOW - 1 * self::MINUTE,
            self::id('y') => self::NOW - 2 * self::MINUTE,
        ], self::NOW);
        $customer = RecentlyViewedList::fromEntries([
            self::id('y') => self::NOW - 5 * self::MINUTE,
            self::id('z') => self::NOW - 6 * self::MINUTE,
        ], self::NOW);

        $merged = $customer->merge($guest, self::NOW);

        static::assertSame([self::id('x'), self::id('y'), self::id('z')], $merged->getProductIds());
        static::assertSame(self::NOW - 2 * self::MINUTE, $merged->getEntries()[self::id('y')], 'the later view of Y wins');
        static::assertSame($merged->getProductIds(), $guest->merge($customer, self::NOW)->getProductIds(), 'merge is symmetric');
    }

    public function testMergeKeepsAtMostTwenty(): void
    {
        $guestEntries = [];
        $customerEntries = [];
        for ($i = 0; $i < 15; ++$i) {
            $guestEntries[self::id('g' . $i)] = self::NOW - (2 * $i) * self::MINUTE;
            $customerEntries[self::id('c' . $i)] = self::NOW - (2 * $i + 1) * self::MINUTE;
        }

        $merged = RecentlyViewedList::fromEntries($customerEntries, self::NOW)
            ->merge(RecentlyViewedList::fromEntries($guestEntries, self::NOW), self::NOW);

        static::assertSame(20, $merged->count());
        static::assertSame([self::id('g0'), self::id('c0'), self::id('g1')], \array_slice($merged->getProductIds(), 0, 3));
        static::assertSame(self::id('c9'), $merged->getProductIds()[19]);
    }

    public function testEmptyList(): void
    {
        static::assertTrue(RecentlyViewedList::empty()->isEmpty());
        static::assertSame([], RecentlyViewedList::fromEntries([], self::NOW)->getProductIds());
    }

    public static function id(string $name): string
    {
        return md5($name);
    }
}
