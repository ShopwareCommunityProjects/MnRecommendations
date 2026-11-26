<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\RecommendationPlacementInterface;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Tests\Integration\Storefront\StorefrontTestCase;
use Mn\Recommendations\Tests\Integration\Storefront\WidgetFakeType;
use Mn\Recommendations\Tests\Support\StoreApiGuide\GuideComparator;
use Mn\Recommendations\Tests\Support\StoreApiGuide\GuideParser;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Response;

/**
 * FEAT-0008 R20: runs every example of the Store API guide
 * (docs/store-api.md, `mn-example` markers) in the kernel against its own
 * fixtures in a throwaway headless channel, and compares each response with
 * the documented one (GuideComparator, architecture.md section 8).
 *
 * Every example needs an entry in fixtures(): a guide example without one
 * fails, so a new example is never skipped silently. The examples run in
 * document order; the consent examples rely on that (give, withdraw, read on
 * one token).
 *
 * Fixtures:
 * - setup S (a test type returning two products R1 and R2), with an English
 *   and a German heading, assigned to product H; H's layout has one
 *   `mn-recommendations` element (assigned, tabs, box settings) as its first
 *   section, block and slot;
 * - the `cart` placement with S and box settings; a placement registered by
 *   this test (`placement-of-another-extension` doesn't depend on the
 *   example plugin) with S and without box settings;
 * - product C for the cart, the click and the order; a registered customer
 *   for the order; counting on.
 *
 * Field types alone can't show that a 204 request did what the guide says,
 * or that a documented value is right; some examples have checks:
 * `events-report` reads the daily totals (so a renamed request field
 * fails), `recently-viewed-clear` reads the list again,
 * `attribution-order` checks that the order line of C was attributed to S
 * and `cart` (mn_recommendation_order_line_origin), and the German heading
 * and the consent examples compare their values with the documented ones.
 * Daily totals and origins go with the channel and its orders.
 *
 * MN_RECOMMENDATIONS_GUIDE=<path> checks another copy of the guide (used to
 * prove the check fails on a renamed field).
 *
 * @phpstan-import-type HeadlessChannel from StoreApiTestTrait
 * @phpstan-import-type GuideExample from GuideParser
 */
class GuideExamplesTest extends StorefrontTestCase
{
    use StoreApiTestTrait;

