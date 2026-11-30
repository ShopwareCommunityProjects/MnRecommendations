<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\CrossCutting;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Tests\Integration\Storefront\WidgetFakeType;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * FEAT-0001 R28 under FEAT-0002 (owner decision 2026-11-24, instead of a full
 * tests/perf run): saved compact box settings add no database query. Each
 * place is requested with its setting "not customised" (box settings null, the
 * state of every shop updated from the first release) and with compact image,
 * name and price; both must issue exactly the same number of queries.
 *
 * Counted with MySQL's session counter `Questions` on the shop's connection:
 * the in-process kernel and the test share that connection, so every
 * statement of the request is counted, whatever code issued it. Each state is
 * measured twice, each time after a warm-up request, and must be stable.
 *
 * Product pages go through the HTTP cache: every measured product page
 * request uses a product of its own (a cache miss, as the first request after
 * a change).
 *
 * testTimingIsRecorded is informational (median of 20 per state) and only runs
 * with MN_RECOMMENDATIONS_TIMING=1 (which also prints the query counts); run it
 * prod-like (APP_ENV=prod after cache:clear, no profiler) and read the table
 * it prints. Results: docs/performance.md, "FEAT-0002".
 */
class BoxSettingsQueryCountTest extends CrossCuttingTestCase
{
    private const COMPACT = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']];

    private const PLACEMENTS = [AutoRecentlyViewedPlacement::NAME, CartPlacement::NAME, OffcanvasCartPlacement::NAME, CheckoutPlacement::NAME];

    /** @var list<string> recommended products */
    private array $recommended = [];

    private string $inCart;

