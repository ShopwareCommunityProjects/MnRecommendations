<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Regression;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Tests\Integration\Storefront\StorefrontTestCase;
use Mn\Recommendations\Tests\Integration\Storefront\WidgetFakeType;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\Service\ResetInterface;

/**
 * R5 baselines (FEAT-0002): the recommendation markup FEAT-0001 renders, recorded
 * before any FEAT-0002 template change. "Updated shop, no setting changed, same
 * boxes": every case renders a page with no box settings saved and compares the
 * recommendation markup with a committed fixture in fixtures/box-baseline/.
 *
 * Cases (one per page named in the R5 AC): product page with the element
 * (direct setup), category page with the element (direct and placeholder) and
 * the widget response that fills that placeholder, cart (`cart`), off-canvas cart
 * (`offcanvasCart`), confirm (`checkout`), and the automatic block
 * (`autoRecentlyViewed`): its page placeholder and its widget response.
 *
 * Data: the test owns everything it renders. It creates its own storefront sales
 * channel (a copy of the base channel's defaults and theme, domain
 * <base domain>/mn-rec-box-baseline) so its placement rows never touch rows other
 * suites use, plus products, setups, placement rows, layouts, a category and a
 * customer per test. All of it is deleted after the test (products, rows) or
 * after the class (the sales channel).
 *
 * Normalised per run only: the channel's URL and base path, and the generated ids,
 * product numbers and product URLs (replaced by named tokens such as {product:A},
 * {number:A}, {url:A}). Whitespace: every run of whitespace becomes one space inside
 * a tag and one line break between a tag and its neighbour. So a line break in a
 * fixture means "whitespace here" (which can show as a space next to inline tags
 * such as span, a or button), and tags on the same line touch: adding or removing
 * whitespace next to a tag is a difference, changing its amount is not.
 *
 * Environment: the markup depends on the Shopware version (major.minor.patch),
 * the channel's theme, language, currency and the listing settings the product box
 * reads. Each fixture starts with that fingerprint; in a shop with another
 * fingerprint the cases are skipped, unless MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1
 * (set in CI's v6.7.16.0 leg, which pins those settings), which makes them fail.
 * The baseline also assumes that no other active plugin or app changes the core
 * product box templates (component/product/card/*); a failure names the active
 * plugins and apps so such a cause is visible.
 *
 * Regenerating the fixtures:
 *
 *   MN_RECOMMENDATIONS_BOX_BASELINE_RECORD=1 <shop root>/vendor/bin/phpunit --filter BoxBaselineTest
 *
 * writes every fixture from the current templates and marks the cases skipped.
 * The fixtures were recorded from the unchanged FEAT-0001 templates. Regenerating
 * them accepts the current markup as "what an untouched shop renders": that is a
 * deliberate R5 decision (a visible change for merchants who changed nothing),
 * never a way to make a failing FEAT-0002 change pass.
 */
class BoxBaselineTest extends StorefrontTestCase
{
    private const FIXTURES = __DIR__ . '/fixtures/box-baseline/';

    private const RECORD_ENV = 'MN_RECOMMENDATIONS_BOX_BASELINE_RECORD';

    private const REQUIRED_ENV = 'MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED';

    private const CHANNEL_ID_SEED = 'mn-recommendations-box-baseline-channel';

    private const PATH_SUFFIX = '/mn-rec-box-baseline';

    private const HEADING = 'MN-REC baseline heading';

    private const CUSTOMER_PASSWORD = 'shopware-ci-box-baseline';

    /** The test's sales channel, created once per class. */
    private static ?string $channelId = null;

    private static ?string $channelUrl = null;

    /** @var array<string, string> generated id or number => token */
    private array $tokens = [];

    /** @var array<string, string> product label => id, for the product URL tokens */
    private array $products = [];

    /** @var list<Session> */
    private array $sessions = [];

    /** @var array<string, string> the browser's cookies */
    private array $cookies = [];

    private ?Session $session = null;

    private ?string $customerId = null;

    /** @var list<string> recommended products A, B, C (variant) */
    private array $recommended = [];

    private string $inCart;

    protected function setUp(): void
    {
        parent::setUp();
        self::channel();
        $this->createCatalogue();
    }

