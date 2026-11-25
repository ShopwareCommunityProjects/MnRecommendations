<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Defaults;

/**
 * The statistics Admin API (FEAT-0004 T6): the response shapes T7–T9 rely
 * on, the period limit of the retention window (R13), the setup summary
 * (R18), the order line origins (R19, R12) and uppercase ids (LRN-0001).
 * ACL: tests/Integration/CrossCutting/AdminAclTest.php.
 */
class StatisticsApiTest extends IntegrationTestCase
{
    use StatisticsFixturesTrait;

    private const BASE = '/api/_action/mn-recommendations/statistics';

    protected function tearDown(): void
    {
        try {
            $this->cleanStatistics();
        } finally {
            parent::tearDown();
        }
    }

    public function testTheStatisticsResponseWithUppercaseIdsAndAPeriodBeyondTheRetentionWindow(): void
    {
        $channel = static::salesChannelId();
        $setupId = $this->statSetup('MN-REC T6 api');
        $today = self::utcToday();
        $this->statRow($today->modify('-1 day'), $channel, $setupId, 'mn-recommendations', 'home', 4, 1, 1);
        $this->statOrder($channel, $today->modify('-1 day'), 1.0, [['gross' => 12.5, 'setupId' => $setupId, 'placement' => 'mn-recommendations', 'pageType' => 'home']]);

        $body = static::json(static::adminApi('POST', self::BASE, [
            'salesChannelId' => strtoupper($channel),
            'setupId' => strtoupper($setupId),
            'from' => '2000-01-01',
            'to' => $today->modify('+3 days')->format('Y-m-d'),
            'figure' => 'orders',
            'split' => 'placement',
        ]));

        $earliest = TrackingConventions::retentionCutoff($today);
        static::assertSame(['from' => $earliest, 'to' => $today->format('Y-m-d'), 'earliestDay' => $earliest, 'today' => $today->format('Y-m-d')], $body['period'], 'clamped to 13 months and today');
        static::assertSame(['salesChannelId' => $channel, 'setupId' => $setupId], $body['filter']);
        static::assertIsArray($body['currency']);
        static::assertSame(Defaults::CURRENCY, $body['currency']['id']);
        static::assertIsString($body['currency']['isoCode']);
        static::assertSame(
            [['setupId' => $setupId, 'name' => 'MN-REC T6 api', 'deleted' => false, 'impressions' => 4, 'clicks' => 1, 'addToCart' => 1, 'orders' => 1, 'revenue' => 12.5]],
            $body['setups'],
        );
        static::assertSame(
            [['key' => 'mn-recommendations|home', 'placement' => 'mn-recommendations', 'pageType' => 'home', 'impressions' => 4, 'clicks' => 1, 'addToCart' => 1, 'orders' => 1, 'revenue' => 12.5]],
            $body['placements'],
        );

        $series = $body['series'];
        static::assertIsArray($series);
        static::assertSame(['figure', 'split', 'granularity', 'days', 'total', 'groups', 'others'], array_keys($series));
        static::assertSame(['orders', 'placement', 'month'], [$series['figure'], $series['split'], $series['granularity']], '13 months: a series per month');
        static::assertIsArray($series['days']);
        $yesterday = array_search($today->modify('-1 day')->format('Y-m-01'), $series['days'], true);
        static::assertIsInt($yesterday);
        static::assertIsArray($series['groups']);
        static::assertCount(1, $series['groups']);
        $group = $series['groups'][0];
        static::assertIsArray($group);
        static::assertSame(['key' => 'mn-recommendations|home', 'setupId' => null, 'name' => null, 'deleted' => false, 'placement' => 'mn-recommendations', 'pageType' => 'home'], array_diff_key($group, ['values' => true]));
        static::assertSame(['impressions', 'clicks', 'addToCart', 'orders', 'revenue'], array_keys($group['values']));
        static::assertSame(1, $group['values']['orders'][$yesterday]);
        static::assertSame(12.5, $group['values']['revenue'][$yesterday]);
        static::assertCount(\count($series['days']), $group['values']['impressions']);
        static::assertNull($series['others']);
    }

    public function testInvalidFiltersAreRejected(): void
    {
        $today = self::utcToday();
        foreach ([
            ['setupId' => 'not-an-id'],
            ['salesChannelId' => 42],
            ['from' => '2026-02-30', 'to' => '2026-03-01'],
            ['from' => $today->format('Y-m-d')],
            ['from' => $today->format('Y-m-d'), 'to' => $today->modify('-1 day')->format('Y-m-d')],
            ['from' => '2000-01-01', 'to' => '2000-01-31'],
            ['figure' => 'ctr'],
            ['split' => 'day'],
        ] as $body) {
            $errors = static::json(static::adminApi('POST', self::BASE, $body), 400);
            static::assertArrayHasKey('errors', $errors, json_encode($body, \JSON_THROW_ON_ERROR));
        }
        static::json(static::adminApi('GET', self::BASE . '/setup/nope'), 400);
        static::json(static::adminApi('GET', self::BASE . '/order/nope'), 400);
    }

    public function testTheSetupSummarySumsTheLast30DaysOfAllChannels(): void
    {
        $setupId = $this->statSetup('MN-REC T6 summary');
        $today = self::utcToday();
        $this->statRow($today, static::salesChannelId(), $setupId, 'cart', '', 10, 2, 1);
        $this->statRow($today->modify('-29 days'), $this->secondChannel(), $setupId, 'cart', '', 5, 1);
        $this->statRow($today->modify('-30 days'), static::salesChannelId(), $setupId, 'cart', '', 1000, 1000);
        $this->statOrder($this->secondChannel(), $today->modify('-3 days'), 2.0, [['gross' => 30.0, 'setupId' => $setupId]]);
        $this->statOrder(static::salesChannelId(), $today->modify('-31 days'), 1.0, [['gross' => 99.0, 'setupId' => $setupId]]);

        static::assertSame([
            'setupId' => $setupId,
            'from' => $today->modify('-29 days')->format('Y-m-d'),
            'to' => $today->format('Y-m-d'),
            'impressions' => 15,
            'clicks' => 3,
            'addToCart' => 1,
            'orders' => 1,
            'revenue' => 15.0,
        ], array_diff_key(static::json(static::adminApi('GET', self::BASE . '/setup/' . strtoupper($setupId))), ['currency' => true]));
    }

    public function testTheOrderEndpointReturnsOnlyAttributedLinesAlsoOfOldOrders(): void
    {
        $setupId = $this->statSetup('MN-REC T6 order origin');
        // 14 months old: beyond the retention of the daily totals (R12)
        [$orderId, [$attributed]] = $this->statOrder(static::salesChannelId(), self::utcToday()->modify('-14 months'), 1.0, [
            ['gross' => 19.0, 'setupId' => $setupId, 'placement' => 'mn-recommendations', 'pageType' => 'product'],
            ['gross' => 5.0],
        ]);

        static::assertSame(
            [$attributed => ['setupId' => $setupId, 'setupName' => 'MN-REC T6 order origin', 'deleted' => false, 'placement' => 'mn-recommendations', 'pageType' => 'product']],
            static::json(static::adminApi('GET', self::BASE . '/order/' . strtoupper($orderId))),
        );

        [$plainOrder] = $this->statOrder(static::salesChannelId(), self::utcToday(), 1.0, [['gross' => 5.0]]);
        $response = static::adminApi('GET', self::BASE . '/order/' . $plainOrder);
        static::assertSame(200, $response->getStatusCode());
        static::assertSame('{}', $response->getContent(), 'an object, also when empty');
    }
}
