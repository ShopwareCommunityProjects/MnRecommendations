<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Placement\AutoRecentlyViewed;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\GuestHistoryCookie;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetterInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * R29 acceptance through the storefront kernel (with Shopware's HTTP cache layer):
 * the automatic recently-viewed block is on in S1 (the base channel) and off in S2
 * (tests/ci/seed/auto-recently-viewed.php).
 *
 * Placement settings are UNIQUE per placement and sales channel and the database is
 * shared: rows that exist before the test are restored afterwards.
 *
 *   MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID, MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_URL
 *   MN_RECOMMENDATIONS_CUSTOMER_ID (the base customer, password BASE_CUSTOMER_PASSWORD)
 */
class AutoRecentlyViewedPageTest extends IntegrationTestCase
{
    /** The password tests/ci/seed.php gives the base customer. */
    private const BASE_CUSTOMER_PASSWORD = 'shopware-ci';

    private const AUTO_MARKER = 'data-mn-recommendation-placement="autoRecentlyViewed"';

    private const ELEMENT_MARKER = 'data-mn-recommendation-placement="mn-recommendations"';

    private const WIDGET = '/widgets/mn-recommendations';

    private const RECORD = '/mn-recommendations/recently-viewed';

    /** @var list<array{string, string}> entity and id, deleted after the test */
    private array $created = [];

    /** @var list<array<string, mixed>> placement setting rows of autoRecentlyViewed before the test */
    private array $savedSettings = [];

    /** @var list<string> orders placed by the test */
    private array $orders = [];

    /** null while browsing as a guest: a started session makes pages private, so they bypass the HTTP cache */
    private ?Session $session = null;

    private bool $ready = false;

    /** reset the kernel's services after each request (off where the HTTP cache must survive) */
    private bool $resetServices = true;

    /** @var array<string, string> the browser's cookies */
    private array $cookies = [];

    private string $setupId;

    protected function setUp(): void
    {
        parent::setUp();
        self::env('MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID');
        $this->newBrowser();
        $this->saveSettings();
        $this->ready = true;
        $this->setupId = $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC auto recently viewed test',
            'type' => 'recentlyViewed',
            'maxProducts' => 8,
            'active' => true,
            'heading' => 'MN-REC auto recently viewed heading',
        ]);
    }

    protected function tearDown(): void
    {
        if (!$this->ready) {
            parent::tearDown();

            return;
        }
        foreach ($this->orders as $orderId) {
            static::repository('order')->delete([['id' => $orderId]], static::adminContext());
        }
        $this->deleteSettings();
        foreach (array_reverse($this->created) as [$entity, $id]) {
            static::repository($entity)->delete([['id' => $id]], static::adminContext());
        }
        $this->restoreSettings();
        $this->created = [];
        $this->orders = [];
        parent::tearDown();
    }

    public function testBlockAboveTheFooterInS1AndNotInS2(): void
    {
        $this->setPlacement(static::salesChannelId(), $this->setupId, true);
        $this->setPlacement(self::secondId(), $this->setupId, false);

        $product = $this->createProduct();
        $search = 'MN-REC-ARV-' . Uuid::randomHex();
        $this->createProduct(['name' => $search]);
        $category = $this->createCategory(null);
        $landing = $this->createLandingPage($this->createLayout('landingpage', null));

        $pages = [
            'home' => '/',
            'category' => '/navigation/' . $category,
            'product' => '/detail/' . $product,
            'cart' => '/checkout/cart',
            'landing page' => '/landingPage/' . $landing,
            'search' => '/search?search=' . $search,
        ];

        foreach ($pages as $name => $path) {
            $html = $this->page(self::firstUrl() . $path);
            static::assertSame(1, substr_count($html, self::AUTO_MARKER), 'S1 ' . $name . ' shows the block once');
            self::assertHas('data-mn-recommendation-setup="' . $this->setupId . '"', $html);
            self::assertHas('data-mn-requires-cookie="mn-recently-viewed"', $html, 'no request without consent');
            $block = strpos($html, self::AUTO_MARKER);
            $main = strpos($html, 'id="content-main"');
            $footer = strpos($html, 'footer-main');
            static::assertNotFalse($main);
            static::assertNotFalse($footer, 'S1 ' . $name . ' has the footer');
            static::assertGreaterThan($main, $block, 'S1 ' . $name . ': below the content');
            static::assertLessThan($footer, $block, 'S1 ' . $name . ': above the footer');
            self::assertHas('data-mn-recently-viewed="true"', $html, 'the recording plugin is attached');

            $html = $this->page(self::secondUrl() . $path);
            self::assertLacks(self::AUTO_MARKER, $html, 'S2 ' . $name . ' shows no block');
        }

        // the product page passes the current product, so it is not shown in its own list (R6)
        $html = $this->page(self::firstUrl() . '/detail/' . $product);
        preg_match('/<div class="mn-recommendations-placeholder"[^>]*>/', $html, $placeholder);
        self::assertHas('productId=' . $product, html_entity_decode($placeholder[0] ?? ''), 'the widget gets the product: ' . ($placeholder[0] ?? 'no placeholder'));
        self::assertHas('&quot;productId&quot;:&quot;' . $product . '&quot;', $html, 'the recording plugin gets the product id');
        self::assertHas('&quot;productId&quot;:null', $this->page(self::firstUrl() . '/'), 'no product id elsewhere');
    }

    public function testOffAfterInstallationWithoutARow(): void
    {
        $this->deleteSettings();

        self::assertLacks(self::AUTO_MARKER, $this->page(self::firstUrl() . '/'));
        self::assertLacks(self::AUTO_MARKER, $this->page(self::secondUrl() . '/'));
    }

    public function testConfirmFinishAndAccountPagesNeverShowTheBlock(): void
    {
        $this->setPlacement(static::salesChannelId(), $this->setupId, true);
        $product = $this->createProduct();

        self::assertLacks(self::AUTO_MARKER, $this->page(self::firstUrl() . '/account/login'), 'login page');

        $this->login();
        foreach (['/account', '/account/profile', '/account/order', '/account/address'] as $path) {
            self::assertLacks(self::AUTO_MARKER, $this->page(self::firstUrl() . $path), $path);
        }

        $this->addToCart($product);
        self::assertHas(self::AUTO_MARKER, $this->page(self::firstUrl() . '/checkout/cart'), 'the cart shows it, logged in too');
        self::assertLacks(self::AUTO_MARKER, $this->page(self::firstUrl() . '/checkout/confirm'), 'confirm page');

        $order = $this->request('POST', self::firstUrl() . '/checkout/order', ['tos' => 'on']);
        static::assertTrue($order->isRedirection(), 'the order is placed: ' . $order->getStatusCode());
        $location = (string) $order->headers->get('Location');
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        static::assertIsString($query['orderId'] ?? null, 'redirect to the finish page: ' . $location);
        $this->orders[] = $query['orderId'];

        $finish = $this->page(self::firstUrl() . '/checkout/finish?orderId=' . $query['orderId']);
        self::assertHas('finish', $finish);
        self::assertLacks(self::AUTO_MARKER, $finish, 'finish page');
    }

    public function testARecentlyViewedElementReplacesTheAutomaticBlock(): void
    {
        $this->setPlacement(static::salesChannelId(), $this->setupId, true);
        $elementSetup = $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC element recently viewed test',
            'type' => 'recentlyViewed',
            'maxProducts' => 8,
            'active' => true,
        ]);

        $pages = [
            'product' => '/detail/' . $this->createProduct(['cmsPageId' => $this->createLayout('product_detail', $elementSetup)]),
            'category' => '/navigation/' . $this->createCategory($this->createLayout('product_list', $elementSetup)),
            'landing page' => '/landingPage/' . $this->createLandingPage($this->createLayout('landingpage', $elementSetup)),
        ];

        foreach ($pages as $name => $path) {
            $html = $this->page(self::firstUrl() . $path);
            static::assertSame(1, substr_count($html, self::ELEMENT_MARKER), $name . ': the element placeholder (R16)');
            self::assertHas('data-mn-recommendation-setup="' . $elementSetup . '"', $html, $name);
            self::assertLacks(self::AUTO_MARKER, $html, $name . ': no automatic block');
        }
    }

    public function testWidgetForThePlacement(): void
    {
        $this->setPlacement(static::salesChannelId(), $this->setupId, true);
        $this->setPlacement(self::secondId(), $this->setupId, false);
        $products = [];
        foreach (['A', 'B', 'C', 'D'] as $name) {
            $products[$name] = $this->createProduct(['name' => 'MN-REC ARV ' . $name]);
        }
        $onD = ['placement' => AutoRecentlyViewedPlacement::NAME, 'productId' => $products['D']];

        // without consent and without history: nothing
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget($onD)->getStatusCode(), 'no consent, no history');

        // consent without viewed products: nothing
        $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget($onD)->getStatusCode(), 'consent, no history');

        // R1: A, B, C, D viewed; on D the block shows C, B, A
        foreach ($products as $productId) {
            static::assertSame(Response::HTTP_NO_CONTENT, $this->request('POST', self::firstUrl() . self::RECORD, ['productId' => $productId], xhr: true)->getStatusCode());
            usleep(2000);
        }
        static::assertArrayHasKey(GuestHistoryCookie::NAME, $this->cookies);

        $response = $this->widget($onD);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        $html = (string) $response->getContent();
        self::assertHas('MN-REC auto recently viewed heading', $html);
        self::assertHas('data-mn-recommendation-placement="autoRecentlyViewed"', $html);
        preg_match_all('/data-mn-recommendation-product="([0-9a-f]{32})"/', $html, $matches);
        static::assertSame([$products['C'], $products['B'], $products['A']], $matches[1]);
        self::assertHas('no-store', (string) $response->headers->get('Cache-Control'));

        // a client can't pick another setup
        static::assertSame(Response::HTTP_OK, $this->widget([...$onD, 'setupId' => Uuid::randomHex()])->getStatusCode());

        // the same browser in S2 (block off): nothing
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget($onD, self::secondUrl())->getStatusCode(), 'S2 is off');

        // the consent cookie removed again: nothing
        unset($this->cookies[ConsentCookie::NAME]);
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget($onD)->getStatusCode(), 'consent revoked');
        $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;

        // a setup of another type configured for the placement: nothing (allowedTypes)
        $ruleBased = $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC auto recently viewed wrong type',
            'type' => 'ruleBased',
            'maxProducts' => 8,
            'active' => true,
        ]);
        $this->setPlacement(static::salesChannelId(), $ruleBased, true);
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget($onD)->getStatusCode(), 'non-recentlyViewed setup');
    }

    public function testSwitchingTheBlockReachesCachedPages(): void
    {
        $this->resetServices = false;
        // a category page (HTTP-cacheable, unlike the search page)
        $category = '/navigation/' . $this->createCategory(null);
        $this->setPlacement(static::salesChannelId(), $this->setupId, false);
        self::assertLacks(self::AUTO_MARKER, $this->page(self::firstUrl() . $category));

        // switched on through the DAL (as the administration does): the cached page gets the block
        $this->setPlacement(static::salesChannelId(), $this->setupId, true);
        self::assertHas(self::AUTO_MARKER, $this->page(self::firstUrl() . $category));

        // a change without DAL events is not visible: the page comes from the HTTP cache
        static::connection()->executeStatement(
            'UPDATE mn_recommendation_placement_setting SET active = 0 WHERE placement = :placement AND sales_channel_id = :salesChannelId',
            ['placement' => AutoRecentlyViewedPlacement::NAME, 'salesChannelId' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        self::assertHas(self::AUTO_MARKER, $this->page(self::firstUrl() . $category), 'served from the HTTP cache');

        // switched off through the DAL: the cached page loses the block
        $this->setPlacement(static::salesChannelId(), $this->setupId, false);
        self::assertLacks(self::AUTO_MARKER, $this->page(self::firstUrl() . $category));
    }

    /**
     * @param array<string, string> $query
     */
    private function widget(array $query, ?string $baseUrl = null): Response
    {
        return $this->request('GET', ($baseUrl ?? self::firstUrl()) . self::WIDGET . '?' . http_build_query($query), xhr: true);
    }

    private function login(): void
    {
        $email = static::connection()->fetchOne(
            'SELECT email FROM customer WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(static::customerId())],
        );
        static::assertIsString($email);

        $this->session = new Session(new MockArraySessionStorage());
        $response = $this->request('POST', self::firstUrl() . '/account/login', ['username' => $email, 'password' => self::BASE_CUSTOMER_PASSWORD]);
        static::assertLessThan(400, $response->getStatusCode());
        // logged-in, plus cart-filled when the customer's stored cart has items
        static::assertContains('logged-in', explode(',', $this->cookies['sw-states'] ?? ''), 'the customer is logged in: ' . $response->getStatusCode() . ' ' . json_encode(array_keys($this->cookies)) . ' ' . substr(strip_tags((string) $response->getContent()), 0, 300));
    }

    private function addToCart(string $productId): void
    {
        $response = $this->request('POST', self::firstUrl() . '/checkout/line-item/add', [
            'redirectTo' => 'frontend.checkout.cart.page',
            'lineItems' => [$productId => ['id' => $productId, 'referencedId' => $productId, 'type' => 'product', 'quantity' => 1]],
        ], xhr: true);
        static::assertLessThan(400, $response->getStatusCode());
    }

    /**
     * A full page as HTML, following redirects.
     */
    private function page(string $url): string
    {
        $response = $this->request('GET', $url);
        for ($i = 0; $i < 3 && $response->isRedirection(); ++$i) {
            $location = (string) $response->headers->get('Location');
            $response = $this->request('GET', str_starts_with($location, 'http') ? $location : self::origin($url) . $location);
        }
        static::assertSame(200, $response->getStatusCode(), $url);

        return (string) $response->getContent();
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function request(string $method, string $url, array $parameters = [], bool $xhr = false): Response
    {
        // each storefront request starts with fresh per-request memoization, as in production
        static::service(PlacementSettings::class)->reset();
        static::service(SetupLoader::class)->reset();
        static::service(AssignmentResolver::class)->reset();

        $request = Request::create($url, $method, $parameters, $this->cookies, [], $xhr ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []);
        if ($this->session !== null || $xhr || $method !== 'GET') {
            $this->session ??= new Session(new MockArraySessionStorage());
            $request->setSession($this->session);
        }
        $response = static::kernel()->handle($request);
        // as after every request in production (kernel.reset): without it the next request in this
        // process may resolve its SEO URL with the previous request's state (renders the home page).
        // The reset also empties the in-process HTTP cache, so the cache test switches it off.
        if ($this->resetServices) {
            $resetter = static::container()->get('services_resetter');
            \assert($resetter instanceof ServicesResetterInterface);
            $resetter->reset();
        }

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $response;
    }

    private function newBrowser(): void
    {
        $this->session = null;
        $this->cookies = [];
    }

    private function setPlacement(string $salesChannelId, string $setupId, bool $active): void
    {
        $existing = static::connection()->fetchOne(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :salesChannelId',
            ['placement' => AutoRecentlyViewedPlacement::NAME, 'salesChannelId' => Uuid::fromHexToBytes($salesChannelId)],
        );

        static::repository('mn_recommendation_placement_setting')->upsert([[
            'id' => \is_string($existing) ? $existing : Uuid::randomHex(),
            'placement' => AutoRecentlyViewedPlacement::NAME,
            'salesChannelId' => $salesChannelId,
            'setupId' => $setupId,
            'active' => $active,
        ]], static::adminContext());
    }

    private function saveSettings(): void
    {
        $this->savedSettings = static::connection()->fetchAllAssociative(
            'SELECT * FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id IN (:first, :second)',
            [
                'placement' => AutoRecentlyViewedPlacement::NAME,
                'first' => Uuid::fromHexToBytes(static::salesChannelId()),
                'second' => Uuid::fromHexToBytes(self::secondId()),
            ],
        );
        $this->deleteSettings();
    }

    /**
     * Deletes the placement's rows in S1 and S2 through the DAL (invalidates cached pages).
     */
    private function deleteSettings(): void
    {
        $ids = static::connection()->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id IN (:first, :second)',
            [
                'placement' => AutoRecentlyViewedPlacement::NAME,
                'first' => Uuid::fromHexToBytes(static::salesChannelId()),
                'second' => Uuid::fromHexToBytes(self::secondId()),
            ],
        );
        if ($ids !== []) {
            static::repository('mn_recommendation_placement_setting')->delete(array_map(static fn (mixed $id): array => ['id' => (string) $id], $ids), static::adminContext());
        }
    }

    private function restoreSettings(): void
    {
        foreach ($this->savedSettings as $row) {
            $setupId = $row['setup_id'] ?? null;
            $setupExists = \is_string($setupId) && static::connection()->fetchOne('SELECT 1 FROM mn_recommendation_setup WHERE id = :id', ['id' => $setupId]) !== false;
            static::repository('mn_recommendation_placement_setting')->upsert([[
                'id' => Uuid::fromBytesToHex((string) $row['id']),
                'placement' => (string) $row['placement'],
                'salesChannelId' => Uuid::fromBytesToHex((string) $row['sales_channel_id']),
                'setupId' => $setupExists ? Uuid::fromBytesToHex((string) $setupId) : null,
                // never write back an active row without a setup (R4: a deleted setup switches its placements off)
                'active' => (bool) $row['active'] && $setupExists,
            ]], static::adminContext());
        }
        $this->savedSettings = [];
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function createProduct(array $extra = []): string
    {
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($taxId);
        $number = 'MN-REC-ARV-' . Uuid::randomHex();

        return $this->create('product', [
            'productNumber' => $number,
            'name' => $number,
            'stock' => 10,
            'active' => true,
            'taxId' => $taxId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => 16.8, 'linked' => true]],
            'visibilities' => [
                ['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
                ['salesChannelId' => self::secondId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            ],
            ...$extra,
        ]);
    }

    /**
     * A category below the navigation root shared by S1 and S2; without a layout it uses the default one.
     */
    private function createCategory(?string $cmsPageId): string
    {
        $root = static::connection()->fetchOne(
            'SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertIsString($root);

        return $this->create('category', [
            'name' => 'MN-REC ARV category',
            'parentId' => $root,
            'active' => true,
            'visible' => false,
            'cmsPageId' => $cmsPageId,
        ]);
    }

    private function createLandingPage(string $cmsPageId): string
    {
        return $this->create('landing_page', [
            'name' => 'MN-REC ARV landing page',
            'url' => 'mn-rec-arv-' . Uuid::randomHex(),
            'active' => true,
            'cmsPageId' => $cmsPageId,
            'salesChannels' => [['id' => static::salesChannelId()], ['id' => self::secondId()]],
        ]);
    }

    /**
     * A layout with a recently-viewed mn-recommendations element, or with a text only.
     */
    private function createLayout(string $type, ?string $setupId): string
    {
        $block = $setupId === null
            ? [
                'type' => 'text',
                'position' => 0,
                'sectionPosition' => 'main',
                'slots' => [['type' => 'text', 'slot' => 'content', 'config' => ['content' => ['source' => 'static', 'value' => '<p>MN-REC ARV</p>']]]],
            ]
            : [
                'type' => 'mn-recommendations',
                'position' => 0,
                'sectionPosition' => 'main',
                'slots' => [[
                    'type' => RecommendationsCmsElementResolver::TYPE,
                    'slot' => 'recommendations',
                    'config' => [
                        'source' => ['source' => 'static', 'value' => 'fixed'],
                        'setupId' => ['source' => 'static', 'value' => $setupId],
                    ],
                ]],
            ];

        return $this->create('cms_page', [
            'type' => $type,
            'name' => 'MN-REC ARV test layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => [$block]]],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $entity, array $data): string
    {
        $id = Uuid::randomHex();
        static::repository($entity)->create([['id' => $id, ...$data]], static::adminContext());
        $this->created[] = [$entity, $id];

        return $id;
    }

    private static function firstUrl(): string
    {
        $url = static::connection()->fetchOne(
            'SELECT url FROM sales_channel_domain WHERE sales_channel_id = :id AND language_id = (SELECT language_id FROM sales_channel WHERE id = :id) ORDER BY created_at LIMIT 1',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertIsString($url, 'the sales channel has a domain');

        return rtrim($url, '/');
    }

    private static function secondUrl(): string
    {
        return rtrim(self::env('MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_URL'), '/');
    }

    private static function secondId(): string
    {
        return self::env('MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID');
    }

    private static function origin(string $url): string
    {
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? 'localhost') . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Like assertStringContainsString, without dumping a whole page on failure.
     */
    private static function assertHas(string $needle, string $haystack, string $message = ''): void
    {
        static::assertTrue(str_contains($haystack, $needle), trim($message . ': missing ' . $needle, ': '));
    }

    private static function assertLacks(string $needle, string $haystack, string $message = ''): void
    {
        static::assertFalse(str_contains($haystack, $needle), trim($message . ': unexpected ' . $needle, ': '));
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!\is_string($value) || $value === '') {
            static::markTestSkipped('Set ' . $name . ' (see tests/ci/seed/auto-recently-viewed.php).');
        }

        return $value;
    }
}
