<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\StatisticsReader;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;

/**
 * The statistics reader (FEAT-0004 T6): orders and revenue from the origins
 * and the order's current state (R5), the sales channel and period filters
 * on the tables and the daily series (R14–R16), and deleted setups (R15).
 *
 * The shop may hold figures of other setups, so assertions look at the
 * test's own setups (or filter by them). The test owns its data
 * (StatisticsFixturesTrait).
 */
class StatisticsReaderTest extends IntegrationTestCase
{
    use StatisticsFixturesTrait;

    protected function tearDown(): void
    {
        try {
            $this->cleanStatistics();
        } finally {
            parent::tearDown();
        }
    }

    public function testRevenueIsInTheDefaultCurrencyAndCancelledOrdersDropOutUntilReopened(): void
    {
        $a = $this->statSetup('MN-REC T6 revenue A');
        $b = $this->statSetup('MN-REC T6 revenue B');
        $today = self::utcToday();
        // a placement name of its own, so other figures of the shop don't add to its row
        $placement = 'mn-rec-t6-' . substr($a, 0, 8);
        $day = $today->format('Y-m-d');
        $reader = static::service(StatisticsReader::class);
        $totalOrdersBefore = $reader->read(null, null, $day, $day)['series']['total']['orders'][0];

        // one order (currency factor 1.1) with a line from A and a line from B in the same placement, plus one unattributed line
        [$orderId] = $this->statOrder(static::salesChannelId(), $today, 1.1, [
            ['gross' => 119.0, 'setupId' => $a, 'placement' => $placement],
            ['gross' => 55.0, 'setupId' => $b, 'placement' => $placement],
            ['gross' => 30.0],
        ]);

        $figures = $this->setupFigures();
        static::assertSame(['orders' => 1, 'revenue' => 108.18], $figures[$a], '119.00 / 1.1, one order for A');
        static::assertSame(['orders' => 1, 'revenue' => 50.0], $figures[$b], 'the same order counts once for B');
        $result = $reader->read(null, null, $day, $day);
        static::assertSame($totalOrdersBefore + 1, $result['series']['total']['orders'][0], 'the day\'s total counts the order once');
        $placementRow = array_column($result['placements'], null, 'key')[$placement];
        static::assertSame([1, 158.18], [$placementRow['orders'], $placementRow['revenue']], 'two lines of one order in one placement: 1 order');

        $this->transition($orderId, StateMachineTransitionActions::ACTION_CANCEL);
        $figures = $this->setupFigures();
        static::assertSame(['orders' => 0, 'revenue' => 0.0], $figures[$a] ?? ['orders' => 0, 'revenue' => 0.0], 'cancelled: no orders, no revenue');
        static::assertSame(['orders' => 0, 'revenue' => 0.0], $figures[$b] ?? ['orders' => 0, 'revenue' => 0.0]);

        $this->transition($orderId, StateMachineTransitionActions::ACTION_REOPEN);
        $figures = $this->setupFigures();
        static::assertSame(['orders' => 1, 'revenue' => 108.18], $figures[$a], 'reopened: counted again');
    }