    protected function tearDown(): void
    {
        try {
            $this->removeCartsAndContexts();
        } finally {
            parent::tearDown();
        }
    }

    public static function tearDownAfterClass(): void
    {
        try {
            if (self::$channelId !== null) {
                self::removeChannel(self::$channelId);
                self::$channelId = null;
                self::$channelUrl = null;
            }
        } finally {
            parent::tearDownAfterClass();
        }
    }

    public function testProductPageWithTheElement(): void
    {
        $setupId = $this->token($this->createSetup($this->recommended, self::HEADING, WidgetFakeType::DIRECT_NAME), 'setup');
        $layout = $this->token($this->createLayout('product_detail', [['setupId' => $setupId]]), 'layout');
        $host = $this->product('host', ['cmsPageId' => $layout]);

        $html = $this->page('/detail/' . $host);

        $this->assertBaseline('product-page-element', $this->extract($html, 'cms-element-mn-recommendations', 1));
    }

    public function testCategoryPageWithTheElement(): void
    {
        $html = $this->categoryPage();

        $this->assertBaseline('category-page-element', $this->extract($html, 'cms-element-mn-recommendations', 2));
    }

    public function testCategoryPageElementWidgetResponse(): void
    {
        $html = $this->categoryPage();

        // the URL the storefront plugin requests for the placeholder element, as rendered into the page
        static::assertSame(1, preg_match_all('/data-mn-recommendation-widget-options="([^"]*)"/', $html, $options), 'one placeholder on the page');
        $decoded = json_decode(html_entity_decode($options[1][0], \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($decoded);
        $url = $decoded['url'] ?? null;
        static::assertIsString($url);
        $base = (string) parse_url(self::channelUrl(), \PHP_URL_PATH);
        static::assertStringStartsWith($base . '/widgets/mn-recommendations?', $url);

        $response = $this->request('GET', substr($url, \strlen($base)), xhr: true);

        $this->assertBaseline('category-page-element-widget', $this->normalise($this->html($response)));
    }

    /**
     * A category page with two elements: a directly rendered setup and a placeholder setup.
     */
    private function categoryPage(): string
    {
        $direct = $this->token($this->createSetup($this->recommended, self::HEADING, WidgetFakeType::DIRECT_NAME), 'setup:direct');
        $placeholder = $this->token($this->createSetup($this->recommended, self::HEADING), 'setup:placeholder');
        $layout = $this->token($this->createLayout('product_list', [
            ['setupId' => $direct, 'boxLayout' => 'image', 'displayMode' => 'cover', 'elMinWidth' => '200px'],
            ['setupId' => $placeholder, 'boxLayout' => 'minimal', 'displayMode' => 'contain', 'elMinWidth' => '250px'],
        ]), 'layout');
        $category = $this->token($this->create('category', [
            'name' => 'MN-REC baseline category',
            'parentId' => $this->navigationRoot(),
            'active' => true,
            'visible' => false,
            'cmsPageId' => $layout,
        ]), 'category');

        return $this->page('/navigation/' . $category);
    }

    public function testCart(): void
    {
        $this->setPlacement(CartPlacement::NAME, $this->createSetup($this->recommended, self::HEADING));
        $this->addToCart();

        $html = $this->page('/checkout/cart');

        $this->assertBaseline('cart', $this->extract($html, 'mn-recommendations-placement-cart', 1));
    }

    public function testOffcanvasCart(): void
    {
        $this->setPlacement(OffcanvasCartPlacement::NAME, $this->createSetup($this->recommended, self::HEADING));
        $this->addToCart();

        $html = $this->html($this->request('GET', '/checkout/offcanvas', xhr: true));

        $this->assertBaseline('offcanvas-cart', $this->extract($html, 'mn-recommendations-placement-offcanvas-cart', 1));
    }

    public function testConfirm(): void
    {
        $this->setPlacement(CheckoutPlacement::NAME, $this->createSetup($this->recommended, self::HEADING));
        $this->login();
        $this->addToCart();

        $html = $this->page('/checkout/confirm');

        $this->assertBaseline('confirm', $this->extract($html, 'mn-recommendations-placement-checkout', 1));
    }

    public function testAutomaticBlockPlaceholderOnAPage(): void
    {
        $this->setPlacement(AutoRecentlyViewedPlacement::NAME, $this->recentlyViewedSetup());

        $html = $this->page('/detail/' . $this->recommended[0]);

        $this->assertBaseline('auto-recently-viewed-placeholder', $this->extract($html, 'mn-recommendations-auto-recently-viewed', 1));
    }

    public function testAutomaticBlockWidgetResponse(): void
    {
        $this->setPlacement(AutoRecentlyViewedPlacement::NAME, $this->recentlyViewedSetup());
        $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        foreach ($this->recommended as $productId) {
            $record = $this->request('POST', '/mn-recommendations/recently-viewed', ['productId' => $productId], xhr: true);
            static::assertSame(Response::HTTP_NO_CONTENT, $record->getStatusCode(), 'recorded');
            usleep(2000);
        }

        $response = $this->request('GET', '/widgets/mn-recommendations?' . http_build_query([
            'placement' => AutoRecentlyViewedPlacement::NAME,
            'productId' => $this->inCart,
        ]), xhr: true);

        $this->assertBaseline('auto-recently-viewed-widget', $this->normalise($this->html($response)));
    }

    // ---- data -------------------------------------------------------------------------

    /**
     * A: description and manufacturer; B: list price (sale badge, strike price);
     * C: a variant with one option (variant characteristics); D: the cart product.
     */
    private function createCatalogue(): void
    {
        $manufacturer = $this->token($this->create('product_manufacturer', ['name' => 'MN-REC baseline brand']), 'manufacturer');
        $a = $this->product('A', [
            'description' => 'MN-REC baseline description of A.',
            'manufacturerId' => $manufacturer,
        ]);
        $b = $this->product('B', [
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => 16.8, 'linked' => true, 'listPrice' => ['currencyId' => Defaults::CURRENCY, 'gross' => 29.99, 'net' => 25.2, 'linked' => true]]],
        ]);

        $optionId = Uuid::randomHex();
        $this->token($this->create('property_group', [
            'name' => 'MN-REC baseline colour',
            'displayType' => 'text',
            'sortingType' => 'alphanumeric',
            'options' => [['id' => $optionId, 'name' => 'MN-REC red']],
        ]), 'propertyGroup');
        $this->token($optionId, 'propertyOption');
        $parent = $this->product('C-parent', ['name' => 'MN-REC baseline C']);
        $number = 'MN-REC-BL-' . Uuid::randomHex();
        $c = $this->create('product', [
            'parentId' => $parent,
            'productNumber' => $number,
            'stock' => 10,
            'options' => [['id' => $optionId]],
        ]);
        $this->token($c, 'product:C');
        $this->token($number, 'number:C');
        $this->products['C'] = $c;

        $this->recommended = [$a, $b, $c];
        $this->inCart = $this->product('D');
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function product(string $label, array $extra = []): string
    {
        $number = 'MN-REC-BL-' . Uuid::randomHex();
        $id = $this->createProduct([
            'productNumber' => $number,
            'name' => 'MN-REC baseline ' . $label,
            'visibilities' => [['salesChannelId' => self::channel(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            ...$extra,
        ]);
        $this->token($id, 'product:' . $label);
        $this->token($number, 'number:' . $label);
        $this->products[$label] = $id;

        return $id;
    }

    private function recentlyViewedSetup(): string
    {
        return $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC baseline recently viewed',
            'type' => 'recentlyViewed',
            'maxProducts' => 8,
            'active' => true,
            'heading' => self::HEADING,
        ]);
    }

    private function setPlacement(string $placement, string $setupId): void
    {
        $this->token($setupId, 'setup');
        $this->create('mn_recommendation_placement_setting', [
            'placement' => $placement,
            'salesChannelId' => self::channel(),
            'setupId' => $setupId,
            'active' => true,
        ]);
    }

    /**
     * @param list<array<string, string>> $elements slot config values per element (setupId and optional presentation)
     */
    private function createLayout(string $type, array $elements): string
    {
        $blocks = [];
        foreach ($elements as $position => $values) {
            $config = ['source' => ['source' => 'static', 'value' => 'fixed']];
            foreach ($values as $key => $value) {
                $config[$key] = ['source' => 'static', 'value' => $value];
            }
            $blocks[] = [
                'type' => 'mn-recommendations',
                'position' => $position,
                'sectionPosition' => 'main',
                'slots' => [['type' => RecommendationsCmsElementResolver::TYPE, 'slot' => 'recommendations', 'config' => $config]],
            ];
        }

        return $this->create('cms_page', [
            'type' => $type,
            'name' => 'MN-REC baseline layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => $blocks]],
        ]);
    }

    private function navigationRoot(): string
    {
        $root = static::connection()->fetchOne(
            'SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(self::channel())],
        );
        static::assertIsString($root);

        return $root;
    }

    /**
     * A customer of the test's channel, logged in through the storefront.
     */
    private function login(): void
    {
        $channel = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(country_id)) country_id, LOWER(HEX(customer_group_id)) customer_group_id FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(self::channel())],
        );
        static::assertIsArray($channel);
        $salutationId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        static::assertIsString($salutationId);
        // older 6.7 releases still require a default payment method on the customer (as tests/ci/seed.php)
        $payment = static::service(CustomerDefinition::class)->getField('defaultPaymentMethodId') !== null
            ? ['defaultPaymentMethodId' => static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1')]
            : [];

        $email = 'mn-recommendations-box-baseline-' . Uuid::randomHex() . '@example.com';
        $addressId = Uuid::randomHex();
        $this->customerId = $this->create('customer', [
            'salesChannelId' => self::channel(),
            'groupId' => $channel['customer_group_id'],
            'customerNumber' => 'MN-REC-BL-' . Uuid::randomHex(),
            'salutationId' => $salutationId,
            'firstName' => 'Baseline',
            'lastName' => 'Boxes',
            'email' => $email,
            'password' => self::CUSTOMER_PASSWORD,
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [[
                'id' => $addressId,
                'salutationId' => $salutationId,
                'firstName' => 'Baseline',
                'lastName' => 'Boxes',
                'street' => 'Teststraße 1',
                'zipcode' => '10115',
                'city' => 'Berlin',
                'countryId' => $channel['country_id'],
            ]],
            ...$payment,
        ]);

        $response = $this->request('POST', '/account/login', ['username' => $email, 'password' => self::CUSTOMER_PASSWORD]);
        static::assertLessThan(400, $response->getStatusCode(), 'login');
    }

