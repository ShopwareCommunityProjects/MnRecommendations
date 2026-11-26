<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Core\Event\RecommendationsLoadedEvent;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tests\Integration\Storefront\StorefrontTestCase;
use Mn\Recommendations\Tests\Integration\Storefront\WidgetFakeType;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * FEAT-0008 R4, R5, R18: the Shopping Experiences element in Store API CMS
 * responses (product detail and category routes, both HTTP-cacheable).
 *
 * - `assigned` with tabs on a product page: the setups with their products
 *   and the tab presentation; a recently-viewed setup in the same element is
 *   `deferred`, without products.
 * - `fixed` on a category page: its products.
 * - The items carry Store API products (the same fields as /store-api/product)
 *   and no setup entity fields (architecture.md, Risk 6).
 *
 * Each test owns a throwaway headless channel and its data.
 *
 * @phpstan-import-type HeadlessChannel from StoreApiTestTrait
 */
class CmsElementTest extends StorefrontTestCase
{
    use StoreApiTestTrait;

    private const COMPACT = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name']];

    protected function tearDown(): void
    {
        try {
            $this->tearDownStoreApi();
        } finally {
            parent::tearDown();
        }
    }

    public function testProductPageCarriesAssignedSetupsAsTabsAndDefersRecentlyViewed(): void
    {
        $channel = $this->createHeadlessChannel();
        $recommended = [$this->apiProduct($channel), $this->apiProduct($channel)];
        $direct = $this->createSetup($recommended, 'MN-REC API direct', WidgetFakeType::DIRECT_NAME);
        $recent = $this->createSetup([], 'MN-REC API recently viewed', RecommendationsCmsElementResolver::RECENTLY_VIEWED_TYPE);
        $host = $this->apiProduct($channel, ['cmsPageId' => $this->createLayout('product_detail', 'assigned', 'tabs', null, self::COMPACT)]);
        foreach ([$direct, $recent] as $position => $setupId) {
            $this->create('mn_recommendation_product_assignment', ['productId' => $host, 'setupId' => $setupId, 'position' => $position]);
        }

        $data = self::elementData(static::json($this->storeApi($channel, 'POST', '/store-api/product/' . $host))['product'] ?? null);

        static::assertSame(StoreApiConventions::ALIAS_ELEMENT, $data['apiAlias']);
        static::assertSame('assigned', $data['source']);
        static::assertSame('tabs', $data['presentation']);
        static::assertFalse($data['countingEnabled'], 'counting is off by default');
        static::assertSame(self::COMPACT, self::field($data, 'layout')['boxSettings'], 'layout stays where docs/compatibility.md promises it');

        $items = self::field($data, 'items');
        static::assertCount(2, $items);
        [$first, $second] = [self::arrayAt($items, 0), self::arrayAt($items, 1)];

        static::assertSame(['mode' => 'direct', 'setupId' => $direct, 'type' => WidgetFakeType::DIRECT_NAME, 'heading' => 'MN-REC API direct'], self::pick($first, ['mode', 'setupId', 'type', 'heading']));
        $recommendation = self::field($first, 'recommendation');
        static::assertSame(StoreApiConventions::ALIAS_RECOMMENDATION, $recommendation['apiAlias']);
        static::assertSame($recommended, self::productIds($recommendation));
        static::assertSame(self::COMPACT, $recommendation['boxSettings'], 'the element\'s box settings, as the storefront renders them');

        static::assertSame(
            ['mode' => 'deferred', 'setupId' => $recent, 'type' => 'recentlyViewed', 'heading' => 'MN-REC API recently viewed', 'recommendation' => null],
            self::pick($second, ['mode', 'setupId', 'type', 'heading', 'recommendation']),
            'shopper-specific: no products in the cacheable response (R18)',
        );
    }

