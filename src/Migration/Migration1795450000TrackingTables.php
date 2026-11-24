<?php declare(strict_types=1);

namespace Mn\Recommendations\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The tables of recommendation tracking (FEAT-0004), DBAL only:
 *
 * - `mn_recommendation_daily_stat`: anonymous daily totals of impressions,
 *   clicks and add to cart per UTC day, sales channel, setup, placement and
 *   page type (R7, R8). No foreign key on the setup: deleted setups keep
 *   their figures until the 13-month purge (R13, R15).
 * - `mn_recommendation_order_line_origin`: the recommendation an order line
 *   is attributed to (R4, R12). It lives as long as the order line (FK
 *   cascade) and is never purged.
 *
 * Runs again safely (`CREATE TABLE IF NOT EXISTS`).
 *
 * @internal
 */
class Migration1795450000TrackingTables extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795450000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_daily_stat` (
                `day` DATE NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `setup_id` BINARY(16) NOT NULL,
                `placement` VARCHAR(64) NOT NULL,
                `page_type` VARCHAR(16) NOT NULL DEFAULT \'\',
                `impressions` INT UNSIGNED NOT NULL DEFAULT 0,
                `clicks` INT UNSIGNED NOT NULL DEFAULT 0,
                `add_to_cart` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`day`, `sales_channel_id`, `setup_id`, `placement`, `page_type`),
                KEY `idx_setup_day` (`setup_id`, `day`),
                CONSTRAINT `fk_mn_rec_daily_stat_channel` FOREIGN KEY (`sales_channel_id`)
                    REFERENCES `sales_channel` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_order_line_origin` (
                `order_line_item_id` BINARY(16) NOT NULL,
                `order_line_item_version_id` BINARY(16) NOT NULL,
                `order_id` BINARY(16) NOT NULL,
                `order_version_id` BINARY(16) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `setup_id` BINARY(16) NOT NULL,
                `setup_name` VARCHAR(255) NULL,
                `placement` VARCHAR(64) NOT NULL,
                `page_type` VARCHAR(16) NOT NULL DEFAULT \'\',
                `ordered_at` DATETIME(3) NOT NULL,
                `line_total_gross` DECIMAL(20,4) NOT NULL,
                `currency_factor` DOUBLE NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`order_line_item_id`, `order_line_item_version_id`),
                KEY `idx_channel_ordered` (`sales_channel_id`, `ordered_at`),
                KEY `idx_setup_ordered` (`setup_id`, `ordered_at`),
                KEY `idx_order` (`order_id`, `order_version_id`),
                CONSTRAINT `fk_mn_rec_origin_line` FOREIGN KEY (`order_line_item_id`, `order_line_item_version_id`)
                    REFERENCES `order_line_item` (`id`, `version_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }
}
