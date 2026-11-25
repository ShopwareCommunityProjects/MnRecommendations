<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\PurgeStatisticsTaskHandler;
use Mn\Recommendations\Tracking\StatisticsReader;
use Mn\Recommendations\Tracking\StatisticsWriter;
use Mn\Recommendations\Tracking\TrackingConventions;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Monthly totals (FEAT-0004 T10b): a response that reads complete months from
 * the monthly totals is exactly the response from the daily totals only, for
 * periods crossing month boundaries and the partially kept oldest month of
 * the retention window; a late beacon for a finished month is read from the
 * daily totals until the nightly run rolls the month up, and is included in
 * its monthly totals afterwards; a change to a rolled-up month is rebuilt by
 * the next run.
 *
 * The monthly totals and markers are derived data of the whole shop: the test
 * deletes them before and after (the next nightly run rebuilds them). Its
 * daily totals and orders are its own (StatisticsFixturesTrait).
 */
class MonthlyStatisticsTest extends IntegrationTestCase
{
    use StatisticsFixturesTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearMonthlyTotals();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanStatistics();
        } finally {
            try {
                $this->clearMonthlyTotals();
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testMonthlyTotalsGiveTheDailyResponseAndIncludeLateBeaconsAfterTheNightlyRun(): void
    {
        $channel = static::salesChannelId();
        $other = $this->secondChannel();
        $a = $this->statSetup('MN-REC T10b A');
        $b = $this->statSetup('MN-REC T10b B');
        $today = self::utcToday();
        $cutoff = new \DateTimeImmutable(TrackingConventions::retentionCutoff($today), new \DateTimeZone('UTC'));
        $thisMonth = $today->modify('first day of this month');
        $lastMonth = $thisMonth->modify('-1 month');

        // the cutoff day and the day before it, the first, the 15th and the last day of every month since, today
        $days = [$cutoff, $cutoff->modify('-1 day'), $today];
        for ($month = $cutoff->modify('first day of this month'); $month <= $thisMonth; $month = $month->modify('+1 month')) {
            array_push($days, $month, $month->modify('+14 days'), $month->modify('last day of this month'));
        }
        $days = array_values(array_unique(array_filter(array_map(static fn (\DateTimeImmutable $day): string => $day->format('Y-m-d'), $days), static fn (string $day): bool => $day <= $today->format('Y-m-d'))));
        foreach ($days as $n => $day) {
            $date = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
            $this->statRow($date, $channel, $a, 'cart', '', 100 + $n, 10 + $n, $n % 3);
            $this->statRow($date, $channel, $a, 'mn-recommendations', 'product', 50 + $n, 5);
            $this->statRow($date, $other, $b, 'checkout', '', 30 + $n, 3, 1);
        }
        $this->statOrder($channel, $lastMonth->modify('-1 month')->modify('+3 days'), 1.0, [['gross' => 40.0, 'setupId' => $a]]);
        $this->statOrder($other, $today, 2.0, [['gross' => 30.0, 'setupId' => $b, 'placement' => 'checkout']]);

        $reader = static::service(StatisticsReader::class);
        $periods = [
            // 13 months: from the cutoff (its month is kept partially) to today
            [$cutoff->format('Y-m-d'), $today->format('Y-m-d')],
            // more than 92 days, starting and ending inside a month
            [$lastMonth->modify('-3 months')->modify('+9 days')->format('Y-m-d'), $lastMonth->modify('+20 days')->format('Y-m-d')],
        ];
        $filters = [[null, null, 'setup'], [$channel, null, 'placement'], [null, $a, 'none'], [$other, $b, 'setup']];
        $read = static function () use ($reader, $periods, $filters): array {
            $responses = [];
            foreach ($periods as [$from, $to]) {
                foreach ($filters as [$salesChannelId, $setupId, $split]) {
                    $responses[] = $reader->read($salesChannelId, $setupId, $from, $to, 'clicks', $split);
                }
            }

            return $responses;
        };
        $clicksOfA = static fn (): int => array_column($reader->read(null, $a, $cutoff->format('Y-m-d'), $today->format('Y-m-d'))['setups'], 'clicks', 'setupId')[$a];

        $dailyOnly = $read();
        static::assertSame('month', $dailyOnly[0]['series']['granularity']);
        static::assertSame('month', $dailyOnly[4]['series']['granularity']);
        static::assertSame($cutoff->format('Y-m-01'), $dailyOnly[0]['series']['days'][0], 'the partial first month is a bucket');
        $expectedClicks = array_sum(array_map(static fn (int $n): int => 15 + $n, array_keys(array_filter($days, static fn (string $day): bool => $day >= $cutoff->format('Y-m-d')))));
        static::assertSame($expectedClicks, $clicksOfA(), 'not the day before the cutoff');

        // the night of this month's first day: last month has just ended and is not rolled up yet
        $handler = static::service(PurgeStatisticsTaskHandler::class);
        $handler->rollUp($thisMonth);
        static::assertTrue($this->hasMarker($lastMonth->modify('-1 month'), $channel));
        static::assertFalse($this->hasMarker($lastMonth, $channel));
        static::assertSame($dailyOnly, $read(), 'complete months from the monthly totals: the same response');

        // one complete month rolled up for some sales channels only: the others' days of that month from the daily totals
        static::connection()->beginTransaction();
        try {
            static::assertSame(1, (int) static::connection()->executeStatement(
                'DELETE FROM `' . PurgeStatisticsTaskHandler::TABLE_MONTHLY_ROLLUP . '` WHERE `month` = :month AND `sales_channel_id` = :channel',
                ['month' => $lastMonth->modify('-1 month')->format('Y-m-d'), 'channel' => Uuid::fromHexToBytes($other)],
            ));
            static::assertSame($dailyOnly, $read(), 'mixed month: monthly for one sales channel, daily for the other');
        } finally {
            static::connection()->rollBack();
        }

        // a late beacon for last month's last day: read from the daily totals until the next run
        $writer = new StatisticsWriter(static::connection(), static::service(PlacementRegistry::class), new NullLogger());
        $writer->write($channel, [['type' => TrackingConventions::EVENT_CLICK, 'setupId' => $a, 'placement' => 'cart', 'pageType' => '']], $lastMonth->modify('last day of this month')->setTime(23, 59, 59));
        static::assertSame($expectedClicks + 1, $clicksOfA());
        $withLateBeacon = $read();

        // the next night: last month is rolled up, the late beacon included
        $handler->rollUp($thisMonth->modify('+1 day'));
        static::assertTrue($this->hasMarker($lastMonth, $channel));
        static::assertTrue($this->hasMarker($lastMonth, $other));
        static::assertSame($withLateBeacon, $read());
        static::assertSame($expectedClicks + 1, $clicksOfA());

        // a change to a rolled-up month (a request delayed by more than a day): the next run rebuilds only that month and channel
        $writer->write($channel, [['type' => TrackingConventions::EVENT_CLICK, 'setupId' => $a, 'placement' => 'cart', 'pageType' => '']], $lastMonth->modify('-1 month')->modify('+1 day'));
        static::assertSame(1, $handler->rollUp($thisMonth->modify('+1 day')));
        static::assertSame(0, $handler->rollUp($thisMonth->modify('+1 day')), 'nothing changed: nothing rebuilt');
        static::assertSame($expectedClicks + 2, $clicksOfA());
        static::assertSame($this->readDailyOnly($read), $read());
    }

    /**
     * The reader's responses without any rollup marker (daily totals only),
     * inside a transaction that is rolled back.
     *
     * @param callable(): array<mixed> $read
     *
     * @return array<mixed>
     */
    private function readDailyOnly(callable $read): array
    {
        static::connection()->beginTransaction();
        try {
            static::connection()->executeStatement('DELETE FROM `' . PurgeStatisticsTaskHandler::TABLE_MONTHLY_ROLLUP . '`');

            return $read();
        } finally {
            static::connection()->rollBack();
        }
    }

    private function hasMarker(\DateTimeImmutable $month, string $channel): bool
    {
        return static::connection()->fetchOne(
            'SELECT 1 FROM `' . PurgeStatisticsTaskHandler::TABLE_MONTHLY_ROLLUP . '` WHERE `month` = :month AND `sales_channel_id` = :channel',
            ['month' => $month->format('Y-m-01'), 'channel' => Uuid::fromHexToBytes($channel)],
        ) !== false;
    }

    private function clearMonthlyTotals(): void
    {
        static::connection()->executeStatement('DELETE FROM `' . PurgeStatisticsTaskHandler::TABLE_MONTHLY_ROLLUP . '`');
        static::connection()->executeStatement('DELETE FROM `' . PurgeStatisticsTaskHandler::TABLE_MONTHLY_STAT . '`');
    }
}
