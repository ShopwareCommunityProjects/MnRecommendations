<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\AlsoBought;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\ParameterType;
use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Rebuilds mn_recommendation_co_purchase (R7, R8): per sales channel, the
 * pairs of products ordered together in at least MIN_ORDER_COUNT orders of
 * the last DAYS days, with the number of shared orders.
 *
 * - Only live order versions and product line items count.
 * - Cancelled orders don't count, whatever their payment state (resolved Q5).
 * - Ordered variants count as their parent (resolved Q4); a product ordered
 *   twice in one order (or two variants of it) counts once for that order.
 *
 * Each channel is computed into a temporary table first (read under READ
 * COMMITTED, so the shop's order and product rows are not locked), then
 * swapped in by one transaction (delete and insert), so readers see either
 * the old or the new pairs, never a half-built table. Afterwards the cache
 * tag mn-recommendation-co-purchase is invalidated once, also when a later
 * channel fails after earlier ones were swapped.
 *
 * @internal
 */
class CoPurchaseIndexer
{
    public const DAYS = 90;

    public const MIN_ORDER_COUNT = 3;

    private const BUILD_TABLE = 'mn_recommendation_co_purchase_build';

    /**
     * The distinct (order, product) pairs of a channel's counted orders; used twice for the self-join.
     */
    private const ORDER_PRODUCTS = '
        SELECT DISTINCT line_item.order_id, COALESCE(product.parent_id, product.id) AS product_id
        FROM `order`
        INNER JOIN state_machine_state order_state ON order_state.id = `order`.state_id
        INNER JOIN order_line_item line_item
            ON line_item.order_id = `order`.id
            AND line_item.order_version_id = `order`.version_id
            AND line_item.version_id = `order`.version_id
        INNER JOIN product ON product.id = line_item.product_id AND product.version_id = :liveVersion
        WHERE `order`.version_id = :liveVersion
            AND `order`.sales_channel_id = :salesChannelId
            AND `order`.order_date_time >= :since
            AND order_state.technical_name <> :cancelled
            AND line_item.type = :productType';

    public function __construct(
        private readonly Connection $connection,
        private readonly CacheInvalidator $cacheInvalidator,
    ) {
    }

    /**
     * Rebuilds the given sales channels (null: all) and returns the number of pairs per channel.
     * A pair is stored in both directions (A with B and B with A), each counted.
     *
     * @param list<string>|null $salesChannelIds
     *
     * @throws \InvalidArgumentException for an id that is no sales channel
     *
     * @return array<string, int> sales channel id => stored pairs
     */
    public function rebuild(?array $salesChannelIds = null, ?\DateTimeImmutable $now = null): array
    {
        $salesChannelIds = $this->salesChannelIds($salesChannelIds);
        $now = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));
        $since = $now->sub(new \DateInterval('P' . self::DAYS . 'D'));

        $pairs = [];
        try {
            foreach ($salesChannelIds as $salesChannelId) {
                $pairs[$salesChannelId] = $this->rebuildChannel($salesChannelId, $since, $now);
            }
        } finally {
            // also when a later channel fails: the channels swapped so far changed
            if ($pairs !== []) {
                $this->cacheInvalidator->invalidate([RecommendationCacheInvalidator::CO_PURCHASE_TAG]);
            }
        }

        return $pairs;
    }

    private function rebuildChannel(string $salesChannelId, \DateTimeImmutable $since, \DateTimeImmutable $now): int
    {
        $channel = Uuid::fromHexToBytes($salesChannelId);

        $this->connection->executeStatement('DROP TEMPORARY TABLE IF EXISTS ' . self::BUILD_TABLE);
        $this->connection->executeStatement('
            CREATE TEMPORARY TABLE ' . self::BUILD_TABLE . ' (
                product_id BINARY(16) NOT NULL,
                related_product_id BINARY(16) NOT NULL,
                order_count INT NOT NULL,
                PRIMARY KEY (product_id, related_product_id)
            ) ENGINE=InnoDB');

        try {
            $this->readCommitted(fn () => $this->connection->executeStatement(
                'INSERT INTO ' . self::BUILD_TABLE . ' (product_id, related_product_id, order_count)
                 SELECT a.product_id, b.product_id, COUNT(*)
                 FROM (' . self::ORDER_PRODUCTS . ') a
                 INNER JOIN (' . self::ORDER_PRODUCTS . ') b ON b.order_id = a.order_id AND b.product_id <> a.product_id
                 GROUP BY a.product_id, b.product_id
                 HAVING COUNT(*) >= :minOrderCount',
                [
                    'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                    'salesChannelId' => $channel,
                    'since' => $since->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                    'cancelled' => OrderStates::STATE_CANCELLED,
                    'productType' => 'product',
                    'minOrderCount' => self::MIN_ORDER_COUNT,
                ],
                ['minOrderCount' => ParameterType::INTEGER],
            ));

            return (int) $this->connection->transactional(function (Connection $connection) use ($channel, $now): int {
                $connection->executeStatement(
                    'DELETE FROM mn_recommendation_co_purchase WHERE sales_channel_id = :salesChannelId',
                    ['salesChannelId' => $channel],
                );

                return (int) $connection->executeStatement(
                    'INSERT INTO mn_recommendation_co_purchase (sales_channel_id, product_id, related_product_id, order_count, updated_at)
                     SELECT :salesChannelId, product_id, related_product_id, order_count, :updatedAt FROM ' . self::BUILD_TABLE,
                    ['salesChannelId' => $channel, 'updatedAt' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT)],
                );
            });
        } finally {
            $this->connection->executeStatement('DROP TEMPORARY TABLE IF EXISTS ' . self::BUILD_TABLE);
        }
    }

    /**
     * Runs the build statement under READ COMMITTED. Under InnoDB's default
     * REPEATABLE READ, INSERT ... SELECT takes shared next-key locks on the
     * order, line item and product rows it reads, blocking checkouts and stock
     * updates for the whole build; READ COMMITTED reads a consistent snapshot
     * without row locks. The session's previous level is restored afterwards.
     *
     * @param \Closure(): mixed $statement
     */
    private function readCommitted(\Closure $statement): void
    {
        $previous = $this->sessionIsolationLevel();
        $this->connection->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        try {
            $statement();
        } finally {
            $this->connection->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL ' . $previous);
        }
    }

    /**
     * The session's isolation level as SQL (e.g. "REPEATABLE READ"). MySQL 8 and
     * MariaDB 11.1+ name the variable transaction_isolation, older MariaDB tx_isolation.
     */
    private function sessionIsolationLevel(): string
    {
        try {
            $level = $this->connection->fetchOne('SELECT @@SESSION.transaction_isolation');
        } catch (DbalException) {
            $level = $this->connection->fetchOne('SELECT @@SESSION.tx_isolation');
        }

        $level = str_replace('-', ' ', strtoupper(\is_string($level) ? $level : ''));

        return \in_array($level, ['READ UNCOMMITTED', 'READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE'], true) ? $level : 'REPEATABLE READ';
    }

    /**
     * @param list<string>|null $ids
     *
     * @return list<string>
     */
    private function salesChannelIds(?array $ids): array
    {
        if ($ids === null) {
            return array_map('strval', $this->connection->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM sales_channel ORDER BY created_at, id'));
        }

        $ids = array_values(array_unique(array_map(strtolower(...), $ids)));
        foreach ($ids as $id) {
            if (!Uuid::isValid($id)) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a sales channel id.', $id));
            }
        }
        if ($ids === []) {
            return [];
        }

        $existing = array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM sales_channel WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($ids)],
            ['ids' => ArrayParameterType::BINARY],
        ));
        $unknown = array_diff($ids, $existing);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(\sprintf('Unknown sales channel id(s): %s.', implode(', ', $unknown)));
        }

        return $ids;
    }
}
