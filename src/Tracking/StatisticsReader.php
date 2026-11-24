<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reads the recommendation figures for the administration (R5, R13–R16, R18,
 * R19). Impressions, clicks and add to cart are sums of the daily totals;
 * orders and revenue are calculated from the order line origins joined with
 * the order's current state, so orders cancelled at any time are excluded and
 * reopened orders count again (R5). Orders are distinct orders per group (an
 * order with lines from setups A and B counts once for each); revenue is the
 * gross line total divided by the order's currency factor, in the default
 * currency.
 *
 * Days are UTC days. The period is clamped to the retention window of the
 * daily totals (TrackingConventions::retentionCutoff(), the same day the
 * purge keeps) and to today, so orders and the other figures always cover the
 * same days. Response shapes: see Controller\Admin\StatisticsController.
 *
 * @internal
 *
 * @phpstan-type Figures array{impressions: int, clicks: int, addToCart: int, orders: int, revenue: float}
 * @phpstan-type SeriesValues array{impressions: list<int>, clicks: list<int>, addToCart: list<int>, orders: list<int>, revenue: list<float>}
 * @phpstan-type SeriesGroup array{key: string, setupId: string|null, name: string|null, deleted: bool, placement: string|null, pageType: string|null, values: SeriesValues}
 * @phpstan-type Series array{figure: string, split: string, days: list<string>, total: SeriesValues, groups: list<SeriesGroup>, others: SeriesValues|null}
 */
class StatisticsReader
{
    public const FIGURES = ['impressions', 'clicks', 'addToCart', 'orders', 'revenue'];

    public const SPLITS = ['none', 'setup', 'placement'];

    /** Series split: this many groups, the rest is summed up in "others". */
    public const SERIES_TOP = 10;

    /** Days of the setup summary (R18), today included. */
    public const SUMMARY_DAYS = 30;

    public function __construct(private readonly Connection $connection)
    {
    }

