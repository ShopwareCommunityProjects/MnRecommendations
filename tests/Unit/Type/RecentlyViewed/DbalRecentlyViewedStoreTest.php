<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\Type\RecentlyViewed\DbalRecentlyViewedStore;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Millisecond view times ↔ UTC DATETIME(3).
 */
class DbalRecentlyViewedStoreTest extends TestCase
{
    #[TestWith([0, '1970-01-01 00:00:00.000'])]
    #[TestWith([1_795_000_000_123, '2026-11-18 11:06:40.123'])]
    #[TestWith([1_795_000_000_007, '2026-11-18 11:06:40.007'])]
    public function testConversion(int $milliseconds, string $dateTime): void
    {
        static::assertSame($dateTime, DbalRecentlyViewedStore::toDateTime($milliseconds));
        static::assertSame($milliseconds, DbalRecentlyViewedStore::toMilliseconds($dateTime));
    }

    public function testDateTimeWithoutFraction(): void
    {
        static::assertSame(1_795_000_000_000, DbalRecentlyViewedStore::toMilliseconds('2026-11-18 11:06:40'));
    }
}
