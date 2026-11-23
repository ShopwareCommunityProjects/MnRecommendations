<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\AlsoBought;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexer;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexTask;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;

/**
 * The rebuild's statements per channel with a recording connection: compute
 * into a temporary table, swap in one transaction, invalidate the cache tag
 * once. The SQL itself is tested against a shop (tests/Integration/Type/AlsoBought).
 */
class CoPurchaseIndexerTest extends TestCase
{
    private const CHANNEL_1 = '0190a000000000000000000000000001';
    private const CHANNEL_2 = '0190a000000000000000000000000002';

    /** @var list<array{sql: string, inTransaction: bool, params: array<mixed>}> */
    private array $statements = [];

    /** @var list<list<string>> */
    private array $invalidated = [];

    /** A statement starting with this throws (after $failAfter successful ones). */
    private ?string $failOn = null;

    private int $failAfter = 0;

    /** The session's isolation level as MySQL reports it. */
    private string $isolation = 'REPEATABLE-READ';

    public function testSwapsEachChannelInOneTransactionAndInvalidatesTheTagOnce(): void
    {
        $pairs = $this->indexer([self::CHANNEL_1, self::CHANNEL_2])->rebuild(null, new \DateTimeImmutable('2026-11-23 12:00:00', new \DateTimeZone('UTC')));

        static::assertSame([self::CHANNEL_1 => 7, self::CHANNEL_2 => 7], $pairs);
        static::assertSame([['mn-recommendation-co-purchase']], $this->invalidated);

        $perChannel = array_chunk($this->statements, 8);
        static::assertCount(2, $perChannel);
        foreach ($perChannel as $statements) {
            static::assertSame([
                ['DROP TEMPORARY TABLE', false],
                ['CREATE TEMPORARY TABLE', false],
                ['SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED', false],
                ['INSERT INTO mn_recommendation_co_purchase_build', false],
                ['SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ', false],
                ['DELETE FROM mn_recommendation_co_purchase', true],
                ['INSERT INTO mn_recommendation_co_purchase ', true],
                ['DROP TEMPORARY TABLE', false],
            ], array_map(static fn (array $statement): array => [self::start($statement['sql']), $statement['inTransaction']], $statements));
        }

        $build = $this->statements[3];
        static::assertSame('2026-08-25 12:00:00.000', $build['params']['since'], '90 days back');
        static::assertSame(3, $build['params']['minOrderCount']);
        static::assertSame('cancelled', $build['params']['cancelled']);
        static::assertStringContainsString('COALESCE(product.parent_id, product.id)', $build['sql'], 'variants count as their parent');
    }

    public function testRestoresTheSessionsIsolationLevelWhenTheBuildFails(): void
    {
        $this->failOn = 'INSERT INTO mn_recommendation_co_purchase_build';
        $this->isolation = 'READ-UNCOMMITTED';

        try {
            $this->indexer([self::CHANNEL_1])->rebuild();
            static::fail('The build error is rethrown.');
        } catch (\RuntimeException $e) {
            static::assertSame('statement failed', $e->getMessage());
        }

        static::assertSame([
            'DROP TEMPORARY TABLE',
            'CREATE TEMPORARY TABLE',
            'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED',
            'INSERT INTO mn_recommendation_co_purchase_build',
            'SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED',
            'DROP TEMPORARY TABLE',
        ], array_map(static fn (array $statement): string => self::start($statement['sql']), $this->statements), 'the previous level is restored, nothing swapped');
        static::assertSame([], $this->invalidated, 'nothing swapped, nothing invalidated');
    }

    public function testInvalidatesTheSwappedChannelsWhenALaterChannelFails(): void
    {
        $this->failOn = 'INSERT INTO mn_recommendation_co_purchase_build';
        $this->failAfter = 1;

        try {
            $this->indexer([self::CHANNEL_1, self::CHANNEL_2])->rebuild();
            static::fail('The second channel\'s error is rethrown.');
        } catch (\RuntimeException $e) {
            static::assertSame('statement failed', $e->getMessage());
        }

        static::assertSame([['mn-recommendation-co-purchase']], $this->invalidated, 'channel 1 was swapped');
    }

    public function testRejectsUnknownSalesChannels(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->indexer([self::CHANNEL_1])->rebuild([self::CHANNEL_1, self::CHANNEL_2]);
    }

    public function testAcceptsUppercaseIds(): void
    {
        $pairs = $this->indexer([self::CHANNEL_1])->rebuild([strtoupper(self::CHANNEL_1)]);

        static::assertSame([self::CHANNEL_1 => 7], $pairs);
    }

    public function testNothingToRebuildInvalidatesNothing(): void
    {
        static::assertSame([], $this->indexer([])->rebuild());
        static::assertSame([], $this->invalidated);
    }

    public function testTheTaskRunsDaily(): void
    {
        static::assertSame('mn_recommendations.co_purchase_index', CoPurchaseIndexTask::getTaskName());
        static::assertSame(86400, CoPurchaseIndexTask::getDefaultInterval());
    }

    /**
     * @param list<string> $existingChannels
     */
    private function indexer(array $existingChannels): CoPurchaseIndexer
    {
        $inTransaction = false;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(static function (string $sql, array $params = []) use ($existingChannels): array {
            if (!isset($params['ids'])) {
                return $existingChannels;
            }
            $asked = array_map(static fn (string $bytes): string => bin2hex($bytes), $params['ids']);

            return array_values(array_intersect($existingChannels, $asked));
        });
        $connection->method('fetchOne')->willReturnCallback(fn (string $sql): string => $sql === 'SELECT @@SESSION.transaction_isolation' ? $this->isolation : throw new \LogicException($sql));
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) use (&$inTransaction): int {
            $this->statements[] = ['sql' => $sql, 'inTransaction' => $inTransaction, 'params' => $params];
            if ($this->failOn !== null && self::start($sql) === $this->failOn && $this->failAfter-- <= 0) {
                throw new \RuntimeException('statement failed');
            }

            return 7;
        });
        $connection->method('transactional')->willReturnCallback(static function (\Closure $callback) use (&$inTransaction, $connection): mixed {
            $inTransaction = true;
            try {
                return $callback($connection);
            } finally {
                $inTransaction = false;
            }
        });

        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->method('invalidate')->willReturnCallback(function (array $tags): void {
            $this->invalidated[] = array_values($tags);
        });

        return new CoPurchaseIndexer($connection, $cacheInvalidator);
    }

    private static function start(string $sql): string
    {
        $sql = (string) preg_replace('/\s+/', ' ', trim($sql));
        if (str_starts_with($sql, 'SET SESSION TRANSACTION ISOLATION LEVEL')) {
            return $sql;
        }
        foreach (['DROP TEMPORARY TABLE', 'CREATE TEMPORARY TABLE', 'INSERT INTO mn_recommendation_co_purchase_build', 'DELETE FROM mn_recommendation_co_purchase', 'INSERT INTO mn_recommendation_co_purchase '] as $start) {
            if (str_starts_with($sql, $start)) {
                return $start;
            }
        }

        return $sql;
    }
}
