<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\OpenSearch;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Tests\Integration\StoreApi\StoreApiTestTrait;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntitySearcherSearchEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 *
 * FEAT-0009 R6 (amended 2026-11-27), architecture section 7: a response in
 * which an OpenSearch failure emptied a rule-based placement carries
 * `no-store` (core's `_noStore` request attribute, set by
 * ResponseCacheGuard), so it is never stored in the HTTP cache and the next
 * request after recovery shows products.
 *
 * The failure: a listener on ElasticsearchEntitySearcherSearchEvent throws for
 * searches titled RuleBasedType::CANDIDATES_TITLE only, so core's own searches
 * are untouched. Core's searcher rethrows it (throw = 1), the plugin's breaker
 * opens without fallback and the placement is empty. With throw = 0 core falls
 * back to the database, the placement keeps its products and nothing is marked
 * (Open question 18), so this suite needs throw = 1: it skips otherwise and
 * fails with MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1.
 *
 * Each case requests the same URL twice: during the failure (no rule-based
 * items for the element's marker, `Cache-Control` with `no-store`, the
 * listener fired), then healthy (the element's products, no `no-store`). The
 * healthy run is the control on the same page and checks that the breaker
 * resets between requests. In-process kernel()->handle() never goes through
 * Shopware's HttpCacheKernel, so nothing is ever stored here; the proof that
 * an outage response isn't stored and the next request after recovery shows
 * products is T13's live check.
 *
 * Architecture Risk 12: the header is asserted on the in-process response,
 * not only the request attribute. Core's CacheResponseSubscriber adds
 * `no-store` for `_noStore` with the HTTP cache on or off, as long as the
 * request has a sales channel context; in tier-app's dev kernel the product
 * page otherwise answers `no-cache, private` (the profiler's session), and the
 * healthy control proves that nothing else adds `no-store`.
 *
 * Data: a manufacturer of its own, a source product S with a product layout
 * holding a fixed rule-based element ("same manufacturer"), candidates C1 and
 * C2 (distinct sales), visible in the base storefront channel and, for the
 * Store API case, a throwaway headless channel. Deleted afterwards, the index
 * updated for them.
 */
class OutageCacheTest extends OpenSearchTestCase
{
    use StoreApiTestTrait;

    /** the placement name of the Shopping Experiences element in the markup */
    private const ELEMENT_PLACEMENT = 'mn-recommendations';

    private bool $prepared = false;

    /** @var list<array{string, string}> [entity, id] created by this test, deleted products first, then in reverse order */
    private array $owned = [];

    /** @var list<string> */
    private array $productIds = [];

    private string $manufacturerId;

    private string $source;

    /** @var list<string> C1, C2: best seller first */
    private array $candidates;

    private string $setupId;

    private ?\Closure $failure = null;

    /** rule-based candidate searches the failure listener made fail */
    private int $failedSearches = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $throws = static::kernel()->getEnvironment() === 'test'
            || filter_var(static::container()->getParameter('elasticsearch.throw_exception'), \FILTER_VALIDATE_BOOL);
        if (!$throws) {
            $reason = 'core falls back to the database on OpenSearch errors (SHOPWARE_ES_THROW_EXCEPTION=0), so no placement is emptied; run with tests/opensearch/switch.sh on --throw=1';
            if (getenv(self::REQUIRED_ENV) === '1') {
                static::fail('OutageCacheTest needs throw = 1 (' . self::REQUIRED_ENV . '=1): ' . $reason);
            }
            static::markTestSkipped($reason . '.');
        }
    }

    protected function tearDown(): void
    {
        try {
            $this->healOpenSearch();
        } finally {
            try {
                $this->removeFixtures();
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testAStorefrontProductPageWithAnOutageEmptiedElementIsNotStored(): void
    {
        $this->createCatalogue();
        $url = '/detail/' . $this->source . '?mnOutageCache=' . Uuid::randomHex();

        $this->failOpenSearch();
        $during = $this->productPage($url);
        static::assertGreaterThanOrEqual(1, $this->failedSearches, 'precondition: the rule-based candidate search reached OpenSearch and failed');
        static::assertSame([], $this->elementProductIds((string) $during->getContent()), 'during the failure the element shows no rule-based products');
        static::assertTrue(self::noStore($during), 'during the failure the page is not stored (Cache-Control: ' . $during->headers->get('Cache-Control') . ')');

        $this->healOpenSearch();
        $after = $this->productPage($url);
        static::assertSame($this->candidates, $this->elementProductIds((string) $after->getContent()), 'healthy (same URL, after recovery): the element shows its products');
        static::assertFalse(self::noStore($after), 'healthy: no no-store (nothing else marks the page) (Cache-Control: ' . $after->headers->get('Cache-Control') . ')');
    }

    public function testAStoreApiProductResponseWithAnOutageEmptiedElementIsNotStored(): void
    {
        $this->createCatalogue();
        $channel = $this->createHeadlessChannel();
        $this->makeVisibleIn($channel, $this->productIds);
        static::reindex($this->productIds);

        $this->failOpenSearch();
        $during = $this->storeApi($channel, 'POST', '/store-api/product/' . $this->source);
        static::assertGreaterThanOrEqual(1, $this->failedSearches, 'precondition: the rule-based candidate search reached OpenSearch and failed');
        static::assertSame([], self::apiElementProductIds(static::json($during), $this->setupId), 'during the failure the element carries no item of the setup');
        static::assertTrue(self::noStore($during), 'during the failure the response is not stored (Cache-Control: ' . $during->headers->get('Cache-Control') . ')');

        $this->healOpenSearch();
        $after = $this->storeApi($channel, 'POST', '/store-api/product/' . $this->source);
        static::assertSame($this->candidates, self::apiElementProductIds(static::json($after), $this->setupId), 'healthy (after recovery): the element carries its products');
        static::assertFalse(self::noStore($after), 'healthy: no no-store (Cache-Control: ' . $after->headers->get('Cache-Control') . ')');
    }

    // ---- the failure ----------------------------------------------------------------------

    private function failOpenSearch(): void
    {
        $this->failedSearches = 0;
        $this->failure = function (ElasticsearchEntitySearcherSearchEvent $event): void {
            if ($event->getCriteria()->getTitle() === RuleBasedType::CANDIDATES_TITLE) {
                ++$this->failedSearches;

                throw new \RuntimeException('OutageCacheTest: simulated OpenSearch failure');
            }
        };
        self::eventDispatcher()->addListener(ElasticsearchEntitySearcherSearchEvent::class, $this->failure);
    }

    private function healOpenSearch(): void
    {
        if ($this->failure !== null) {
            self::eventDispatcher()->removeListener(ElasticsearchEntitySearcherSearchEvent::class, $this->failure);
            $this->failure = null;
        }
    }

    private static function noStore(Response $response): bool
    {
        return str_contains((string) $response->headers->get('Cache-Control'), 'no-store');
    }

    // ---- requests -------------------------------------------------------------------------

    /**
     * The product page without a session (as a cacheable page is requested), following the
     * redirect to the SEO URL; fresh per-request services, as in production.
     */
    private function productPage(string $url): Response
    {
        $query = (string) parse_url($url, \PHP_URL_QUERY);
        $response = $this->storefrontRequest($url);
        for ($i = 0; $i < 3 && $response->isRedirection(); ++$i) {
            $path = (string) parse_url((string) $response->headers->get('Location'), \PHP_URL_PATH);
            $response = $this->storefrontRequest($path . '?' . $query);
        }
        static::assertSame(200, $response->getStatusCode(), 'the page renders (' . substr(strip_tags((string) $response->getContent()), 0, 500) . ')');

        return $response;
    }

    private function storefrontRequest(string $pathAndQuery): Response
    {
        static::resetRequestState();
        static::service(SetupLoader::class)->reset();

        return static::kernel()->handle(Request::create($this->storefrontUrl() . $pathAndQuery));
    }

    private function storefrontUrl(): string
    {
        $url = static::connection()->fetchOne(
            'SELECT url FROM sales_channel_domain WHERE sales_channel_id = :id ORDER BY created_at LIMIT 1',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertIsString($url, 'the sales channel has a domain');

        return rtrim($url, '/');
    }

    /**
     * Product ids the element shows from this test's setup (recommendations.html.twig's item attributes).
     *
     * @return list<string>
     */
    private function elementProductIds(string $html): array
    {
        preg_match_all(
            '/data-mn-recommendation-setup="' . $this->setupId . '"\s+data-mn-recommendation-placement="' . self::ELEMENT_PLACEMENT . '"\s+data-mn-recommendation-type="' . RuleBasedType::NAME . '"\s+data-mn-recommendation-product="([0-9a-f]{32})"/',
            $html,
            $matches,
        );
        if ($matches[1] === [] && str_contains($html, 'data-mn-recommendation-product=') && str_contains($html, $this->setupId)) {
            static::fail('Items of the setup are in the page but the attribute pattern no longer matches recommendations.html.twig: update OutageCacheTest::elementProductIds().');
        }

        return array_values(array_unique($matches[1]));
    }

    /**
     * Product ids of the setup's item in the `mn-recommendations` slot of a Store API product response.
     *
     * @param array<mixed> $data
     *
     * @return list<string>
     */
    private static function apiElementProductIds(array $data, string $setupId): array
    {
        $page = $data['product']['cmsPage'] ?? null;
        static::assertIsArray($page, 'the response has the product\'s CMS page');
        $slotFound = false;
        $ids = [];
        foreach (\is_array($page['sections'] ?? null) ? $page['sections'] : [] as $section) {
            foreach (\is_array($section['blocks'] ?? null) ? $section['blocks'] : [] as $block) {
                foreach (\is_array($block['slots'] ?? null) ? $block['slots'] : [] as $slot) {
                    if (!\is_array($slot) || ($slot['type'] ?? null) !== RecommendationsCmsElementResolver::TYPE) {
                        continue;
                    }
                    $slotFound = true;
                    $items = $slot['data']['items'] ?? null;
                    static::assertIsArray($items, 'the element has items');
                    foreach ($items as $item) {
                        if (!\is_array($item) || ($item['setupId'] ?? null) !== $setupId) {
                            continue;
                        }
                        foreach (\is_array($item['recommendation']['products'] ?? null) ? $item['recommendation']['products'] : [] as $product) {
                            static::assertIsArray($product);
                            static::assertIsString($product['id'] ?? null);
                            $ids[] = $product['id'];
                        }
                    }
                }
            }
        }
        static::assertTrue($slotFound, 'the CMS page has the mn-recommendations slot');

        return $ids;
    }

    // ---- data -----------------------------------------------------------------------------

    private function createCatalogue(): void
    {
        $this->prepared = true;
        $this->manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC OS outage cache']);
        $this->setupId = $this->own('mn_recommendation_setup', [
            'name' => 'MN-REC OS outage cache',
            'type' => RuleBasedType::NAME,
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'maxProducts' => 8,
            'active' => true,
        ]);
        $layoutId = $this->own('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC OS outage cache layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => [[
                'type' => 'mn-recommendations',
                'position' => 0,
                'sectionPosition' => 'main',
                'slots' => [['type' => RecommendationsCmsElementResolver::TYPE, 'slot' => 'recommendations', 'config' => [
                    'source' => ['source' => 'static', 'value' => 'fixed'],
                    'presentation' => ['source' => 'static', 'value' => 'stacked'],
                    'setupId' => ['source' => 'static', 'value' => $this->setupId],
                ]]],
            ]]]],
        ]);
        $this->source = $this->createProduct('S', 5, $layoutId);
        $this->candidates = [$this->createProduct('C1', 30), $this->createProduct('C2', 20)];
        static::reindex($this->productIds);
    }

    private function createProduct(string $label, int $sales, ?string $layoutId = null): string
    {
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($taxId);
        $id = Uuid::randomHex();
        static::repository('product')->create([[
            'id' => $id,
            'productNumber' => 'MNRECOC' . strtoupper(substr($id, 0, 12)) . $label,
            'name' => 'MN-REC OS outage cache ' . $label,
            'stock' => 10,
            'active' => true,
            'taxId' => $taxId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => 16.8, 'linked' => true]],
            'manufacturerId' => $this->manufacturerId,
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            ...($layoutId !== null ? ['cmsPageId' => $layoutId] : []),
        ]], static::adminContext());
        $this->owned[] = ['product', $id];
        $this->productIds[] = $id;
        // `sales` is write-protected in the DAL; createCatalogue() reindexes afterwards
        static::connection()->executeStatement('UPDATE product SET sales = :sales WHERE id = :id', ['sales' => $sales, 'id' => Uuid::fromHexToBytes($id)]);

        return $id;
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
     * Deletes everything the test created, each step even when an earlier one failed (the first
     * failure is rethrown), and updates the index for the deleted products.
     */
    private function removeFixtures(): void
    {
        if (!$this->prepared) {
            return;
        }
        $this->prepared = false;

        $steps = [
            'headless channel' => function (): void {
                $this->tearDownStoreApi();
            },
            'owned entities' => function (): void {
                // products first (a layout can't be deleted while a product uses it), then the rest in reverse order
                $owned = array_reverse($this->owned);
                usort($owned, static fn (array $a, array $b): int => ($b[0] === 'product') <=> ($a[0] === 'product'));
                $this->owned = [];
                $failure = null;
                foreach ($owned as [$entity, $id]) {
                    try {
                        static::repository($entity)->delete([['id' => $id]], static::adminContext());
                    } catch (\Throwable $e) {
                        $failure ??= $e;
                    }
                }
                if ($failure !== null) {
                    throw $failure;
                }
            },
            'index' => function (): void {
                $productIds = $this->productIds;
                $this->productIds = [];
                static::reindex($productIds);
            },
        ];

        $failure = null;
        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $failure ??= new \RuntimeException('OutageCacheTest cleanup of ' . $name . ' failed: ' . $e->getMessage(), 0, $e);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private static function eventDispatcher(): EventDispatcherInterface
    {
        $dispatcher = static::container()->get('event_dispatcher');
        static::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