    private function addToCart(): void
    {
        $response = $this->request('POST', '/checkout/line-item/add', [
            'redirectTo' => 'frontend.checkout.cart.page',
            'lineItems' => [$this->inCart => ['id' => $this->inCart, 'referencedId' => $this->inCart, 'type' => 'product', 'quantity' => 1]],
        ]);
        static::assertLessThan(400, $response->getStatusCode(), 'add to cart: ' . substr((string) $response->getContent(), 0, 2000));
    }

    // ---- requests ---------------------------------------------------------------------

    private function page(string $path): string
    {
        $response = $this->request('GET', $path);
        for ($i = 0; $i < 3 && $response->isRedirection(); ++$i) {
            $location = (string) $response->headers->get('Location');
            $response = $this->request('GET', str_starts_with($location, self::channelUrl()) ? substr($location, \strlen(self::channelUrl())) : $location);
        }

        return $this->html($response);
    }

    /**
     * A storefront request in the test's channel, with the browser's session and cookies.
     *
     * @param array<string, mixed> $parameters
     */
    private function request(string $method, string $path, array $parameters = [], bool $xhr = false): Response
    {
        // each request starts with fresh services and memoization, as in production
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();
        static::service(PlacementSettings::class)->reset();
        static::service(SetupLoader::class)->reset();
        static::service(AssignmentResolver::class)->reset();

        if ($this->session === null) {
            $this->session = $this->sessions[] = new Session(new MockArraySessionStorage());
        }
        $request = Request::create(self::channelUrl() . $path, $method, $parameters, $this->cookies, [], $xhr ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []);
        $request->setSession($this->session);
        $response = static::kernel()->handle($request);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $response;
    }

