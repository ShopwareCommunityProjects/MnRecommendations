<?php declare(strict_types=1);

namespace Mn\Recommendations\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The Store API session (FEAT-0008 T1), DBAL only (StoreApi\Session\ApiSessionStore):
 * one row per Store API context token that stated consent, recorded a view
 * or reported events, keyed by the SHA-256 of the token (the token itself
 * is never stored).
 *
 * - consent_stated: whether consent was ever stated for the token (tells
 *   "never stated" from "stated false"; the login transfer carries consent
 *   over only when it was stated).
 * - customer_id: only while statistics consent is given (attribution across
 *   the customer's sessions); deleting the customer deletes the rows.
 * - recently_viewed: guests only, {"<product id>": <view ms>, ...}.
 * - origins: [{"p", "s", "pl", "g", "ts"}], the newest per product, at most 10.
 * - report_window_start, report_count: the report flood window.
 *
 * The daily recently viewed purge deletes rows not updated for 30 days, and
 * rows without consent after 24 hours (idx_updated). Runs again safely.
 *
 * @internal
 */
class Migration1795480000StoreApiSession extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1795480000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement('
            CREATE TABLE IF NOT EXISTS `mn_recommendation_api_session` (
                `token_hash` BINARY(32) NOT NULL,
                `sales_channel_id` BINARY(16) NOT NULL,
                `customer_id` BINARY(16) NULL,
                `consent_stated` TINYINT(1) NOT NULL DEFAULT 0,
                `consent_recently_viewed` TINYINT(1) NOT NULL DEFAULT 0,
                `consent_statistics` TINYINT(1) NOT NULL DEFAULT 0,
                `recently_viewed` JSON NULL,
                `origins` JSON NULL,
                `report_window_start` DATETIME(3) NULL,
                `report_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `updated_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`token_hash`),
                KEY `idx_customer` (`customer_id`, `updated_at`),
                KEY `idx_updated` (`updated_at`),
                CONSTRAINT `fk_mn_rec_api_session_channel` FOREIGN KEY (`sales_channel_id`)
                    REFERENCES `sales_channel` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_mn_rec_api_session_customer` FOREIGN KEY (`customer_id`)
                    REFERENCES `customer` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ');
    }
}
