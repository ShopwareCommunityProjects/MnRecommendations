<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\OpenSearch;

use Doctrine\DBAL\ArrayParameterType;
use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Tests\Integration\StoreApi\StoreApiTestTrait;
use Mn\Recommendations\Type\AlsoBought\AlsoBoughtType;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Telemetry\Metrics\MeterProvider;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Kernel;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelEntityIdSearchResultLoadedEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * FEAT-0009 R1 and R2: every surface that can show rule-based recommendations
 * gets its candidates from OpenSearch while core searches products in
 * OpenSearch, and core's own switch alone moves them to the database.
 *
 * One data-provider case per surface (R1): the fixed setup (element on a
 * product page), the assigned setup, assigned tabs, the cart, the off-canvas
 * cart, the checkout confirm page, the example extension's placement (skipped
 * without the example plugin), the "also bought" fallback (a source without
 * co-purchase pairs), and the Store API setup, placement (`cart`) and
 * assigned routes. Each case runs the surface twice, as two requests:
 *   - "on": the surface shows exactly the rule-based candidates of the test
 *     data (positive control: rendered by the setup of this test, type
 *     `ruleBased`), and every rule-based candidate search of the request was
 *     served by OpenSearch (CandidateSearchRecorder), at least one;
 *   - "off", inside withCoreSearchOff() (core's switch, R2 at kernel level):
 *     the same products in the same order, at least one candidate search ran
 *     (so the page was really rendered again, not taken from a cache) and
 *     OpenSearch served none of them.
 * Cached pages: the real guard is the "off" run's check that at least one
 * candidate search ran. Storefront product pages are requested without a
 * session and each run uses its own query parameter; that only matters in
 * prod-mode runs, where Shopware's HTTP cache stores the pages. In tier-app's
 * dev kernel they are `no-cache, private` (the profiler starts a session).
 *
 * R2 with core's real configuration: testCoresConfigurationSwitchAloneSendsTheSearchesToTheDatabase
 * boots a second kernel from the shop's configuration with only
 * SHOPWARE_ES_ENABLED=0 (OpenSearch keeps running and indexing), as a
 * shop operator switches core's storefront product search off. The Store API
 * cart placement then searches the database, with the same products. The
 * plugin has no setting of its own (config.xml holds only the statistics
 * switch); T8 checks the same switch on the whole cart page.
 *
 * "Above the footer" (autoRecentlyViewed) isn't a surface here: it only
 * allows recently viewed, so it never shows rule-based recommendations
 * (architecture question 5, removed from R1 by the owner).
 *
 * Data: one manufacturer and category of its own, a source product S and the
 * candidates C1 to C3 (distinct sales, so the order doesn't depend on
 * tie-breaks), all visible in the base storefront channel (and in a throwaway
 * headless channel for the Store API cases). The setup's rules are "same
 * manufacturer" and "same category". The placement rows `cart`,
 * `offcanvasCart` and `checkout` of the base channel are kept aside and
 * restored. Everything is deleted afterwards and the index updated for the
 * deleted products (reindex()).
 *
 * Run it inside the shop slot with tests/opensearch/switch.sh on (see
 * tests/opensearch/README.md); it skips without OpenSearch and fails with
 * MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1.
 */
class SurfacesTest extends OpenSearchTestCase
{
    use StoreApiTestTrait;

    private const EXAMPLE_PLACEMENT = 'exampleCheckoutFinish';

    private const STOREFRONT_PLACEMENTS = [CartPlacement::NAME, OffcanvasCartPlacement::NAME, CheckoutPlacement::NAME];

    /** the placement name of the Shopping Experiences element in the markup */
    private const ELEMENT_PLACEMENT = 'mn-recommendations';

    /** SalesChannelEntityIdSearchResultLoadedEvent's name for products: every candidate search, on either engine */
    private const ID_SEARCH_EVENT = 'sales_channel.product.id.search.result.loaded';

    private const CUSTOMER_PASSWORD = 'shopware-ci-t5-os';

    /** Set once fixtures are created, so tearDown has something to clean up. */
    private bool $prepared = false;

    /** @var list<array{string, string}> [entity, id] created by this test, deleted in reverse order */
    private array $owned = [];

    /** @var list<string> product ids created by this test (reindexed after their deletion) */
    private array $productIds = [];

    /** @var list<array<string, mixed>>|null placement rows of the base channel kept aside */
    private ?array $keptPlacementRows = null;

    /** @var list<Session> storefront sessions; their carts and contexts are deleted */
    private array $sessions = [];

    private ?string $customerId = null;

    /** @var array{id: string, accessKey: string, languageId: string, germanLanguageId: string|null}|null */
    private ?array $channel = null;

    private ?string $storefrontUrl = null;

    /** the cart token of the Store API placement case (reused by the configured kernel) */
    private ?string $apiToken = null;

    private string $manufacturerId;

    private string $categoryId;

    private string $source;

    /** @var list<string> C1, C2, C3: best seller first */
    private array $candidates;

    private string $setupId;

    /** rule-based candidate searches of the current run, on either engine (see countCandidateSearches()) */
    private int $candidateSearches = 0;

    private ?\Closure $searchCounter = null;

    protected function tearDown(): void
    {
        try {
            $this->stopCountingCandidateSearches(self::eventDispatcher());
        } finally {
            try {
                $this->removeFixtures();
            } finally {
                parent::tearDown();
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function surfaces(): iterable
    {
        yield 'fixed setup (element on a product page)' => ['fixed'];
        yield 'assigned setup' => ['assigned'];
        yield 'assigned tabs' => ['tabs'];
        yield 'cart' => ['cart'];
        yield 'off-canvas cart' => ['offcanvas'];
        yield 'checkout confirm' => ['checkout'];
        yield 'example placement' => ['example'];
        yield 'also-bought fallback' => ['alsoBoughtFallback'];
        yield 'Store API setup route' => ['apiSetup'];
        yield 'Store API placement route (cart)' => ['apiPlacement'];
        yield 'Store API assigned route' => ['apiAssigned'];
    }

    #[DataProvider('surfaces')]
    public function testTheSurfaceSearchesInOpenSearchAndCoresSwitchMovesItToTheDatabase(string $surface): void
    {
        if ($surface === 'example' && !static::service(PlacementRegistry::class)->has(self::EXAMPLE_PLACEMENT)) {
            static::markTestSkipped('The example plugin MnRecommendationsExample is not installed (placement ' . self::EXAMPLE_PLACEMENT . ' not registered); see CLAUDE.md, "Example plugin".');
        }
        $this->createCatalogue();
        $run = $this->prepareSurface($surface);

        $on = $this->observe(self::eventDispatcher(), static fn (): array => $run('on'));
        static::assertSame($this->candidates, array_values(array_unique($on['ids'])), $surface . ': the surface shows the rule-based candidates of the test data (' . json_encode($on) . ')');
        static::assertGreaterThanOrEqual(1, $on['openSearch'], $surface . ': OpenSearch served the candidate search (R1)');
        static::assertSame($on['all'], $on['openSearch'], $surface . ': every rule-based candidate search of the request came from OpenSearch (R1)');

        $off = static::withCoreSearchOff(fn (): array => $this->observe(self::eventDispatcher(), static fn (): array => $run('off')));
        static::assertGreaterThanOrEqual(1, $off['all'], $surface . ', core\'s search off: the candidate search ran again (no cached page)');
        static::assertSame(0, $off['openSearch'], $surface . ', core\'s search off: no candidate search reached OpenSearch (R2)');
        static::assertSame($on['ids'], $off['ids'], $surface . ', core\'s search off: the same products in the same order from the database');
    }

    /**
     * R2 through core's real configuration: a kernel booted from the shop's
     * configuration with SHOPWARE_ES_ENABLED=0 (indexing and OpenSearch stay
     * on) runs the Store API cart placement on the database. The first run
     * in the test kernel (switch on) is the positive control.
     */
    public function testCoresConfigurationSwitchAloneSendsTheSearchesToTheDatabase(): void
    {
        $this->createCatalogue();
        $request = $this->prepareSurface('apiPlacement');

        $on = $this->observe(self::eventDispatcher(), static fn (): array => $request('on'));
        static::assertSame($this->candidates, $on['ids']);
        static::assertGreaterThanOrEqual(1, $on['openSearch'], 'with core\'s switch on, OpenSearch serves the candidate search');
        static::assertSame($on['all'], $on['openSearch']);

        $off = $this->inKernelWithEnv(['SHOPWARE_ES_ENABLED' => '0'], function (KernelInterface $kernel): array {
            $helper = $kernel->getContainer()->get(ElasticsearchHelper::class);
            static::assertInstanceOf(ElasticsearchHelper::class, $helper);
            $aware = new Criteria();
            $aware->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
            static::assertFalse($helper->allowSearch(static::service(ProductDefinition::class), Context::createDefaultContext(), $aware), 'the configured kernel has core\'s product search off');
            static::assertTrue($helper->allowIndexing(), 'OpenSearch itself stays enabled in the shop (indexing on)');

            $dispatcher = $kernel->getContainer()->get('event_dispatcher');
            static::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

            return $this->observe($dispatcher, fn (): array => $this->apiPlacementIds($kernel, 'off'));
        });
        static::assertGreaterThanOrEqual(1, $off['all'], 'SHOPWARE_ES_ENABLED=0: the candidate search ran');
        static::assertSame(0, $off['openSearch'], 'SHOPWARE_ES_ENABLED=0: no candidate search reached OpenSearch (R2)');
        static::assertSame($on['ids'], $off['ids'], 'SHOPWARE_ES_ENABLED=0: the same products from the database');
    }

    /**
     * The recorder counts only searches with the rule-based candidate title
     * (the cross-task convention; the harness's `candidateQueries` uses the same value).
     */
    public function testTheRecorderFiltersOnTheRuleBasedCandidateTitle(): void
    {
        static::assertSame(RuleBasedType::CANDIDATES_TITLE, CandidateSearchRecorder::title());
        static::assertSame('mn-recommendations::rule-based::candidates', RuleBasedType::CANDIDATES_TITLE, 'the title keeps its value (perf harness, SQL query counting)');
    }

    // ---- runs ---------------------------------------------------------------------------

    /**
     * Runs one request of a surface and records which engine served its
     * rule-based candidate searches.
     *
     * @param callable(): list<string> $run returns the shown product ids
     *
     * @return array{ids: list<string>, openSearch: int, all: int}
     */
    private function observe(EventDispatcherInterface $dispatcher, callable $run): array
    {
        static::resetRequestState();
        $recorder = new CandidateSearchRecorder($dispatcher);
        $recorder->start();
        $this->countCandidateSearches($dispatcher);
        try {
            $ids = $run();
        } finally {
            $recorder->stop();
            $this->stopCountingCandidateSearches($dispatcher);
        }

        return ['ids' => $ids, 'openSearch' => $recorder->count(), 'all' => $this->candidateSearches];
    }

    /**
     * Counts every rule-based candidate search of the product repository,
     * whichever engine served it (the event fires after MySQL and OpenSearch searches alike).
     */
    private function countCandidateSearches(EventDispatcherInterface $dispatcher): void
    {
        $this->candidateSearches = 0;
        $this->searchCounter = function (SalesChannelEntityIdSearchResultLoadedEvent $event): void {
            if ($event->getResult()->getCriteria()->getTitle() === RuleBasedType::CANDIDATES_TITLE) {
                ++$this->candidateSearches;
            }
        };
        $dispatcher->addListener(self::ID_SEARCH_EVENT, $this->searchCounter);
    }

    private function stopCountingCandidateSearches(EventDispatcherInterface $dispatcher): void
    {
        if ($this->searchCounter !== null) {
            $dispatcher->removeListener(self::ID_SEARCH_EVENT, $this->searchCounter);
            $this->searchCounter = null;
        }
    }

    /**
     * Sets up the surface and returns its request: given the run's label, it
     * returns the product ids the surface shows from this test's setups, in order.
     *
     * @return \Closure(string): list<string>
     */
    private function prepareSurface(string $surface): \Closure
    {
        switch ($surface) {
            case 'fixed':
                $this->useLayout($this->source, $this->createLayout('fixed', 'stacked', $this->setupId));

                return fn (string $run): array => $this->elementIds($this->productPage($this->source, $run), false);

            case 'assigned':
                $this->assign($this->source, [$this->setupId]);
                $this->useLayout($this->source, $this->createLayout('assigned', 'stacked'));

                return fn (string $run): array => $this->elementIds($this->productPage($this->source, $run), false);

            case 'tabs':
                $second = $this->ruleBasedSetup('MN-REC OS tab two', [['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 50, 'percentAbove' => 50]]);
                $this->assign($this->source, [$this->setupId, $second]);
                $this->useLayout($this->source, $this->createLayout('assigned', 'tabs'));

                return fn (string $run): array => $this->elementIds($this->productPage($this->source, $run), true, $second);

            case 'cart':
            case 'offcanvas':
                $placement = $surface === 'cart' ? CartPlacement::NAME : OffcanvasCartPlacement::NAME;
                $this->keepPlacementRows();
                $this->setPlacement($placement);
                $session = $this->storefrontSession(false);

                return fn (string $run): array => $this->placementIds(
                    $this->html($this->storefrontRequest($session, $surface === 'cart' ? '/checkout/cart' : '/checkout/offcanvas', xhr: $surface === 'offcanvas')),
                    $placement,
                );

            case 'checkout':
                $this->keepPlacementRows();
                $this->setPlacement(CheckoutPlacement::NAME);
                $session = $this->storefrontSession(true);

                return fn (string $run): array => $this->placementIds($this->html($this->storefrontRequest($session, '/checkout/confirm')), CheckoutPlacement::NAME);

            case 'example':
                $channel = $this->headlessChannel();
                $this->own('mn_recommendation_placement_setting', ['placement' => self::EXAMPLE_PLACEMENT, 'salesChannelId' => $channel['id'], 'setupId' => $this->setupId, 'active' => true]);

                return fn (string $run): array => $this->apiIds(
                    $this->storeApi($channel, 'POST', '/store-api/mn-recommendations/placement/' . self::EXAMPLE_PLACEMENT, ['sourceProductIds' => [$this->source]]),
                    self::EXAMPLE_PLACEMENT,
                );

            case 'alsoBoughtFallback':
                $channel = $this->headlessChannel();
                // S has no co-purchase pairs (a new product): the type fills from the rule-based setup assigned to S
                $alsoBought = $this->own('mn_recommendation_setup', ['name' => 'MN-REC OS also bought', 'type' => AlsoBoughtType::NAME, 'maxProducts' => 8, 'active' => true]);
                $this->assign($this->source, [$this->setupId]);

                return fn (string $run): array => $this->apiIds(
                    $this->storeApi($channel, 'POST', '/store-api/mn-recommendations/setup/' . $alsoBought, ['productId' => $this->source]),
                    null,
                    $alsoBought,
                );

            case 'apiSetup':
                $channel = $this->headlessChannel();

                return fn (string $run): array => $this->apiIds(
                    $this->storeApi($channel, 'POST', '/store-api/mn-recommendations/setup/' . $this->setupId, ['productId' => $this->source]),
                    null,
                );

            case 'apiPlacement':
                $channel = $this->headlessChannel();
                $this->own('mn_recommendation_placement_setting', ['placement' => CartPlacement::NAME, 'salesChannelId' => $channel['id'], 'setupId' => $this->setupId, 'active' => true]);
                $token = static::contextToken($this->storeApi($channel, 'GET', '/store-api/checkout/cart'));
                $this->fillStoreApiCart($channel, $token, [$this->source]);
                $this->apiToken = $token;

                return fn (string $run): array => $this->apiIds(
                    $this->storeApi($channel, 'POST', '/store-api/mn-recommendations/placement/' . CartPlacement::NAME, [], $token),
                    CartPlacement::NAME,
                );

            case 'apiAssigned':
                $channel = $this->headlessChannel();
                $this->assign($this->source, [$this->setupId]);

                return function (string $run) use ($channel): array {
                    $data = static::json($this->storeApi($channel, 'POST', '/store-api/mn-recommendations/product/' . $this->source . '/assigned'));
                    static::assertIsArray($data['recommendations'] ?? null);
                    $ids = [];
                    foreach ($data['recommendations'] as $recommendation) {
                        static::assertIsArray($recommendation);
                        if (($recommendation['setupId'] ?? null) === $this->setupId) {
                            $ids = self::productIdsOf($recommendation);
                        }
                    }

                    return $ids;
                };
        }

        static::fail('unknown surface ' . $surface);
    }

    /**
     * The Store API cart placement through another kernel (same channel and cart as the apiPlacement case).
     *
     * @return list<string>
     */
    private function apiPlacementIds(KernelInterface $kernel, string $run): array
    {
        static::assertNotNull($this->channel);
        static::assertNotNull($this->apiToken);
        $request = Request::create('/store-api/mn-recommendations/placement/' . CartPlacement::NAME, 'POST', [], [], [], [
            'HTTP_SW_ACCESS_KEY' => $this->channel['accessKey'],
            'HTTP_' . strtoupper(str_replace('-', '_', PlatformRequest::HEADER_CONTEXT_TOKEN)) => $this->apiToken,
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
        ], '{}');

        return $this->apiIds($kernel->handle($request), CartPlacement::NAME);
    }

    /**
     * Runs $callable with a second kernel booted from the shop's configuration
     * with these environment variables changed (as a shop operator sets them in
     * .env.local). The variables are restored afterwards.
     *
     * A second kernel touches process-wide statics: its constructor and
     * shutdown() set and null Kernel::$connection (restored to the test
     * kernel's connection), Framework::boot() binds MeterProvider to the second
     * container (bound back to the test kernel's container, otherwise it points
     * at a dead container for the rest of the process), and it registers the
     * feature flags and sets CacheValueCompressor::$compress/$compressMethod and
     * Feature::$emitDeprecations from its parameters, which equal the test
     * kernel's (same environment and configuration), so they are left as they are.
     *
     * @template T
     *
     * @param array<string, string> $env
     * @param callable(KernelInterface): T $callable
     *
     * @return T
     */
    private function inKernelWithEnv(array $env, callable $callable): mixed
    {
        $previous = [];
        foreach ($env as $name => $value) {
            $previous[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv($name . '=' . $value);
        }
        /** @var KernelInterface|null $kernel */
        $kernel = null;
        try {
            $shopwareDir = getenv('SHOPWARE_DIR') ?: \dirname(__DIR__, 6);
            $classLoader = require $shopwareDir . '/vendor/autoload.php';
            // the test kernel's connection: Kernel keeps it in a static property
            $created = KernelFactory::create(environment: static::kernel()->getEnvironment(), debug: false, classLoader: $classLoader, connection: static::connection());
            static::assertInstanceOf(KernelInterface::class, $created);
            $kernel = $created;
            $kernel->boot();

            return $callable($kernel);
        } finally {
            try {
                $kernel?->shutdown();
            } finally {
                // shutdown() forgets the static connection; the test kernel keeps using it
                (new \ReflectionProperty(Kernel::class, 'connection'))->setValue(null, static::connection());
                // Framework::boot() of the second kernel bound the meter to its container
                MeterProvider::bindMeter(static::container());
                foreach ($previous as $name => [$envValue, $serverValue, $getenvValue]) {
                    if ($envValue === null) {
                        unset($_ENV[$name]);
                    } else {
                        $_ENV[$name] = $envValue;
                    }
                    if ($serverValue === null) {
                        unset($_SERVER[$name]);
                    } else {
                        $_SERVER[$name] = $serverValue;
                    }
                    putenv($getenvValue === false ? $name : $name . '=' . $getenvValue);
                }
            }
        }
    }

    // ---- reading the surfaces ------------------------------------------------------------

    /**
     * Product ids shown by the element on a product page, from this test's setups.
     *
     * @return list<string>
     */
    private function elementIds(string $html, bool $tabs, ?string $secondSetup = null): array
    {
        if ($tabs) {
            static::assertStringContainsString('data-mn-recommendation-tabs="true"', $html, 'the assigned setups are shown as tabs');
        } else {
            static::assertStringNotContainsString('data-mn-recommendation-tabs="true"', $html);
        }
        $items = self::items($html, self::ELEMENT_PLACEMENT);
        $ids = [];
        $setups = [];
        foreach ($items as $item) {
            if ($item['setup'] === $this->setupId || $item['setup'] === $secondSetup) {
                $ids[] = $item['product'];
                $setups[$item['setup']][] = $item['product'];
            }
        }
        if ($secondSetup !== null) {
            static::assertSame([$this->setupId, $secondSetup], array_keys($setups), 'both tabs show their rule-based products, in assignment order');
            foreach ($setups as $setupId => $tabIds) {
                // both setups match C1 to C3 (same manufacturer and category; same manufacturer and price ±50 %)
                static::assertSame($this->candidates, $tabIds, 'tab of setup ' . $setupId . ': its rule-based candidates');
            }
        }

        return $ids;
    }

    /**
     * Product ids a storefront placement shows from this test's setup.
     *
     * @return list<string>
     */
    private function placementIds(string $html, string $placement): array
    {
        $ids = [];
        foreach (self::items($html, $placement) as $item) {
            if ($item['setup'] === $this->setupId) {
                $ids[] = $item['product'];
            }
        }

        return $ids;
    }

    /**
     * The recommendation items in storefront markup (recommendations.html.twig) of a placement, type ruleBased.
     *
     * @return list<array{setup: string, product: string}>
     */
    private static function items(string $html, string $placement): array
    {
        preg_match_all(
            '/data-mn-recommendation-setup="([0-9a-f]{32})"\s+data-mn-recommendation-placement="' . preg_quote($placement, '/') . '"\s+data-mn-recommendation-type="([^"]*)"\s+data-mn-recommendation-product="([0-9a-f]{32})"/',
            $html,
            $matches,
            \PREG_SET_ORDER,
        );
        if ($matches === [] && str_contains($html, 'data-mn-recommendation-product=')) {
            static::fail('Recommendation items are in the page but the attribute pattern (setup, placement, type, product, in this order) no longer matches recommendations.html.twig: update SurfacesTest::items().');
        }
        $items = [];
        foreach ($matches as $match) {
            if ($match[2] === RuleBasedType::NAME || $match[2] === AlsoBoughtType::NAME) {
                $items[] = ['setup' => $match[1], 'product' => $match[3]];
            }
        }

        return $items;
    }

    /**
     * Product ids of a Store API recommendation response, checking it comes from this test's setup.
     *
     * @return list<string>
     */
    private function apiIds(Response $response, ?string $placement, ?string $setupId = null): array
    {
        $data = static::json($response);
        if ($placement !== null) {
            static::assertSame($placement, $data['placement'] ?? null);
        }
        static::assertSame($setupId ?? $this->setupId, $data['setupId'] ?? null, 'the response comes from the test\'s setup');

        return self::productIdsOf($data);
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<string>
     */
    private static function productIdsOf(array $data): array
    {
        static::assertIsArray($data['products'] ?? null);
        $ids = [];
        foreach ($data['products'] as $product) {
            static::assertIsArray($product);
            static::assertIsString($product['id'] ?? null);
            $ids[] = $product['id'];
        }

        return $ids;
    }

    // ---- storefront -----------------------------------------------------------------------

    /**
     * The product page, rendered for this run: the run's own query parameter keeps
     * Shopware's HTTP cache from answering with the page of the other run.
     */
    private function productPage(string $productId, string $run): string
    {
        $query = ['mnOpenSearchRun' => $run . '-' . Uuid::randomHex()];
        // without a session, like CachedPageTest: the page may go into Shopware's HTTP cache
        $response = $this->storefrontRequest(null, '/detail/' . $productId, 'GET', $query);
        for ($i = 0; $i < 3 && $response->isRedirection(); ++$i) {
            $location = (string) $response->headers->get('Location');
            $path = (string) parse_url($location, \PHP_URL_PATH);
            $response = $this->storefrontRequest(null, $path, 'GET', $query);
        }

        return $this->html($response);
    }

    /**
     * A shopper's session with S in the cart; logged in as a customer of its own for the confirm page.
     */
    private function storefrontSession(bool $loggedIn): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $this->sessions[] = $session;
        if ($loggedIn) {
            $email = $this->createCustomer();
            $login = $this->storefrontRequest($session, '/account/login', 'POST', ['username' => $email, 'password' => self::CUSTOMER_PASSWORD]);
            static::assertLessThan(400, $login->getStatusCode(), 'login');
        }
        $response = $this->storefrontRequest($session, '/checkout/line-item/add', 'POST', [
            'redirectTo' => 'frontend.checkout.cart.page',
            'lineItems' => [$this->source => ['id' => $this->source, 'referencedId' => $this->source, 'type' => 'product', 'quantity' => 1]],
        ]);
        static::assertLessThan(400, $response->getStatusCode(), 'add to cart');

        return $session;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function storefrontRequest(?Session $session, string $path, string $method = 'GET', array $parameters = [], bool $xhr = false): Response
    {
        // fresh services per request, as in production (kernel->handle() doesn't reset them)
        static::resetRequestState();
        static::service(PlacementSettings::class)->reset();
        static::service(SetupLoader::class)->reset();
        static::service(AssignmentResolver::class)->reset();

        $request = Request::create($this->storefrontUrl() . $path, $method, $parameters, [], [], $xhr ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []);
        if ($session !== null) {
            $request->setSession($session);
        }

        return static::kernel()->handle($request);
    }

    private function html(Response $response): string
    {
        $content = (string) $response->getContent();
        static::assertSame(200, $response->getStatusCode(), substr(strip_tags($content), 0, 1000));

        return $content;
    }

    private function storefrontUrl(): string
    {
        if ($this->storefrontUrl === null) {
            $url = static::connection()->fetchOne(
                'SELECT url FROM sales_channel_domain WHERE sales_channel_id = :id ORDER BY created_at LIMIT 1',
                ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
            );
            static::assertIsString($url, 'the sales channel has a domain');
            $this->storefrontUrl = rtrim($url, '/');
        }

        return $this->storefrontUrl;
    }

    // ---- data -------------------------------------------------------------------------------

    /**
     * S and C1 to C3 (manufacturer and category of their own, distinct sales), the
     * rule-based setup, and an up-to-date index for them.
     */
    private function createCatalogue(): void
    {
        $this->prepared = true;
        $this->manufacturerId = $this->own('product_manufacturer', ['name' => 'MN-REC OS surfaces']);
        // the same-category rule uses the source's main category in the channel: a category of the channel's
        // navigation tree (the headless channel shares it), visible in the menu: before 6.7.16 Shopware never
        // picks a hidden category as a product's SEO category, so the rule would find nothing on 6.7.14
        $navigationId = static::connection()->fetchOne(
            'SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertIsString($navigationId);
        $this->categoryId = $this->own('category', ['name' => 'MN-REC OS surfaces', 'parentId' => $navigationId, 'active' => true, 'visible' => true]);
        $this->source = $this->createProduct('S', 5);
        $this->candidates = [$this->createProduct('C1', 30), $this->createProduct('C2', 20), $this->createProduct('C3', 10)];
        $this->setupId = $this->ruleBasedSetup('MN-REC OS surfaces', [['type' => 'sameManufacturer'], ['type' => 'sameCategory']]);
        static::reindex($this->productIds);
    }

    private function createProduct(string $label, int $sales): string
    {
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($taxId);
        $id = Uuid::randomHex();
        // letters and digits only: no punctuation tie-break differences between the engines (question 1)
        $number = 'MNRECOS' . strtoupper(substr($id, 0, 12)) . $label;
        $data = [
            'id' => $id,
            'productNumber' => $number,
            'name' => 'MN-REC OS surfaces ' . $label,
            'stock' => 10,
            'active' => true,
            'taxId' => $taxId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => 16.8, 'linked' => true]],
            'manufacturerId' => $this->manufacturerId,
            'categories' => [['id' => $this->categoryId]],
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ];
        static::repository('product')->create([$data], static::adminContext());
        $this->owned[] = ['product', $id];
        $this->productIds[] = $id;
        // `sales` is write-protected in the DAL (core's order updater writes it with SQL, as the perf seed does);
        // createCatalogue() reindexes afterwards, so the index has the value too
        static::connection()->executeStatement('UPDATE product SET sales = :sales WHERE id = :id', ['sales' => $sales, 'id' => Uuid::fromHexToBytes($id)]);

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function ruleBasedSetup(string $name, array $rules): string
    {
        return $this->own('mn_recommendation_setup', [
            'name' => $name,
            'type' => RuleBasedType::NAME,
            'config' => ['v' => 1, 'rules' => $rules],
            'maxProducts' => 8,
            'active' => true,
            'heading' => $name,
        ]);
    }

    /**
     * @param list<string> $setupIds
     */
    private function assign(string $productId, array $setupIds): void
    {
        foreach ($setupIds as $position => $setupId) {
            $this->own('mn_recommendation_product_assignment', ['productId' => $productId, 'setupId' => $setupId, 'position' => $position]);
        }
    }

    private function createLayout(string $source, string $presentation, ?string $setupId = null): string
    {
        return $this->own('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC OS surfaces layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => [[
                'type' => 'mn-recommendations',
                'position' => 0,
                'sectionPosition' => 'main',
                'slots' => [['type' => RecommendationsCmsElementResolver::TYPE, 'slot' => 'recommendations', 'config' => [
                    'source' => ['source' => 'static', 'value' => $source],
                    'presentation' => ['source' => 'static', 'value' => $presentation],
                    'setupId' => ['source' => 'static', 'value' => $setupId],
                ]]],
            ]]]],
        ]);
    }

    private function useLayout(string $productId, string $layoutId): void
    {
        static::repository('product')->update([['id' => $productId, 'cmsPageId' => $layoutId]], static::adminContext());
    }

    /**
     * A throwaway headless channel in which the test's products are visible (deleted by tearDownStoreApi()).
     *
     * @return array{id: string, accessKey: string, languageId: string, germanLanguageId: string|null}
     */
    private function headlessChannel(): array
    {
        $channel = $this->channel = $this->createHeadlessChannel();
        $this->makeVisibleIn($channel, $this->productIds);
        static::reindex($this->productIds);

        return $channel;
    }

    private function setPlacement(string $placement): void
    {
        static::repository('mn_recommendation_placement_setting')->create([[
            'id' => Uuid::randomHex(),
            'placement' => $placement,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $this->setupId,
            'active' => true,
        ]], static::adminContext());
    }

    /**
     * Keeps the base channel's rows of the storefront placements aside (restored in tearDown).
     */
    private function keepPlacementRows(): void
    {
        $this->keptPlacementRows = static::connection()->fetchAllAssociative(
            'SELECT * FROM mn_recommendation_placement_setting WHERE placement IN (:placements) AND sales_channel_id = :channel',
            ['placements' => self::STOREFRONT_PLACEMENTS, 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
            ['placements' => ArrayParameterType::STRING],
        );
        $this->deleteStorefrontPlacementRows();
    }

    private function deleteStorefrontPlacementRows(): void
    {
        $ids = static::connection()->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement IN (:placements) AND sales_channel_id = :channel',
            ['placements' => self::STOREFRONT_PLACEMENTS, 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
            ['placements' => ArrayParameterType::STRING],
        );
        if ($ids !== []) {
            // through the DAL, so cached pages are invalidated
            static::repository('mn_recommendation_placement_setting')->delete(array_map(static fn (mixed $id): array => ['id' => (string) $id], $ids), static::adminContext());
        }
    }

    /**
     * A customer of the base channel for this test only.
     *
     * @return string the email address
     */
    private function createCustomer(): string
    {
        $channel = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(country_id)) country_id, LOWER(HEX(customer_group_id)) customer_group_id FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertIsArray($channel);
        $salutationId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        static::assertIsString($salutationId);
        // older 6.7 releases still require a default payment method on the customer (as tests/ci/seed.php)
        $payment = static::service(CustomerDefinition::class)->getField('defaultPaymentMethodId') !== null
            ? ['defaultPaymentMethodId' => static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1')]
            : [];

        $this->customerId = Uuid::randomHex();
        $addressId = Uuid::randomHex();
        $email = 'mn-recommendations-t5-os-' . $this->customerId . '@example.com';
        $address = ['salutationId' => $salutationId, 'firstName' => 'OpenSearch', 'lastName' => 'Surfaces', 'street' => 'Teststraße 1', 'zipcode' => '10115', 'city' => 'Berlin', 'countryId' => $channel['country_id']];
        static::repository('customer')->create([[
            'id' => $this->customerId,
            'salesChannelId' => static::salesChannelId(),
            'groupId' => $channel['customer_group_id'],
            'customerNumber' => 'MN-REC-T5-OS-' . $this->customerId,
            'salutationId' => $salutationId,
            'firstName' => 'OpenSearch',
            'lastName' => 'Surfaces',
            'email' => $email,
            'password' => self::CUSTOMER_PASSWORD,
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [['id' => $addressId, ...$address]],
            ...$payment,
        ]], static::adminContext());

        return $email;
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
     * Deletes everything the test created, each step even when an earlier one failed
     * (the first failure is rethrown), and updates the index for the deleted products.
     */
    private function removeFixtures(): void
    {
        if (!$this->prepared) {
            return;
        }
        $this->prepared = false;

        $steps = [
            'placement rows' => function (): void {
                $kept = $this->keptPlacementRows;
                if ($kept === null) {
                    return;
                }
                $this->deleteStorefrontPlacementRows();
                foreach ($kept as $row) {
                    $setupId = $row['setup_id'] ?? null;
                    $setupExists = \is_string($setupId) && static::connection()->fetchOne('SELECT 1 FROM mn_recommendation_setup WHERE id = :id', ['id' => $setupId]) !== false;
                    $boxSettings = \is_string($row['box_settings'] ?? null) && $row['box_settings'] !== '' ? json_decode($row['box_settings'], true, 512, \JSON_THROW_ON_ERROR) : null;
                    static::repository('mn_recommendation_placement_setting')->upsert([[
                        'id' => Uuid::fromBytesToHex((string) $row['id']),
                        'placement' => (string) $row['placement'],
                        'salesChannelId' => Uuid::fromBytesToHex((string) $row['sales_channel_id']),
                        'setupId' => $setupExists ? Uuid::fromBytesToHex((string) $setupId) : null,
                        'active' => (bool) $row['active'],
                        'boxSettings' => \is_array($boxSettings) ? $boxSettings : null,
                    ]], static::adminContext());
                }
                $this->keptPlacementRows = null;
            },
            'storefront carts and the customer' => function (): void {
                $tokens = array_values(array_filter(array_map(static fn (Session $session): mixed => $session->get('sw-context-token'), $this->sessions), 'is_string'));
                $this->sessions = [];
                if ($tokens !== []) {
                    static::connection()->executeStatement('DELETE FROM cart WHERE token IN (:tokens)', ['tokens' => $tokens], ['tokens' => ArrayParameterType::STRING]);
                    static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE token IN (:tokens)', ['tokens' => $tokens], ['tokens' => ArrayParameterType::STRING]);
                }
                if ($this->customerId !== null) {
                    $customer = ['id' => Uuid::fromHexToBytes($this->customerId)];
                    static::connection()->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', $customer);
                    static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE customer_id = :id', $customer);
                    static::repository('customer')->delete([['id' => $this->customerId]], static::adminContext());
                    $this->customerId = null;
                }
            },
            'headless channel' => function (): void {
                $this->channel = null;
                $this->apiToken = null;
                $this->tearDownStoreApi();
            },
            'owned entities' => function (): void {
                // products first (a product's layout can't be deleted while the product uses it), then the rest in reverse order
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
                $failure ??= new \RuntimeException('SurfacesTest cleanup of ' . $name . ' failed: ' . $e->getMessage(), 0, $e);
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