    private function html(Response $response): string
    {
        $content = (string) $response->getContent();
        static::assertSame(200, $response->getStatusCode(), substr(strip_tags($content), 0, 1000));

        return $content;
    }

    // ---- markup -----------------------------------------------------------------------

    /**
     * The elements whose class list contains $class (with their content), normalised.
     */
    private function extract(string $html, string $class, int $expectedCount): string
    {
        $pattern = '/<div\b[^>]*\bclass="(?:[^"]*\s)?' . preg_quote($class, '/') . '(?:\s[^"]*)?"/';
        $roots = [];
        $offset = 0;
        while (preg_match($pattern, $html, $match, \PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1];
            $end = self::closingDivEnd($html, $start);
            $roots[] = substr($html, $start, $end - $start);
            $offset = $end;
        }
        static::assertCount($expectedCount, $roots, 'elements with the class ' . $class);

        return $this->normalise(implode("\n", $roots));
    }

    /**
     * The offset after the </div> closing the <div> that starts at $start.
     */
    private static function closingDivEnd(string $html, int $start): int
    {
        $depth = 0;
        preg_match_all('/<div\b|<\/div\s*>/', $html, $tags, \PREG_OFFSET_CAPTURE, $start);
        foreach ($tags[0] as [$tag, $position]) {
            $depth += str_starts_with($tag, '</') ? -1 : 1;
            if ($depth === 0) {
                return $position + \strlen($tag);
            }
        }
        static::fail('unclosed <div> at offset ' . $start);
    }

