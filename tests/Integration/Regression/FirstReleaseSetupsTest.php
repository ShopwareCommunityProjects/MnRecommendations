<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Regression;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\GuestHistoryCookie;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Kernel;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * R24: setups created in the first release show the same products when
 * iteration-2 types are added.
 *
 * fixtures/first-release-setups.json holds the release-1 setups, the catalogue
 * they work on and the products each showed in release 1. The test creates
 * the data (fixed ids, removed afterwards), then
 *   1. asserts the recorded results with the shop's container;
 *   2. boots a second kernel whose container also has Iteration2DummyType,
 *      registered through the tag mn.recommendations.type like an extension
 *      would (RegressionKernel), and asserts identical results there;
 *   3. checks the dummy type really is registered and works in that container.
 *
 * MN_RECOMMENDATIONS_REGRESSION_RECORD=1 prints the current results instead
 * of asserting them (only for new fixture entries).
 */
class FirstReleaseSetupsTest extends IntegrationTestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/first-release-setups.json';

    private const PREFIX = 'mn-recommendations-regression-';

    private static ?KernelInterface $iteration2Kernel = null;

    public static function tearDownAfterClass(): void
    {
        try {
            if (self::$iteration2Kernel !== null) {
                $cacheDir = self::$iteration2Kernel->getCacheDir();
                self::$iteration2Kernel->shutdown();
                self::$iteration2Kernel = null;
                (new Filesystem())->remove($cacheDir);
            }
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function tearDown(): void
    {
        try {
            if (getenv('MN_RECOMMENDATIONS_SALES_CHANNEL_ID')) {
                $this->removeCatalogue();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testFirstReleaseSetupsShowTheSameProductsWithAnIteration2TypeRegistered(): void
    {
        $fixture = self::fixture();
        $this->removeCatalogue();
        $this->createCatalogue($fixture);

        // 1. release 1: the shop's container
        $results = $this->results(static::container(), $fixture);
        if (getenv('MN_RECOMMENDATIONS_REGRESSION_RECORD')) {
            fwrite(\STDERR, json_encode($results, \JSON_PRETTY_PRINT) . \PHP_EOL);
            static::markTestIncomplete('Recorded, not asserted.');
        }
        foreach ($fixture['requests'] as $index => $request) {
            static::assertNotNull($request['expected'], 'request ' . $index . ' has a recorded result');
            static::assertSame($request['expected'], $results[$index], ($request['setup'] ?? 'assigned for ' . ($request['assignedFor'] ?? '?')) . ' (release 1 result)');
        }
        static::assertNotSame([], array_merge(...array_values($results)), 'the fixture shows products at all');

        // 2. the same setups with an iteration-2 type registered through the tag
        $container = self::iteration2Container();
        $types = $container->get(TypeRegistry::class);
        static::assertInstanceOf(TypeRegistry::class, $types);
        static::assertTrue($types->has(Iteration2DummyType::NAME), 'the dummy type is registered through the tag');
        static::assertFalse(static::service(TypeRegistry::class)->has(Iteration2DummyType::NAME), 'the shop container is unchanged');
        foreach (['recentlyViewed', 'alsoBought', 'ruleBased'] as $builtIn) {
            static::assertTrue($types->has($builtIn), $builtIn . ' is still registered');
        }

        static::assertSame($results, $this->results($container, $fixture), 'identical results with the iteration-2 type');

        // 3. the new type works next to them
        $dummySetup = self::id('setup', 'iteration-2-dummy');
        static::repository('mn_recommendation_setup')->create([[
            'id' => $dummySetup,
            'name' => 'MN-REC regression iteration-2 dummy',
            'type' => Iteration2DummyType::NAME,
            'config' => ['v' => 1, 'ids' => [self::id('product', 'A'), self::id('product', 'F')]],
            'maxProducts' => 8,
        ]], static::adminContext());
        $service = $container->get(RecommendationService::class);
        static::assertInstanceOf(RecommendationService::class, $service);
        $factory = $container->get(SalesChannelContextFactory::class);
        static::assertInstanceOf(AbstractSalesChannelContextFactory::class, $factory);
        $dummy = $service->recommend(RecommendationRequest::forProduct($dummySetup, 'mn-recommendations', self::id('product', 'SOURCE')), $factory->create(Uuid::randomHex(), static::salesChannelId()));
        static::assertSame([self::id('product', 'A')], array_values($dummy->getProducts()->getIds()), 'the pipeline rules apply to the new type (F is inactive)');
    }

    /**
     * The shown products per request, as product keys.
     *
     * @param array{setups: array<string, array<string, mixed>>, requests: list<array{setup?: string, currentProduct?: string, history?: list<string>, sources?: list<string>, cart?: list<string>, assignedFor?: string, expected: list<string>|null}>} $fixture
     *
     * @return list<list<string>>
     */
    private function results(ContainerInterface $container, array $fixture): array
    {
        $service = $container->get(RecommendationService::class);
        $factory = $container->get(SalesChannelContextFactory::class);
        $setupLoader = $container->get(SetupLoader::class);
        $resolver = $container->get(AssignmentResolver::class);
        \assert($service instanceof RecommendationService && $factory instanceof AbstractSalesChannelContextFactory);
        \assert($setupLoader instanceof SetupLoader && $resolver instanceof AssignmentResolver);

        $keys = [];
        foreach (array_keys(self::fixture()['products']) as $key) {
            $keys[self::id('product', $key)] = $key;
        }

        $setupNames = [];
        foreach (array_keys($fixture['setups']) as $key) {
            $setupNames[self::id('setup', $key)] = $key;
        }

        $results = [];
        foreach ($fixture['requests'] as $request) {
            $setupLoader->reset();
            $resolver->reset();

            $now = (int) floor(microtime(true) * 1000);
            $cookies = [ConsentCookie::NAME => ConsentCookie::VALUE];
            $entries = [];
            foreach ($request['history'] ?? [] as $age => $key) {
                $entries[self::id('product', $key)] = $now - 1000 * ($age + 1);
            }
            if ($entries !== []) {
                $cookies[GuestHistoryCookie::NAME] = GuestHistoryCookie::encode(RecentlyViewedList::fromEntries($entries, $now));
            }

            $httpRequest = new Request(cookies: $cookies);
            $context = $factory->create(Uuid::randomHex(), static::salesChannelId());

            if (isset($request['assignedFor'])) {
                // the element in "assigned" mode: the product's effective setups, each shown on its own
                $shown = [];
                foreach ($resolver->resolve(self::id('product', $request['assignedFor']), $context)->setupIds as $setupId) {
                    $shown[] = '@' . ($setupNames[$setupId] ?? $setupId);
                    $result = $service->recommend(RecommendationRequest::forProduct($setupId, 'mn-recommendations', self::id('product', $request['assignedFor']))->withRequest($httpRequest), $context);
                    array_push($shown, ...array_map(static fn (string $id): string => $keys[$id] ?? $id, array_values($result->getProducts()->getIds())));
                }
                $results[] = $shown;

                continue;
            }

            \assert(isset($request['setup']));
            if (isset($request['sources'])) {
                // a cart placement: several sources, no current product, the cart for "already in cart"
                $cart = new Cart(Uuid::randomHex());
                foreach ($request['cart'] ?? [] as $key) {
                    $cart->add(new LineItem(self::id('product', $key), LineItem::PRODUCT_LINE_ITEM_TYPE, self::id('product', $key)));
                }
                $recommendationRequest = (new RecommendationRequest(self::id('setup', $request['setup']), 'cart'))
                    ->withSourceProductIds(array_map(static fn (string $key): string => self::id('product', $key), $request['sources']))
                    ->withCart($cart);
            } else {
                \assert(isset($request['currentProduct']));
                $recommendationRequest = RecommendationRequest::forProduct(self::id('setup', $request['setup']), 'mn-recommendations', self::id('product', $request['currentProduct']));
            }

            $result = $service->recommend($recommendationRequest->withRequest($httpRequest), $context);
            $results[] = array_map(static fn (string $id): string => $keys[$id] ?? $id, array_values($result->getProducts()->getIds()));
        }

        return $results;
    }

    private static function iteration2Container(): ContainerInterface
    {
        if (self::$iteration2Kernel === null) {
            $shopwareDir = getenv('SHOPWARE_DIR') ?: \dirname(__DIR__, 6);
            $classLoader = require $shopwareDir . '/vendor/autoload.php';
            $previous = KernelFactory::$kernelClass;
            KernelFactory::$kernelClass = RegressionKernel::class;
            try {
                $kernel = KernelFactory::create(environment: getenv('APP_ENV') ?: 'prod', debug: false, classLoader: $classLoader);
            } finally {
                KernelFactory::$kernelClass = $previous;
            }
            \assert($kernel instanceof Kernel);
            // compiled fresh every run: a non-debug kernel would not notice changed services
            (new Filesystem())->remove($kernel->getCacheDir());
            $kernel->boot();
            self::$iteration2Kernel = $kernel;
        }

        return self::$iteration2Kernel->getContainer();
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function createCatalogue(array $fixture): void
    {
        $context = static::adminContext();
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        $root = static::connection()->fetchOne('SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        static::assertIsString($taxId);
        static::assertIsString($root);

        static::repository('product_manufacturer')->create([
            ['id' => self::id('manufacturer', 'M'), 'name' => 'MN-REC regression M'],
            ['id' => self::id('manufacturer', 'N'), 'name' => 'MN-REC regression N'],
        ], $context);
        static::repository('tag')->create([['id' => self::id('tag', 'T'), 'name' => 'MN-REC regression T']], $context);
        // visible in the navigation: before 6.7.16 Shopware never picks a hidden category as a product's
        // SEO category, so the same-category rule would find nothing for SOURCE on 6.7.14
        static::repository('category')->create([['id' => self::id('category', 'C'), 'name' => 'MN-REC regression category', 'parentId' => $root, 'active' => true, 'visible' => true]], $context);
        static::repository('property_group')->create([[
            'id' => self::id('property-group', 'colour'),
            'name' => 'MN-REC regression colour',
            'options' => [
                ['id' => self::id('option', 'red'), 'name' => 'red'],
                ['id' => self::id('option', 'blue'), 'name' => 'blue'],
            ],
        ]], $context);

        /** @var array<string, array<string, mixed>> $products */
        $products = $fixture['products'];
        $payload = [];
        foreach ($products as $key => $product) {
            $price = (float) $product['price'];
            $payload[] = [
                'id' => self::id('product', $key),
                // ruleBased sorts ties by product number
                'productNumber' => 'MN-REC-REGRESSION-' . $key,
                'name' => 'MN-REC regression ' . $key,
                'stock' => (int) ($product['stock'] ?? 10),
                'active' => (bool) ($product['active'] ?? true),
                'taxId' => $taxId,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $price, 'net' => round($price / 1.19, 2), 'linked' => false]],
                'manufacturerId' => self::id('manufacturer', (string) $product['manufacturer']),
                'tags' => array_map(static fn (string $tag): array => ['id' => self::id('tag', $tag)], (array) ($product['tags'] ?? [])),
                'categories' => ($product['category'] ?? false) ? [['id' => self::id('category', 'C')]] : [],
                'properties' => isset($product['colour']) ? [['id' => self::id('option', (string) $product['colour'])]] : [],
                'visibilities' => ($product['visible'] ?? true) ? [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]] : [],
            ];
        }
        static::repository('product')->create($payload, $context);

        /** @var array<string, array<string, mixed>> $setups */
        $setups = $fixture['setups'];
        $payload = [];
        foreach ($setups as $key => $setup) {
            $config = json_decode(str_replace('"@colour"', '"' . self::id('property-group', 'colour') . '"', (string) json_encode($setup['config'])), true);
            $payload[] = [
                'id' => self::id('setup', $key),
                'name' => 'MN-REC regression ' . $key,
                'type' => $setup['type'],
                'config' => $config,
                'maxProducts' => $setup['maxProducts'] ?? 8,
                'excludeOutOfStock' => $setup['excludeOutOfStock'] ?? false,
                'excludeInCart' => $setup['excludeInCart'] ?? false,
                'active' => $setup['active'] ?? true,
                'heading' => $setup['heading'] ?? null,
            ];
        }
        static::repository('mn_recommendation_setup')->create($payload, $context);

        /** @var array<string, list<string>> $assignments */
        $assignments = $fixture['productAssignments'];
        $payload = [];
        foreach ($assignments as $product => $setupKeys) {
            foreach ($setupKeys as $position => $setupKey) {
                $payload[] = ['productId' => self::id('product', $product), 'setupId' => self::id('setup', $setupKey), 'position' => $position];
            }
        }
        static::repository('mn_recommendation_product_assignment')->create($payload, $context);

        /** @var array<string, list<string>> $categoryAssignments */
        $categoryAssignments = $fixture['categoryAssignments'];
        $payload = [];
        foreach ($categoryAssignments as $category => $setupKeys) {
            foreach ($setupKeys as $position => $setupKey) {
                $payload[] = ['categoryId' => self::id('category', $category), 'setupId' => self::id('setup', $setupKey), 'position' => $position];
            }
        }
        static::repository('mn_recommendation_category_assignment')->create($payload, $context);

        /** @var list<array{product: string, related: string, orderCount: int}> $coPurchase */
        $coPurchase = $fixture['coPurchase'];
        foreach ($coPurchase as $row) {
            static::connection()->insert('mn_recommendation_co_purchase', [
                'sales_channel_id' => Uuid::fromHexToBytes(static::salesChannelId()),
                'product_id' => Uuid::fromHexToBytes(self::id('product', $row['product'])),
                'related_product_id' => Uuid::fromHexToBytes(self::id('product', $row['related'])),
                'order_count' => $row['orderCount'],
                'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
            ]);
        }
    }

    /**
     * Removes the fixture's data, also what a crashed run left behind.
     */
    private function removeCatalogue(): void
    {
        $fixture = self::fixture();
        $context = static::adminContext();
        $productIds = array_map(static fn (string $key): string => self::id('product', $key), array_keys($fixture['products']));

        static::connection()->executeStatement(
            'DELETE FROM mn_recommendation_co_purchase WHERE product_id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($productIds)],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::BINARY],
        );
        $delete = static function (string $entity, array $ids) use ($context): void {
            $existing = static::connection()->fetchFirstColumn(
                'SELECT LOWER(HEX(id)) FROM `' . $entity . '` WHERE id IN (:ids)',
                ['ids' => Uuid::fromHexToBytesList($ids)],
                ['ids' => \Doctrine\DBAL\ArrayParameterType::BINARY],
            );
            if ($existing !== []) {
                static::repository($entity)->delete(array_map(static fn (mixed $id): array => ['id' => (string) $id], $existing), $context);
            }
        };
        $delete('mn_recommendation_setup', [...array_map(static fn (string $key): string => self::id('setup', $key), array_keys($fixture['setups'])), self::id('setup', 'iteration-2-dummy')]);
        $delete('product', $productIds);
        $delete('product_manufacturer', [self::id('manufacturer', 'M'), self::id('manufacturer', 'N')]);
        $delete('tag', [self::id('tag', 'T')]);
        $delete('category', [self::id('category', 'C')]);
        $delete('property_group', [self::id('property-group', 'colour')]);
    }

    /**
     * @return array{products: array<string, array<string, mixed>>, coPurchase: list<array{product: string, related: string, orderCount: int}>, setups: array<string, array<string, mixed>>, productAssignments: array<string, list<string>>, categoryAssignments: array<string, list<string>>, requests: list<array{setup?: string, currentProduct?: string, history?: list<string>, sources?: list<string>, cart?: list<string>, assignedFor?: string, expected: list<string>|null}>}
     */
    private static function fixture(): array
    {
        $fixture = json_decode((string) file_get_contents(self::FIXTURE), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($fixture);

        /** @var array{products: array<string, array<string, mixed>>, coPurchase: list<array{product: string, related: string, orderCount: int}>, setups: array<string, array<string, mixed>>, productAssignments: array<string, list<string>>, categoryAssignments: array<string, list<string>>, requests: list<array{setup?: string, currentProduct?: string, history?: list<string>, sources?: list<string>, cart?: list<string>, assignedFor?: string, expected: list<string>|null}>} $fixture */
        return $fixture;
    }

    private static function id(string $kind, string $key): string
    {
        return Uuid::fromStringToHex(self::PREFIX . $kind . '-' . $key);
    }
}
