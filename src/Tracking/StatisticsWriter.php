<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Mn\Recommendations\Core\PlacementRegistry;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Adds parsed beacon events to the daily totals (R7, R8): one row per UTC
 * day, sales channel, setup, placement and page type, with the counters
 * only. Events of unregistered placements (other than the element) and of
 * setups that don't exist are dropped, so forged requests can't fill the
 * table. All events of a beacon go into one multi-row upsert.
 *
 * Best effort (R23): a deadlock or lock wait timeout is retried once; any
 * other database error (table missing before `plugin:update`, ...) or a
 * second failure is logged as a warning and the counts are lost.
 *
 * @internal
 *
 * @phpstan-import-type BeaconEvent from BeaconParser
 */
class StatisticsWriter
{
    private const COUNTER = [
        TrackingConventions::EVENT_IMPRESSION => 'impressions',
        TrackingConventions::EVENT_CLICK => 'clicks',
        TrackingConventions::EVENT_ADD_TO_CART => 'add_to_cart',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly PlacementRegistry $placements,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<BeaconEvent> $events
     */
    public function write(string $salesChannelId, array $events, ?\DateTimeImmutable $now = null): void
    {
        $events = array_values(array_filter(
            $events,
            fn (array $event): bool => $event['placement'] === TrackingConventions::ELEMENT_PLACEMENT || $this->placements->has($event['placement']),
        ));
        if ($events === []) {
            return;
        }

        try {
            $existing = array_flip($this->existingSetups(array_values(array_unique(array_column($events, 'setupId')))));

            /** @var array<string, array{setupId: string, placement: string, pageType: string, impressions: int, clicks: int, add_to_cart: int}> $rows */
            $rows = [];
            foreach ($events as $event) {
                if (!isset($existing[$event['setupId']])) {
                    continue;
                }
                $key = $event['setupId'] . '|' . $event['placement'] . '|' . $event['pageType'];
                $rows[$key] ??= ['setupId' => $event['setupId'], 'placement' => $event['placement'], 'pageType' => $event['pageType'], 'impressions' => 0, 'clicks' => 0, 'add_to_cart' => 0];
                ++$rows[$key][self::COUNTER[$event['type']]];
            }
            if ($rows === []) {
                return;
            }
            // the same row order in every request keeps lock waits short
            ksort($rows);

            $rows = array_values($rows);
            $day = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
            try {
                $this->upsert($salesChannelId, $rows, $day);
            } catch (RetryableException) {
                // deadlock or lock wait timeout on a popular row: one more try
                $this->upsert($salesChannelId, $rows, $day);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('MnRecommendations: recommendation statistics not stored: ' . $e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * @param list<string> $setupIds lowercase hex
     *
     * @return list<string>
     */
    private function existingSetups(array $setupIds): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_setup WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($setupIds)],
            ['ids' => ArrayParameterType::BINARY],
        );

        return $ids;
    }

    /**
     * @param list<array{setupId: string, placement: string, pageType: string, impressions: int, clicks: int, add_to_cart: int}> $rows
     */
    private function upsert(string $salesChannelId, array $rows, string $day): void
    {
        $values = [];
        $parameters = [];
        foreach ($rows as $i => $row) {
            $values[] = "(:day, :channel, :setup{$i}, :placement{$i}, :pageType{$i}, :impressions{$i}, :clicks{$i}, :addToCart{$i})";
            $parameters['setup' . $i] = Uuid::fromHexToBytes($row['setupId']);
            $parameters['placement' . $i] = $row['placement'];
            $parameters['pageType' . $i] = $row['pageType'];
            $parameters['impressions' . $i] = $row['impressions'];
            $parameters['clicks' . $i] = $row['clicks'];
            $parameters['addToCart' . $i] = $row['add_to_cart'];
        }
        $parameters['day'] = $day;
        $parameters['channel'] = Uuid::fromHexToBytes($salesChannelId);

        $this->connection->executeStatement(
            'INSERT INTO `' . TrackingConventions::TABLE_DAILY_STAT . '`
                (`day`, `sales_channel_id`, `setup_id`, `placement`, `page_type`, `impressions`, `clicks`, `add_to_cart`)
             VALUES ' . implode(', ', $values) . '
             ON DUPLICATE KEY UPDATE
                `impressions` = `impressions` + VALUES(`impressions`),
                `clicks` = `clicks` + VALUES(`clicks`),
                `add_to_cart` = `add_to_cart` + VALUES(`add_to_cart`)',
            $parameters,
        );
    }
}
