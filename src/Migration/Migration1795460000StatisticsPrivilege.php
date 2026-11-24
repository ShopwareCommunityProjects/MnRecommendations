<?php declare(strict_types=1);

namespace Mn\Recommendations\Migration;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Adds the statistics privilege (FEAT-0004 R20) to every saved role that
 * contains the Recommendations viewer role: saved roles keep their privilege
 * list until they are saved again, so the mapping in the administration's
 * acl/index.js alone would not reach them. Roles without the viewer role are
 * not touched. Runs again safely.
 *
 * @internal
 */
class Migration1795460000StatisticsPrivilege extends MigrationStep
{
    public const VIEWER_ROLE = 'mn_recommendation_setup.viewer';

    public function getCreationTimestamp(): int
    {
        return 1795460000;
    }

    public function update(Connection $connection): void
    {
        $this->addAdditionalPrivileges($connection, [self::VIEWER_ROLE => [TrackingConventions::PRIVILEGE]]);
    }
}