    public function testTheChannelAndPeriodFiltersApplyToTablesAndSeries(): void
    {
        $channel = static::salesChannelId();
        $other = $this->secondChannel();
        $a = $this->statSetup('MN-REC T6 filter A');
        $b = $this->statSetup('MN-REC T6 filter B');
        $today = self::utcToday();

        // 60 days in both channels; large counts so the test's setups lead the series split
        for ($d = 0; $d < 60; ++$d) {
            $day = $today->modify('-' . $d . ' days');
            foreach ([$channel, $other] as $c) {
                $this->statRow($day, $c, $a, 'cart', '', 1000, 20, 10);
                $this->statRow($day, $c, $a, 'mn-recommendations', 'product', 500, 5);
                $this->statRow($day, $c, $b, 'mn-recommendations', 'category', 300, 3, 1);
            }
        }
        $this->statOrder($channel, $today->modify('-5 days'), 1.0, [['gross' => 20.0, 'setupId' => $a]]);
        $this->statOrder($channel, $today->modify('-40 days'), 1.0, [['gross' => 40.0, 'setupId' => $a]]);
        $this->statOrder($other, $today->modify('-5 days'), 1.0, [['gross' => 80.0, 'setupId' => $a]]);

        $from = $today->modify('-29 days')->format('Y-m-d');
        $to = $today->format('Y-m-d');
        $reader = static::service(StatisticsReader::class);

        // per setup: only this channel and the last 30 days
        $result = $reader->read($channel, null, $from, $to);
        $setups = array_column($result['setups'], null, 'setupId');
        static::assertSame(
            ['setupId' => $a, 'name' => 'MN-REC T6 filter A', 'deleted' => false, 'impressions' => 45000, 'clicks' => 750, 'addToCart' => 300, 'orders' => 1, 'revenue' => 20.0],
            $setups[$a],
        );
        static::assertSame([9000, 90, 30, 0], [$setups[$b]['impressions'], $setups[$b]['clicks'], $setups[$b]['addToCart'], $setups[$b]['orders']]);

        // per placement, the element split by page type (per setup, so other figures of the shop don't interfere)
        $placements = array_column($reader->read($channel, $a, $from, $to)['placements'], null, 'key');
        static::assertSame(['cart', 'mn-recommendations|product'], array_keys($placements));
        static::assertSame(['key' => 'cart', 'placement' => 'cart', 'pageType' => '', 'impressions' => 30000, 'clicks' => 600, 'addToCart' => 300, 'orders' => 1, 'revenue' => 20.0], $placements['cart']);
        static::assertSame(['mn-recommendations', 'product', 15000, 150, 0], [
            $placements['mn-recommendations|product']['placement'], $placements['mn-recommendations|product']['pageType'],
            $placements['mn-recommendations|product']['impressions'], $placements['mn-recommendations|product']['clicks'], $placements['mn-recommendations|product']['orders'],
        ]);
        $elementB = $reader->read($channel, $b, $from, $to)['placements'];
        static::assertSame(['mn-recommendations|category'], array_column($elementB, 'key'));

        // the series: every day of the period, total
        $series = $reader->read($channel, $a, $from, $to)['series'];
        static::assertCount(30, $series['days']);
        static::assertSame($from, $series['days'][0]);
        static::assertSame($to, $series['days'][29]);
        static::assertSame(array_fill(0, 30, 1500), $series['total']['impressions']);
        static::assertSame(1, $series['total']['orders'][24], 'the order 5 days ago');
        static::assertSame(20.0, $series['total']['revenue'][24]);
        static::assertSame(1, array_sum($series['total']['orders']), 'not the order 40 days ago nor the other channel\'s');
        static::assertSame([], $series['groups']);
        static::assertNull($series['others']);

        // split by placement
        $byPlacement = $reader->read($channel, $a, $from, $to, 'impressions', 'placement')['series'];
        static::assertSame(['cart', 'mn-recommendations|product'], array_column($byPlacement['groups'], 'key'));
        static::assertSame(array_fill(0, 30, 1000), $byPlacement['groups'][0]['values']['impressions']);
        static::assertSame(['mn-recommendations', 'product'], [$byPlacement['groups'][1]['placement'], $byPlacement['groups'][1]['pageType']]);

        // split by setup, all setups of the channel
        $bySetup = array_column($reader->read($channel, null, $from, $to, 'impressions', 'setup')['series']['groups'], null, 'key');
        static::assertSame(array_fill(0, 30, 1500), $bySetup[$a]['values']['impressions']);
        static::assertSame(array_fill(0, 30, 300), $bySetup[$b]['values']['impressions']);
        static::assertSame(['MN-REC T6 filter A', false], [$bySetup[$a]['name'], $bySetup[$a]['deleted']]);

        // all channels: both channels' figures
        $all = array_column($reader->read(null, null, $from, $to)['setups'], null, 'setupId');
        static::assertSame([90000, 2], [$all[$a]['impressions'], $all[$a]['orders']]);
        static::assertSame(100.0, $all[$a]['revenue']);
    }

    public function testASplitSeriesShowsTheTopTenAndSumsUpTheRestAsOthers(): void
    {
        $channel = $this->secondChannel();
        $day = self::utcToday()->modify('-1 day');
        $setups = [];
        for ($i = 0; $i < 12; ++$i) {
            $setups[$i] = $this->deletedSetupId();
            // far above any manual test figures, so these lead
            $this->statRow($day, $channel, $setups[$i], 'cart', '', 1_000_000 + $i);
        }
        $series = static::service(StatisticsReader::class)->read($channel, null, $day->format('Y-m-d'), $day->format('Y-m-d'), 'impressions', 'setup')['series'];

        static::assertSame(array_reverse(\array_slice($setups, 2)), array_column($series['groups'], 'key'), 'the 10 largest, largest first');
        static::assertNotNull($series['others']);
        $top = array_sum(array_map(static fn (array $group): int => $group['values']['impressions'][0], $series['groups']));
        static::assertSame($series['total']['impressions'][0] - $top, $series['others']['impressions'][0], 'others is the rest of the total');
        static::assertGreaterThanOrEqual(2_000_001, $series['others']['impressions'][0]);
    }

    public function testADeletedSetupKeepsItsFiguresWithAMarkerAndItsLastName(): void
    {
        $deleted = $this->deletedSetupId();
        $today = self::utcToday();
        $this->statRow($today, static::salesChannelId(), $deleted, 'cart', '', 7, 2);
        $this->statOrder(static::salesChannelId(), $today, 1.0, [['gross' => 10.0, 'setupId' => $deleted, 'setupName' => 'MN-REC T6 gone']]);

        $result = static::service(StatisticsReader::class)->read(null, $deleted, $today->format('Y-m-d'), $today->format('Y-m-d'), 'impressions', 'setup');

        static::assertSame(
            [['setupId' => $deleted, 'name' => 'MN-REC T6 gone', 'deleted' => true, 'impressions' => 7, 'clicks' => 2, 'addToCart' => 0, 'orders' => 1, 'revenue' => 10.0]],
            $result['setups'],
        );
        static::assertTrue($result['series']['groups'][0]['deleted']);
    }

    /**
     * Orders and revenue per setup of today, all channels.
     *
     * @return array<string, array{orders: int, revenue: float}>
     */
    private function setupFigures(): array
    {
        $today = self::utcToday()->format('Y-m-d');
        $figures = [];
        foreach (static::service(StatisticsReader::class)->read(null, null, $today, $today)['setups'] as $row) {
            $figures[$row['setupId']] = ['orders' => $row['orders'], 'revenue' => $row['revenue']];
        }

        return $figures;
    }

    private function transition(string $orderId, string $action): void
    {
        // the state machine through the Admin API, as the administration does it
        static::json(static::adminApi('POST', '/api/_action/order/' . $orderId . '/state/' . $action));
    }
}
