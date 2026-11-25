<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Nightly maintenance of the recommendation statistics:
 *
 * 1. Purge (R13): deletes rows of mn_recommendation_daily_stat whose day lies
 *    more than 13 calendar months (UTC) before today, in batches of 10,000 so
 *    no long lock is held, and the monthly totals and markers of every month
 *    that isn't kept completely (before the first full month of the retention
 *    window; the partially kept oldest month is only ever read from daily
 *    rows). mn_recommendation_order_line_origin is never touched (R12).
 * 2. Rollup (T10b): builds the monthly totals of finished months from the
 *    daily totals, per month and sales channel, and writes a marker with the
 *    fingerprint of the daily rows used (row count and counter sums). Each
 *    run compares the fingerprints of all finished months of the retention
 *    window with the markers and rebuilds only the missing or changed ones,
 *    so it is idempotent and repairs late or deleted daily rows. A marker
 *    with zeros is written for sales channels without daily rows, so readers
 *    of one sales channel know that month is complete.
 *
 * A month is rolled up from the second day after it ended on: the daily
 * writer stamps events with the day they arrive, so after the month's last
 * day only requests in flight at midnight can still add to it. Until its
 * rollup, the reader reads the month from daily rows.
 *
 * Reads of the daily totals are plain consistent reads (no locks on the live
 * table); each month and sales channel is replaced in its own transaction.
 * Before `plugin:update` created the monthly tables, the purge of monthly
 * rows and the rollup are skipped.
 *
 * @internal
 */
#[AsMessageHandler(handles: PurgeStatisticsTask::class)]
final class PurgeStatisticsTaskHandler extends ScheduledTaskHandler
{
    public const BATCH_SIZE = 10_000;

    public const TABLE_MONTHLY_STAT = 'mn_recommendation_monthly_stat';

    public const TABLE_MONTHLY_ROLLUP = 'mn_recommendation_monthly_rollup';

