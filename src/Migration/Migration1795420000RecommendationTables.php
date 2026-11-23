<?php declare(strict_types=1);

namespace Mn\Recommendations\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * All tables of the plugin:
 *
 * - merchandiser data, managed through the DAL: setups (with a translated
 *   heading), product and category assignments, placement settings;
 * - shopper and statistics data, DBAL only: the recently-viewed lists of
 *   customers and the precomputed co-purchase pairs.
 *
 * @internal
 */
class Migration1795420000RecommendationTables extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795420000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_setup` (
                `id` BINARY(16) NOT NULL,
                `name` VARCHAR(255) NOT NULL,
                `type` VARCHAR(64) NOT NULL,
                `config` JSON NULL,
                `max_products` INT NOT NULL DEFAULT 8,
                `exclude_out_of_stock` TINYINT(1) NOT NULL DEFAULT 0,
                `exclude_in_cart` TINYINT(1) NOT NULL DEFAULT 0,
                `active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                CONSTRAINT `json.mn_recommendation_setup.config` CHECK (JSON_VALID(`config`))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_setup_translation` (
                `mn_recommendation_setup_id` BINARY(16) NOT NULL,
                `language_id` BINARY(16) NOT NULL,
                `heading` VARCHAR(255) NULL,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`mn_recommendation_setup_id`, `language_id`),
                CONSTRAINT `fk.mn_recommendation_setup_translation.setup_id` FOREIGN KEY (`mn_recommendation_setup_id`)
                    REFERENCES `mn_recommendation_setup` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.mn_recommendation_setup_translation.language_id` FOREIGN KEY (`language_id`)
                    REFERENCES `language` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_product_assignment` (
                `id` BINARY(16) NOT NULL,
                `product_id` BINARY(16) NOT NULL,
                `product_version_id` BINARY(16) NOT NULL,
                `setup_id` BINARY(16) NOT NULL,
                `position` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.mn_recommendation_product_assignment` (`product_id`, `product_version_id`, `setup_id`),
                KEY `idx.mn_recommendation_product_assignment.setup_id` (`setup_id`),
                CONSTRAINT `fk.mn_recommendation_product_assignment.product_id` FOREIGN KEY (`product_id`, `product_version_id`)
                    REFERENCES `product` (`id`, `version_id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.mn_recommendation_product_assignment.setup_id` FOREIGN KEY (`setup_id`)
                    REFERENCES `mn_recommendation_setup` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_category_assignment` (
                `id` BINARY(16) NOT NULL,
                `category_id` BINARY(16) NOT NULL,
                `category_version_id` BINARY(16) NOT NULL,
                `setup_id` BINARY(16) NOT NULL,
                `position` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.mn_recommendation_category_assignment` (`category_id`, `category_version_id`, `setup_id`),
                KEY `idx.mn_recommendation_category_assignment.setup_id` (`setup_id`),
                CONSTRAINT `fk.mn_recommendation_category_assignment.category_id` FOREIGN KEY (`category_id`, `category_version_id`)
                    REFERENCES `category` (`id`, `version_id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.mn_recommendation_category_assignment.setup_id` FOREIGN KEY (`setup_id`)
                    REFERENCES `mn_recommendation_setup` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_placement_setting` (
                `id` BINARY(16) NOT NULL,
                `placement` VARCHAR(64) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `setup_id` BINARY(16) NULL,
                `active` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` DATETIME(3) NOT NULL,
                `updated_at` DATETIME(3) NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq.mn_recommendation_placement_setting` (`placement`, `sales_channel_id`),
                KEY `idx.mn_recommendation_placement_setting.setup_id` (`setup_id`),
                CONSTRAINT `fk.mn_recommendation_placement_setting.sales_channel_id` FOREIGN KEY (`sales_channel_id`)
                    REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk.mn_recommendation_placement_setting.setup_id` FOREIGN KEY (`setup_id`)
                    REFERENCES `mn_recommendation_setup` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        // No product FK: deleted products are filtered when read and purged by the scheduled task.
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_recently_viewed` (
                `customer_id` BINARY(16) NOT NULL,
                `product_id` BINARY(16) NOT NULL,
                `viewed_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`customer_id`, `product_id`),
                KEY `idx.mn_recommendation_recently_viewed.customer_viewed` (`customer_id`, `viewed_at`),
                KEY `idx.mn_recommendation_recently_viewed.viewed_at` (`viewed_at`),
                CONSTRAINT `fk.mn_recommendation_recently_viewed.customer_id` FOREIGN KEY (`customer_id`)
                    REFERENCES `customer` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        // Rebuilt per sales channel by the co-purchase indexer; product ids are parents (variants normalized).
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_co_purchase` (
                `sales_channel_id` BINARY(16) NOT NULL,
                `product_id` BINARY(16) NOT NULL,
                `related_product_id` BINARY(16) NOT NULL,
                `order_count` INT NOT NULL,
                `updated_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`sales_channel_id`, `product_id`, `related_product_id`),
                KEY `idx.mn_recommendation_co_purchase.ranking` (`sales_channel_id`, `product_id`, `order_count`),
                CONSTRAINT `fk.mn_recommendation_co_purchase.sales_channel_id` FOREIGN KEY (`sales_channel_id`)
                    REFERENCES `sales_channel` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }
}