    public function testFixedElementOnACategoryCarriesItsProducts(): void
    {
        $channel = $this->createHeadlessChannel();
        static::service(SystemConfigService::class)->set(TrackingConventions::CONFIG_KEY, true, $channel['id']);
        $recommended = [$this->apiProduct($channel), $this->apiProduct($channel)];
        $setup = $this->createSetup($recommended, 'MN-REC API fixed', WidgetFakeType::DIRECT_NAME);
        $navigationId = static::connection()->fetchOne('SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($channel['id'])]);
        static::assertIsString($navigationId);
        $category = $this->create('category', [
            'parentId' => $navigationId,
            'name' => 'MN-REC API element category',
            'active' => true,
            'cmsPageId' => $this->createLayout('product_list', 'fixed', 'stacked', $setup),
        ]);

        // the element has no box settings of its own: those a listener sets apply (ADR-0012)
        $listenerSettings = ['v' => 1, 'size' => 'normal', 'parts' => ['name', 'price']];
        $listener = static function (RecommendationsLoadedEvent $event) use ($setup, $listenerSettings): void {
            if ($event->getSetupId() === $setup) {
                $event->setResult($event->getResult()->withBoxSettings(BoxSettings::fromArray($listenerSettings)));
            }
        };
        $dispatcher = static::container()->get('event_dispatcher');
        static::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(RecommendationsLoadedEvent::class, $listener);
        try {
            $data = self::elementData(static::json($this->storeApi($channel, 'POST', '/store-api/category/' . $category)));
        } finally {
            $dispatcher->removeListener(RecommendationsLoadedEvent::class, $listener);
        }

        static::assertSame('fixed', $data['source']);
        static::assertSame('stacked', $data['presentation']);
        static::assertTrue($data['countingEnabled'], 'counting is on for this channel');
        $items = self::field($data, 'items');
        static::assertCount(1, $items);
        $item = self::arrayAt($items, 0);
        static::assertSame(['mode' => 'direct', 'setupId' => $setup], self::pick($item, ['mode', 'setupId']));
        $recommendation = self::field($item, 'recommendation');
        static::assertSame($recommended, self::productIds($recommendation));
        static::assertNull(self::field($data, 'layout')['boxSettings'], 'element without box settings');
        static::assertSame($listenerSettings, $recommendation['boxSettings'], 'the listener\'s box settings, as the storefront template falls back to them');
        static::assertTrue($recommendation['countingEnabled']);
    }

    /**
     * R5 and architecture.md Risk 6. In 0.4.0 a direct item's `result` (a
     * RecommendationResult, neither Struct nor JsonSerializable) was encoded
     * by core's StructNormalizer (a JSON round trip) as `[]`: no setup fields
     * leaked, but no products came either. Now: exactly the documented
     * fields, Store API products, no setup entity fields.
     */
    public function testItemsCarryStoreApiProductsAndNoSetupEntityFields(): void
    {
        $channel = $this->createHeadlessChannel();
        $recommended = $this->apiProduct($channel);
        $setup = $this->createSetup([$recommended], 'MN-REC API fields', WidgetFakeType::DIRECT_NAME);
        $host = $this->apiProduct($channel, ['cmsPageId' => $this->createLayout('product_detail', 'fixed', 'stacked', $setup)]);

        $response = $this->storeApi($channel, 'POST', '/store-api/product/' . $host);
        $data = self::elementData(static::json($response)['product'] ?? null);

        static::assertSame(['apiAlias', 'countingEnabled', 'items', 'layout', 'presentation', 'source'], self::sortedKeys($data));
        $item = self::arrayAt(self::field($data, 'items'), 0);
        static::assertSame(['apiAlias', 'heading', 'mode', 'recommendation', 'setupId', 'type'], self::sortedKeys($item));
        $recommendation = self::field($item, 'recommendation');
        static::assertSame(['apiAlias', 'boxSettings', 'countingEnabled', 'heading', 'placement', 'products', 'setupId', 'type'], self::sortedKeys($recommendation));

        $listed = static::json($this->storeApi($channel, 'POST', '/store-api/product', ['ids' => [$recommended]]));
        $listedProduct = self::arrayAt(self::field($listed, 'elements'), 0);
        $elementProduct = self::arrayAt(self::field($recommendation, 'products'), 0);
        static::assertSame('product', $elementProduct['apiAlias']);
        static::assertSame(self::sortedKeys($listedProduct), self::sortedKeys($elementProduct), 'the fields of a Store API product list entry');

        $json = (string) json_encode($data, \JSON_THROW_ON_ERROR);
        foreach (['"setup":', '"result":', '"maxProducts":', '"config":', '"excludeInCart":'] as $setupField) {
            static::assertStringNotContainsString($setupField, $json, 'no setup entity field: ' . $setupField);
        }
        static::assertDoesNotMatchRegularExpression('/<(div|span|a|img)\b/', $json, 'no HTML');
    }

    /**
     * A product of the headless channel only.
     *
     * @param HeadlessChannel $channel
     * @param array<string, mixed> $extra
     */
    private function apiProduct(array $channel, array $extra = []): string
    {
        return $this->createProduct([
            'visibilities' => [['salesChannelId' => $channel['id'], 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            ...$extra,
        ]);
    }

    /**
     * @param array<string, mixed>|null $boxSettings
     */
    private function createLayout(string $type, string $source, string $presentation, ?string $setupId = null, ?array $boxSettings = null): string
    {
        return $this->create('cms_page', [
            'type' => $type,
            'name' => 'MN-REC Store API element test layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => [[
                'type' => 'mn-recommendations',
                'position' => 0,
                'sectionPosition' => 'main',
                'slots' => [['type' => RecommendationsCmsElementResolver::TYPE, 'slot' => 'recommendations', 'config' => [
                    'source' => ['source' => 'static', 'value' => $source],
                    'presentation' => ['source' => 'static', 'value' => $presentation],
                    'setupId' => ['source' => 'static', 'value' => $setupId],
                    'boxSettings' => ['source' => 'static', 'value' => $boxSettings],
                ]]],
            ]]]],
        ]);
    }

    /**
     * The slot data of the first `mn-recommendations` slot of an entity's CMS page.
     *
     * @return array<string, mixed>
     */
    private static function elementData(mixed $entity): array
    {
        static::assertIsArray($entity);
        $page = $entity['cmsPage'] ?? null;
        static::assertIsArray($page, 'the response has a CMS page');
        foreach (\is_array($page['sections'] ?? null) ? $page['sections'] : [] as $section) {
            foreach (\is_array($section['blocks'] ?? null) ? $section['blocks'] : [] as $block) {
                foreach (\is_array($block['slots'] ?? null) ? $block['slots'] : [] as $slot) {
                    if (\is_array($slot) && ($slot['type'] ?? null) === RecommendationsCmsElementResolver::TYPE) {
                        $data = $slot['data'] ?? null;
                        static::assertIsArray($data, 'the element has data');

                        /** @var array<string, mixed> $data */
                        return $data;
                    }
                }
            }
        }
        static::fail('no mn-recommendations slot in the CMS page');
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function field(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        static::assertIsArray($value, $key . ' is an object or a list');

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<array-key, mixed> $list
     *
     * @return array<string, mixed>
     */
    private static function arrayAt(array $list, int $index): array
    {
        $value = array_values($list)[$index] ?? null;
        static::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $keys
     *
     * @return array<string, mixed>
     */
    private static function pick(array $data, array $keys): array
    {
        $picked = [];
        foreach ($keys as $key) {
            static::assertArrayHasKey($key, $data);
            $picked[$key] = $data[$key];
        }

        return $picked;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private static function sortedKeys(array $data): array
    {
        $keys = array_map('strval', array_keys($data));
        sort($keys);

        return $keys;
    }

    /**
     * @param array<string, mixed> $recommendation
     *
     * @return list<string>
     */
    private static function productIds(array $recommendation): array
    {
        $ids = [];
        foreach (self::field($recommendation, 'products') as $product) {
            static::assertIsArray($product);
            static::assertIsString($product['id'] ?? null);
            $ids[] = $product['id'];
        }

        return $ids;
    }
}
