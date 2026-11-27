<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Mn\Recommendations\Migration\Migration1795490000PlacementWithoutSetupInactive;
use Mn\Recommendations\Tests\Integration\CrossCutting\CrossCuttingTestCase;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A deleted setup switches its placements off (R4 of the 1.0.0 release).
 *
 * Before 1.0.0 the foreign key set setup_id to null and left the rows
 * active, which blocked saving the placements tab. Each delete path gets its
 * own case: Admin API as admin, Admin API as a deleter whose role lacks
 * mn_recommendation_placement_setting:update (a role saved before that
 * privilege was added to the deleter), and the Sync API. Each case uses the
 * setup in the cart placement of two sales channels, plus another setup's
 * active row that must stay unchanged (positive control).
 *
 * One more Sync API case deletes two setups in one payload, each used in a
 * placement: both rows are switched off.
 *
 * The migration case repairs an own broken row and leaves an own active row
 * with a setup and an own inactive row without a setup alone. The migration
 * runs shop-wide, like on plugin:update, so the case runs it inside a
 * transaction that is rolled back and asserts only on its own rows.
 *
 * Uses S1 and S2 of tests/ci/seed/auto-recently-viewed.php; the placement
 * rows of cart, offcanvasCart and checkout in both channels are kept aside
 * and restored.
 */
class SetupDeletionPlacementTest extends CrossCuttingTestCase
{
    private const PLACEMENTS = ['cart', 'offcanvasCart', 'checkout'];

    /** Privileges of the module's viewer and deleter roles (acl/index.js) without mn_recommendation_placement_setting:update. */
    private const DELETER_WITHOUT_PLACEMENT_UPDATE = [
        'mn_recommendation_setup:read',
        'mn_recommendation_setup_translation:read',
        'mn_recommendation_placement_setting:read',
        'sales_channel:read',
        'mn_recommendation_setup:delete',
        'mn_recommendation_setup_translation:delete',
        'mn_recommendation_product_assignment:delete',
        'mn_recommendation_category_assignment:delete',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepPlacementSettings(self::PLACEMENTS, [static::salesChannelId(), static::secondSalesChannelId()]);
    }

    public function testDeletingThroughTheAdminApiAsAdminSwitchesThePlacementsOff(): void
    {
        [$setupId, $otherSetupId] = $this->arrange();

        static::json(static::adminApi('DELETE', '/api/mn-recommendation-setup/' . $setupId), Response::HTTP_NO_CONTENT);

        $this->assertSwitchedOff($setupId, $otherSetupId);
    }

    public function testDeletingAsADeleterWithoutThePlacementUpdatePrivilegeSwitchesThePlacementsOff(): void
    {
        [$setupId, $otherSetupId] = $this->arrange();
        $token = $this->restrictedUserToken(self::DELETER_WITHOUT_PLACEMENT_UPDATE);

        // the role really lacks the privilege: the user can't switch a placement off itself
        $cartRowId = $this->row('cart', static::salesChannelId())['id'];
        static::json($this->requestAs($token, 'PATCH', '/api/mn-recommendation-placement-setting/' . $cartRowId, ['active' => false]), Response::HTTP_FORBIDDEN);
        static::assertTrue($this->row('cart', static::salesChannelId())['active'], 'the forbidden update changed nothing');

        static::json($this->requestAs($token, 'DELETE', '/api/mn-recommendation-setup/' . $setupId), Response::HTTP_NO_CONTENT);

        $this->assertSwitchedOff($setupId, $otherSetupId);
    }

    public function testDeletingThroughTheSyncApiSwitchesThePlacementsOff(): void
    {
        [$setupId, $otherSetupId] = $this->arrange();

        static::json(static::adminApi('POST', '/api/_action/sync', [
            'delete-setup' => [
                'entity' => 'mn_recommendation_setup',
                'action' => 'delete',
                'payload' => [['id' => $setupId]],
            ],
        ]));

        $this->assertSwitchedOff($setupId, $otherSetupId);
    }

