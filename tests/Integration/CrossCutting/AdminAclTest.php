<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\CrossCutting;

use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\TrackingConventions;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admin endpoints check the user's privileges: a restricted administration
 * user gets 403 without them and the data with them. Users and roles are
 * created through the DAL in system scope (an admin integration can't create
 * users) and deleted after each test.
 *
 * The privilege sets follow the administration's mappings: Shopware's
 * cms.viewer/cms.editor roles plus what
 * src/Resources/app/administration/src/module/mn-recommendations/acl/index.js
 * merges into cms.viewer (tests/js/admin-helpers.test.mjs checks that mapping).
 */
class AdminAclTest extends IntegrationTestCase
{
    /** Shopware's cms.viewer and cms.editor privileges (sw-cms/acl/index.ts, without media.creator). */
    private const CMS_ROLE = [
        'category:read', 'category_translation:read', 'cms_page:read', 'cms_section:read', 'cms_block:read', 'cms_slot:read',
        'landing_page:read', 'media:read', 'media_folder:read', 'media_default_folder:read', 'sales_channel:read',
        'delivery_time:read', 'product:read', 'product_media:read', 'product_sorting:read', 'property_group:read',
        'property_group_option:read', 'product_cross_selling:read', 'product_cross_selling_assigned_products:read',
        'product_manufacturer:read',
        'cms_page:update', 'cms_section:create', 'cms_section:update', 'cms_section:delete', 'cms_block:create',
        'cms_block:update', 'cms_block:delete', 'cms_slot:create', 'cms_slot:update', 'cms_slot:delete',
        'currency:read', 'product_stream:read', 'category:update', 'landing_page:update',
    ];

    /** Shopware's product.viewer privileges that matter here (sw-product/acl/index.js, abridged). */
    private const PRODUCT_VIEWER = [
        'product:read', 'product_translation:read', 'product_visibility:read', 'product_category:read', 'main_category:read',
        'category:read', 'sales_channel:read', 'product_cross_selling:read', 'product_cross_selling_assigned_products:read',
    ];

    /** What the plugin merges into cms.viewer, product.viewer and category.viewer. */
    private const SETUP_READ = ['mn_recommendation_setup:read', 'mn_recommendation_setup_translation:read'];