    private const INSERT_CHUNK = 500;

    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly Connection $connection,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    public function run(): void
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $this->purge($today);
        $this->rollUp($today);
    }

    /**
     * @return int the number of deleted daily rows
     */
    public function purge(\DateTimeImmutable $today): int
    {
        $cutoff = TrackingConventions::retentionCutoff($today);

        $deleted = 0;
        do {
            $batch = (int) $this->connection->executeStatement(
                'DELETE FROM `' . TrackingConventions::TABLE_DAILY_STAT . '` WHERE `day` < :cutoff LIMIT ' . self::BATCH_SIZE,
                ['cutoff' => $cutoff],
            );
            $deleted += $batch;
        } while ($batch === self::BATCH_SIZE);

        // monthly totals: a few thousand rows per month, no batches needed
        try {
            $firstMonth = self::firstFullMonth($cutoff);
            foreach ([self::TABLE_MONTHLY_ROLLUP, self::TABLE_MONTHLY_STAT] as $table) {
                $this->connection->executeStatement('DELETE FROM `' . $table . '` WHERE `month` < :month', ['month' => $firstMonth]);
            }
        } catch (TableNotFoundException) {
            // before plugin:update
        }

        return $deleted;
    }

    /**
     * Builds the monthly totals of finished months that are missing or whose
     * daily totals changed since their rollup.
     *
     * @return int the number of rebuilt month and sales channel combinations
     */
    public function rollUp(\DateTimeImmutable $today): int
    {
        $today = $today->setTimezone(new \DateTimeZone('UTC'));
        $firstMonth = self::firstFullMonth(TrackingConventions::retentionCutoff($today));
        // months before the month of yesterday: a month is rolled up from the second day after it ended on
        $endMonth = $today->modify('-1 day')->modify('first day of this month')->format('Y-m-d');
        if ($firstMonth >= $endMonth) {
            return 0;
        }

        try {
            $markers = [];
            foreach ($this->connection->fetchAllAssociative(
                'SELECT `month`, LOWER(HEX(`sales_channel_id`)) AS `channel`, `daily_rows`, `impressions`, `clicks`, `add_to_cart`
                 FROM `' . self::TABLE_MONTHLY_ROLLUP . '` WHERE `month` >= :first AND `month` < :end',
                ['first' => $firstMonth, 'end' => $endMonth],
            ) as $row) {
                $markers[(string) $row['month']][(string) $row['channel']] = self::fingerprint($row);
            }
        } catch (TableNotFoundException) {
            return 0;
        }

        $fingerprints = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT DATE_FORMAT(`day`, \'%Y-%m-01\') AS `month`, LOWER(HEX(`sales_channel_id`)) AS `channel`,
                    COUNT(*) AS `daily_rows`, SUM(`impressions`) AS `impressions`, SUM(`clicks`) AS `clicks`, SUM(`add_to_cart`) AS `add_to_cart`
             FROM `' . TrackingConventions::TABLE_DAILY_STAT . '`
             WHERE `day` >= :first AND `day` < :end
             GROUP BY `month`, `sales_channel_id`',
            ['first' => $firstMonth, 'end' => $endMonth],
        ) as $row) {
            $fingerprints[(string) $row['month']][(string) $row['channel']] = self::fingerprint($row);
        }
        /** @var list<string> $channels */
        $channels = $this->connection->fetchFirstColumn('SELECT LOWER(HEX(`id`)) FROM `sales_channel`');

        $rebuilt = 0;
        for ($month = new \DateTimeImmutable($firstMonth, new \DateTimeZone('UTC')); $month->format('Y-m-d') < $endMonth; $month = $month->modify('+1 month')) {
            $key = $month->format('Y-m-d');
            foreach (array_unique([...$channels, ...array_keys($fingerprints[$key] ?? [])]) as $channel) {
                $expected = $fingerprints[$key][$channel] ?? self::fingerprint([]);
                if (($markers[$key][$channel] ?? null) === $expected) {
                    continue;
                }
                $this->rebuild($month, (string) $channel);
                ++$rebuilt;
            }
        }

        return $rebuilt;
    }

    /**
     * Replaces the monthly totals and the marker of one month and sales channel.
     */
    private function rebuild(\DateTimeImmutable $month, string $channel): void
    {
        $channelBytes = Uuid::fromHexToBytes($channel);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `setup_id`, `placement`, `page_type`, COUNT(*) AS `daily_rows`,
                    SUM(`impressions`) AS `impressions`, SUM(`clicks`) AS `clicks`, SUM(`add_to_cart`) AS `add_to_cart`
             FROM `' . TrackingConventions::TABLE_DAILY_STAT . '`
             WHERE `sales_channel_id` = :channel AND `day` >= :first AND `day` <= :last
             GROUP BY `setup_id`, `placement`, `page_type`',
            ['channel' => $channelBytes, 'first' => $month->format('Y-m-d'), 'last' => $month->format('Y-m-t')],
        );
        // the marker describes exactly the rows written, read in the same statement
        $fingerprint = self::fingerprint([]);
        foreach ($rows as $row) {
            foreach (self::fingerprint($row) as $name => $value) {
                $fingerprint[$name] += $value;
            }
        }

        $this->connection->transactional(function (Connection $connection) use ($month, $channelBytes, $rows, $fingerprint): void {
            $connection->executeStatement(
                'DELETE FROM `' . self::TABLE_MONTHLY_STAT . '` WHERE `month` = :month AND `sales_channel_id` = :channel',
                ['month' => $month->format('Y-m-d'), 'channel' => $channelBytes],
            );
            foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
                $values = [];
                $parameters = [];
                foreach ($chunk as $row) {
                    $values[] = '(?, ?, ?, ?, ?, ?, ?, ?)';
                    array_push($parameters, $month->format('Y-m-d'), $channelBytes, $row['setup_id'], $row['placement'], $row['page_type'],
                        (int) $row['impressions'], (int) $row['clicks'], (int) $row['add_to_cart']);
                }
                $connection->executeStatement(
                    'INSERT INTO `' . self::TABLE_MONTHLY_STAT . '`
                        (`month`, `sales_channel_id`, `setup_id`, `placement`, `page_type`, `impressions`, `clicks`, `add_to_cart`)
                     VALUES ' . implode(', ', $values),
                    $parameters,
                );
            }
            $connection->executeStatement(
                'INSERT INTO `' . self::TABLE_MONTHLY_ROLLUP . '`
                    (`month`, `sales_channel_id`, `daily_rows`, `impressions`, `clicks`, `add_to_cart`, `created_at`)
                 VALUES (:month, :channel, :dailyRows, :impressions, :clicks, :addToCart, :now)
                 ON DUPLICATE KEY UPDATE `daily_rows` = VALUES(`daily_rows`), `impressions` = VALUES(`impressions`),
                    `clicks` = VALUES(`clicks`), `add_to_cart` = VALUES(`add_to_cart`), `created_at` = VALUES(`created_at`)',
                [
                    'month' => $month->format('Y-m-d'),
                    'channel' => $channelBytes,
                    'dailyRows' => $fingerprint['daily_rows'],
                    'impressions' => $fingerprint['impressions'],
                    'clicks' => $fingerprint['clicks'],
                    'addToCart' => $fingerprint['add_to_cart'],
                    'now' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                ],
            );
        });
    }

    /**
     * The first month (Y-m-d, its first day) whose days are all kept: the
     * cutoff's month if the cutoff is its first day, else the next month.
     */
    public static function firstFullMonth(string $cutoff): string
    {
        $day = new \DateTimeImmutable($cutoff, new \DateTimeZone('UTC'));

        return $day->format('d') === '01' ? $day->format('Y-m-d') : $day->modify('first day of next month')->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{daily_rows: int, impressions: int, clicks: int, add_to_cart: int}
     */
    private static function fingerprint(array $row): array
    {
        return [
            'daily_rows' => (int) ($row['daily_rows'] ?? 0),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'clicks' => (int) ($row['clicks'] ?? 0),
            'add_to_cart' => (int) ($row['add_to_cart'] ?? 0),
        ];
    }
}
