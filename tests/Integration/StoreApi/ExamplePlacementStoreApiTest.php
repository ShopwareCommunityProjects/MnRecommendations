<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * FEAT-0008 R2: a placement of another extension is reachable through the
 * Store API placement route like a built-in one. With the example plugin
 * (examples/MnRecommendationsExample) installed, `exampleCheckoutFinish`,
 * switched on in a headless channel, returns its setup's recommendations
 * for the given sourceProductIds (uppercase, LRN-0001) and its box settings.
 *
 * Skipped when the example plugin isn't installed; see CLAUDE.md, "Example plugin".
 */
class ExamplePlacementStoreApiTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    private const PLACEMENT = 'exampleCheckoutFinish';

    private const BOX_SETTINGS = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']];

    /** @var list<array{string, string}> [entity, id] created by this test, deleted in reverse order */
    private array $owned = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!static::service(PlacementRegistry::class)->has(self::PLACEMENT)) {
            static::markTestSkipped('The example plugin MnRecommendationsExample is not installed (placement ' . self::PLACEMENT . ' not registered); see CLAUDE.md, "Example plugin".');
        }
    }

    protected function tearDown(): void
    {
        try {
            $this->tearDownStoreApi();
        } finally {
            try {
                foreach (array_reverse($this->owned) as [$entity, $id]) {
                    static::repository($entity)->delete([['id' => $id]], static::adminContext());
                }
                $this->owned = [];
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testTheExamplePlacementIsReachable(): void
    {
        $channel = $this->createHeadlessChannel();
        $manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC API example placement']);
        $source = $this->createVariantFamily($channel, 1, 20.0, ['manufacturerId' => $manufacturerId]);
        $recommended = $this->createVariantFamily($channel, 1, 30.0, ['manufacturerId' => $manufacturerId]);
        $setupId = $this->own('mn_recommendation_setup', [
            'name' => 'MN-REC API example placement',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'maxProducts' => 8,
            'active' => true,
        ]);
        static::repository('mn_recommendation_placement_setting')->create([[
            'id' => Uuid::randomHex(),
            'placement' => self::PLACEMENT,
            'salesChannelId' => $channel['id'],
            'setupId' => $setupId,
            'active' => true,
            'boxSettings' => self::BOX_SETTINGS,
        ]], static::adminContext());

        $data = static::json($this->storeApi($channel, 'POST', '/store-api/mn-recommendations/placement/' . self::PLACEMENT, ['sourceProductIds' => [strtoupper($source['parentId'])]]));

        static::assertSame(self::PLACEMENT, $data['placement']);
        static::assertSame($setupId, $data['setupId']);
        static::assertSame(self::BOX_SETTINGS, $data['boxSettings']);
        static::assertIsArray($data['products']);
        $ids = array_column($data['products'], 'id');
        static::assertNotSame([], $ids);
        static::assertSame([], array_diff($ids, [$recommended['parentId'], ...$recommended['variantIds']]), 'only the other product, never the source');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function own(string $entity, array $data): string
    {
        $id = Uuid::randomHex();
        static::repository($entity)->create([['id' => $id, ...$data]], static::adminContext());
        $this->owned[] = [$entity, $id];

        return $id;
    }
}
