<?php declare(strict_types=1);

namespace Mn\Recommendations\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Switches off placement settings that are active without a setup (R4 of
 * the 1.0.0 release). Before 1.0.0, deleting a setup set the rows' setup_id
 * to null but left them active, which blocked saving the administration's
 * placements tab; Entity\Setup\SetupDeletionSubscriber switches them off for
 * new deletions. The storefront and Store API already showed nothing for
 * such rows, so the output doesn't change. Inactive rows and rows with a
 * setup are not touched. Runs again safely (a second run changes nothing).
 *
 * @internal
 */
class Migration1795490000PlacementWithoutSetupInactive extends MigrationStep
{
    public const SQL = '
        UPDATE `mn_recommendation_placement_setting`
        SET `active` = 0, `updated_at` = :now
        WHERE `active` = 1 AND `setup_id` IS NULL';

    public function getCreationTimestamp(): int
    {
        return 1795490000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(self::SQL, [
            'now' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }
}
