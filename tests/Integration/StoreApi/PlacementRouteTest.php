<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\Controller\StoreApi\PlacementRecommendationRoute;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * FEAT-0008 T2: the placement route `/store-api/mn-recommendations/placement/{placement}`
 * in throwaway headless sales channels (their placement rows and config
 * values go with them).
 *
 * - R2: `cart` on in channel A, off in B, 2 products in the cart; empty cart;
 * - R6: German heading through sw-language-id, compact box settings without
 *   price, countingEnabled on and off;
 * - R7: unknown placement, malformed and uppercase ids, wrong parameter types,
 *   too many sourceProductIds, offline product; every status below 500;
 * - R18: two shoppers in sequence get their own result (customer group and
 *   cart; guest histories through T3's consent and record routes); no-store, private.
 *
 * The example extension's placement: ExamplePlacementStoreApiTest.
 */
class PlacementRouteTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    private const COMPACT_WITHOUT_PRICE = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'rating']];

    private const LIST_PRICE = 100.0;

    private const GROUP_PRICE = 55.0;

    /** @var list<array{string, string}> [entity, id] created by this test, deleted in reverse order */
    private array $owned = [];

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

    public function testR2TheCartPlacementFollowsTheSettingsOfTheSalesChannelAndTheCart(): void
    {
        $a = $this->createHeadlessChannel();
        $b = $this->createHeadlessChannel();
        $manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC API R2']);
        $families = [];
        foreach (range(1, 5) as $i) {
            $families[] = $family = $this->createVariantFamily($a, 1, 20.0 + $i, ['manufacturerId' => $manufacturerId]);
            $this->makeVisibleIn($b, [$family['parentId']]);
        }
        $setupId = $this->ruleBasedSetup('MN-REC API R2', ['heading' => 'MN-REC API R2 heading']);
        $this->placement(CartPlacement::NAME, $a, $setupId, true, self::COMPACT_WITHOUT_PRICE);
        $this->placement(CartPlacement::NAME, $b, $setupId, false, self::COMPACT_WITHOUT_PRICE);
        $cartFamilies = [$families[0], $families[1]];
        $cartVariants = array_map(static fn (array $f): string => $f['variantIds'][0], $cartFamilies);

        // A: placement on, 2 products in the cart
        $tokenA = self::contextToken($this->storeApi($a, 'GET', '/store-api/checkout/cart'));
        $this->fillStoreApiCart($a, $tokenA, $cartVariants);
        $inA = static::json($this->storeApi($a, 'GET', '/store-api/mn-recommendations/placement/' . CartPlacement::NAME, token: $tokenA));
        $shown = self::productIds($inA);
        static::assertNotSame([], $shown, 'A: S recommends');
        static::assertSame($setupId, $inA['setupId']);
        static::assertSame(CartPlacement::NAME, $inA['placement']);
        static::assertSame(self::COMPACT_WITHOUT_PRICE, $inA['boxSettings'], 'A: the placement\'s box settings');
        static::assertSame('MN-REC API R2 heading', $inA['heading']);
        $cartIds = array_merge(...array_map(static fn (array $f): array => [$f['parentId'], ...$f['variantIds']], $cartFamilies));
        static::assertSame([], array_intersect($shown, $cartIds), 'A: no cart product');

        // B: placement off
        $tokenB = self::contextToken($this->storeApi($b, 'GET', '/store-api/checkout/cart'));
        $this->fillStoreApiCart($b, $tokenB, $cartVariants);
        $inB = static::json($this->storeApi($b, 'GET', '/store-api/mn-recommendations/placement/' . CartPlacement::NAME, token: $tokenB));
        static::assertSame([], $inB['products'], 'B: placement off');
        static::assertNull($inB['setupId'], 'B: placement off');

        // A, empty cart
        $empty = static::json($this->storeApi($a, 'POST', '/store-api/mn-recommendations/placement/' . CartPlacement::NAME, []));
        static::assertSame([], $empty['products'], 'A: empty cart');
        static::assertSame(CartPlacement::NAME, $empty['placement']);
        static::assertSame(self::COMPACT_WITHOUT_PRICE, $empty['boxSettings'], 'A: empty cart keeps the placement\'s box settings');
    }

    public function testR6GermanHeadingCompactBoxesWithoutPriceAndTheCountingFlag(): void
    {
        $channel = $this->createHeadlessChannel(withGerman: true);
        \assert($channel['germanLanguageId'] !== null);
        $manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC API R6']);
        $families = [];
        foreach (range(1, 3) as $i) {
            $families[] = $this->createVariantFamily($channel, 1, 20.0 + $i, ['manufacturerId' => $manufacturerId]);
        }
        $setupId = $this->ruleBasedSetup('MN-REC API R6', ['translations' => [
            Defaults::LANGUAGE_SYSTEM => ['heading' => 'MN-REC API R6 English'],
            $channel['germanLanguageId'] => ['heading' => 'MN-REC API R6 Deutsch'],
        ]]);
        $this->placement(OffcanvasCartPlacement::NAME, $channel, $setupId, true, self::COMPACT_WITHOUT_PRICE);
        $token = self::contextToken($this->storeApi($channel, 'GET', '/store-api/checkout/cart'));
        $this->fillStoreApiCart($channel, $token, [$families[0]['variantIds'][0]]);
        $path = '/store-api/mn-recommendations/placement/' . OffcanvasCartPlacement::NAME;
        $config = static::service(SystemConfigService::class);

        try {
            $config->set(TrackingConventions::CONFIG_KEY, true, $channel['id']);
            $german = static::json($this->storeApi($channel, 'GET', $path, token: $token, languageId: $channel['germanLanguageId']));
            static::assertNotSame([], $german['products']);
            static::assertSame('MN-REC API R6 Deutsch', $german['heading']);
            static::assertIsArray($german['boxSettings']);
            static::assertSame('compact', $german['boxSettings']['size']);
            static::assertIsArray($german['boxSettings']['parts']);
            static::assertNotContains('price', $german['boxSettings']['parts']);
            static::assertTrue($german['countingEnabled'], 'counting on');

            $config->set(TrackingConventions::CONFIG_KEY, false, $channel['id']);
            $english = static::json($this->storeApi($channel, 'GET', $path, token: $token, languageId: $channel['languageId']));
            static::assertSame('MN-REC API R6 English', $english['heading']);
            static::assertFalse($english['countingEnabled'], 'counting off');
        } finally {
            $config->set(TrackingConventions::CONFIG_KEY, null, $channel['id']);
        }
    }

    public function testR7ErrorsAndEmptyResults(): void
    {
        $channel = $this->createHeadlessChannel();
        $family = $this->createVariantFamily($channel, 2);
        $viewed = [$this->createVariantFamily($channel, 1), $this->createVariantFamily($channel, 1)];
        $offline = $this->createVariantFamily($channel, 1);
        $recentlyViewed = $this->own('mn_recommendation_setup', ['name' => 'MN-REC API R7 recently viewed', 'type' => 'recentlyViewed', 'maxProducts' => 8, 'active' => true]);
        $this->placement(AutoRecentlyViewedPlacement::NAME, $channel, $recentlyViewed, true, self::COMPACT_WITHOUT_PRICE);
        $path = '/store-api/mn-recommendations/placement/';
        // a guest with recently-viewed consent and 3 views (the current product among them)
        $token = $this->guestWithViews($channel, [$family['parentId'], $viewed[0]['parentId'], $viewed[1]['parentId']]);
        static::repository('product')->update([['id' => $offline['parentId'], 'active' => false]], static::adminContext());

        // unknown placement: 404 with the code
        $unknown = $this->storeApi($channel, 'GET', $path . 'noSuchPlacement');
        static::assertSame(StoreApiConventions::ERROR_PLACEMENT_NOT_FOUND, static::json($unknown, 404)['errors'][0]['code'] ?? null);

        // uppercase ids are accepted (LRN-0001): the views without the current product
        $upper = static::json($this->storeApi($channel, 'GET', $path . AutoRecentlyViewedPlacement::NAME, token: $token, query: ['productId' => strtoupper($family['variantIds'][1])]));
        static::assertSame($recentlyViewed, $upper['setupId'], 'uppercase productId');
        $shown = self::productIds($upper);
        static::assertNotSame([], $shown, 'uppercase productId: the history is shown');
        static::assertSame([], array_intersect($shown, [$family['parentId'], ...$family['variantIds']]), 'uppercase productId: not the current product\'s family');
        static::assertSame([], array_diff($shown, [$viewed[0]['parentId'], $viewed[1]['parentId'], ...$viewed[0]['variantIds'], ...$viewed[1]['variantIds']]), 'only viewed products');
        $upperSources = static::json($this->storeApi($channel, 'POST', $path . CartPlacement::NAME, ['sourceProductIds' => [strtoupper($family['parentId'])], 'productId' => strtoupper($family['parentId'])]));
        static::assertSame([], $upperSources['products'], 'uppercase sourceProductIds (cart placement ignores them)');
        // the GET form sourceProductIds[] (validated for every placement)
        static::json($this->storeApi($channel, 'GET', $path . CartPlacement::NAME . '?sourceProductIds[]=' . strtoupper($family['parentId']) . '&sourceProductIds[]=' . $offline['parentId']));
        $getMalformed = $this->storeApi($channel, 'GET', $path . CartPlacement::NAME . '?sourceProductIds[]=' . $family['parentId'] . '&sourceProductIds[]=nope');
        static::assertSame(StoreApiConventions::ERROR_INVALID_ID, static::json($getMalformed, 400)['errors'][0]['code'] ?? null, 'GET sourceProductIds[] is read');

        // sourceProductIds: variants as their parent (order kept, duplicates and unknown ids as given)
        $unknownId = Uuid::randomHex();
        static::assertSame(
            [$family['parentId'], $unknownId, $viewed[0]['parentId']],
            static::service(PlacementRecommendationRoute::class)->asParents([$family['variantIds'][0], $unknownId, $family['variantIds'][1], $viewed[0]['parentId']]),
        );

        // an offline product with the same history: empty, with the placement's box settings
        $offlineData = static::json($this->storeApi($channel, 'POST', $path . AutoRecentlyViewedPlacement::NAME, ['productId' => $offline['parentId']], $token));
        static::assertSame([], $offlineData['products'], 'offline product');
        static::assertSame(self::COMPACT_WITHOUT_PRICE, $offlineData['boxSettings'], 'offline product');

        $cases = [
            'malformed product id' => [['productId' => 'nope'], StoreApiConventions::ERROR_INVALID_ID],
            'product id of the wrong type' => [['productId' => ['a']], StoreApiConventions::ERROR_INVALID_PARAMETER],
            'malformed source product id' => [['sourceProductIds' => [$family['parentId'], 'nope']], StoreApiConventions::ERROR_INVALID_ID],
            'source product ids not a list' => [['sourceProductIds' => $family['parentId']], StoreApiConventions::ERROR_INVALID_PARAMETER],
            'source product id of the wrong type' => [['sourceProductIds' => [12]], StoreApiConventions::ERROR_INVALID_PARAMETER],
            '11 source product ids' => [['sourceProductIds' => array_map(static fn (): string => Uuid::randomHex(), range(1, 11))], StoreApiConventions::ERROR_INVALID_PARAMETER],
        ];
        foreach ($cases as $label => [$body, $code]) {
            $response = $this->storeApi($channel, 'POST', $path . AutoRecentlyViewedPlacement::NAME, $body);
            static::assertLessThan(500, $response->getStatusCode(), $label);
            static::assertSame($code, static::json($response, 400)['errors'][0]['code'] ?? null, $label);
        }
        $tenIds = static::json($this->storeApi($channel, 'POST', $path . AutoRecentlyViewedPlacement::NAME, ['sourceProductIds' => array_map(static fn (): string => Uuid::randomHex(), range(1, 10))]));
        static::assertSame([], $tenIds['products'], '10 source product ids are allowed');
    }

    public function testR18TwoShoppersInSequenceGetTheirOwnResultsAndNothingIsCached(): void
    {
        $channel = $this->createHeadlessChannel();
        $groupId = $this->own('customer_group', ['name' => 'MN-REC API R18 group', 'displayGross' => true]);
        $ruleId = $this->own('rule', [
            'name' => 'MN-REC API R18 group rule',
            'priority' => 1,
            'conditions' => [['type' => CustomerGroupRule::RULE_NAME, 'value' => ['operator' => '=', 'customerGroupIds' => [$groupId]]]],
        ]);
        $manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC API R18']);
        $groupPrices = ['prices' => [['ruleId' => $ruleId, 'quantityStart' => 1, 'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => self::GROUP_PRICE, 'net' => round(self::GROUP_PRICE / 1.19, 2), 'linked' => false]]]]];
        $x = $this->createVariantFamily($channel, 1, self::LIST_PRICE, ['manufacturerId' => $manufacturerId, ...$groupPrices]);
        $y = $this->createVariantFamily($channel, 1, self::LIST_PRICE, ['manufacturerId' => $manufacturerId, ...$groupPrices]);
        $this->createVariantFamily($channel, 1, self::LIST_PRICE, ['manufacturerId' => $manufacturerId, ...$groupPrices]);
        $setupId = $this->ruleBasedSetup('MN-REC API R18', ['excludeInCart' => true]);
        $this->placement(CartPlacement::NAME, $channel, $setupId, true, null);

        $special = $this->storeApiLogin($channel, $this->createStoreApiCustomer($channel, $groupId));
        $default = $this->storeApiLogin($channel, $this->createStoreApiCustomer($channel));
        $this->fillStoreApiCart($channel, $special, [$x['variantIds'][0]]);
        $this->fillStoreApiCart($channel, $default, [$y['variantIds'][0]]);
        $path = '/store-api/mn-recommendations/placement/' . CartPlacement::NAME;

        foreach ([[$special, $x, $y, self::GROUP_PRICE, 'special group'], [$default, $y, $x, self::LIST_PRICE, 'default group'], [$special, $x, $y, self::GROUP_PRICE, 'special group again']] as [$token, $own, $other, $price, $label]) {
            $response = $this->storeApi($channel, 'GET', $path, token: $token);
            $cacheControl = (string) $response->headers->get('Cache-Control');
            static::assertStringContainsString('no-store', $cacheControl, $label);
            static::assertStringContainsString('private', $cacheControl, $label);
            $data = static::json($response);
            $shown = self::productIds($data);
            $ownFamily = [$own['parentId'], ...$own['variantIds']];
            $otherFamily = [$other['parentId'], ...$other['variantIds']];
            static::assertSame([], array_intersect($shown, $ownFamily), $label . ': not the own cart product');
            static::assertNotSame([], array_intersect($shown, $otherFamily), $label . ': the other shopper\'s cart product (' . json_encode($shown) . ')');
            foreach (self::products($data) as $product) {
                $prices = $product['calculatedPrices'] ?? [];
                $shownPrice = \is_array($prices) && $prices !== [] ? $prices[0] : $product['calculatedPrice'];
                static::assertIsArray($shownPrice);
                static::assertEqualsWithDelta($price, $shownPrice['unitPrice'], 0.001, $label . ': price');
            }
        }
    }

    public function testR18TwoGuestsInSequenceGetTheirOwnHistory(): void
    {
        $channel = $this->createHeadlessChannel();
        $first = [$this->createVariantFamily($channel, 1)['parentId'], $this->createVariantFamily($channel, 1)['parentId']];
        $second = [$this->createVariantFamily($channel, 1)['parentId'], $this->createVariantFamily($channel, 1)['parentId']];
        $setupId = $this->own('mn_recommendation_setup', ['name' => 'MN-REC API R18 recently viewed', 'type' => 'recentlyViewed', 'maxProducts' => 8, 'active' => true]);
        $this->placement(AutoRecentlyViewedPlacement::NAME, $channel, $setupId, true, null);
        $tokenA = $this->guestWithViews($channel, $first);
        $tokenB = $this->guestWithViews($channel, $second);

        foreach ([[$tokenA, $first, 'guest A'], [$tokenB, $second, 'guest B'], [$tokenA, $first, 'guest A again']] as [$token, $views, $label]) {
            $response = $this->storeApi($channel, 'GET', '/store-api/mn-recommendations/placement/' . AutoRecentlyViewedPlacement::NAME, token: $token);
            $cacheControl = (string) $response->headers->get('Cache-Control');
            static::assertStringContainsString('no-store', $cacheControl, $label);
            static::assertStringContainsString('private', $cacheControl, $label);
            $shown = self::productIds(static::json($response));
            sort($shown);
            sort($views);
            static::assertSame($views, $shown, $label . ': only the own views');
        }
    }

    /**
     * A guest token with recently-viewed consent and the given views (T3's routes).
     *
     * @param array{id: string, accessKey: string, languageId: string, germanLanguageId: string|null} $channel
     * @param list<string> $productIds
     */
    private function guestWithViews(array $channel, array $productIds): string
    {
        $consent = $this->storeApi($channel, 'POST', '/store-api/mn-recommendations/consent', ['recentlyViewed' => true]);
        $token = self::contextToken($consent);
        static::assertTrue(static::json($consent)['recentlyViewed'] ?? null, 'consent stated');
        foreach ($productIds as $productId) {
            static::json($this->storeApi($channel, 'POST', '/store-api/mn-recommendations/recently-viewed/record', ['productId' => $productId], $token), 204);
            usleep(2000);
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function ruleBasedSetup(string $name, array $data = []): string
    {
        return $this->own('mn_recommendation_setup', [
            'name' => $name,
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'maxProducts' => 8,
            'active' => true,
            ...$data,
        ]);
    }

    /**
     * A placement row of the channel (deleted with the channel).
     *
     * @param array{id: string} $channel
     * @param array<string, mixed>|null $boxSettings
     */
    private function placement(string $placement, array $channel, string $setupId, bool $active, ?array $boxSettings): void
    {
        static::repository('mn_recommendation_placement_setting')->create([[
            'id' => Uuid::randomHex(),
            'placement' => $placement,
            'salesChannelId' => $channel['id'],
            'setupId' => $setupId,
            'active' => $active,
            'boxSettings' => $boxSettings,
        ]], static::adminContext());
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

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array<string, mixed>>
     */
    private static function products(array $data): array
    {
        static::assertIsArray($data['products'] ?? null);
        /** @var list<array<string, mixed>> $products */
        $products = array_values($data['products']);

        return $products;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private static function productIds(array $data): array
    {
        return array_map(static fn (array $product): string => (string) $product['id'], self::products($data));
    }
}