    /** @var array<string, string> layout per state, for product pages */
    private array $layouts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepPlacementSettings(self::PLACEMENTS, [static::salesChannelId()]);
        foreach (['A', 'B', 'C', 'D'] as $label) {
            $this->recommended[] = $this->createProduct(['name' => 'MN-REC T13 query count ' . $label]);
        }
        $this->inCart = $this->createProduct(['name' => 'MN-REC T13 query count in cart']);
    }

    public function testProductPageElement(): void
    {
        $this->assertSameQueryCount('product page element', $this->productPage(...));
    }

    public function testCart(): void
    {
        $setupId = $this->createSetup($this->recommended, 'MN-REC T13 heading');
        $this->addToCart($this->inCart);

        $this->assertSameQueryCount('cart', $this->placement(CartPlacement::NAME, $setupId, fn (): Response => $this->request('GET', static::storefrontUrl() . '/checkout/cart')));
    }

    public function testOffcanvasCart(): void
    {
        $setupId = $this->createSetup($this->recommended, 'MN-REC T13 heading');
        $this->addToCart($this->inCart);

        $this->assertSameQueryCount('off-canvas cart', $this->placement(OffcanvasCartPlacement::NAME, $setupId, fn (): Response => $this->request('GET', static::storefrontUrl() . '/checkout/offcanvas', xhr: true)));
    }

    public function testConfirm(): void
    {
        $setupId = $this->createSetup($this->recommended, 'MN-REC T13 heading');
        $this->login($this->createCustomer()['email']);
        $this->addToCart($this->inCart);

        $this->assertSameQueryCount('confirm', $this->placement(CheckoutPlacement::NAME, $setupId, fn (): Response => $this->request('GET', static::storefrontUrl() . '/checkout/confirm')));
    }

    public function testAutomaticBlockWidget(): void
    {
        $this->assertSameQueryCount('automatic block widget', $this->automaticBlockWidget());
    }

    /**
     * Informational: median server time of 20 requests per place and state.
     */
    public function testTimingIsRecorded(): void
    {
        if (getenv('MN_RECOMMENDATIONS_TIMING') !== '1') {
            static::markTestSkipped('Informational timing: set MN_RECOMMENDATIONS_TIMING=1 (prod-like: APP_ENV=prod after cache:clear).');
        }

        $rows = [];
        $rows[] = $this->timing('product page element', $this->productPage(...));
        $rows[] = $this->timing('automatic block widget', $this->automaticBlockWidget());

        $setupId = $this->createSetup($this->recommended, 'MN-REC T13 heading');
        $this->addToCart($this->inCart);
        $rows[] = $this->timing('cart', $this->placement(CartPlacement::NAME, $setupId, fn (): Response => $this->request('GET', static::storefrontUrl() . '/checkout/cart')));
        $rows[] = $this->timing('off-canvas cart', $this->placement(OffcanvasCartPlacement::NAME, $setupId, fn (): Response => $this->request('GET', static::storefrontUrl() . '/checkout/offcanvas', xhr: true)));
        $this->login($this->createCustomer()['email']);
        $this->addToCart($this->inCart);
        $rows[] = $this->timing('confirm', $this->placement(CheckoutPlacement::NAME, $setupId, fn (): Response => $this->request('GET', static::storefrontUrl() . '/checkout/confirm')));

        $report = \sprintf("\nBox settings timing (median of 20, ms; APP_ENV=%s)\n%-24s %10s %10s %8s\n", (string) getenv('APP_ENV'), 'place', 'not set', 'compact', 'delta');
        foreach ($rows as [$place, $without, $with]) {
            $report .= \sprintf("%-24s %10.1f %10.1f %+8.1f\n", $place, $without, $with, $with - $without);
        }
        fwrite(\STDERR, $report);
        static::assertCount(5, $rows);
    }

    // ---- places ---------------------------------------------------------------------

    /**
     * A product page with the element, rendered into the page. Every call
     * creates a product of its own (outside the measured request), so the
     * page never comes from the HTTP cache.
     *
     * @return \Closure(): Response
     */
    private function productPage(bool $compact): \Closure
    {
        if ($this->layouts === []) {
            $setupId = $this->createSetup($this->recommended, 'MN-REC T13 heading', WidgetFakeType::DIRECT_NAME);
            $this->layouts = [
                'without' => $this->createLayout($setupId, null),
                'with' => $this->createLayout($setupId, self::COMPACT),
            ];
        }
        $host = $this->createProduct(['name' => 'MN-REC T13 query count host', 'cmsPageId' => $this->layouts[$compact ? 'with' : 'without']]);

        return fn (): Response => $this->measured(fn (): Response => $this->request('GET', static::storefrontUrl() . '/detail/' . $host));
    }

    /**
     * A placement shown with the setup; its row has box settings null or
     * compact (written only when the state changes, outside the measured request).
     *
     * @param \Closure(): Response $request
     *
     * @return \Closure(bool): (\Closure(): Response)
     */
    private function placement(string $placement, string $setupId, \Closure $request): \Closure
    {
        $current = null;

        return function (bool $compact) use ($placement, $setupId, $request, &$current): \Closure {
            if ($current !== $compact) {
                $this->setPlacementRow($placement, $setupId, $compact);
                $current = $compact;
            }

            return fn (): Response => $this->measured($request);
        };
    }

    /**
     * @return \Closure(bool): (\Closure(): Response)
     */
    private function automaticBlockWidget(): \Closure
    {
        $setupId = $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC T13 recently viewed',
            'type' => 'recentlyViewed',
            'maxProducts' => 8,
            'active' => true,
        ]);
        $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        foreach ($this->recommended as $productId) {
            $record = $this->request('POST', static::storefrontUrl() . '/mn-recommendations/recently-viewed', ['productId' => $productId], xhr: true);
            static::assertSame(Response::HTTP_NO_CONTENT, $record->getStatusCode(), 'recorded');
            usleep(2000);
        }
        $url = static::storefrontUrl() . '/widgets/mn-recommendations?' . http_build_query([
            'placement' => AutoRecentlyViewedPlacement::NAME,
            'productId' => $this->inCart,
        ]);

        return $this->placement(AutoRecentlyViewedPlacement::NAME, $setupId, fn (): Response => $this->request('GET', $url, xhr: true));
    }

    // ---- measuring ------------------------------------------------------------------

    /**
     * Not customised, compact, not customised, compact: a warm-up request after
     * each switch, then one counted request.
     *
     * @param \Closure(bool): (\Closure(): Response) $place prepares the state and returns its request
     */
    private function assertSameQueryCount(string $label, \Closure $place): void
    {
        $counts = ['without' => [], 'with' => []];
        foreach ([false, true, false, true] as $compact) {
            $warmUp = $place($compact);
            self::settleCacheInvalidations();
            $this->assertState($label, $warmUp(), $compact);
            $request = $place($compact);
            self::settleCacheInvalidations();
            $overhead = $this->counterOverhead();
            $before = $this->questions();
            $response = $request();
            $counts[$compact ? 'with' : 'without'][] = $this->questions() - $before - $overhead;
            $this->assertState($label, $response, $compact);
        }

        if (getenv('MN_RECOMMENDATIONS_TIMING') === '1') {
            fwrite(\STDERR, \sprintf("\n%s: queries not customised %s, compact %s", $label, implode('/', $counts['without']), implode('/', $counts['with'])));
        }
        static::assertGreaterThan(0, $counts['without'][0], $label . ': queries counted');
        static::assertSame($counts['without'][0], $counts['without'][1], $label . ': stable count without box settings');
        static::assertSame($counts['with'][0], $counts['with'][1], $label . ': stable count with box settings');
        static::assertSame($counts['without'][0], $counts['with'][0], $label . ': compact box settings add no query');
    }

    /**
     * @param \Closure(bool): (\Closure(): Response) $place
     *
     * @return array{string, float, float}
     */
    private function timing(string $label, \Closure $place): array
    {
        $medians = [];
        foreach ([false, true] as $compact) {
            $place($compact)();
            $place($compact)();
            $times = [];
            for ($i = 0; $i < 20; ++$i) {
                $request = $place($compact);
                $start = hrtime(true);
                $response = $request();
                $times[] = (hrtime(true) - $start) / 1e6;
                $this->assertState($label, $response, $compact);
            }
            sort($times);
            $medians[] = ($times[9] + $times[10]) / 2;
        }

        return [$label, $medians[0], $medians[1]];
    }

    /**
     * The request shows recommendations, compact exactly in the compact state.
     */
    private function assertState(string $label, Response $response, bool $compact): void
    {
        $html = (string) $response->getContent();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $label . ': ' . substr(strip_tags($html), 0, 300));
        static::assertStringContainsString('data-mn-recommendation-product="' . $this->recommended[0] . '"', $html, $label . ': recommendations shown');
        static::assertSame($compact, str_contains($html, 'mn-recommendations-compact'), $label . ': compact boxes ' . ($compact ? 'shown' : 'not shown'));
    }

    /**
     * Follows a redirect (product pages) inside the measured request.
     *
     * @param \Closure(): Response $request
     */
    private function measured(\Closure $request): Response
    {
        $response = $request();
        if ($response->isRedirection()) {
            $location = (string) $response->headers->get('Location');
            $response = $this->request('GET', str_starts_with($location, 'http') ? $location : self::origin(static::storefrontUrl()) . $location);
        }

        return $response;
    }

    /**
     * Waits until every cache invalidation made so far is visible to the next
     * request. Symfony's TagAwareAdapter (Shopware's object cache) trusts the
     * tag versions it read within the last 0.15 s (knownTagVersionsTtl). With
     * immediate invalidation (APP_ENV=test, as in CI: `delay_enabled: false`)
     * a request right after a write (the placement row, a new product, the
     * warm-up's own writes) reloads invalidated caches or not depending on
     * timing: in the first public CI run two identical rounds of the same
     * request differed by up to 15 queries. Waiting longer than that lifetime before the
     * warm-up and before the counted request makes the count deterministic;
     * with delayed invalidation (dev and prod default) nothing changes.
     */
    private static function settleCacheInvalidations(): void
    {
        usleep(200_000);
    }

    private function questions(): int
    {
        $row = static::connection()->fetchAssociative("SHOW SESSION STATUS LIKE 'Questions'");
        static::assertIsArray($row);

        return (int) $row['Value'];
    }

    /**
     * Statements the counter itself adds between two readings.
     */
    private function counterOverhead(): int
    {
        $first = $this->questions();

        return $this->questions() - $first;
    }

    // ---- data -----------------------------------------------------------------------

    private function setPlacementRow(string $placement, string $setupId, bool $compact): void
    {
        $existing = static::connection()->fetchOne(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
            ['placement' => $placement, 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::repository('mn_recommendation_placement_setting')->upsert([[
            'id' => \is_string($existing) ? $existing : Uuid::randomHex(),
            'placement' => $placement,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $setupId,
            'active' => true,
            'boxSettings' => $compact ? self::COMPACT : null,
        ]], static::adminContext());
    }

    /**
     * @param array<string, mixed>|null $boxSettings
     */
    private function createLayout(string $setupId, ?array $boxSettings): string
    {
        static::assertSame([], BoxSettings::validate($boxSettings));

        return $this->create('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC T13 query count layout',
            'sections' => [[
                'type' => 'default',
                'position' => 0,
                'sizingMode' => 'boxed',
                'blocks' => [[
                    'type' => 'mn-recommendations',
                    'position' => 0,
                    'sectionPosition' => 'main',
                    'slots' => [[
                        'type' => RecommendationsCmsElementResolver::TYPE,
                        'slot' => 'recommendations',
                        'config' => [
                            'source' => ['source' => 'static', 'value' => 'fixed'],
                            'setupId' => ['source' => 'static', 'value' => $setupId],
                            // as the administration stores an untouched element (value null)
                            'boxSettings' => ['source' => 'static', 'value' => $boxSettings],
                        ],
                    ]],
                ]],
            ]],
        ]);
    }
}
