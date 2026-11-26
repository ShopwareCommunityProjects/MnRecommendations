<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Foundation;

use Mn\Recommendations\MnRecommendations;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * The plugin's tables and DAL entities in an installed shop: schema and
 * foreign keys, and create, read and delete through the Admin API.
 */
class FoundationTest extends IntegrationTestCase
{
    /** Not a real placement, so the test never touches a shop's settings. */
    private const PLACEMENT = 'mnRecommendationsFoundationTest';

    /**
     * @var list<array{string, string}> entity name and id, removed after each test
     */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as [$entity, $id]) {
            static::connection()->executeStatement(
                'DELETE FROM `' . $entity . '` WHERE id = :id',
                ['id' => Uuid::fromHexToBytes($id)],
            );
        }
        $this->created = [];
    }

    public function testAllTablesExistWithTheirForeignKeys(): void
    {
        $tables = static::connection()->fetchFirstColumn(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE :prefix',
            ['prefix' => 'mn\_recommendation\_%'],
        );
        sort($tables);
        $expected = MnRecommendations::TABLES;
        sort($expected);
        static::assertSame($expected, $tables);

        $rows = static::connection()->fetchAllAssociative(
            'SELECT k.TABLE_NAME AS child, k.COLUMN_NAME AS col, k.REFERENCED_TABLE_NAME AS parent, r.DELETE_RULE AS on_delete
             FROM information_schema.KEY_COLUMN_USAGE k
             INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                 ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME LIKE :prefix',
            ['prefix' => 'mn\_recommendation\_%'],
        );
        $foreignKeys = array_map(static fn (array $row): string => \sprintf('%s.%s -> %s %s', $row['child'], $row['col'], $row['parent'], $row['on_delete']), $rows);
        sort($foreignKeys);

        static::assertSame([
            'mn_recommendation_api_session.customer_id -> customer CASCADE',
            'mn_recommendation_api_session.sales_channel_id -> sales_channel CASCADE',
            'mn_recommendation_category_assignment.category_id -> category CASCADE',
            'mn_recommendation_category_assignment.category_version_id -> category CASCADE',
            'mn_recommendation_category_assignment.setup_id -> mn_recommendation_setup CASCADE',
            'mn_recommendation_co_purchase.sales_channel_id -> sales_channel CASCADE',
            'mn_recommendation_daily_stat.sales_channel_id -> sales_channel CASCADE',
            'mn_recommendation_monthly_rollup.sales_channel_id -> sales_channel CASCADE',
            'mn_recommendation_monthly_stat.sales_channel_id -> sales_channel CASCADE',
            'mn_recommendation_order_line_origin.order_line_item_id -> order_line_item CASCADE',
            'mn_recommendation_order_line_origin.order_line_item_version_id -> order_line_item CASCADE',
            'mn_recommendation_placement_setting.sales_channel_id -> sales_channel CASCADE',
            'mn_recommendation_placement_setting.setup_id -> mn_recommendation_setup SET NULL',
            'mn_recommendation_product_assignment.product_id -> product CASCADE',
            'mn_recommendation_product_assignment.product_version_id -> product CASCADE',
            'mn_recommendation_product_assignment.setup_id -> mn_recommendation_setup CASCADE',
            'mn_recommendation_recently_viewed.customer_id -> customer CASCADE',
            'mn_recommendation_setup_translation.language_id -> language CASCADE',
            'mn_recommendation_setup_translation.mn_recommendation_setup_id -> mn_recommendation_setup CASCADE',
        ], $foreignKeys);
    }

    public function testSetupsAssignmentsAndPlacementSettingsThroughTheAdminApi(): void
    {
        $german = $this->germanLanguageId();
        $productId = $this->createProduct();
        $categoryId = $this->createCategory();

        // Setup with an English and a German heading
        $setupId = Uuid::randomHex();
        static::json(static::adminApi('POST', '/api/mn-recommendation-setup', [
            'id' => $setupId,
            'name' => 'Similar shirts',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'excludeInCart' => true,
            'translations' => [
                Defaults::LANGUAGE_SYSTEM => ['heading' => 'You may also like'],
                $german => ['heading' => 'Das könnte dir auch gefallen'],
            ],
        ]), 204);
        $this->created[] = ['mn_recommendation_setup', $setupId];

        $english = $this->attributes(static::json(static::adminApi('GET', '/api/mn-recommendation-setup/' . $setupId)));
        static::assertSame('Similar shirts', $english['name']);
        static::assertSame('ruleBased', $english['type']);
        static::assertSame(['v' => 1, 'rules' => [['type' => 'sameManufacturer']]], $english['config']);
        static::assertSame(8, $english['maxProducts'], 'default maximum');
        static::assertFalse($english['excludeOutOfStock']);
        static::assertTrue($english['excludeInCart']);
        static::assertTrue($english['active']);
        static::assertSame('You may also like', $english['heading']);
        $germanSetup = $this->attributes(static::json(static::adminApi('GET', '/api/mn-recommendation-setup/' . $setupId, null, ['sw-language-id' => $german])));
        static::assertSame('Das könnte dir auch gefallen', $germanSetup['heading']);

        // Assignments and a placement setting
        $productAssignmentId = Uuid::randomHex();
        static::json(static::adminApi('POST', '/api/mn-recommendation-product-assignment', ['id' => $productAssignmentId, 'productId' => $productId, 'setupId' => $setupId, 'position' => 1]), 204);
        $this->created[] = ['mn_recommendation_product_assignment', $productAssignmentId];
        $categoryAssignmentId = Uuid::randomHex();
        static::json(static::adminApi('POST', '/api/mn-recommendation-category-assignment', ['id' => $categoryAssignmentId, 'categoryId' => $categoryId, 'setupId' => $setupId]), 204);
        $this->created[] = ['mn_recommendation_category_assignment', $categoryAssignmentId];
        $placementId = Uuid::randomHex();
        static::json(static::adminApi('POST', '/api/mn-recommendation-placement-setting', ['id' => $placementId, 'placement' => self::PLACEMENT, 'salesChannelId' => static::salesChannelId(), 'setupId' => $setupId, 'active' => true]), 204);
        $this->created[] = ['mn_recommendation_placement_setting', $placementId];

        // Read through product.mnRecommendationAssignments and category.mnRecommendationAssignments
        $product = $this->searchOne('product', $productId, ['mnRecommendationAssignments' => ['associations' => ['setup' => []]]]);
        $assignments = $this->included($product, 'mnRecommendationAssignments');
        static::assertCount(1, $assignments);
        static::assertSame($setupId, $assignments[0]['setupId']);
        static::assertSame(1, $assignments[0]['position']);
        static::assertSame(Defaults::LIVE_VERSION, $assignments[0]['productVersionId']);
        static::assertSame('Similar shirts', $this->included($assignments[0], 'setup')['name']);

        $category = $this->searchOne('category', $categoryId, ['mnRecommendationAssignments' => []]);
        $assignments = $this->included($category, 'mnRecommendationAssignments');
        static::assertCount(1, $assignments);
        static::assertSame($setupId, $assignments[0]['setupId']);
        static::assertSame(0, $assignments[0]['position'], 'default position');

        $placement = $this->attributes(static::json(static::adminApi('GET', '/api/mn-recommendation-placement-setting/' . $placementId)));
        static::assertSame(self::PLACEMENT, $placement['placement']);
        static::assertTrue($placement['active']);

        // The same placement twice in one sales channel is rejected (unique key).
        static::assertGreaterThanOrEqual(400, static::adminApi('POST', '/api/mn-recommendation-placement-setting', ['placement' => self::PLACEMENT, 'salesChannelId' => static::salesChannelId()])->getStatusCode());

        // Delete
        static::json(static::adminApi('DELETE', '/api/mn-recommendation-category-assignment/' . $categoryAssignmentId), 204);
        static::assertSame([], $this->included($this->searchOne('category', $categoryId, ['mnRecommendationAssignments' => []]), 'mnRecommendationAssignments'));

        // Deleting the product removes its assignments.
        static::json(static::adminApi('DELETE', '/api/product/' . $productId), 204);
        static::assertFalse($this->rowExists('mn_recommendation_product_assignment', $productAssignmentId));

        // Deleting the setup keeps the placement setting, without a setup; translations go with the setup.
        static::json(static::adminApi('DELETE', '/api/mn-recommendation-setup/' . $setupId), 204);
        static::assertFalse($this->rowExists('mn_recommendation_setup', $setupId));
        static::assertSame(0, (int) static::connection()->fetchOne(
            'SELECT COUNT(*) FROM mn_recommendation_setup_translation WHERE mn_recommendation_setup_id = :id',
            ['id' => Uuid::fromHexToBytes($setupId)],
        ));
        $placement = $this->attributes(static::json(static::adminApi('GET', '/api/mn-recommendation-placement-setting/' . $placementId)));
        static::assertNull($placement['setupId']);

        static::json(static::adminApi('DELETE', '/api/mn-recommendation-placement-setting/' . $placementId), 204);
        static::assertFalse($this->rowExists('mn_recommendation_placement_setting', $placementId));
    }

    public function testDeletingASetupRemovesItsAssignments(): void
    {
        $productId = $this->createProduct();
        $categoryId = $this->createCategory();
        $setupId = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $setupId,
            'name' => 'Recently viewed',
            'type' => 'recentlyViewed',
            'productAssignments' => [['productId' => $productId]],
            'categoryAssignments' => [['categoryId' => $categoryId]],
        ]], static::adminContext());
        $this->created[] = ['mn_recommendation_setup', $setupId];

        static::repository('mn_recommendation_setup')->delete([['id' => $setupId]], static::adminContext());

        foreach (['mn_recommendation_product_assignment', 'mn_recommendation_category_assignment'] as $table) {
            static::assertSame(0, (int) static::connection()->fetchOne(
                'SELECT COUNT(*) FROM `' . $table . '` WHERE setup_id = :id',
                ['id' => Uuid::fromHexToBytes($setupId)],
            ), $table);
        }
    }

    private function createProduct(): string
    {
        $id = Uuid::randomHex();
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($taxId);
        static::repository('product')->create([[
            'id' => $id,
            'productNumber' => 'MN-REC-' . $id,
            'name' => 'Recommendations test product',
            'stock' => 10,
            'taxId' => $taxId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 8.4, 'linked' => true]],
        ]], static::adminContext());
        $this->created[] = ['product', $id];

        return $id;
    }

    private function createCategory(): string
    {
        $id = Uuid::randomHex();
        static::repository('category')->create([['id' => $id, 'name' => 'Recommendations test category']], static::adminContext());
        $this->created[] = ['category', $id];

        return $id;
    }

    private function germanLanguageId(): string
    {
        $id = static::connection()->fetchOne(
            'SELECT LOWER(HEX(language.id)) FROM language INNER JOIN locale ON locale.id = language.translation_code_id WHERE locale.code = :code LIMIT 1',
            ['code' => 'de-DE'],
        );
        if (!\is_string($id)) {
            static::markTestSkipped('The shop has no German language.');
        }

        return $id;
    }

    /**
     * One entity through POST /api/search/<entity> (plain JSON, associations nested).
     *
     * @param array<string, mixed> $associations
     *
     * @return array<string, mixed>
     */
    private function searchOne(string $entity, string $id, array $associations): array
    {
        $data = static::json(static::adminApi('POST', '/api/search/' . $entity, ['ids' => [$id], 'associations' => $associations]))['data'] ?? null;
        static::assertIsArray($data);
        static::assertCount(1, $data);
        static::assertIsArray($data[0]);

        /** @var array<string, mixed> */
        return $data[0];
    }

    /**
     * A loaded association of an entity (own or from an extension): a list for to-many, the entity for to-one.
     *
     * @param array<string, mixed> $entity
     *
     * @return array<int|string, mixed>
     */
    private function included(array $entity, string $association): array
    {
        // Associations added by an entity extension are serialized under "extensions".
        if (!\array_key_exists($association, $entity) && \is_array($entity['extensions'] ?? null)) {
            $entity = $entity['extensions'];
        }
        static::assertArrayHasKey($association, $entity);
        static::assertIsArray($entity[$association], $association . ' is not loaded');

        return $entity[$association];
    }

    /**
     * @param array<string, mixed> $document a response with one entity in "data"
     *
     * @return array<string, mixed>
     */
    private function attributes(array $document): array
    {
        $data = $document['data'] ?? null;
        static::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    private function rowExists(string $table, string $id): bool
    {
        return static::connection()->fetchOne('SELECT 1 FROM `' . $table . '` WHERE id = :id', ['id' => Uuid::fromHexToBytes($id)]) !== false;
    }
}
