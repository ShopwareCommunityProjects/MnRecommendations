<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\Type\RecentlyViewed\PurgeRecentlyViewedTask;
use Mn\Recommendations\Type\RecentlyViewed\PurgeRecentlyViewedTaskHandler;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;

/**
 * The daily purge of customers' entries older than 30 days (R3), and of the
 * Store API sessions (FEAT-0008; the rules are in ApiSessionStoreTest).
 */
class PurgeRecentlyViewedTaskHandlerTest extends TestCase
{
    private const NOW = 1_795_000_000_000;

    public function testTaskIsDaily(): void
    {
        static::assertSame('mn_recommendations.purge_recently_viewed', PurgeRecentlyViewedTask::getTaskName());
        static::assertSame(86_400, PurgeRecentlyViewedTask::getDefaultInterval());
    }

    public function testDeletesEntriesOlderThanThirtyDaysAndPurgesTheStoreApiSessions(): void
    {
        $store = new StaticRecentlyViewedStore();
        $store->lists['c1'] = [
            md5('old') => self::NOW - RecentlyViewedList::MAX_AGE_MS - 1,
            md5('new') => self::NOW - 60_000,
        ];
        $clock = new MockClock(\DateTimeImmutable::createFromFormat('U', (string) intdiv(self::NOW, 1000)) ?: throw new \LogicException());

        $sessions = $this->createMock(ApiSessionStore::class);
        $sessions->expects(static::once())->method('purge')->willReturn(0);

        /** @var StaticEntityRepository<ScheduledTaskCollection> $tasks */
        $tasks = new StaticEntityRepository([]);
        (new PurgeRecentlyViewedTaskHandler($tasks, new NullLogger(), new RecentlyViewedHistory($store, $clock), $sessions))->run();

        static::assertSame([md5('new')], array_keys($store->lists['c1']));
        static::assertSame(['purge:' . (self::NOW - RecentlyViewedList::MAX_AGE_MS)], $store->writes);
    }
}