    private function normalise(string $html): string
    {
        $url = self::channelUrl();
        $path = (string) parse_url($url, \PHP_URL_PATH);
        $replacements = [];

        // product URLs (SEO URL or /detail/<id>) before the ids they contain
        foreach ($this->products as $label => $productId) {
            $seoPaths = static::connection()->fetchFirstColumn(
                'SELECT seo_path_info FROM seo_url WHERE foreign_key = :id AND sales_channel_id = :channel AND route_name = :route',
                ['id' => Uuid::fromHexToBytes($productId), 'channel' => Uuid::fromHexToBytes(self::channel()), 'route' => 'frontend.detail.page'],
            );
            foreach ([...$seoPaths, 'detail/' . $productId] as $productPath) {
                $replacements[$url . '/' . ltrim((string) $productPath, '/')] = '{url:' . $label . '}';
            }
        }
        $replacements[$url] = '{storefront}';
        $replacements[$path . '/'] = '{base}/';
        $shippingInfoPage = static::service(SystemConfigService::class)->get('core.basicInformation.shippingPaymentInfoPage', self::channel());
        if (\is_string($shippingInfoPage) && $shippingInfoPage !== '') {
            $replacements[strtolower($shippingInfoPage)] = '{shippingPaymentInfoPage}';
        }
        foreach ($this->tokens as $value => $token) {
            $replacements[$value] = '{' . $token . '}';
        }

        // the same values JSON-escaped (\/) inside attributes
        foreach ($replacements as $search => $replace) {
            $replacements[str_replace('/', '\/', $search)] ??= str_replace('/', '\/', $replace);
        }
        // longest first, so a URL is replaced before the base URL it starts with
        uksort($replacements, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a) ?: strcmp($a, $b));
        $html = strtr($html, $replacements);

        // one space per whitespace run, then a line break for each run next to a tag (see the class doc)
        $html = (string) preg_replace('/\s+/', ' ', $html);
        $html = (string) preg_replace('/> </', ">\n<", $html);
        $html = (string) preg_replace('/> /', ">\n", $html);
        $html = (string) preg_replace('/ </', "\n<", $html);

