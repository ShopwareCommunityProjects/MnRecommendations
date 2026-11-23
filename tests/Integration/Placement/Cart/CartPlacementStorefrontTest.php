<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Placement\Cart;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Tests\Integration\Storefront\StorefrontTestCase;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The placements `cart`, `offcanvasCart` and `checkout` in rendered storefront
 * pages (R17–R20), with the base sales channel S1 and the persistent second
 * storefront channel S2 of tests/ci/seed/auto-recently-viewed.php
 * (MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID/_URL; skipped without them;
 * S2's theme isn't compiled, so S2 is checked in the HTML only). The cart is filled through the storefront
 * like a shopper does. No order is placed.
 *
 * Placement settings are unique per placement and channel: existing `cart`,
 * `offcanvasCart` and `checkout` rows of S1 and S2 are kept aside
 * during the test and restored afterwards with raw inserts. The restore
 * doesn't invalidate caches, and the rows are lost if the process dies
 * before tearDown. Two runs of this class against the same database at the
 * same time interfere (same placement rows); a kept row whose setup is gone
 * by then is restored without a setup. Other placements (e.g. T7's `autoRecentlyViewed`) are left
 * alone, so "renders nothing" checks look for the placement under test only.
 *
 * The confirm page needs a logged-in customer: the test creates its own (not
 * the shared seed customer, whose saved cart other suites touch).
 */
class CartPlacementStorefrontTest extends StorefrontTestCase
{
    private const PLACEMENTS = [CartPlacement::NAME, OffcanvasCartPlacement::NAME, CheckoutPlacement::NAME];

    private const CUSTOMER_PASSWORD = 'shopware-ci-t9';

    /** Set once the base setUp ran (the env is configured), so tearDown has something to clean up. */
    private bool $prepared = false;

    private ?string $secondChannelId = null;

    private ?string $customerId = null;

    private string $secondUrl;

    /** @var list<array<string, mixed>> placement setting rows of S1 and S2 kept aside */
    private array $keptRows = [];

    /** @var list<Session> the shoppers' sessions; their carts are deleted after the test */
    private array $sessions = [];

    private string $inCart;

    private string $recommended;

    private string $setupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secondChannelId = strtolower(self::env('MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID'));
        $this->secondUrl = rtrim(self::env('MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_URL'), '/');
        $this->prepared = true;
        $this->keepPlacementRows();

        $visibleInBoth = ['visibilities' => [
            ['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
            ['salesChannelId' => $this->secondChannelId, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL],
        ]];
        $this->inCart = $this->createProduct($visibleInBoth);
        $this->recommended = $this->createProduct($visibleInBoth);
        // the type returns the cart product too: the pipeline must drop it
        $this->setupId = $this->createSetup([$this->inCart, $this->recommended], 'MN-REC T9 heading');
    }

    protected function tearDown(): void
    {
        try {
            $this->restorePlacementsAndCarts();
        } finally {
            parent::tearDown();
        }
    }

    private function restorePlacementsAndCarts(): void
    {
        if (!$this->prepared) {
            // skipped without the seed env: nothing of this class was created
            return;
        }
        $this->prepared = false;

        static::connection()->executeStatement(
            'DELETE FROM mn_recommendation_placement_setting WHERE placement IN (:placements) AND sales_channel_id IN (:channels)',
            ['placements' => self::PLACEMENTS, 'channels' => array_map(Uuid::fromHexToBytes(...), array_filter([static::salesChannelId(), $this->secondChannelId]))],
            ['placements' => \Doctrine\DBAL\ArrayParameterType::STRING, 'channels' => \Doctrine\DBAL\ArrayParameterType::BINARY],
        );
        foreach ($this->keptRows as $row) {
            // IGNORE: a concurrent run on the same database may have written the row again
            static::connection()->executeStatement(
                'INSERT IGNORE INTO mn_recommendation_placement_setting (id, placement, sales_channel_id, setup_id, active, created_at, updated_at)
                 SELECT :id, :placement, :sales_channel_id, (SELECT id FROM mn_recommendation_setup WHERE id = :setup_id), :active, :created_at, :updated_at',
                $row,
            );
        }
        $this->keptRows = [];

        $tokens = array_values(array_filter(array_map(static fn (Session $session): mixed => $session->get('sw-context-token'), $this->sessions), 'is_string'));
        if ($tokens !== []) {
            static::connection()->executeStatement('DELETE FROM cart WHERE token IN (:tokens)', ['tokens' => $tokens], ['tokens' => \Doctrine\DBAL\ArrayParameterType::STRING]);
            static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE token IN (:tokens)', ['tokens' => $tokens], ['tokens' => \Doctrine\DBAL\ArrayParameterType::STRING]);
        }
        $this->sessions = [];
        if ($this->customerId !== null) {
            $customer = ['id' => Uuid::fromHexToBytes($this->customerId)];
            static::connection()->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', $customer);
            static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE customer_id = :id', $customer);
            $this->customerId = null;
        }
    }

    public function testCartPageShowsRecommendationsInTheActiveChannelOnly(): void
    {
        $this->setPlacement(CartPlacement::NAME, static::salesChannelId(), true);
        $this->setPlacement(CartPlacement::NAME, (string) $this->secondChannelId, false);

        $s1 = $this->shopperWithCart(self::storefrontUrl());
        $html = $this->html($this->request($s1, self::storefrontUrl(), '/checkout/cart'));
        static::assertStringContainsString('data-mn-recommendation-placement="cart"', $html, 'S1: the placement is active');
        static::assertStringContainsString('data-mn-recommendation-product="' . $this->recommended . '"', $html);
        static::assertStringNotContainsString('data-mn-recommendation-product="' . $this->inCart . '"', $html, 'the cart product is not recommended');
        static::assertStringContainsString('MN-REC T9 heading', $html);

        $s2 = $this->shopperWithCart($this->secondUrl);
        $html = $this->html($this->request($s2, $this->secondUrl, '/checkout/cart'));
        static::assertStringContainsString($this->productNumber($this->inCart), $html, 'S2: the cart page shows the cart');
        static::assertStringContainsString($this->secondUrl, $html, 'S2 was rendered, not S1');
        static::assertStringNotContainsString(self::marker(CartPlacement::NAME), $html, 'S2: the placement is inactive, nothing is rendered');
    }

    public function testOffcanvasCartShowsRecommendationsWhenActive(): void
    {
        $this->setPlacement(OffcanvasCartPlacement::NAME, static::salesChannelId(), true);
        $shopper = $this->shopperWithCart(self::storefrontUrl());

        $html = $this->html($this->request($shopper, self::storefrontUrl(), '/checkout/offcanvas', xhr: true));
        static::assertStringContainsString('data-mn-recommendation-placement="offcanvasCart"', $html);
        static::assertStringContainsString('data-mn-recommendation-product="' . $this->recommended . '"', $html);
        static::assertStringNotContainsString('data-mn-recommendation-product="' . $this->inCart . '"', $html);

        $this->setPlacement(OffcanvasCartPlacement::NAME, static::salesChannelId(), false);
        $html = $this->html($this->request($shopper, self::storefrontUrl(), '/checkout/offcanvas', xhr: true));
        static::assertStringNotContainsString(self::marker(OffcanvasCartPlacement::NAME), $html, 'switched off: nothing');
    }

    public function testCartPlacementDoesNotShowOnTheConfirmPage(): void
    {
        // each page has its own placement: cart active, checkout without a row
        $this->setPlacement(CartPlacement::NAME, static::salesChannelId(), true);
        $shopper = $this->loggedInShopperWithCart();

        $html = $this->html($this->request($shopper, self::storefrontUrl(), '/checkout/confirm'));
        static::assertStringContainsString($this->productNumber($this->inCart), $html, 'the confirm page shows the cart');
        static::assertStringNotContainsString(self::marker(CheckoutPlacement::NAME), $html);
        static::assertStringNotContainsString(self::marker(CartPlacement::NAME), $html, 'the cart placement stays on the cart pages');
    }

    public function testConfirmPageShowsRecommendationsWhenCheckoutIsActive(): void
    {
        $this->setPlacement(CheckoutPlacement::NAME, static::salesChannelId(), true);
        $shopper = $this->loggedInShopperWithCart();

        $html = $this->html($this->request($shopper, self::storefrontUrl(), '/checkout/confirm'));
        static::assertStringContainsString('data-mn-recommendation-placement="checkout"', $html);
        static::assertStringContainsString('data-mn-recommendation-product="' . $this->recommended . '"', $html);
        static::assertStringNotContainsString('data-mn-recommendation-product="' . $this->inCart . '"', $html);

        $this->setPlacement(CheckoutPlacement::NAME, static::salesChannelId(), false);
        $html = $this->html($this->request($shopper, self::storefrontUrl(), '/checkout/confirm'));
        static::assertStringContainsString($this->productNumber($this->inCart), $html);
        static::assertStringNotContainsString(self::marker(CheckoutPlacement::NAME), $html, 'inactive: nothing (R18)');
    }

    public function testEmptyResultRendersNothing(): void
    {
        $this->setPlacement(CartPlacement::NAME, static::salesChannelId(), true, $this->createSetup([$this->inCart], 'MN-REC T9 empty'));
        $shopper = $this->shopperWithCart(self::storefrontUrl());

        $html = $this->html($this->request($shopper, self::storefrontUrl(), '/checkout/cart'));
        static::assertStringContainsString($this->productNumber($this->inCart), $html);
        static::assertStringNotContainsString(self::marker(CartPlacement::NAME), $html, 'no heading, box or space (R20)');
        static::assertStringNotContainsString('MN-REC T9 empty', $html);
    }

    /**
     * Carried by every rendered box and placeholder of the placement (recommendations.html.twig, placeholder.html.twig).
     */
    private static function marker(string $placement): string
    {
        return 'data-mn-recommendation-placement="' . $placement . '"';
    }

    private function setPlacement(string $placement, string $salesChannelId, bool $active, ?string $setupId = null): void
    {
        static::repository('mn_recommendation_placement_setting')->upsert([[
            'id' => Uuid::fromStringToHex('mn-rec-t9-' . $placement . '-' . $salesChannelId),
            'placement' => $placement,
            'salesChannelId' => $salesChannelId,
            'setupId' => $setupId ?? $this->setupId,
            'active' => $active,
        ]], static::adminContext());
    }

    private function shopperWithCart(string $baseUrl): Session
    {
        $session = $this->sessions[] = new Session(new MockArraySessionStorage());
        $this->addToCart($session, $baseUrl);

        return $session;
    }

    private function loggedInShopperWithCart(): Session
    {
        $email = $this->createCustomer();

        $session = $this->sessions[] = new Session(new MockArraySessionStorage());
        $login = $this->request($session, self::storefrontUrl(), '/account/login', 'POST', ['username' => $email, 'password' => self::CUSTOMER_PASSWORD]);
        static::assertLessThan(400, $login->getStatusCode(), 'login');
        $this->addToCart($session, self::storefrontUrl());

        return $session;
    }

    /**
     * A customer of the base channel for this test only (deleted by the parent's tearDown).
     *
     * @return string the email address
     */
    private function createCustomer(): string
    {
        $base = Uuid::fromHexToBytes(static::salesChannelId());
        $channel = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(country_id)) country_id, LOWER(HEX(customer_group_id)) customer_group_id FROM sales_channel WHERE id = :id',
            ['id' => $base],
        );
        static::assertIsArray($channel);
        $salutationId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        static::assertIsString($salutationId);

        // older 6.7 releases still require a default payment method on the customer (as tests/ci/seed.php)
        $payment = static::service(CustomerDefinition::class)->getField('defaultPaymentMethodId') !== null
            ? ['defaultPaymentMethodId' => static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1')]
            : [];

        $email = 'mn-recommendations-t9-' . Uuid::randomHex() . '@example.com';
        $addressId = Uuid::randomHex();
        $this->customerId = $this->create('customer', [
            'salesChannelId' => static::salesChannelId(),
            'groupId' => $channel['customer_group_id'],
            'customerNumber' => 'MN-REC-T9-' . Uuid::randomHex(),
            'salutationId' => $salutationId,
            'firstName' => 'T9',
            'lastName' => 'Placements',
            'email' => $email,
            'password' => self::CUSTOMER_PASSWORD,
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [[
                'id' => $addressId,
                'salutationId' => $salutationId,
                'firstName' => 'T9',
                'lastName' => 'Placements',
                'street' => 'Teststraße 1',
                'zipcode' => '10115',
                'city' => 'Berlin',
                'countryId' => $channel['country_id'],
            ]],
            ...$payment,
        ]);

        return $email;
    }

    private function addToCart(Session $session, string $baseUrl): void
    {
        $response = $this->request($session, $baseUrl, '/checkout/line-item/add', 'POST', [
            'redirectTo' => 'frontend.checkout.cart.page',
            'lineItems' => [$this->inCart => ['id' => $this->inCart, 'referencedId' => $this->inCart, 'type' => 'product', 'quantity' => 1]],
        ]);
        static::assertLessThan(400, $response->getStatusCode(), 'add to cart: ' . substr((string) $response->getContent(), 0, 3000));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function request(Session $session, string $baseUrl, string $path, string $method = 'GET', array $parameters = [], bool $xhr = false): Response
    {
        // Each request starts with fresh services, as in production. kernel->handle() doesn't
        // reset them here, and e.g. Shopware's CachedDomainLoader would keep a domain list
        // loaded by an earlier test, without the S2 domain ("Sales Channel Not Found").
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();
        static::service(PlacementSettings::class)->reset();
        static::service(SetupLoader::class)->reset();
        static::service(AssignmentResolver::class)->reset();

        $request = Request::create(rtrim($baseUrl, '/') . $path, $method, $parameters, [], [], $xhr ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : []);
        $request->setSession($session);

        return static::kernel()->handle($request);
    }

    private function html(Response $response): string
    {
        $content = (string) $response->getContent();
        static::assertSame(200, $response->getStatusCode(), substr($content, 0, 2000));

        return $content;
    }

    private function productNumber(string $productId): string
    {
        $number = static::connection()->fetchOne('SELECT product_number FROM product WHERE id = :id', ['id' => Uuid::fromHexToBytes($productId)]);
        static::assertIsString($number);

        return $number;
    }

    private function keepPlacementRows(): void
    {
        $where = 'placement IN (:placements) AND sales_channel_id IN (:channels)';
        $parameters = ['placements' => self::PLACEMENTS, 'channels' => [Uuid::fromHexToBytes(static::salesChannelId()), Uuid::fromHexToBytes((string) $this->secondChannelId)]];
        $types = ['placements' => \Doctrine\DBAL\ArrayParameterType::STRING, 'channels' => \Doctrine\DBAL\ArrayParameterType::BINARY];

        $this->keptRows = static::connection()->fetchAllAssociative('SELECT * FROM mn_recommendation_placement_setting WHERE ' . $where, $parameters, $types);
        if ($this->keptRows !== []) {
            static::connection()->executeStatement('DELETE FROM mn_recommendation_placement_setting WHERE ' . $where, $parameters, $types);
        }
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
