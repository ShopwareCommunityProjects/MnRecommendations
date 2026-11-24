<?php declare(strict_types=1);

namespace Mn\Recommendations\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * The placement's product box settings (FEAT-0002 R4): a nullable JSON column
 * on mn_recommendation_placement_setting. Existing rows get NULL ("not
 * customised"), so every place keeps looking as before (R5). Runs again
 * safely: the column is only added if it is missing.
 *
 * @internal
 */
class Migration1795430000PlacementBoxSettings extends MigrationStep
{
    public const TABLE = 'mn_recommendation_placement_setting';

    public const COLUMN = 'box_settings';

    public function getCreationTimestamp(): int
    {
        return 1795430000;
    }

    public function update(Connection $connection): void
    {
        if ($this->boxSettingsColumnExists($connection)) {
            return;
        }

        $connection->executeStatement('
            ALTER TABLE `mn_recommendation_placement_setting`
                ADD COLUMN `box_settings` JSON NULL AFTER `active`,
                ADD CONSTRAINT `json.mn_recommendation_placement_setting.box_settings` CHECK (JSON_VALID(`box_settings`))
        ');
    }

    /**
     * Own query instead of MigrationStep::columnExists(), whose implementation
     * changes with the v6.8.0.0 feature flag.
     */
    private function boxSettingsColumnExists(Connection $connection): bool
    {
        return $connection->fetchOne(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => self::TABLE, 'column' => self::COLUMN],
        ) !== false;
    }
}