    public static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
    }

    /**
     * The period limited to the retention window and today, or null when
     * nothing of it is left.
     *
     * @return array{from: string, to: string}|null Y-m-d
     */
    public static function clampPeriod(string $from, string $to, \DateTimeImmutable $today): ?array
    {
        $earliest = TrackingConventions::retentionCutoff($today);
        $todayDay = $today->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $from = max($from, $earliest);
        $to = min($to, $todayDay);

        return $from <= $to ? ['from' => $from, 'to' => $to] : null;
    }

    /**
     * Tables per setup and per placement plus the daily series.
     *
     * @param string|null $salesChannelId lowercase hex, null for all sales channels
     * @param string|null $setupId lowercase hex, null for all setups
     * @param string $from Y-m-d, already clamped (clampPeriod())
     * @param string $to Y-m-d, already clamped
     * @param string $figure one of FIGURES: ranks the groups of a split series
     * @param string $split one of SPLITS
     *
     * @return array{
     *     setups: list<array{setupId: string, name: string|null, deleted: bool, impressions: int, clicks: int, addToCart: int, orders: int, revenue: float}>,
     *     placements: list<array{key: string, placement: string, pageType: string, impressions: int, clicks: int, addToCart: int, orders: int, revenue: float}>,
     *     series: Series
     * }
     */
    public function read(?string $salesChannelId, ?string $setupId, string $from, string $to, string $figure = 'impressions', string $split = 'none'): array
    {
        $origins = $this->originRows($salesChannelId, $setupId, $from, $to);

        // tables
        $setupStats = $this->statRows('LOWER(HEX(`setup_id`)) AS `setup`', '`setup`', $salesChannelId, $setupId, $from, $to);
        $placementStats = $this->statRows('`placement`, `page_type`', '`placement`, `page_type`', $salesChannelId, $setupId, $from, $to);

        /** @var array<string, array{figures: Figures, orders: array<string, true>}> $bySetup */
        $bySetup = [];
        foreach ($setupStats as $row) {
            $bySetup[(string) $row['setup']] = ['figures' => self::counters($row), 'orders' => []];
        }
        /** @var array<string, array{placement: string, pageType: string, figures: Figures, orders: array<string, true>}> $byPlacement */
        $byPlacement = [];
        foreach ($placementStats as $row) {
            $key = self::placementKey((string) $row['placement'], (string) $row['page_type']);
            $byPlacement[$key] = ['placement' => (string) $row['placement'], 'pageType' => (string) $row['page_type'], 'figures' => self::counters($row), 'orders' => []];
        }
        foreach ($origins as $origin) {
            $bySetup[$origin['setup']] ??= ['figures' => self::counters([]), 'orders' => []];
            $bySetup[$origin['setup']]['orders'][$origin['order']] = true;
            $bySetup[$origin['setup']]['figures']['revenue'] += $origin['revenue'];

            $key = self::placementKey($origin['placement'], $origin['pageType']);
            $byPlacement[$key] ??= ['placement' => $origin['placement'], 'pageType' => $origin['pageType'], 'figures' => self::counters([]), 'orders' => []];
            $byPlacement[$key]['orders'][$origin['order']] = true;
            $byPlacement[$key]['figures']['revenue'] += $origin['revenue'];
        }

        $series = $this->series($salesChannelId, $setupId, $from, $to, $figure, $split, $origins);

        $setupIds = array_keys($bySetup);
        foreach ($series['groups'] as $group) {
            if ($group['setupId'] !== null) {
                $setupIds[] = $group['setupId'];
            }
        }
        $names = $this->setupNames(array_values(array_unique($setupIds)));

        $setups = [];
        foreach ($bySetup as $id => $entry) {
            $setups[] = [
                'setupId' => (string) $id,
                'name' => $names[$id]['name'] ?? null,
                'deleted' => $names[$id]['deleted'] ?? true,
                ...self::finish($entry['figures'], $entry['orders']),
            ];
        }
        $placements = [];
        foreach ($byPlacement as $key => $entry) {
            $placements[] = [
                'key' => (string) $key,
                'placement' => $entry['placement'],
                'pageType' => $entry['pageType'],
                ...self::finish($entry['figures'], $entry['orders']),
            ];
        }
        usort($setups, static fn (array $a, array $b): int => $b['impressions'] <=> $a['impressions'] ?: strcmp($a['setupId'], $b['setupId']));
        usort($placements, static fn (array $a, array $b): int => $b['impressions'] <=> $a['impressions'] ?: strcmp($a['key'], $b['key']));

        foreach ($series['groups'] as $i => $group) {
            if ($group['setupId'] !== null) {
                $series['groups'][$i]['name'] = $names[$group['setupId']]['name'] ?? null;
                $series['groups'][$i]['deleted'] = $names[$group['setupId']]['deleted'] ?? true;
            }
        }

        return ['setups' => $setups, 'placements' => $placements, 'series' => $series];
    }

    /**
     * One setup's figures of the last 30 days (today included) over all sales channels (R18).
     *
     * @return array{from: string, to: string, impressions: int, clicks: int, addToCart: int, orders: int, revenue: float}
     */
    public function setupSummary(string $setupId, ?\DateTimeImmutable $today = null): array
    {
        $today = ($today ?? self::today())->setTimezone(new \DateTimeZone('UTC'));
        $to = $today->format('Y-m-d');
        $from = $today->modify('-' . (self::SUMMARY_DAYS - 1) . ' days')->format('Y-m-d');

        $figures = self::counters($this->statRows('1 AS `one`', null, null, $setupId, $from, $to)[0] ?? []);
        $orders = [];
        foreach ($this->originRows(null, $setupId, $from, $to) as $origin) {
            $orders[$origin['order']] = true;
            $figures['revenue'] += $origin['revenue'];
        }

        return ['from' => $from, 'to' => $to, ...self::finish($figures, $orders)];
    }

    /**
     * The origins of an order's attributed lines (R19, R12: also for orders
     * older than the retention window), keyed by line item id. The setup name
     * is the current one, or the snapshot taken at order time when the setup
     * was deleted.
     *
     * @return array<string, array{setupId: string, setupName: string|null, deleted: bool, placement: string, pageType: string}>
     */
    public function orderOrigins(string $orderId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(origin.`order_line_item_id`)) AS `line`, LOWER(HEX(origin.`setup_id`)) AS `setup`,
                    origin.`setup_name`, origin.`placement`, origin.`page_type`, setup.`name` AS `current_name`, setup.`id` IS NOT NULL AS `exists`
             FROM `' . TrackingConventions::TABLE_ORDER_LINE_ORIGIN . '` origin
             LEFT JOIN `mn_recommendation_setup` setup ON setup.`id` = origin.`setup_id`
             WHERE origin.`order_id` = :order AND origin.`order_version_id` = :live',
            ['order' => Uuid::fromHexToBytes($orderId), 'live' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );

        $origins = [];
        foreach ($rows as $row) {
            $exists = (bool) $row['exists'];
            $name = $exists ? $row['current_name'] : $row['setup_name'];
            $origins[(string) $row['line']] = [
                'setupId' => (string) $row['setup'],
                'setupName' => $name === null ? null : (string) $name,
                'deleted' => !$exists,
                'placement' => (string) $row['placement'],
                'pageType' => (string) $row['page_type'],
            ];
        }

        return $origins;
    }

    /**
     * The default currency, in which revenue is given.
     *
     * @return array{id: string, isoCode: string, symbol: string, decimals: int}
     */
    public function currency(): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `iso_code`, `symbol`, `total_rounding` FROM `currency` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes(Defaults::CURRENCY)],
        ) ?: [];
        $rounding = json_decode((string) ($row['total_rounding'] ?? ''), true);

        return [
            'id' => Defaults::CURRENCY,
            'isoCode' => (string) ($row['iso_code'] ?? ''),
            'symbol' => (string) ($row['symbol'] ?? ''),
            'decimals' => \is_array($rounding) && \is_int($rounding['decimals'] ?? null) ? $rounding['decimals'] : 2,
        ];
    }

    /**
     * Every day of the period (missing days as 0), the total, and for a split
     * the top groups by the chosen figure plus "others".
     *
     * @param list<array{day: string, setup: string, placement: string, pageType: string, order: string, revenue: float}> $origins
     *
     * @return Series
     */
    private function series(?string $salesChannelId, ?string $setupId, string $from, string $to, string $figure, string $split, array $origins): array
    {
        $days = [];
        $end = new \DateTimeImmutable($to, new \DateTimeZone('UTC'));
        for ($day = new \DateTimeImmutable($from, new \DateTimeZone('UTC')); $day <= $end; $day = $day->modify('+1 day')) {
            $days[] = $day->format('Y-m-d');
        }
        $index = array_flip($days);

        $select = match ($split) {
            'setup' => '`day`, LOWER(HEX(`setup_id`)) AS `setup`',
            'placement' => '`day`, `placement`, `page_type`',
            default => '`day`',
        };
        $group = match ($split) {
            'setup' => '`day`, `setup`',
            'placement' => '`day`, `placement`, `page_type`',
            default => '`day`',
        };

        /** @var array<string, array{setupId: string|null, placement: string|null, pageType: string|null, counters: array<string, list<int>>, orders: list<array<string, true>>, revenue: list<float>}> $groups */
        $groups = [];
        $newGroup = fn (?string $setup, ?string $placement, ?string $pageType): array => [
            'setupId' => $setup, 'placement' => $placement, 'pageType' => $pageType,
            'counters' => ['impressions' => array_fill(0, \count($days), 0), 'clicks' => array_fill(0, \count($days), 0), 'addToCart' => array_fill(0, \count($days), 0)],
            'orders' => array_fill(0, \count($days), []),
            'revenue' => array_fill(0, \count($days), 0.0),
        ];
        $total = $newGroup(null, null, null);
        $groupKey = static fn (string $setup, string $placement, string $pageType): string => match ($split) {
            'setup' => $setup,
            'placement' => self::placementKey($placement, $pageType),
            default => '',
        };

        foreach ($this->statRows($select, $group, $salesChannelId, $setupId, $from, $to) as $row) {
            $i = $index[(string) $row['day']] ?? null;
            if ($i === null) {
                continue;
            }
            $counters = self::counters($row);
            foreach (['impressions', 'clicks', 'addToCart'] as $name) {
                $total['counters'][$name][$i] += $counters[$name];
            }
            if ($split === 'none') {
                continue;
            }
            $key = $groupKey((string) ($row['setup'] ?? ''), (string) ($row['placement'] ?? ''), (string) ($row['page_type'] ?? ''));
            $groups[$key] ??= $split === 'setup' ? $newGroup($key, null, null) : $newGroup(null, (string) $row['placement'], (string) $row['page_type']);
            foreach (['impressions', 'clicks', 'addToCart'] as $name) {
                $groups[$key]['counters'][$name][$i] += $counters[$name];
            }
        }
        foreach ($origins as $origin) {
            $i = $index[$origin['day']] ?? null;
            if ($i === null) {
                continue;
            }
            $total['orders'][$i][$origin['order']] = true;
            $total['revenue'][$i] += $origin['revenue'];
            if ($split === 'none') {
                continue;
            }
            $key = $groupKey($origin['setup'], $origin['placement'], $origin['pageType']);
            $groups[$key] ??= $split === 'setup' ? $newGroup($key, null, null) : $newGroup(null, $origin['placement'], $origin['pageType']);
            $groups[$key]['orders'][$i][$origin['order']] = true;
            $groups[$key]['revenue'][$i] += $origin['revenue'];
        }

        // top groups by the chosen figure over the period, the rest summed up in "others"
        $values = array_map(fn (array $g): array => self::seriesValues($g['counters'], $g['orders'], $g['revenue']), $groups);
        $rank = array_map(static fn (array $v): float => (float) array_sum($v[$figure] ?? []), $values);
        uksort($groups, static fn (int|string $a, int|string $b): int => $rank[$b] <=> $rank[$a] ?: strcmp((string) $a, (string) $b));

        $top = [];
        $others = null;
        foreach ($groups as $key => $g) {
            if (\count($top) < self::SERIES_TOP) {
                $top[] = [
                    'key' => (string) $key,
                    'setupId' => $g['setupId'],
                    'name' => null,
                    'deleted' => false,
                    'placement' => $g['placement'],
                    'pageType' => $g['pageType'],
                    'values' => $values[$key],
                ];
                continue;
            }
            $others ??= $newGroup(null, null, null);
            foreach (['impressions', 'clicks', 'addToCart'] as $name) {
                foreach ($g['counters'][$name] as $i => $n) {
                    $others['counters'][$name][$i] += $n;
                }
            }
            foreach ($g['orders'] as $i => $orders) {
                $others['orders'][$i] += $orders;
                $others['revenue'][$i] += $g['revenue'][$i];
            }
        }

        return [
            'figure' => $figure,
            'split' => $split,
            'days' => $days,
            'total' => self::seriesValues($total['counters'], $total['orders'], $total['revenue']),
            'groups' => $top,
            'others' => $others === null ? null : self::seriesValues($others['counters'], $others['orders'], $others['revenue']),
        ];
    }

    /**
     * @param array<string, array<int, int>> $counters
     * @param array<int, array<string, true>> $orders
     * @param array<int, float> $revenue
     *
     * @return SeriesValues
     */
    private static function seriesValues(array $counters, array $orders, array $revenue): array
    {
        return [
            'impressions' => array_values($counters['impressions'] ?? []),
            'clicks' => array_values($counters['clicks'] ?? []),
            'addToCart' => array_values($counters['addToCart'] ?? []),
            'orders' => array_values(array_map(static fn (array $set): int => \count($set), $orders)),
            'revenue' => array_values(array_map(static fn (float $sum): float => round($sum, 2), $revenue)),
        ];
    }

    /**
     * Sums of the daily totals, grouped as asked.
     *
     * @return list<array<string, mixed>>
     */
    private function statRows(string $select, ?string $groupBy, ?string $salesChannelId, ?string $setupId, string $from, string $to): array
    {
        [$where, $parameters] = self::where('`day`', $salesChannelId, $setupId, $from, $to, false);

        return $this->connection->fetchAllAssociative(
            'SELECT ' . $select . ', SUM(`impressions`) AS `impressions`, SUM(`clicks`) AS `clicks`, SUM(`add_to_cart`) AS `add_to_cart`
             FROM `' . TrackingConventions::TABLE_DAILY_STAT . '`
             WHERE ' . $where . ($groupBy === null ? '' : ' GROUP BY ' . $groupBy),
            $parameters,
        );
    }

    /**
     * Revenue per UTC day, setup, placement, page type and order, for orders
     * that are not cancelled now.
     *
     * @return list<array{day: string, setup: string, placement: string, pageType: string, order: string, revenue: float}>
     */
    private function originRows(?string $salesChannelId, ?string $setupId, string $from, string $to): array
    {
        [$where, $parameters] = self::where('origin.`ordered_at`', $salesChannelId, $setupId, $from, $to, true, 'origin.');
        $parameters['cancelled'] = OrderStates::STATE_CANCELLED;

        $rows = $this->connection->fetchAllAssociative(
            'SELECT DATE(origin.`ordered_at`) AS `day`, LOWER(HEX(origin.`setup_id`)) AS `setup`, origin.`placement`, origin.`page_type`,
                    LOWER(HEX(origin.`order_id`)) AS `order`, SUM(origin.`line_total_gross` / NULLIF(origin.`currency_factor`, 0)) AS `revenue`
             FROM `' . TrackingConventions::TABLE_ORDER_LINE_ORIGIN . '` origin
             INNER JOIN `order` ON `order`.`id` = origin.`order_id` AND `order`.`version_id` = origin.`order_version_id`
             INNER JOIN `state_machine_state` state ON state.`id` = `order`.`state_id`
             WHERE ' . $where . ' AND state.`technical_name` <> :cancelled
             GROUP BY `day`, `setup`, origin.`placement`, origin.`page_type`, `order`',
            $parameters,
        );

        return array_map(static fn (array $row): array => [
            'day' => (string) $row['day'],
            'setup' => (string) $row['setup'],
            'placement' => (string) $row['placement'],
            'pageType' => (string) $row['page_type'],
            'order' => (string) $row['order'],
            'revenue' => (float) $row['revenue'],
        ], $rows);
    }

    /**
     * @return array{string, array<string, string>}
     */
    private static function where(string $column, ?string $salesChannelId, ?string $setupId, string $from, string $to, bool $dateTime, string $alias = ''): array
    {
        if ($dateTime) {
            $conditions = [$column . ' >= :from', $column . ' < :toExclusive'];
            $parameters = [
                'from' => $from . ' 00:00:00.000',
                'toExclusive' => (new \DateTimeImmutable($to, new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d') . ' 00:00:00.000',
            ];
        } else {
            $conditions = [$column . ' >= :from', $column . ' <= :to'];
            $parameters = ['from' => $from, 'to' => $to];
        }
        if ($salesChannelId !== null) {
            $conditions[] = $alias . '`sales_channel_id` = :channel';
            $parameters['channel'] = Uuid::fromHexToBytes($salesChannelId);
        }
        if ($setupId !== null) {
            $conditions[] = $alias . '`setup_id` = :setup';
            $parameters['setup'] = Uuid::fromHexToBytes($setupId);
        }

        return [implode(' AND ', $conditions), $parameters];
    }

    /**
     * Current names of existing setups; deleted setups get the newest name
     * snapshot of their order line origins, or null.
     *
     * @param list<string> $setupIds
     *
     * @return array<string, array{name: string|null, deleted: bool}>
     */
    private function setupNames(array $setupIds): array
    {
        if ($setupIds === []) {
            return [];
        }
        $names = [];
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(`id`)), `name` FROM `mn_recommendation_setup` WHERE `id` IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($setupIds)],
            ['ids' => ArrayParameterType::BINARY],
        );
        foreach ($rows as $id => $name) {
            $names[(string) $id] = ['name' => (string) $name, 'deleted' => false];
        }

        $deleted = array_values(array_diff($setupIds, array_keys($names)));
        if ($deleted !== []) {
            // the newest name snapshot per deleted setup
            $snapshots = $this->connection->fetchAllAssociative(
                'SELECT LOWER(HEX(origin.`setup_id`)) AS `setup`, MAX(origin.`setup_name`) AS `setup_name`
                 FROM `' . TrackingConventions::TABLE_ORDER_LINE_ORIGIN . '` origin
                 INNER JOIN (
                     SELECT `setup_id`, MAX(`created_at`) AS `newest`
                     FROM `' . TrackingConventions::TABLE_ORDER_LINE_ORIGIN . '`
                     WHERE `setup_id` IN (:ids) AND `setup_name` IS NOT NULL
                     GROUP BY `setup_id`
                 ) newest ON newest.`setup_id` = origin.`setup_id` AND newest.`newest` = origin.`created_at`
                 WHERE origin.`setup_name` IS NOT NULL
                 GROUP BY origin.`setup_id`',
                ['ids' => Uuid::fromHexToBytesList($deleted)],
                ['ids' => ArrayParameterType::BINARY],
            );
            foreach ($snapshots as $row) {
                $names[(string) $row['setup']] ??= ['name' => (string) $row['setup_name'], 'deleted' => true];
            }
            foreach ($deleted as $id) {
                $names[$id] ??= ['name' => null, 'deleted' => true];
            }
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Figures
     */
    private static function counters(array $row): array
    {
        return [
            'impressions' => (int) ($row['impressions'] ?? 0),
            'clicks' => (int) ($row['clicks'] ?? 0),
            'addToCart' => (int) ($row['add_to_cart'] ?? 0),
            'orders' => 0,
            'revenue' => 0.0,
        ];
    }

    /**
     * @param Figures $figures
     * @param array<string, true> $orders
     *
     * @return Figures
     */
    private static function finish(array $figures, array $orders): array
    {
        $figures['orders'] = \count($orders);
        $figures['revenue'] = round($figures['revenue'], 2);

        return $figures;
    }

    /**
     * The key of a placement row: the placement, plus "|<page type>" for the
     * element (the only placement with a page type).
     */
    public static function placementKey(string $placement, string $pageType): string
    {
        return $pageType === '' ? $placement : $placement . '|' . $pageType;
    }
}
