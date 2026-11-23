<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * RecentlyViewedStore on the table mn_recommendation_recently_viewed.
 * View times are stored as UTC DATETIME(3), converted here, so the order of
 * views within the same second survives.
 *
 * @internal
 */
class DbalRecentlyViewedStore implements RecentlyViewedStore
{
    public const TABLE = 'mn_recommendation_recently_viewed';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function fetch(string $customerId, int $sinceMs, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        /** @var array<string, string> $rows */
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(`product_id`)), `viewed_at`
             FROM `' . self::TABLE . '`
             WHERE `customer_id` = :customerId AND `viewed_at` > :since
             ORDER BY `viewed_at` DESC
             LIMIT ' . $limit,
            ['customerId' => Uuid::fromHexToBytes($customerId), 'since' => self::toDateTime($sinceMs)],
        );

        $entries = [];
        foreach ($rows as $productId => $viewedAt) {
            $entries[(string) $productId] = self::toMilliseconds($viewedAt);
        }

        return $entries;
    }

    public function record(string $customerId, string $productId, int $viewedAtMs, int $sinceMs, int $keep): void
    {
        $customer = Uuid::fromHexToBytes($customerId);

        $this->connection->executeStatement(
            'INSERT INTO `' . self::TABLE . '` (`customer_id`, `product_id`, `viewed_at`) VALUES (:customerId, :productId, :viewedAt)
             ON DUPLICATE KEY UPDATE `viewed_at` = GREATEST(`viewed_at`, VALUES(`viewed_at`))',
            ['customerId' => $customer, 'productId' => Uuid::fromHexToBytes($productId), 'viewedAt' => self::toDateTime($viewedAtMs)],
        );

        // Trim: older than the maximum age, or beyond the $keep newest. The
        // derived table lets MySQL read the table it deletes from.
        $this->connection->executeStatement(
            'DELETE FROM `' . self::TABLE . '`
             WHERE `customer_id` = :customerId
               AND (`viewed_at` <= :since OR `product_id` NOT IN (
                   SELECT `product_id` FROM (
                       SELECT `product_id` FROM `' . self::TABLE . '`
                       WHERE `customer_id` = :customerId
                       ORDER BY `viewed_at` DESC, `product_id`
                       LIMIT ' . max(0, $keep) . '
                   ) AS `newest`
               ))',
            ['customerId' => $customer, 'since' => self::toDateTime($sinceMs)],
        );
    }

    public function replace(string $customerId, RecentlyViewedList $list): void
    {
        if ($list->isEmpty()) {
            $this->clear($customerId);

            return;
        }

        $customer = Uuid::fromHexToBytes($customerId);
        $productIds = array_map(Uuid::fromHexToBytes(...), $list->getProductIds());

        $values = [];
        $parameters = ['customerId' => $customer];
        $i = 0;
        foreach ($list->getEntries() as $productId => $viewedAt) {
            $values[] = '(:customerId, :product' . $i . ', :viewedAt' . $i . ')';
            $parameters['product' . $i] = Uuid::fromHexToBytes($productId);
            $parameters['viewedAt' . $i] = self::toDateTime($viewedAt);
            ++$i;
        }

        $this->connection->transactional(function (Connection $connection) use ($customer, $productIds, $values, $parameters): void {
            $connection->executeStatement(
                'DELETE FROM `' . self::TABLE . '` WHERE `customer_id` = :customerId AND `product_id` NOT IN (:productIds)',
                ['customerId' => $customer, 'productIds' => $productIds],
                ['productIds' => ArrayParameterType::BINARY],
            );
            $connection->executeStatement(
                'INSERT INTO `' . self::TABLE . '` (`customer_id`, `product_id`, `viewed_at`) VALUES ' . implode(', ', $values) . '
                 ON DUPLICATE KEY UPDATE `viewed_at` = VALUES(`viewed_at`)',
                $parameters,
            );
        });
    }

    public function clear(string $customerId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM `' . self::TABLE . '` WHERE `customer_id` = :customerId',
            ['customerId' => Uuid::fromHexToBytes($customerId)],
        );
    }

    public function purge(int $beforeMs): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM `' . self::TABLE . '` WHERE `viewed_at` < :before',
            ['before' => self::toDateTime($beforeMs)],
        );
    }

    /**
     * Unix milliseconds as a UTC DATETIME(3) string.
     */
    public static function toDateTime(int $milliseconds): string
    {
        $seconds = intdiv($milliseconds, 1000);
        $fraction = $milliseconds - $seconds * 1000;
        if ($fraction < 0) {
            --$seconds;
            $fraction += 1000;
        }

        return gmdate('Y-m-d H:i:s', $seconds) . \sprintf('.%03d', $fraction);
    }

    /**
     * A UTC DATETIME(3) string as unix milliseconds.
     */
    public static function toMilliseconds(string $dateTime): int
    {
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.v', $dateTime, new \DateTimeZone('UTC'))
            ?: \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dateTime, new \DateTimeZone('UTC'));
        if ($parsed === false) {
            return 0;
        }

        return $parsed->getTimestamp() * 1000 + (int) $parsed->format('v');
    }
}
