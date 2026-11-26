<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\OpenSearch;

use Doctrine\DBAL\ArrayParameterType;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * R4 and R5 (FEAT-0009): rule-based recommendations with an index that hasn't caught up.
 *
 * A product write inside withIndexFrozen() reaches MySQL but not the index, as when the shop's
 * index lags behind. Then:
 *   - R4: a product that was deleted ("offline", owner question 3), set inactive, made invisible in
 *     the sales channel, or went out of stock (with the setup's exclusion) is not recommended,
 *     although the frozen index still returns it as a candidate (the recorder sees its id). The
 *     pipeline's display load runs on MySQL (I1). For "out of stock" the freeze makes no
 *     difference: the candidate search never filters on stock, so OpenSearch returns X from an
 *     up-to-date index too; only the display load excludes it.
 *   - R5: a new product, a price, a category and a property change reach the recommendations
 *     together with core's listing (Store API product listing, served by OpenSearch): before
 *     reindex() neither shows the change although the same recommendation on MySQL
 *     (withCoreSearchOff()) already does, afterwards both do. Stock follows R4 (owner question 4).
 *
 * Every recommendation run has the recorder control (OpenSearch served the candidate search) and
 * a control product (Y) that is recommended and listed throughout.
 *
 * Data: own categories K and K2 (below the sales channel's navigation root), manufacturer M,
 * colour group with "red"; source S (K, M, red, 100, sales 1) and control Y (K, M, red, 95,
 * sales 10), created once per class; the product X under test (sales 50) per test. Everything,
 * index documents included, is removed after the test or the class.
 *
 * @internal
 */
class StaleIndexTest extends OpenSearchTestCase
{
    /** @var array<string, string> name => id */
    private static array $ids = [];

    /** @var list<array{string, string}> entity and id of the shared data, deleted in reverse order */
    private static array $shared = [];

    private static string $run = '';

    /** @var list<string> setup ids of the test */
    private array $setups = [];

    /** @var list<string> product ids of the test (also deleted ones: their documents are removed) */
    private array $products = [];

    /** @var list<string> Store API context tokens of the test */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::createSharedData();
    }

    protected function tearDown(): void
    {
        try {
            $this->removeTestData();
        } finally {
            parent::tearDown();
        }
    }

    public static function tearDownAfterClass(): void
    {
        try {
            self::removeSharedData();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function staleChanges(): iterable
    {
        yield 'deleted (offline)' => ['deleted'];
        yield 'inactive' => ['inactive'];
        yield 'invisible in the sales channel' => ['invisible'];
        yield 'out of stock with the exclusion' => ['outOfStock'];
    }

    #[DataProvider('staleChanges')]
    public function testAProductChangedWhileTheIndexIsStaleIsNotRecommended(string $change): void
    {
        $setupId = $this->createSetup([['type' => 'sameManufacturer']], excludeOutOfStock: $change === 'outOfStock');
        $x = $this->createProduct(['categories' => [['id' => self::$ids['K']]], 'properties' => [['id' => self::$ids['RED']]]], 100.0);

        $before = $this->recommend($setupId);
        static::assertSame([$x, self::$ids['Y']], $before, 'precondition: X is recommended with an up-to-date index');

        static::withIndexFrozen(function () use ($change, $x): void {
            $this->change($change, $x);
        });

        $after = $this->recommend($setupId);
        static::assertTrue($this->recorder()->returned($x), 'the stale index still returns X as a candidate');
        static::assertSame([self::$ids['Y']], $after, 'X is not recommended, Y still is');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function indexedChanges(): iterable
    {
        yield 'new product' => ['new'];
        yield 'price' => ['price'];
        yield 'category' => ['category'];
        yield 'property' => ['property'];
    }

    #[DataProvider('indexedChanges')]
    public function testAChangeReachesRecommendationsTogetherWithTheListing(string $change): void
    {
        [$rules, $listingFilter] = match ($change) {
            'price' => [[['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 20]], ['min-price' => 80, 'max-price' => 120]],
            'property' => [[['type' => 'sharedProperty', 'propertyGroupId' => self::$ids['COLOUR']]], ['properties' => self::$ids['RED']]],
            default => [[['type' => 'sameCategory']], []],
        };
        $setupId = $this->createSetup($rules);
        $x = match ($change) {
            'new' => Uuid::randomHex(),
            'price' => $this->createProduct(['categories' => [['id' => self::$ids['K']]]], 200.0),
            'category' => $this->createProduct(['categories' => [['id' => self::$ids['K2']]]], 100.0),
            default => $this->createProduct(['categories' => [['id' => self::$ids['K']]]], 100.0),
        };
        $y = self::$ids['Y'];

        static::withIndexFrozen(function () use ($change, $x): void {
            match ($change) {
                'new' => $this->createProduct(['id' => $x, 'categories' => [['id' => self::$ids['K']]], 'properties' => [['id' => self::$ids['RED']]]], 100.0),
                'price' => $this->updateProduct($x, ['price' => self::price(90.0)]),
                'category' => $this->updateProduct($x, ['categories' => [['id' => self::$ids['K']]]]),
                default => $this->updateProduct($x, ['properties' => [['id' => self::$ids['RED']]]]),
            };
        });
        // MySQL has the change, only the index lacks it: the same recommendation on the database shows X
        static::assertSame([$x, $y], static::withCoreSearchOff(fn (): array => $this->recommendedIds($setupId)), 'before reindex: on MySQL the change is already there');

        $listing = $this->listing($listingFilter);
        $recommended = $this->recommend($setupId);
        static::assertContains($y, $listing, 'before reindex: the listing (OpenSearch) works');
        static::assertNotContains($x, $listing, 'before reindex: the listing lacks the change');
        static::assertSame([$y], $recommended, 'before reindex: the recommendations lack the change');

        static::reindex([$x]);

        $listing = $this->listing($listingFilter);
        static::assertContains($x, $listing, 'after reindex: the listing shows the change');
        static::assertContains($y, $listing);
        static::assertSame([$x, $y], $this->recommend($setupId), 'after reindex: the recommendations show it too');
    }

    /**
     * The element's recommendations for S (a new request; the recorder control asserted).
     *
     * @return list<string>
     */
    private function recommend(string $setupId): array
    {
        $recorder = $this->recorder();
        $recorder->reset();
        $ids = $this->recommendedIds($setupId);
        static::assertGreaterThanOrEqual(1, $recorder->count(), 'OpenSearch served the candidate search');

        return $ids;
    }

    /**
     * The element's recommendations for S in a new request, on whatever engine core uses.
     *
     * @return list<string>
     */
    private function recommendedIds(string $setupId): array
    {
        self::newRequest();
        $result = static::service(RecommendationService::class)->recommend(
            RecommendationRequest::forProduct($setupId, 'mn-recommendations', self::$ids['S']),
            $this->guestContext(),
        );

        return array_values(array_map('strval', $result->getProducts()->getIds()));
    }

    /**
     * Core's product listing of K through the Store API (OpenSearch with the switch on).
     *
     * @param array<string, scalar> $filter
     *
     * @return list<string>
     */
    private function listing(array $filter): array
    {
        self::newRequest();
        $accessKey = static::connection()->fetchOne('SELECT access_key FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        static::assertIsString($accessKey);
        $request = Request::create('/store-api/product-listing/' . self::$ids['K'], 'POST', [], [], [], [
            'HTTP_SW_ACCESS_KEY' => $accessKey,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['limit' => 100, ...$filter], \JSON_THROW_ON_ERROR));
        $response = static::kernel()->handle($request);
        $token = $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN);
        if (\is_string($token) && $token !== '') {
            $this->tokens[] = $token;
        }
        $elements = static::json($response)['elements'] ?? null;
        static::assertIsArray($elements);

        $ids = [];
        foreach ($elements as $element) {
            static::assertIsArray($element);
            $ids[] = (string) $element['id'];
        }

        return $ids;
    }

    private function change(string $change, string $productId): void
    {
        match ($change) {
            'deleted' => static::repository('product')->delete([['id' => $productId]], static::adminContext()),
            'inactive' => $this->updateProduct($productId, ['active' => false]),
            'outOfStock' => $this->updateProduct($productId, ['stock' => 0]),
            default => static::repository('product_visibility')->delete(array_map(
                static fn (mixed $id): array => ['id' => (string) $id],
                static::connection()->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM product_visibility WHERE product_id = :id', ['id' => Uuid::fromHexToBytes($productId)]),
            ), static::adminContext()),
        };
    }

    private function guestContext(): SalesChannelContext
    {
        return $this->salesChannelContext();
    }

    private static function newRequest(): void
    {
        static::resetRequestState();
        static::service(SetupLoader::class)->reset();
    }

    /**
     * A product of M (sales 50, X), deleted after the test.
     *
     * @param array<string, mixed> $data
     */
    private function createProduct(array $data, float $gross): string
    {
        $id = \is_string($data['id'] ?? null) ? $data['id'] : Uuid::randomHex();
        $this->products[] = $id;
        self::writeProduct([
            'productNumber' => 'MN-OSS-' . self::$run . '-' . strtoupper(substr($id, 0, 8)),
            'name' => 'MN-REC IT OS stale X',
            'manufacturerId' => self::$ids['M'],
            ...self::productDefaults($gross),
            ...$data,
            'id' => $id,
        ], 50);

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function updateProduct(string $id, array $data): void
    {
        static::repository('product')->update([['id' => $id, ...$data]], static::adminContext());
    }

    /**
     * Creates the product, sets its sales and updates its index document. Inside withIndexFrozen()
     * the index isn't updated (core's updater is off), so the product stays missing from it.
     *
     * @param array<string, mixed> $product with 'id'
     */
    private static function writeProduct(array $product, int $sales): void
    {
        static::repository('product')->create([$product], static::adminContext());
        $id = (string) $product['id'];
        // product.sales is write-protected without any allowed scope: core itself writes it with
        // SQL (as the perf seed does); only this suite's own row
        static::connection()->executeStatement(
            'UPDATE product SET sales = :sales WHERE id = :id AND version_id = :version',
            ['sales' => $sales, 'id' => Uuid::fromHexToBytes($id), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );
        static::reindex([$id]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function productDefaults(float $gross): array
    {
        return [
            'stock' => 10,
            'active' => true,
            'taxId' => self::$ids['TAX'],
            'price' => self::price($gross),
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function price(float $gross): array
    {
        return [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 4), 'linked' => false]];
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function createSetup(array $rules, bool $excludeOutOfStock = false): string
    {
        $id = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $id,
            'name' => 'MN-REC IT OpenSearch stale index',
            'type' => RuleBasedType::NAME,
            'config' => ['v' => 1, 'rules' => $rules],
            'maxProducts' => 20,
            'excludeOutOfStock' => $excludeOutOfStock,
            'active' => true,
        ]], static::adminContext());
        $this->setups[] = $id;

        return $id;
    }

    private function removeTestData(): void
    {
        $products = $this->products;
        $this->products = [];
        try {
            try {
                if ($this->setups !== []) {
                    static::repository('mn_recommendation_setup')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->setups), static::adminContext());
                }
            } finally {
                $this->setups = [];
                if ($this->tokens !== []) {
                    static::connection()->executeStatement('DELETE FROM cart WHERE token IN (:tokens)', ['tokens' => $this->tokens], ['tokens' => ArrayParameterType::STRING]);
                    static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE token IN (:tokens)', ['tokens' => $this->tokens], ['tokens' => ArrayParameterType::STRING]);
                }
                $this->tokens = [];
            }
        } finally {
            self::removeProducts($products);
        }
    }

    /**
     * Deletes the products (those still there), updates their index documents and checks that
     * neither rows nor documents are left.
     *
     * @param list<string> $productIds
     */
    private static function removeProducts(array $productIds): void
    {
        if ($productIds === []) {
            return;
        }
        try {
            $existing = static::connection()->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM product WHERE id IN (:ids)', ['ids' => Uuid::fromHexToBytesList($productIds)], ['ids' => ArrayParameterType::BINARY]);
            if ($existing !== []) {
                static::repository('product')->delete(array_map(static fn (mixed $id): array => ['id' => (string) $id], $existing), static::adminContext());
            }
        } finally {
            static::reindex($productIds);
            $rows = (int) static::connection()->fetchOne('SELECT COUNT(*) FROM product WHERE id IN (:ids)', ['ids' => Uuid::fromHexToBytesList($productIds)], ['ids' => ArrayParameterType::BINARY]);
            $documents = (int) (static::openSearchClient()->count([
                'index' => static::productIndexName(),
                'body' => ['query' => ['ids' => ['values' => $productIds]]],
            ])['count'] ?? -1);
            if ($rows !== 0 || $documents !== 0) {
                throw new \RuntimeException(\sprintf('Cleanup left %d product rows and %d index documents.', $rows, $documents));
            }
        }
    }

    private static function createSharedData(): void
    {
        if (self::$ids !== []) {
            return;
        }
        try {
            self::$run = strtoupper(substr(Uuid::randomHex(), 0, 8));
            $label = 'MN-REC IT OS stale ' . self::$run;
            $context = static::adminContext();
            $navigationId = static::connection()->fetchOne('SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
            $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax WHERE tax_rate = 19 ORDER BY position LIMIT 1') ?: static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
            static::assertIsString($navigationId);
            static::assertIsString($taxId);
            self::$ids['TAX'] = $taxId;

            $create = static function (string $entity, string $name, array $data) use ($context): void {
                $id = Uuid::randomHex();
                static::repository($entity)->create([['id' => $id, ...$data]], $context);
                self::$shared[] = [$entity, $id];
                self::$ids[$name] = $id;
            };
            $create('category', 'K', ['parentId' => $navigationId, 'name' => $label . ' K', 'active' => true]);
            $create('category', 'K2', ['parentId' => $navigationId, 'name' => $label . ' K2', 'active' => true]);
            $create('product_manufacturer', 'M', ['name' => $label]);
            $create('property_group', 'COLOUR', ['name' => $label . ' colour', 'filterable' => true]);
            self::$ids['RED'] = Uuid::randomHex();
            static::repository('property_group_option')->create([['id' => self::$ids['RED'], 'groupId' => self::$ids['COLOUR'], 'name' => $label . ' red']], $context);

            foreach (['S' => [100.0, 1], 'Y' => [95.0, 10]] as $name => [$gross, $sales]) {
                self::$ids[$name] = Uuid::randomHex();
                self::$shared[] = ['product', self::$ids[$name]];
                self::writeProduct([
                    'id' => self::$ids[$name],
                    'productNumber' => 'MN-OSS-' . self::$run . '-' . $name,
                    'name' => 'MN-REC IT OS stale ' . $name,
                    'manufacturerId' => self::$ids['M'],
                    'categories' => [['id' => self::$ids['K']]],
                    'properties' => [['id' => self::$ids['RED']]],
                    ...self::productDefaults($gross),
                ], $sales);
            }
            static::refreshIndex();
        } catch (\Throwable $exception) {
            self::removeSharedData();

            throw $exception;
        }
    }

    private static function removeSharedData(): void
    {
        $productIds = [];
        foreach (self::$shared as [$entity, $id]) {
            if ($entity === 'product') {
                $productIds[] = $id;
            }
        }
        $errors = [];
        try {
            foreach (array_reverse(self::$shared) as [$entity, $id]) {
                if ($entity === 'product') {
                    continue;
                }
                if ($entity === 'product_manufacturer' || $entity === 'property_group') {
                    // the products go first (and their documents)
                    try {
                        self::removeProducts($productIds);
                    } catch (\Throwable $exception) {
                        $errors[] = $exception->getMessage();
                    }
                    $productIds = [];
                }
                try {
                    static::repository($entity)->delete([['id' => $id]], static::adminContext());
                } catch (\Throwable $exception) {
                    $errors[] = $entity . ' ' . $id . ': ' . $exception->getMessage();
                }
            }
        } finally {
            self::$shared = [];
            self::$ids = [];
        }
        if ($errors !== []) {
            throw new \RuntimeException('Cleanup of the stale-index data failed: ' . implode('; ', $errors));
        }
    }
}