        return trim($html) . "\n";
    }

    private function assertBaseline(string $name, string $markup): void
    {
        $file = self::FIXTURES . $name . '.html';
        $header = '<!-- R5 box baseline ' . $name . ' (' . self::fingerprint() . '); regenerate only as a deliberate R5 decision, see BoxBaselineTest -->' . "\n";

        if (getenv(self::RECORD_ENV) === '1') {
            if (!is_dir(self::FIXTURES)) {
                mkdir(self::FIXTURES, 0o777, true);
            }
            file_put_contents($file, $header . $markup);
            static::markTestSkipped('Recorded ' . $file . ' (' . self::RECORD_ENV . '=1).');
        }

        static::assertFileExists($file, 'Record the fixture with ' . self::RECORD_ENV . '=1.');
        $fixture = (string) file_get_contents($file);
        $newline = strpos($fixture, "\n");
        static::assertNotFalse($newline);
        $recordedHeader = substr($fixture, 0, $newline + 1);
        if ($recordedHeader !== $header) {
            $message = 'The fixture was recorded in another environment: ' . trim($recordedHeader) . ' This shop: ' . self::fingerprint() . '. ' . self::extensions();
            if (getenv(self::REQUIRED_ENV) === '1') {
                static::fail($message . ' (' . self::REQUIRED_ENV . '=1)');
            }
            static::markTestSkipped($message);
        }

        static::assertSame(substr($fixture, $newline + 1), $markup, 'R5: the ' . $name . ' markup differs from the FEAT-0001 baseline. ' . self::extensions());
    }

    /**
     * The active plugins and apps besides this one: one of them may change the core product box templates.
     */
    private static function extensions(): string
    {
        $plugins = static::connection()->fetchFirstColumn('SELECT name FROM plugin WHERE active = 1 AND name <> :self ORDER BY name', ['self' => 'MnRecommendations']);
        $apps = static::connection()->fetchFirstColumn('SELECT name FROM app WHERE active = 1 ORDER BY name');

        return 'Active plugins: ' . (implode(', ', $plugins) ?: 'none') . '; active apps: ' . (implode(', ', $apps) ?: 'none') . '.';
    }

    /**
     * What the product box markup depends on besides the plugin: Shopware version,
     * the channel's theme, language and currency, and the settings the box templates read.
     */
    private static function fingerprint(): string
    {
        $channel = Uuid::fromHexToBytes(self::channel());
        $theme = static::connection()->fetchOne(
            'SELECT t.technical_name FROM theme t JOIN theme_sales_channel ts ON ts.theme_id = t.id WHERE ts.sales_channel_id = :id',
            ['id' => $channel],
        );
        $locale = static::connection()->fetchOne(
            'SELECT l.code FROM sales_channel sc JOIN language la ON la.id = sc.language_id JOIN locale l ON l.id = la.locale_id WHERE sc.id = :id',
            ['id' => $channel],
        );
        $currency = static::connection()->fetchOne(
            'SELECT c.iso_code FROM sales_channel sc JOIN currency c ON c.id = sc.currency_id WHERE sc.id = :id',
            ['id' => $channel],
        );
        $config = static::service(SystemConfigService::class);
        $flags = [];
        foreach (['core.cart.wishlistEnabled', 'core.listing.allowBuyInListing', 'core.listing.showReview'] as $key) {
            $flags[] = substr($key, strrpos($key, '.') + 1) . '=' . ($config->getBool($key, self::channel()) ? '1' : '0');
        }
        $version = static::container()->getParameter('kernel.shopware_version');
        // major.minor.patch: the markup doesn't change within a patch's builds
        if (\is_string($version) && preg_match('/^\d+\.\d+\.\d+/', $version, $release) === 1) {
            $version = $release[0];
        }

        return \sprintf(
            'shopware=%s theme=%s locale=%s currency=%s %s',
            \is_string($version) ? $version : '?',
            \is_string($theme) ? $theme : 'none',
            \is_string($locale) ? $locale : '?',
            \is_string($currency) ? $currency : '?',
            implode(' ', $flags),
        );
    }

    /**
     * Registers a generated value (id or product number) to be replaced by {token}.
     */
    private function token(string $value, string $token): string
    {
        // ids appear in lowercase, product numbers as written
        $this->tokens[$value] = $token;
        $this->tokens[strtolower($value)] = $token;

        return $value;
    }

    // ---- the test's sales channel -----------------------------------------------------

    private static function channel(): string
    {
        if (self::$channelId === null) {
            self::$channelId = self::createChannel();
        }

        return self::$channelId;
    }

    private static function channelUrl(): string
    {
        self::channel();
        \assert(self::$channelUrl !== null);

        return self::$channelUrl;
    }

    /**
     * A storefront channel with the base channel's defaults and theme (fixed id;
     * a leftover of an aborted run is removed first).
     */
    private static function createChannel(): string
    {
        $id = Uuid::fromStringToHex(self::CHANNEL_ID_SEED);
        self::removeChannel($id);

        $base = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(language_id)) AS languageId, LOWER(HEX(currency_id)) AS currencyId,
                    LOWER(HEX(payment_method_id)) AS paymentMethodId, LOWER(HEX(shipping_method_id)) AS shippingMethodId,
                    LOWER(HEX(country_id)) AS countryId, LOWER(HEX(customer_group_id)) AS customerGroupId,
                    LOWER(HEX(navigation_category_id)) AS navigationCategoryId
             FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertIsArray($base);
        $domain = static::connection()->fetchAssociative(
            'SELECT url, LOWER(HEX(language_id)) AS languageId, LOWER(HEX(currency_id)) AS currencyId, LOWER(HEX(snippet_set_id)) AS snippetSetId
             FROM sales_channel_domain
             WHERE sales_channel_id = :id AND language_id = UNHEX(:languageId) AND url LIKE \'http%\'
             ORDER BY created_at, url LIMIT 1',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId()), 'languageId' => $base['languageId']],
        );
        static::assertIsArray($domain, 'the base channel has a domain in its default language');
        $url = rtrim((string) $domain['url'], '/') . self::PATH_SUFFIX;

        static::repository('sales_channel')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
            'name' => 'MN-REC box baseline storefront',
            'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
            'active' => true,
            'languageId' => $base['languageId'],
            'currencyId' => $base['currencyId'],
            'paymentMethodId' => $base['paymentMethodId'],
            'shippingMethodId' => $base['shippingMethodId'],
            'countryId' => $base['countryId'],
            'customerGroupId' => $base['customerGroupId'],
            'navigationCategoryId' => $base['navigationCategoryId'],
            'languages' => [['id' => $base['languageId']]],
            'currencies' => [['id' => $base['currencyId']]],
            'paymentMethods' => [['id' => $base['paymentMethodId']]],
            'shippingMethods' => [['id' => $base['shippingMethodId']]],
            'countries' => [['id' => $base['countryId']]],
            'domains' => [[
                'url' => $url,
                'languageId' => $domain['languageId'],
                'currencyId' => $domain['currencyId'],
                'snippetSetId' => $domain['snippetSetId'],
            ]],
        ]], static::adminContext());

        $themeId = static::connection()->fetchOne(
            'SELECT LOWER(HEX(theme_id)) FROM theme_sales_channel WHERE sales_channel_id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        if (\is_string($themeId)) {
            static::repository('theme')->update([['id' => $themeId, 'salesChannels' => [['id' => $id]]]], static::adminContext());
        }
        self::$channelUrl = $url;

        return $id;
    }

    private static function removeChannel(string $id): void
    {
        $channel = ['id' => Uuid::fromHexToBytes($id)];
        if (static::connection()->fetchOne('SELECT 1 FROM sales_channel WHERE id = :id', $channel) === false) {
            return;
        }
        // leftovers of an aborted run: what references the channel without a cascade
        static::connection()->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE sales_channel_id = :id)', $channel);
        static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE sales_channel_id = :id', $channel);
        $customers = static::connection()->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM customer WHERE sales_channel_id = :id', $channel);
        if ($customers !== []) {
            static::repository('customer')->delete(array_map(static fn (mixed $customerId): array => ['id' => (string) $customerId], $customers), static::adminContext());
        }
        $settings = static::connection()->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE sales_channel_id = :id', $channel);
        if ($settings !== []) {
            static::repository('mn_recommendation_placement_setting')->delete(array_map(static fn (mixed $settingId): array => ['id' => (string) $settingId], $settings), static::adminContext());
        }
        static::repository('sales_channel')->delete([['id' => $id]], static::adminContext());
    }

    private function removeCartsAndContexts(): void
    {
        $tokens = array_values(array_filter(array_map(static fn (Session $session): mixed => $session->get('sw-context-token'), $this->sessions), 'is_string'));
        if ($tokens !== []) {
            $types = ['tokens' => \Doctrine\DBAL\ArrayParameterType::STRING];
            static::connection()->executeStatement('DELETE FROM cart WHERE token IN (:tokens)', ['tokens' => $tokens], $types);
            static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE token IN (:tokens)', ['tokens' => $tokens], $types);
        }
        $this->sessions = [];
        $this->session = null;
        $this->cookies = [];
        if ($this->customerId !== null) {
            $customer = ['id' => Uuid::fromHexToBytes($this->customerId)];
            static::connection()->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', $customer);
            static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE customer_id = :id', $customer);
            $this->customerId = null;
        }
    }
}
