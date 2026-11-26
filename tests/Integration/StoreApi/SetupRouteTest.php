<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * FEAT-0008 T2: the setup route `/store-api/mn-recommendations/setup/{setupId}`
 * in a throwaway headless sales channel.
 *
 * - R1: parity with the pipeline call the element makes, for a logged-in
 *   customer of a group with own prices and a candidate in the cart; a
 *   recently-viewed setup without a product answers 200;
 * - R5: product keys equal those of /store-api/product, with and without
 *   `includes`; no HTML;
 * - R7: unknown setup, malformed and uppercase ids, wrong parameter type,
 *   offline product; every status below 500.
 */
class SetupRouteTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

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

    public function testR1TheRouteEqualsThePipelineCallOfTheElementForACustomerWithGroupPricesAndACart(): void
    {
        $channel = $this->createHeadlessChannel();
        $groupId = $this->own('customer_group', ['name' => 'MN-REC API R1 group', 'displayGross' => true]);
        $ruleId = $this->own('rule', [
            'name' => 'MN-REC API R1 group rule',
            'priority' => 1,
            'conditions' => [['type' => CustomerGroupRule::RULE_NAME, 'value' => ['operator' => '=', 'customerGroupIds' => [$groupId]]]],
        ]);
        $manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC API R1']);
        $groupPrices = ['prices' => [['ruleId' => $ruleId, 'quantityStart' => 1, 'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => self::GROUP_PRICE, 'net' => round(self::GROUP_PRICE / 1.19, 2), 'linked' => false]]]]];

        $p = $this->createVariantFamily($channel, 2, self::LIST_PRICE, ['manufacturerId' => $manufacturerId]);
        $inCart = $this->createVariantFamily($channel, 1, self::LIST_PRICE, ['manufacturerId' => $manufacturerId, ...$groupPrices]);
        $candidates = [];
        foreach ([1, 2, 3] as $i) {
            $candidates[] = $this->createVariantFamily($channel, 1, self::LIST_PRICE, ['manufacturerId' => $manufacturerId, ...$groupPrices]);
        }
        $setupId = $this->own('mn_recommendation_setup', [
            'name' => 'MN-REC API R1 rule based',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'maxProducts' => 8,
            'excludeInCart' => true,
            'active' => true,
        ]);

        $customer = $this->createStoreApiCustomer($channel, $groupId);
        $token = $this->storeApiLogin($channel, $customer);
        $this->fillStoreApiCart($channel, $token, [$inCart['variantIds'][0]]);

        $current = $p['variantIds'][0];
        // the sales channel context Shopware resolved for the request (customer, rules)
        $context = null;
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $capture = static function (ResponseEvent $event) use (&$context): void {
            $resolved = $event->getRequest()->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);
            if ($event->isMainRequest() && $resolved instanceof SalesChannelContext) {
                $context = $resolved;
            }
        };
        $dispatcher->addListener(KernelEvents::RESPONSE, $capture);
        try {
            $data = static::json($this->storeApi($channel, 'POST', '/store-api/mn-recommendations/setup/' . $setupId, ['productId' => $current], $token));
        } finally {
            $dispatcher->removeListener(KernelEvents::RESPONSE, $capture);
        }
        $productIds = self::productIds($data);

        // the element's call: the variant is the current product, its parent the source
        static::assertInstanceOf(SalesChannelContext::class, $context);
        static::assertContains($ruleId, $context->getRuleIds(), 'the group rule applies');
        static::assertSame($customer['id'], $context->getCustomerId());
        $setup = static::service(SetupLoader::class)->load($setupId, $context);
        static::assertNotNull($setup);
        $variant = self::salesChannelProductRepository()->search(new Criteria([$current]), $context)->getEntities()->first();
        static::assertInstanceOf(ProductEntity::class, $variant);
        $decision = self::elementResolver()->decide($setup, $variant, $context);
        static::assertNotNull($decision, 'the element shows the setup');
        $expected = static::service(RecommendationService::class)->recommend($decision['request'], $context);
        $expectedIds = array_values($expected->getProducts()->getIds());

        static::assertNotSame([], $productIds, 'the setup recommends something');
        static::assertSame($expectedIds, $productIds, 'same products in the same order as the element');
        $candidateFamilies = array_merge(...array_map(static fn (array $f): array => [$f['parentId'], ...$f['variantIds']], $candidates));
        static::assertSame([], array_diff($productIds, $candidateFamilies), 'only candidates: no cart product, no variant of P');

        static::assertSame($setupId, $data['setupId']);
        static::assertSame('ruleBased', $data['type']);
        static::assertSame(StoreApiConventions::ELEMENT_PLACEMENT, $data['placement']);
        static::assertSame(StoreApiConventions::ALIAS_RECOMMENDATION, $data['apiAlias']);
        foreach (self::products($data) as $product) {
            static::assertEqualsWithDelta(self::GROUP_PRICE, self::shownPrice($product), 0.001, 'the group\'s price for ' . $product['id']);
        }
    }

    public function testR1ARecentlyViewedSetupWithoutAProductAnswers200(): void
    {
        $channel = $this->createHeadlessChannel();
        $setupId = $this->own('mn_recommendation_setup', ['name' => 'MN-REC API R1 recently viewed', 'type' => 'recentlyViewed', 'maxProducts' => 8, 'active' => true]);

        $data = static::json($this->storeApi($channel, 'GET', '/store-api/mn-recommendations/setup/' . $setupId));

        static::assertSame($setupId, $data['setupId']);
        static::assertSame('recentlyViewed', $data['type']);
        static::assertSame([], $data['products']);
    }

    public function testR5ProductsHaveTheKeysOfTheStoreApiProductListAndNoHtml(): void
    {
        $channel = $this->createHeadlessChannel();
        $manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC API R5']);
        $p = $this->createVariantFamily($channel, 1, 20.0, ['manufacturerId' => $manufacturerId]);
        $this->createVariantFamily($channel, 2, 30.0, ['manufacturerId' => $manufacturerId]);
        $setupId = $this->own('mn_recommendation_setup', [
            'name' => 'MN-REC API R5',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'maxProducts' => 8,
            'active' => true,
        ]);

        foreach (['without includes' => [], 'with includes' => ['includes' => ['product' => ['id', 'name', 'calculatedPrice', 'cover']]]] as $label => $extra) {
            $response = $this->storeApi($channel, 'POST', '/store-api/mn-recommendations/setup/' . $setupId, ['productId' => $p['parentId'], ...$extra]);
            $body = (string) $response->getContent();
            $products = self::products(static::json($response));
            static::assertNotSame([], $products, $label);
            static::assertStringNotContainsString('<', $body, $label . ': no HTML');

            $listed = static::json($this->storeApi($channel, 'POST', '/store-api/product', ['ids' => array_column($products, 'id'), ...$extra]));
            static::assertIsArray($listed['elements'] ?? null);
            $byId = array_column($listed['elements'], null, 'id');
            foreach ($products as $product) {
                static::assertIsArray($byId[$product['id']] ?? null, $label . ': listed by /store-api/product');
                $productKeys = array_keys($product);
                $listedKeys = array_keys($byId[$product['id']]);
                sort($productKeys);
                sort($listedKeys);
                static::assertSame($listedKeys, $productKeys, $label . ': the keys of a Store API product list entry');
                static::assertSame('product', $product['apiAlias'] ?? null, $label);
            }
        }
    }

    public function testR7ErrorsAndEmptyResults(): void
    {
        $channel = $this->createHeadlessChannel();
        $manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC API R7']);
        $p = $this->createVariantFamily($channel, 1, 20.0, ['manufacturerId' => $manufacturerId]);
        $offline = $this->createVariantFamily($channel, 1, 20.0, ['manufacturerId' => $manufacturerId]);
        $this->createVariantFamily($channel, 1, 30.0, ['manufacturerId' => $manufacturerId]);
        $setupId = $this->own('mn_recommendation_setup', [
            'name' => 'MN-REC API R7',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'maxProducts' => 8,
            'active' => true,
        ]);
        static::repository('product')->update([['id' => $offline['parentId'], 'active' => false]], static::adminContext());
        $path = static fn (string $id): string => '/store-api/mn-recommendations/setup/' . $id;

        // uppercase ids work (LRN-0001), GET and POST
        $upper = static::json($this->storeApi($channel, 'GET', $path(strtoupper($setupId)), query: ['productId' => strtoupper($p['parentId'])]));
        static::assertNotSame([], self::productIds($upper), 'uppercase ids (GET)');
        static::assertSame($setupId, $upper['setupId']);
        $upperPost = static::json($this->storeApi($channel, 'POST', $path(strtoupper($setupId)), ['productId' => strtoupper($p['parentId'])]));
        static::assertSame(self::productIds($upper), self::productIds($upperPost), 'uppercase ids (POST)');

        // unknown setup: 200, empty
        $unknown = static::json($this->storeApi($channel, 'GET', $path(Uuid::randomHex())));
        static::assertSame([], $unknown['products'], 'unknown setup');
        static::assertNull($unknown['setupId'], 'unknown setup');

        // inactive setup: presented like an unknown one, its heading isn't exposed
        $inactiveId = $this->own('mn_recommendation_setup', [
            'name' => 'MN-REC API R7 inactive',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'maxProducts' => 8,
            'heading' => 'MN-REC API R7 draft heading',
            'active' => false,
        ]);
        $inactive = $this->storeApi($channel, 'POST', $path($inactiveId), ['productId' => $p['parentId']]);
        static::assertStringNotContainsString('draft heading', (string) $inactive->getContent());
        $inactiveData = static::json($inactive);
        static::assertSame([null, null, null, []], [$inactiveData['setupId'], $inactiveData['type'], $inactiveData['heading'], $inactiveData['products']], 'inactive setup');

        // inactive or invisible product: 200, empty
        $offlineData = static::json($this->storeApi($channel, 'POST', $path($setupId), ['productId' => $offline['parentId']]));
        static::assertSame([], $offlineData['products'], 'offline product');
        $invisible = static::json($this->storeApi($channel, 'POST', $path($setupId), ['productId' => Uuid::randomHex()]));
        static::assertSame([], $invisible['products'], 'unknown product');

        // errors
        $cases = [
            'malformed setup id' => [$path('not-an-id'), [], StoreApiConventions::ERROR_INVALID_ID],
            'malformed product id' => [$path($setupId), ['productId' => 'xyz'], StoreApiConventions::ERROR_INVALID_ID],
            'empty product id' => [$path($setupId), ['productId' => ''], StoreApiConventions::ERROR_INVALID_ID],
            'product id of the wrong type' => [$path($setupId), ['productId' => [$p['parentId']]], StoreApiConventions::ERROR_INVALID_PARAMETER],
            'product id as a number' => [$path($setupId), ['productId' => 12], StoreApiConventions::ERROR_INVALID_PARAMETER],
        ];
        foreach ($cases as $label => [$url, $body, $code]) {
            $response = $this->storeApi($channel, 'POST', $url, $body);
            static::assertLessThan(500, $response->getStatusCode(), $label);
            $data = static::json($response, 400);
            static::assertSame($code, $data['errors'][0]['code'] ?? null, $label . ': ' . json_encode($data));
        }
    }

    /**
     * The element's resolver, built from the container's services (it isn't
     * public): R1 compares with the request its decide() builds.
     */
    private static function elementResolver(): RecommendationsCmsElementResolver
    {
        $requestStack = static::container()->get('request_stack');
        \assert($requestStack instanceof RequestStack);
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        return new RecommendationsCmsElementResolver(
            static::service(RecommendationService::class),
            static::service(SetupLoader::class),
            static::service(TypeRegistry::class),
            static::service(AssignmentResolver::class),
            new CacheTagCollector($requestStack, $dispatcher),
            new ResultPresenter(new TrackingSwitch(static::service(SystemConfigService::class))),
        );
    }

    /**
     * @return SalesChannelRepository<ProductCollection>
     */
    private static function salesChannelProductRepository(): SalesChannelRepository
    {
        $repository = static::container()->get('sales_channel.product.repository');
        \assert($repository instanceof SalesChannelRepository);

        return $repository;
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

    /**
     * The price a product box shows: the first advanced price, else the list price.
     *
     * @param array<string, mixed> $product
     */
    private static function shownPrice(array $product): float
    {
        $prices = $product['calculatedPrices'] ?? [];
        $price = \is_array($prices) && $prices !== [] ? $prices[0] : ($product['calculatedPrice'] ?? null);
        static::assertIsArray($price);
        static::assertIsNumeric($price['unitPrice'] ?? null);

        return (float) $price['unitPrice'];
    }
}