    private const TEST_PLACEMENT = 'mnRecommendationsGuideTest';

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const BOX_SETTINGS = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'addToCart']];

    /** @var array<string, RecommendationPlacementInterface>|null the registry's placements before the test */
    private ?array $registeredPlacements = null;

    protected function tearDown(): void
    {
        try {
            if ($this->registeredPlacements !== null) {
                (new \ReflectionProperty(PlacementRegistry::class, 'placements'))->setValue(static::service(PlacementRegistry::class), $this->registeredPlacements);
                $this->registeredPlacements = null;
            }
        } finally {
            try {
                $this->tearDownStoreApi();
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testEveryExampleOfTheGuideMatchesTheApi(): void
    {
        $path = getenv('MN_RECOMMENDATIONS_GUIDE') ?: \dirname(__DIR__, 3) . '/docs/store-api.md';
        $markdown = file_get_contents($path);
        static::assertIsString($markdown, 'the guide ' . $path);
        $examples = GuideParser::parse($markdown);
        $markers = GuideParser::countExampleMarkers($markdown);
        static::assertNotSame(0, $markers);

        $channel = $this->createHeadlessChannel(withGerman: true);
        \assert($channel['germanLanguageId'] !== null);
        $fixtures = $this->fixtures($channel);
        $comparator = new GuideComparator();

        $differences = [];
        $ran = 0;
        foreach ($examples as $example) {
            $name = $example['name'];
            if (!isset($fixtures[$name])) {
                $differences[] = $name . ': no fixture in GuideExamplesTest::fixtures()';

                continue;
            }
            [$prepare, $check] = $fixtures[$name] + [1 => null];
            $request = GuideParser::request($example, $prepare());
            $response = $this->send($channel, $request);
            ++$ran;

            $content = (string) $response->getContent();
            $actual = $content === '' ? null : json_decode($content, true);
            foreach ($comparator->compare($example['status'], $example['response'], $example['hasResponseBody'], $response->getStatusCode(), $actual, $content !== '') as $difference) {
                $differences[] = $name . ': ' . $difference;
            }
            if ($check !== null && $response->getStatusCode() < 300) {
                foreach ($check($actual, $example) as $difference) {
                    $differences[] = $name . ': ' . $difference;
                }
            }
        }

        fwrite(\STDERR, \sprintf("GuideExamplesTest: ran %d examples, %d mn-example markers in %s\n", $ran, $markers, $path));
        static::assertSame([], $differences, 'the guide and the API disagree');
        static::assertSame($markers, $ran, 'every marked example ran');
    }

    /**
     * Per example name: a function that prepares the shop and returns the
     * placeholder values, and optionally a check that returns differences
     * (given the decoded response and the example). The checks cover what
     * field types can't: the effect of 204 requests (their request fields),
     * and the values the guide's text relies on.
     *
     * @param HeadlessChannel $channel
     *
     * @return array<string, array{0: \Closure(): array<string, string>, 1?: \Closure(mixed, GuideExample): list<string>}>
     */
    private function fixtures(array $channel): array
    {
        static::service(SystemConfigService::class)->set(TrackingConventions::CONFIG_KEY, true, $channel['id']);
        \assert($channel['germanLanguageId'] !== null);

        $recommended = [$this->apiProduct($channel), $this->apiProduct($channel)];
        $cartProduct = $this->apiProduct($channel);
        $setup = $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC guide examples',
            'type' => WidgetFakeType::DIRECT_NAME,
            'config' => ['v' => 1, 'ids' => $recommended],
            'maxProducts' => 8,
            'active' => true,
            'translations' => [
                Defaults::LANGUAGE_SYSTEM => ['heading' => 'Goes well with'],
                $channel['germanLanguageId'] => ['heading' => 'Passt dazu'],
            ],
        ]);
        $host = $this->apiProduct($channel, ['cmsPageId' => $this->productLayout()]);
        $this->create('mn_recommendation_product_assignment', ['productId' => $host, 'setupId' => $setup, 'position' => 0]);

        $this->registerTestPlacement();
        foreach ([CartPlacement::NAME => self::BOX_SETTINGS, self::TEST_PLACEMENT => null] as $placement => $boxSettings) {
            // placement rows go with the channel
            static::repository('mn_recommendation_placement_setting')->create([[
                'id' => Uuid::randomHex(),
                'placement' => $placement,
                'salesChannelId' => $channel['id'],
                'setupId' => $setup,
                'active' => true,
                'boxSettings' => $boxSettings,
            ]], static::adminContext());
        }

        $guest = $this->newToken($channel);
        $base = [
            'accessKey' => $channel['accessKey'],
            'contextToken' => $guest,
            'languageId' => $channel['germanLanguageId'],
            'setupId' => $setup,
            'productId' => $host,
            'placement' => self::TEST_PLACEMENT,
        ];

        $cartToken = $this->newToken($channel);
        $this->fillStoreApiCart($channel, $cartToken, [$cartProduct]);
        $recentlyViewedToken = $this->newToken($channel);
        $consentToken = $this->newToken($channel);
        $customerToken = $this->storeApiLogin($channel, $this->createStoreApiCustomer($channel));
        $sameAsDocumented = static fn (array $keys): \Closure => static fn (mixed $actual, array $example): array => self::sameValues($actual, $example['response'], $keys);

        return [
            'setup-for-product' => [static fn (): array => $base],
            'placement-cart' => [static fn (): array => [...$base, 'contextToken' => $cartToken]],
            'placement-cart-empty' => [fn (): array => [...$base, 'contextToken' => $this->newToken($channel)]],
            'placement-of-another-extension' => [static fn (): array => [...$base, 'productId' => $cartProduct]],
            'assigned-setups' => [static fn (): array => $base],
            'element-on-product-page' => [static fn (): array => $base],
            'setup-heading-in-german' => [static fn (): array => $base, $sameAsDocumented(['heading'])],
            'recently-viewed-record' => [function () use ($channel, $base, $recentlyViewedToken, $recommended): array {
                $this->consent($channel, $recentlyViewedToken, ['recentlyViewed' => true]);

                return [...$base, 'contextToken' => $recentlyViewedToken, 'productId' => $recommended[0]];
            }],
            // R1 was recorded: read with another current product, so the list isn't empty
            'recently-viewed-read' => [static fn (): array => [...$base, 'contextToken' => $recentlyViewedToken, 'productId' => $recommended[1]]],
            'recently-viewed-clear' => [
                static fn (): array => [...$base, 'contextToken' => $recentlyViewedToken],
                fn (): array => $this->recentlyViewedOf($channel, $recentlyViewedToken) === [] ? [] : ['the list is not empty after the clear'],
            ],
            'consent-give' => [static fn (): array => [...$base, 'contextToken' => $consentToken], $sameAsDocumented(['recentlyViewed', 'statistics'])],
            'consent-withdraw' => [function () use ($channel, $base, $consentToken): array {
                // statistics consent before the withdrawal, independent of consent-give
                $this->consent($channel, $consentToken, ['statistics' => true]);

                return [...$base, 'contextToken' => $consentToken];
            }, $sameAsDocumented(['recentlyViewed', 'statistics'])],
            'consent-read' => [static fn (): array => [...$base, 'contextToken' => $consentToken], $sameAsDocumented(['recentlyViewed', 'statistics'])],
            'events-report' => [
                static fn (): array => [...$base, 'productId' => $recommended[0]],
                // the guide's report: impression and click in `cart`, impression of the element on a product page
                static fn (): array => self::dailyStatDifferences($channel, $setup, [
                    ['cart', '', 1, 1, 0],
                    ['mn-recommendations', 'product', 1, 0, 0],
                ]),
            ],
            'attribution-click' => [static fn (): array => [...$base, 'contextToken' => $customerToken, 'productId' => $cartProduct]],
            'attribution-order' => [
                function () use ($channel, $base, $customerToken, $cartProduct): array {
                    $this->fillStoreApiCart($channel, $customerToken, [$cartProduct]);

                    return [...$base, 'contextToken' => $customerToken];
                },
                static fn (mixed $order): array => self::attributionDifferences($order, $cartProduct, $setup),
            ],
            'error-invalid-id' => [static fn (): array => $base],
            'error-placement-not-found' => [static fn (): array => $base],
            'error-product-not-found' => [static fn (): array => $base],
            'error-consent-not-boolean' => [fn (): array => [...$base, 'contextToken' => $this->newToken($channel)]],
        ];
    }

    /**
     * The request as the guide writes it, with a browser user agent (the
     * events route drops bot reports, and the guide asks frontends to forward
     * the shopper's).
     *
     * @param HeadlessChannel $channel
     * @param array{method: string, path: string, headers: array<string, string>, body: string|null} $request
     */
    private function send(array $channel, array $request): Response
    {
        $headers = ['user-agent' => self::BROWSER];
        foreach ($request['headers'] as $name => $value) {
            if ($name !== 'content-type') {
                $headers[$name] = $value;
            }
        }
        $body = null;
        if ($request['body'] !== null) {
            $body = json_decode($request['body'], true, 512, \JSON_THROW_ON_ERROR);
            static::assertIsArray($body, 'the example body is a JSON object');
            /** @var array<string, mixed> $body */
        }

        return $this->storeApi($channel, $request['method'], $request['path'], $body, headers: $headers);
    }

    /**
     * The given fields of the response must have the documented values.
     *
     * @param array<array-key, mixed> $keys field names
     *
     * @return list<string>
     */
    private static function sameValues(mixed $actual, mixed $documented, array $keys): array
    {
        $differences = [];
        foreach ($keys as $key) {
            \assert(\is_string($key));
            $actualValue = \is_array($actual) ? ($actual[$key] ?? null) : null;
            $documentedValue = \is_array($documented) ? ($documented[$key] ?? null) : null;
            if ($actualValue !== $documentedValue) {
                $differences[] = \sprintf('$.%s: documented %s, got %s', $key, json_encode($documentedValue), json_encode($actualValue));
            }
        }

        return $differences;
    }

    /**
     * The channel's daily totals of the setup must be exactly these rows.
     *
     * @param HeadlessChannel $channel
     * @param list<array{string, string, int, int, int}> $expected placement, page type, impressions, clicks, add to cart
     *
     * @return list<string>
     */
    private static function dailyStatDifferences(array $channel, string $setupId, array $expected): array
    {
        $rows = static::connection()->fetchAllNumeric(
            'SELECT placement, page_type, SUM(impressions), SUM(clicks), SUM(add_to_cart)
             FROM mn_recommendation_daily_stat WHERE sales_channel_id = :channel AND setup_id = :setup
             GROUP BY placement, page_type ORDER BY placement, page_type',
            ['channel' => Uuid::fromHexToBytes($channel['id']), 'setup' => Uuid::fromHexToBytes($setupId)],
        );
        $rows = array_map(static fn (array $row): array => [(string) $row[0], (string) $row[1], (int) $row[2], (int) $row[3], (int) $row[4]], $rows);

        return $rows === $expected ? [] : ['daily totals: expected ' . json_encode($expected) . ', got ' . json_encode($rows)];
    }

    /**
     * The product ids of the token's recently viewed list.
     *
     * @param HeadlessChannel $channel
     *
     * @return list<mixed>
     */
    private function recentlyViewedOf(array $channel, string $token): array
    {
        $list = static::json($this->storeApi($channel, 'GET', '/store-api/mn-recommendations/recently-viewed', token: $token));
        static::assertIsArray($list['products'] ?? null);

        return array_values(array_column($list['products'], 'id'));
    }

    /**
     * @return list<string>
     */
    private static function attributionDifferences(mixed $order, string $productId, string $setupId): array
    {
        $orderId = \is_array($order) ? ($order['id'] ?? null) : null;
        if (!\is_string($orderId)) {
            return ['the order response has no id'];
        }
        $origins = static::connection()->fetchAllNumeric(
            'SELECT LOWER(HEX(li.product_id)), LOWER(HEX(o.setup_id)), o.placement
             FROM mn_recommendation_order_line_origin o
             INNER JOIN order_line_item li ON li.id = o.order_line_item_id AND li.version_id = o.order_line_item_version_id
             WHERE o.order_id = :order AND o.order_version_id = :version',
            ['order' => Uuid::fromHexToBytes($orderId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );
        $expected = [[$productId, $setupId, CartPlacement::NAME]];

        return $origins === $expected ? [] : ['order line origins: expected ' . json_encode($expected) . ', got ' . json_encode($origins)];
    }

    /**
     * @param HeadlessChannel $channel
     * @param array<string, bool> $consent
     */
    private function consent(array $channel, string $token, array $consent): void
    {
        static::json($this->storeApi($channel, 'POST', '/store-api/mn-recommendations/consent', $consent, $token));
    }

    /**
     * @param HeadlessChannel $channel
     */
    private function newToken(array $channel): string
    {
        return self::contextToken($this->storeApi($channel, 'GET', '/store-api/context'));
    }

    /**
     * A product layout whose first section, block and slot is the element:
     * setups assigned to the product, tabs, box settings.
     */
    private function productLayout(): string
    {
        return $this->create('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC guide examples layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => [[
                'type' => 'mn-recommendations',
                'position' => 0,
                'sectionPosition' => 'main',
                'slots' => [['type' => RecommendationsCmsElementResolver::TYPE, 'slot' => 'recommendations', 'config' => [
                    'source' => ['source' => 'static', 'value' => 'assigned'],
                    'presentation' => ['source' => 'static', 'value' => 'tabs'],
                    'boxSettings' => ['source' => 'static', 'value' => self::BOX_SETTINGS],
                ]]],
            ]]]],
        ]);
    }

    /**
     * A placement of "another extension", registered for this test only
     * (restored in tearDown()).
     */
    private function registerTestPlacement(): void
    {
        $registry = static::service(PlacementRegistry::class);
        $this->registeredPlacements = $registry->all();
        $placement = new class(self::TEST_PLACEMENT) implements RecommendationPlacementInterface {
            public function __construct(private readonly string $name)
            {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getLabelSnippet(): string
            {
                return 'mn-recommendations.placements.' . $this->name . '.label';
            }

            public function supportsSalesChannelSwitch(): bool
            {
                return true;
            }

            public function allowedTypes(): ?array
            {
                return null;
            }
        };
        (new \ReflectionProperty(PlacementRegistry::class, 'placements'))->setValue($registry, [...$this->registeredPlacements, self::TEST_PLACEMENT => $placement]);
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
}
