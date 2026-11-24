<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Mn\Recommendations\Migration\Migration1795460000StatisticsPrivilege;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * FEAT-0004 R20: the privilege migration adds the statistics privilege to saved roles
 * that contain the Recommendations viewer role, and only to those.
 * The roles are created and deleted by the test.
 */
class TrackingMigrationTest extends IntegrationTestCase
{
    /** @var list<string> */
    private array $roles = [];

    protected function tearDown(): void
    {
        try {
            if ($this->roles !== []) {
                static::repository('acl_role')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->roles), static::adminContext());
                $this->roles = [];
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testViewerRolesGainTheStatisticsPrivilegeOthersStayUnchanged(): void
    {
        $viewer = $this->createRole(['mn_recommendation_setup.viewer', 'mn_recommendation_setup:read']);
        $other = $this->createRole(['product.viewer', 'product:read']);

        (new Migration1795460000StatisticsPrivilege())->update(static::connection());

        static::assertContains(TrackingConventions::PRIVILEGE, $this->privileges($viewer));
        static::assertSame(['product.viewer', 'product:read'], $this->privileges($other));
    }

    /**
     * @param list<string> $privileges
     */
    private function createRole(array $privileges): string
    {
        $id = Uuid::randomHex();
        static::repository('acl_role')->create([['id' => $id, 'name' => 'MN-REC tracking migration ' . $id, 'privileges' => $privileges]], static::adminContext());
        $this->roles[] = $id;

        return $id;
    }

    /**
     * @return list<string>
     */
    private function privileges(string $roleId): array
    {
        $json = static::connection()->fetchOne('SELECT privileges FROM acl_role WHERE id = :id', ['id' => Uuid::fromHexToBytes($roleId)]);
        static::assertIsString($json);
        $privileges = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($privileges);

        /** @var list<string> $privileges */
        return $privileges;
    }
}