    public function testTheMigrationSwitchesOffActiveRowsWithoutASetupAndRunsAgainWithoutChanges(): void
    {
        $setupId = $this->createSetup([]);
        $this->setPlacement('cart', static::salesChannelId(), null, true);
        $this->setPlacement('offcanvasCart', static::salesChannelId(), $setupId, true);
        $this->setPlacement('checkout', static::salesChannelId(), null, false);
        $before = $this->rows();
        static::assertTrue($before['cart']['active'], 'the broken row exists before the migration');
        static::assertNull($before['cart']['setupId']);

        // inside a transaction that is rolled back: the migration runs shop-wide, and other rows of the
        // shared shop must not be changed by a test (LRN-0003); the assertions cover only the test's rows
        $connection = static::connection();
        $connection->beginTransaction();
        try {
            usleep(10_000);
            (new Migration1795490000PlacementWithoutSetupInactive())->update($connection);
            $after = $this->rows();

            static::assertFalse($after['cart']['active'], 'the broken row is switched off');
            static::assertNull($after['cart']['setupId']);
            static::assertNotSame($before['cart']['updatedAt'], $after['cart']['updatedAt'], 'updated_at is set');
            static::assertSame($before['offcanvasCart'], $after['offcanvasCart'], 'an active row with a setup is unchanged');
            static::assertSame($before['checkout'], $after['checkout'], 'an inactive row without a setup is unchanged');

            usleep(10_000);
            (new Migration1795490000PlacementWithoutSetupInactive())->update($connection);
            static::assertSame($after, $this->rows(), 'a second run changes nothing');
        } finally {
            $connection->rollBack();
        }
    }

    public function testDeletingTwoSetupsInOneSyncPayloadSwitchesOffTheRowsOfBoth(): void
    {
        $firstSetupId = $this->createSetup([]);
        $secondSetupId = $this->createSetup([]);
        $otherSetupId = $this->createSetup([]);
        $this->setPlacement('cart', static::salesChannelId(), $firstSetupId, true);
        $this->setPlacement('checkout', static::secondSalesChannelId(), $secondSetupId, true);
        $this->setPlacement('offcanvasCart', static::salesChannelId(), $otherSetupId, true);
        static::assertSame(['active' => true, 'setupId' => $firstSetupId], $this->state('cart', static::salesChannelId()));
        static::assertSame(['active' => true, 'setupId' => $secondSetupId], $this->state('checkout', static::secondSalesChannelId()));

        static::json(static::adminApi('POST', '/api/_action/sync', [
            'delete-setups' => [
                'entity' => 'mn_recommendation_setup',
                'action' => 'delete',
                'payload' => [['id' => $firstSetupId], ['id' => $secondSetupId]],
            ],
        ]));

        static::assertSame(0, (int) static::connection()->fetchOne(
            'SELECT COUNT(*) FROM mn_recommendation_setup WHERE id IN (:first, :second)',
            ['first' => Uuid::fromHexToBytes($firstSetupId), 'second' => Uuid::fromHexToBytes($secondSetupId)],
        ), 'both setups are deleted');
        static::assertSame(['active' => false, 'setupId' => null], $this->state('cart', static::salesChannelId()), 'first setup\'s row: off, without a setup');
        static::assertSame(['active' => false, 'setupId' => null], $this->state('checkout', static::secondSalesChannelId()), 'second setup\'s row: off, without a setup');
        static::assertSame(['active' => true, 'setupId' => $otherSetupId], $this->state('offcanvasCart', static::salesChannelId()), 'the other setup\'s row is unchanged');
    }

    /**
     * The setup to delete in cart of S1 and S2, another setup active in offcanvasCart of S1.
     *
     * @return array{string, string} the setup to delete, the other setup
     */
    private function arrange(): array
    {
        $setupId = $this->createSetup([]);
        $otherSetupId = $this->createSetup([]);
        $this->setPlacement('cart', static::salesChannelId(), $setupId, true);
        $this->setPlacement('cart', static::secondSalesChannelId(), $setupId, true);
        $this->setPlacement('offcanvasCart', static::salesChannelId(), $otherSetupId, true);

        static::assertSame(['active' => true, 'setupId' => $setupId], $this->state('cart', static::salesChannelId()));
        static::assertSame(['active' => true, 'setupId' => $setupId], $this->state('cart', static::secondSalesChannelId()));

        return [$setupId, $otherSetupId];
    }

