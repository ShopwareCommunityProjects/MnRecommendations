<?php declare(strict_types=1);

namespace Mn\Recommendations\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Monthly totals for long statistics periods (FEAT-0004 T10b), DBAL only:
 *
 * - `mn_recommendation_monthly_stat`: the daily totals of a finished month
 *   summed up per month (`month` = its first day), sales channel, setup,
 *   placement and page type. Filled nightly from the daily totals by
 *   Tracking\PurgeStatisticsTaskHandler. No foreign key on the setup (like
 *   the daily totals).
 * - `mn_recommendation_monthly_rollup`: one marker per month and sales
 *   channel whose monthly rows are complete, with the fingerprint (number of
 *   daily rows and the counter sums) of the daily totals they were built
 *   from. The statistics reader uses monthly rows only where a marker
 *   exists; the nightly run rebuilds a month and sales channel whose daily
 *   totals no longer match the fingerprint.
 *
 * Also adds `idx_channel_day` to the daily totals (one sales channel's days,
 * for the rollup and for reads of one sales channel) and `idx_ordered` to the
 * order line origins (the period of all sales channels).
 *
 * Runs again safely.
 *
 * @internal
 */
class Migration1795470000MonthlyStatistics extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795470000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_monthly_stat` (
                `month` DATE NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `setup_id` BINARY(16) NOT NULL,
                `placement` VARCHAR(64) NOT NULL,
                `page_type` VARCHAR(16) NOT NULL DEFAULT \'\',
                `impressions` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `clicks` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `add_to_cart` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`month`, `sales_channel_id`, `setup_id`, `placement`, `page_type`),
                KEY `idx_channel_month` (`sales_channel_id`, `month`),
                KEY `idx_setup_month` (`setup_id`, `month`),
                CONSTRAINT `fk_mn_rec_monthly_stat_channel` FOREIGN KEY (`sales_channel_id`)
                    REFERENCES `sales_channel` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_monthly_rollup` (
                `month` DATE NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `daily_rows` INT UNSIGNED NOT NULL,
                `impressions` BIGINT UNSIGNED NOT NULL,
                `clicks` BIGINT UNSIGNED NOT NULL,
                `add_to_cart` BIGINT UNSIGNED NOT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`month`, `sales_channel_id`),
                CONSTRAINT `fk_mn_rec_monthly_rollup_channel` FOREIGN KEY (`sales_channel_id`)
                    REFERENCES `sales_channel` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');

        $this->addIndex($connection, 'mn_recommendation_daily_stat', 'idx_channel_day', '(`sales_channel_id`, `day`)');
        $this->addIndex($connection, 'mn_recommendation_order_line_origin', 'idx_ordered', '(`ordered_at`)');
    }

    private function addIndex(Connection $connection, string $table, string $index, string $columns): void
    {
        $exists = $connection->fetchOne(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index',
            ['table' => $table, 'index' => $index],
        );
        if ($exists === false) {
            // online: the tables stay writable while the index is built (MySQL 8 and MariaDB)
            $connection->executeStatement('ALTER TABLE `' . $table . '` ADD INDEX `' . $index . '` ' . $columns . ', ALGORITHM=INPLACE, LOCK=NONE');
        }
    }
}
