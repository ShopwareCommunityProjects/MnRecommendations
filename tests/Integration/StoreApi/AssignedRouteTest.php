<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tests\Integration\Storefront\StorefrontTestCase;
use Mn\Recommendations\Tests\Integration\Storefront\WidgetFakeType;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * FEAT-0008 R3, R6, R7: `GET|POST /store-api/mn-recommendations/product/{productId}/assigned`.
 *
 * - Setups without products are left out, the rest keep the assignment order;
 *   presentation and box settings come from the product layout's `assigned`
 *   element, `tabs` as configured even with one setup left.
 * - Without such an element: `stacked` and null.
 * - The element's slot config with the product's slot config overrides and
 *   the language fallback, as core merges it for the element itself.
 * - Shopper-specific setups are resolved directly (exclude in cart).
 * - Errors: unknown, inactive, invisible and hidden closeout product 404,
 *   malformed id 400, uppercase id works.
 *
 * Each test owns a throwaway headless channel and its data.
 *
 * @phpstan-import-type HeadlessChannel from StoreApiTestTrait
 */
class AssignedRouteTest extends StorefrontTestCase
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

    public function testOnlySetupsWithProductsInAssignmentOrderWithTheElementPresentation(): void
    {
        $channel = $this->createHeadlessChannel();
        $empty = $this->createSetup([], 'MN-REC API X', WidgetFakeType::DIRECT_NAME);
        $yProducts = [$this->apiProduct($channel), $this->apiProduct($channel)];
        $y = $this->createSetup($yProducts, 'MN-REC API Y', WidgetFakeType::DIRECT_NAME);
        $category = $this->createCategory($channel);
        foreach ([$empty, $y] as $position => $setupId) {
            $this->create('mn_recommendation_category_assignment', ['categoryId' => $category, 'setupId' => $setupId, 'position' => $position]);
        }
        $product = $this->apiProduct($channel, [
            'categories' => [['id' => $category]],
            'cmsPageId' => $this->createLayout('assigned', 'tabs', self::COMPACT),
        ]);

        $data = static::json($this->storeApi($channel, 'GET', '/store-api/mn-recommendations/product/' . $product . '/assigned'));

        static::assertSame(StoreApiConventions::ALIAS_ASSIGNED, $data['apiAlias']);
        static::assertSame($product, $data['productId']);
        static::assertSame('tabs', $data['presentation'], 'as configured, also with one setup left');
        static::assertSame(self::COMPACT, $data['boxSettings']);
        static::assertFalse($data['countingEnabled']);
        $recommendations = self::list($data, 'recommendations');
        static::assertSame([$y], array_column($recommendations, 'setupId'), 'X has no products');
        static::assertSame(StoreApiConventions::ALIAS_RECOMMENDATION, $recommendations[0]['apiAlias']);
        static::assertSame('MN-REC API Y', $recommendations[0]['heading']);
        static::assertSame(self::COMPACT, $recommendations[0]['boxSettings']);
        static::assertSame($yProducts, array_column(self::list($recommendations[0], 'products'), 'id'));
    }

    public function testSeveralSetupsKeepTheAssignmentOrder(): void
    {
        $channel = $this->createHeadlessChannel();
        $second = $this->createSetup([$this->apiProduct($channel)], 'MN-REC API second', WidgetFakeType::DIRECT_NAME);
        $first = $this->createSetup([$this->apiProduct($channel)], 'MN-REC API first', WidgetFakeType::DIRECT_NAME);
        $product = $this->apiProduct($channel);
        foreach ([$first, $second] as $position => $setupId) {
            $this->create('mn_recommendation_product_assignment', ['productId' => $product, 'setupId' => $setupId, 'position' => $position]);
        }

        $data = static::json($this->storeApi($channel, 'POST', '/store-api/mn-recommendations/product/' . $product . '/assigned'));

        static::assertSame([$first, $second], array_column(self::list($data, 'recommendations'), 'setupId'));
        static::assertSame('stacked', $data['presentation'], 'the default product layout has no assigned element');
        static::assertNull($data['boxSettings']);
    }

    /**
     * The layout's slot config exists only in the system language; the
     * product overrides presentation and box settings in German. German
     * requests see the override (as the element in the Store API product
     * page does), requests in the channel's language see the layout.
     */
    public function testProductSlotConfigOverridesAndLanguageFallbackAsTheElement(): void
    {
        $channel = $this->createHeadlessChannel(withGerman: true);
        $german = $channel['germanLanguageId'];
        static::assertIsString($german);
        $setupProducts = [$this->apiProduct($channel)];
        $setups = [
            $this->createSetup($setupProducts, 'MN-REC API one', WidgetFakeType::DIRECT_NAME),
            $this->createSetup($setupProducts, 'MN-REC API two', WidgetFakeType::DIRECT_NAME),
        ];
        $slotId = Uuid::randomHex();
        $product = $this->apiProduct($channel, [
            'cmsPageId' => $this->createLayout('assigned', 'stacked', null, $slotId),
            'translations' => [$german => ['slotConfig' => [$slotId => [
                'presentation' => ['source' => 'static', 'value' => 'tabs'],
                'boxSettings' => ['source' => 'static', 'value' => self::COMPACT],
            ]]]],
        ]);
        foreach ($setups as $position => $setupId) {
            $this->create('mn_recommendation_product_assignment', ['productId' => $product, 'setupId' => $setupId, 'position' => $position]);
        }
        $path = '/store-api/mn-recommendations/product/' . $product . '/assigned';

        $inGerman = static::json($this->storeApi($channel, 'GET', $path, languageId: $german));
        static::assertSame(['tabs', self::COMPACT], [$inGerman['presentation'], $inGerman['boxSettings']]);

        $default = static::json($this->storeApi($channel, 'GET', $path, languageId: $channel['languageId']));
        static::assertSame(['stacked', null], [$default['presentation'], $default['boxSettings']]);

        $page = static::json($this->storeApi($channel, 'POST', '/store-api/product/' . $product, languageId: $german));
        $element = self::elementData($page['product'] ?? null);
        static::assertSame('tabs', $element['presentation'], 'the element in the Store API product page agrees');
        static::assertIsArray($element['layout']);
        static::assertSame(self::COMPACT, $element['layout']['boxSettings']);
    }

    /**
     * @return iterable<string, array{string, int, string|null}>
     */
    public static function errorCases(): iterable
    {
        yield 'unknown product' => ['unknown', 404, StoreApiConventions::ERROR_PRODUCT_NOT_FOUND];
        yield 'inactive product' => ['inactive', 404, StoreApiConventions::ERROR_PRODUCT_NOT_FOUND];
        yield 'product not visible in the channel' => ['invisible', 404, StoreApiConventions::ERROR_PRODUCT_NOT_FOUND];
        yield 'out-of-stock closeout hidden in the channel' => ['closeout', 404, StoreApiConventions::ERROR_PRODUCT_NOT_FOUND];
        yield 'malformed id' => ['malformed', 400, StoreApiConventions::ERROR_INVALID_ID];
        yield 'uppercase id' => ['uppercase', 200, null];
    }

    #[DataProvider('errorCases')]
    public function testErrors(string $case, int $status, ?string $code): void
    {
        $channel = $this->createHeadlessChannel();
        $productId = match ($case) {
            'unknown' => Uuid::randomHex(),
            'inactive' => $this->apiProduct($channel, ['active' => false]),
            // visible in the base storefront channel only
            'invisible' => $this->createProduct(),
            'closeout' => $this->hiddenCloseout($channel),
            'malformed' => 'not-a-product-id',
            default => strtoupper($this->apiProduct($channel)),
        };

        $response = $this->storeApi($channel, 'GET', '/store-api/mn-recommendations/product/' . $productId . '/assigned');

        $data = static::json($response, $status);
        if ($code !== null) {
            $errors = self::list($data, 'errors');
            static::assertSame($code, $errors[0]['code'] ?? null);
        } else {
            static::assertSame(strtolower($productId), $data['productId']);
        }
    }

    /**
     * Shopper-specific setups are resolved directly: this route is never
     * cached (R18). An exclude-in-cart setup leaves out the token's cart product.
     */
    public function testShopperSpecificSetupsAreResolvedForTheShopper(): void
    {
        $channel = $this->createHeadlessChannel();
        [$inCart, $shown] = [$this->apiProduct($channel), $this->apiProduct($channel)];
        $setup = $this->createSetup([$inCart, $shown], 'MN-REC API exclude in cart', WidgetFakeType::DIRECT_NAME);
        static::repository('mn_recommendation_setup')->update([['id' => $setup, 'excludeInCart' => true]], static::adminContext());
        $product = $this->apiProduct($channel);
        $this->create('mn_recommendation_product_assignment', ['productId' => $product, 'setupId' => $setup, 'position' => 0]);
        $token = static::contextToken($this->storeApi($channel, 'GET', '/store-api/context'));
        $this->fillStoreApiCart($channel, $token, [$inCart]);

        $data = static::json($this->storeApi($channel, 'GET', '/store-api/mn-recommendations/product/' . $product . '/assigned', token: $token));

        $recommendations = self::list($data, 'recommendations');
        static::assertSame([$setup], array_column($recommendations, 'setupId'));
        static::assertSame([$shown], array_column(self::list($recommendations[0], 'products'), 'id'), 'the cart product is left out');
    }

    /**
     * An out-of-stock closeout product with "hide closeout products when out
     * of stock" on for the channel (core's product detail route gives 404).
     *
     * @param HeadlessChannel $channel
     */
    private function hiddenCloseout(array $channel): string
    {
        static::service(SystemConfigService::class)->set('core.listing.hideCloseoutProductsWhenOutOfStock', true, $channel['id']);
        $id = $this->apiProduct($channel, ['stock' => 0, 'isCloseout' => true]);
        $response = $this->storeApi($channel, 'POST', '/store-api/product/' . $id);
        static::assertSame(404, $response->getStatusCode(), 'precondition: core hides it too');

        return $id;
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
     * @param HeadlessChannel $channel
     */
    private function createCategory(array $channel): string
    {
        $navigationId = static::connection()->fetchOne('SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($channel['id'])]);
        static::assertIsString($navigationId);

        return $this->create('category', ['parentId' => $navigationId, 'name' => 'MN-REC API assigned category', 'active' => true]);
    }

    /**
     * A product layout with an `assigned` element (config in the system language).
     *
     * @param array<string, mixed>|null $boxSettings
     */
    private function createLayout(string $source, string $presentation, ?array $boxSettings = null, ?string $slotId = null): string
    {
        return $this->create('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC Store API assigned test layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => [[
                'type' => 'mn-recommendations',
                'position' => 0,
                'sectionPosition' => 'main',
                'slots' => [[
                    'id' => $slotId ?? Uuid::randomHex(),
                    'type' => RecommendationsCmsElementResolver::TYPE,
                    'slot' => 'recommendations',
                    'config' => [
                        'source' => ['source' => 'static', 'value' => $source],
                        'presentation' => ['source' => 'static', 'value' => $presentation],
                        'boxSettings' => ['source' => 'static', 'value' => $boxSettings],
                    ],
                ]],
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
                    if (\is_array($slot) && ($slot['type'] ?? null) === RecommendationsCmsElementResolver::TYPE && \is_array($slot['data'] ?? null)) {
                        /** @var array<string, mixed> $data */
                        $data = $slot['data'];

                        return $data;
                    }
                }
            }
        }
        static::fail('no mn-recommendations slot with data in the CMS page');
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function list(array $data, string $key): array
    {
        $list = $data[$key] ?? null;
        static::assertIsArray($list, $key . ' is a list');
        $result = [];
        foreach ($list as $entry) {
            static::assertIsArray($entry);
            /** @var array<string, mixed> $entry */
            $result[] = $entry;
        }

        return $result;
    }
}