    /** @var list<array{string, string}> entity and id, deleted after the test */
    private array $created = [];

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse($this->created) as [$entity, $id]) {
                static::repository($entity)->delete([['id' => $id]], static::adminContext());
            }
            $this->created = [];
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @return iterable<string, array{string, string, list<string>, bool}> method, uri, privileges, whether the answer has data
     */
    public static function endpoints(): iterable
    {
        yield 'types' => ['GET', '/api/_action/mn-recommendations/types', ['mn_recommendation_setup:read'], true];
        yield 'placements' => ['GET', '/api/_action/mn-recommendations/placements', ['mn_recommendation_placement_setting:read'], true];
        yield 'effective assignment' => ['GET', '/api/_action/mn-recommendations/effective-assignment/{product}', ['product:read'], true];
        // FEAT-0004 R20: the statistics privilege; the order origins also need order:read
        yield 'statistics' => ['POST', '/api/_action/mn-recommendations/statistics', [TrackingConventions::PRIVILEGE], true];
        yield 'setup statistics' => ['GET', '/api/_action/mn-recommendations/statistics/setup/{setup}', [TrackingConventions::PRIVILEGE], true];
        yield 'order origins' => ['GET', '/api/_action/mn-recommendations/statistics/order/{order}', [TrackingConventions::PRIVILEGE, 'order:read'], false];
    }

    /**
     * @param list<string> $privileges
     */
    #[DataProvider('endpoints')]
    public function testARestrictedUserNeedsThePrivilegeOfTheEndpoint(string $method, string $uri, array $privileges, bool $hasData): void
    {
        $uri = str_replace(['{product}', '{setup}', '{order}'], [$this->anyProductId(), Uuid::randomHex(), Uuid::randomHex()], $uri);
        $body = $method === 'POST' ? [] : null;

        // a user with some other privilege only
        $without = $this->userToken(['customer:read']);
        static::json($this->request($without, $method, $uri, $body), 403);

        // every listed privilege is needed (the order origins without order:read)
        if (\count($privileges) > 1) {
            static::json($this->request($this->userToken([$privileges[0]]), $method, $uri, $body), 403);
        }

        $with = $this->userToken($privileges);
        $data = static::json($this->request($with, $method, $uri, $body));
        if ($hasData) {
            static::assertNotSame([], $data);
        }
    }

    public function testACmsEditorReadsTheSetupsForTheElementConfig(): void
    {
        $setupId = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $setupId,
            'name' => 'T14 ACL setup',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => []],
            'heading' => 'T14 ACL heading',
        ]], static::adminContext());
        $this->created[] = ['mn_recommendation_setup', $setupId];

        $search = ['ids' => [$setupId], 'associations' => ['translations' => []]];

        // Shopware's CMS roles alone can't list the setups (the element config would show an error)
        $cmsOnly = $this->userToken(self::CMS_ROLE);
        static::json($this->request($cmsOnly, 'POST', '/api/search/mn-recommendation-setup', $search), 403);
        static::json($this->request($cmsOnly, 'GET', '/api/_action/mn-recommendations/types'), 403);

        // with the privileges the plugin adds to cms.viewer: setups, their headings and the type list
        $cmsEditor = $this->userToken([...self::CMS_ROLE, ...self::SETUP_READ]);
        $found = static::json($this->request($cmsEditor, 'POST', '/api/search/mn-recommendation-setup', $search));
        static::assertIsArray($found['data'] ?? null);
        static::assertCount(1, $found['data']);
        $setup = $found['data'][0];
        static::assertIsArray($setup);
        static::assertSame('T14 ACL setup', $setup['name']);
        static::assertSame('T14 ACL heading', $setup['translated']['heading'] ?? null);
        static::assertContains('ruleBased', array_column(static::json($this->request($cmsEditor, 'GET', '/api/_action/mn-recommendations/types')), 'name'));

        // reading isn't changing
        static::json($this->request($cmsEditor, 'PATCH', '/api/mn-recommendation-setup/' . $setupId, ['name' => 'changed']), 403);
    }

    public function testAProductViewerReadsTheAssignedSetupsAndTheEffectiveAssignment(): void
    {
        $setupId = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $setupId,
            'name' => 'T14 ACL product setup',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => []],
            'heading' => 'T14 ACL product heading',
        ]], static::adminContext());
        $this->created[] = ['mn_recommendation_setup', $setupId];
        $productId = $this->anyProductId();
        $assignmentId = Uuid::randomHex();
        static::repository('mn_recommendation_product_assignment')->create([['id' => $assignmentId, 'productId' => $productId, 'setupId' => $setupId, 'position' => 99]], static::adminContext());
        $this->created[] = ['mn_recommendation_product_assignment', $assignmentId];

        $search = ['ids' => [$setupId], 'associations' => ['translations' => []]];
        $effective = '/api/_action/mn-recommendations/effective-assignment/' . $productId;

        // Shopware's product viewer alone: the "Applies" line works, setup names don't
        $productOnly = $this->userToken(self::PRODUCT_VIEWER);
        static::json($this->request($productOnly, 'GET', $effective));
        static::json($this->request($productOnly, 'POST', '/api/search/mn-recommendation-setup', $search), 403);

        // with what the plugin adds to product.viewer: the card's assignments, setup names and headings
        $productViewer = $this->userToken([...self::PRODUCT_VIEWER, ...self::SETUP_READ, 'mn_recommendation_product_assignment:read']);
        $applies = static::json($this->request($productViewer, 'GET', $effective));
        static::assertSame($productId, $applies['productId']);
        static::assertContains($applies['source'], ['own', 'parent', 'category', 'none']);
        $found = static::json($this->request($productViewer, 'POST', '/api/search/mn-recommendation-setup', $search));
        static::assertIsArray($found['data'] ?? null);
        static::assertCount(1, $found['data']);
        static::assertIsArray($found['data'][0]);
        static::assertSame('T14 ACL product heading', $found['data'][0]['translated']['heading'] ?? null);
        $assignments = static::json($this->request($productViewer, 'POST', '/api/search/mn-recommendation-product-assignment', ['ids' => [$assignmentId]]));
        static::assertIsArray($assignments['data'] ?? null);
        static::assertCount(1, $assignments['data']);

        // reading isn't changing
        static::json($this->request($productViewer, 'PATCH', '/api/mn-recommendation-setup/' . $setupId, ['name' => 'changed']), 403);
    }

    /**
     * A token of a new administration user with one role holding the privileges.
     *
     * @param list<string> $privileges
     */
    private function userToken(array $privileges): string
    {
        $roleId = Uuid::randomHex();
        static::repository('acl_role')->create([['id' => $roleId, 'name' => 'MN-REC T14 ' . $roleId, 'privileges' => $privileges]], static::adminContext());
        $this->created[] = ['acl_role', $roleId];

        $localeId = static::connection()->fetchOne('SELECT LOWER(HEX(locale_id)) FROM user ORDER BY created_at LIMIT 1')
            ?: static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM locale WHERE code = \'en-GB\'');
        static::assertIsString($localeId);

        $userId = Uuid::randomHex();
        $username = 'mn-rec-t14-' . $userId;
        $password = bin2hex(random_bytes(12));
        static::repository('user')->create([[
            'id' => $userId,
            'username' => $username,
            'password' => $password,
            'firstName' => 'Restricted',
            'lastName' => 'User',
            'email' => $username . '@example.com',
            'localeId' => $localeId,
            'admin' => false,
            'aclRoles' => [['id' => $roleId]],
        ]], static::adminContext());
        $this->created[] = ['user', $userId];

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
    private function request(string $token, string $method, string $uri, ?array $body = null): Response
    {
        return static::kernel()->handle(Request::create($uri, $method, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $body === null ? null : json_encode($body, \JSON_THROW_ON_ERROR)));
    }

    private function anyProductId(): string
    {
        $id = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM product WHERE parent_id IS NULL ORDER BY created_at LIMIT 1');
        static::assertIsString($id);

        return $id;
    }
}
