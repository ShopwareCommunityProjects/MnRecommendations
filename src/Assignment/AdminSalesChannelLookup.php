<?php declare(strict_types=1);

namespace Mn\Recommendations\Assignment;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Lookups for the effective-assignment admin endpoint: which sales channel
 * and language to resolve a product's assignments in (resolved Q3).
 *
 * @internal
 */
class AdminSalesChannelLookup
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function productExists(string $productId): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM product WHERE id = :id AND version_id = :version',
            ['id' => Uuid::fromHexToBytes($productId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        ) !== false;
    }

    public function salesChannelExists(string $salesChannelId): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($salesChannelId)],
        ) !== false;
    }

    /**
     * The first sales channel the product is visible in (a variant without own
     * visibilities inherits its parent's), else the first storefront channel.
     */
    public function defaultSalesChannelId(string $productId): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(sales_channel.id))
             FROM product
             INNER JOIN product_visibility visibility
                 ON visibility.product_id = COALESCE(product.visibilities, product.id)
                 AND visibility.product_version_id = product.version_id
             INNER JOIN sales_channel ON sales_channel.id = visibility.sales_channel_id
             WHERE product.id = :id AND product.version_id = :version
             ORDER BY sales_channel.created_at, sales_channel.id
             LIMIT 1',
            ['id' => Uuid::fromHexToBytes($productId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );
        if (\is_string($id)) {
            return $id;
        }

        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(id)) FROM sales_channel WHERE type_id = :type ORDER BY created_at, id LIMIT 1',
            ['type' => Uuid::fromHexToBytes(Defaults::SALES_CHANNEL_TYPE_STOREFRONT)],
        );

        return \is_string($id) ? $id : null;
    }

    /**
     * The preferred language (the administration's content language) if the
     * sales channel offers it, else the channel's default language.
     */
    public function languageId(string $salesChannelId, string $preferredLanguageId): string
    {
        $offered = $this->connection->fetchOne(
            'SELECT 1 FROM sales_channel_language WHERE sales_channel_id = :channel AND language_id = :language',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'language' => Uuid::fromHexToBytes($preferredLanguageId)],
        );
        if ($offered !== false) {
            return $preferredLanguageId;
        }

        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(language_id)) FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($salesChannelId)],
        );

        return \is_string($id) ? $id : $preferredLanguageId;
    }
}
