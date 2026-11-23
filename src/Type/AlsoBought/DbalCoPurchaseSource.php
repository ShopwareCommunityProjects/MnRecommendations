<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\AlsoBought;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * One indexed query on mn_recommendation_co_purchase per request, whatever
 * the order volume (R28): the ranking index (sales_channel_id, product_id,
 * order_count) serves the lookup, a window function keeps the best $limit per source.
 *
 * @internal
 */
class DbalCoPurchaseSource implements CoPurchaseSource
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function related(string $salesChannelId, array $productIds, int $minOrderCount, int $limit): array
    {
        $salesChannelId = strtolower($salesChannelId);
        $productIds = array_values(array_filter(array_map(strtolower(...), $productIds), Uuid::isValid(...)));
        if ($productIds === [] || $limit < 1 || !Uuid::isValid($salesChannelId)) {
            return [];
        }

        // Sources are normalized to their parent here too (resolved Q4), in case a caller passes a
        // variant; two variants of one parent count once.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(ranked.source_id)) AS source_id, LOWER(HEX(ranked.related_product_id)) AS related_id, ranked.order_count
             FROM (
                 SELECT source.id AS source_id, co.related_product_id, co.order_count,
                        ROW_NUMBER() OVER (PARTITION BY source.id ORDER BY co.order_count DESC, co.related_product_id) AS row_position
                 FROM (
                     SELECT DISTINCT COALESCE(product.parent_id, product.id) AS id
                     FROM product
                     WHERE product.id IN (:ids) AND product.version_id = :liveVersion
                 ) source
                 INNER JOIN mn_recommendation_co_purchase co
                     ON co.sales_channel_id = :salesChannelId
                     AND co.product_id = source.id
                     AND co.order_count >= :minOrderCount
             ) ranked
             WHERE ranked.row_position <= :limit
             ORDER BY ranked.source_id, ranked.row_position',
            [
                'salesChannelId' => Uuid::fromHexToBytes($salesChannelId),
                'minOrderCount' => $minOrderCount,
                'ids' => Uuid::fromHexToBytesList($productIds),
                'liveVersion' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'limit' => $limit,
            ],
            ['ids' => ArrayParameterType::BINARY, 'minOrderCount' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER],
        );

        $related = [];
        foreach ($rows as $row) {
            $related[(string) $row['source_id']][(string) $row['related_id']] = (int) $row['order_count'];
        }

        return $related;
    }
}