    private function assertSwitchedOff(string $setupId, string $otherSetupId): void
    {
        static::assertFalse(static::connection()->fetchOne('SELECT 1 FROM mn_recommendation_setup WHERE id = :id', ['id' => Uuid::fromHexToBytes($setupId)]), 'the setup is deleted');
        static::assertSame(['active' => false, 'setupId' => null], $this->state('cart', static::salesChannelId()), 'S1 row: off, without a setup');
        static::assertSame(['active' => false, 'setupId' => null], $this->state('cart', static::secondSalesChannelId()), 'S2 row: off, without a setup');
        static::assertSame(['active' => true, 'setupId' => $otherSetupId], $this->state('offcanvasCart', static::salesChannelId()), 'the other setup\'s row is unchanged');
    }

    /**
     * @return array{active: bool, setupId: ?string}
     */
    private function state(string $placement, string $salesChannelId): array
    {
        $row = $this->row($placement, $salesChannelId);

        return ['active' => $row['active'], 'setupId' => $row['setupId']];
    }

    /**
     * @return array<string, array{id: string, active: bool, setupId: ?string, updatedAt: ?string}> the S1 rows by placement
     */
    private function rows(): array
    {
        $rows = [];
        foreach (self::PLACEMENTS as $placement) {
            $rows[$placement] = $this->row($placement, static::salesChannelId());
        }

        return $rows;
    }

    /**
     * @return array{id: string, active: bool, setupId: ?string, updatedAt: ?string}
     */
    private function row(string $placement, string $salesChannelId): array
    {
        $row = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(id)) AS id, active, LOWER(HEX(setup_id)) AS setup_id, updated_at FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
            ['placement' => $placement, 'channel' => Uuid::fromHexToBytes($salesChannelId)],
        );
        static::assertIsArray($row, $placement . ' row exists');
        $setupId = $row['setup_id'] ?? null;

        return [
            'id' => (string) $row['id'],
            'active' => (bool) $row['active'],
            'setupId' => \is_string($setupId) && $setupId !== '' ? $setupId : null,
            'updatedAt' => \is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
    }

    /**
     * A token of a new administration user with one role holding the privileges
     * (user and role are deleted after the test).
     *
     * @param list<string> $privileges
     */
    private function restrictedUserToken(array $privileges): string
    {
        $roleId = $this->create('acl_role', ['name' => 'MN-REC R4 deleter ' . Uuid::randomHex(), 'privileges' => $privileges]);
        $localeId = static::connection()->fetchOne('SELECT LOWER(HEX(locale_id)) FROM user ORDER BY created_at LIMIT 1')
            ?: static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM locale WHERE code = \'en-GB\'');
        static::assertIsString($localeId);

        $username = 'mn-rec-r4-' . Uuid::randomHex();
        $password = bin2hex(random_bytes(12));
        $this->create('user', [
            'username' => $username,
            'password' => $password,
            'firstName' => 'Restricted',
            'lastName' => 'Deleter',
            'email' => $username . '@example.com',
            'localeId' => $localeId,
            'admin' => false,
            'aclRoles' => [['id' => $roleId]],
        ]);

        $response = static::kernel()->handle(Request::create('/api/oauth/token', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'grant_type' => 'password',
            'client_id' => 'administration',
            'username' => $username,
            'password' => $password,
            'scope' => 'write',
        ], \JSON_THROW_ON_ERROR)));
        $token = static::json($response)['access_token'] ?? null;
        static::assertIsString($token);

        return $token;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function requestAs(string $token, string $method, string $uri, ?array $body = null): Response
    {
        return static::kernel()->handle(Request::create($uri, $method, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body === null ? null : json_encode($body, \JSON_THROW_ON_ERROR)));
    }
}
