<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Doctrine\DBAL\ArrayParameterType;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

/**
 * Attribution of Store API orders (FEAT-0008 T4: R10 attribution part, R13),
 * the AC table of architecture.md: clicks are reported through the events
 * route (the call site report -> addOrigins()), orders are placed through
 * the Store API checkout route with a variant (LRN-0034), and the order
 * subscriber's Store API branch attributes them (-> attributeEntries()).
 *
 * The time of an interaction is set with the global clock around the report
 * (and the consent statement); orders are placed at the real time.
 *
 * Runs in a throwaway headless channel with its own customer
 * (StoreApiTestTrait); setups and their daily totals are deleted afterwards,
 * orders and origin rows go with the channel.
 *
 * @phpstan-import-type HeadlessChannel from StoreApiTestTrait
 * @phpstan-import-type StoreApiCustomer from StoreApiTestTrait
 */
class ApiAttributionTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const HOUR = 3600;

    private const DAY = 86400;

    /** @var list<string> */
    private array $setups = [];

    /** @var HeadlessChannel */
    private array $channel;

    /** @var StoreApiCustomer */
    private array $customer;

    private string $setupS;

    private string $setupT;

    private string $parentId;

    private string $variantA;

    private string $variantB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->channel = $this->createHeadlessChannel();
        $this->switchCounting(true);
        $this->setupS = $this->createSetup('MN-REC API attribution S');
        $this->setupT = $this->createSetup('MN-REC API attribution T');
        $family = $this->createVariantFamily($this->channel);
        $this->parentId = $family['parentId'];
        [$this->variantA, $this->variantB] = $family['variantIds'];
        $this->customer = $this->createStoreApiCustomer($this->channel);
    }

    protected function tearDown(): void
    {
        try {
            Clock::set(new NativeClock());
            if ($this->setups !== []) {
                static::connection()->executeStatement(
                    'DELETE FROM mn_recommendation_daily_stat WHERE setup_id IN (:ids)',
                    ['ids' => Uuid::fromHexToBytesList($this->setups)],
                    ['ids' => ArrayParameterType::BINARY],
                );
            }
        } finally {
            try {
                // the orders (and with them the origin rows) go first: a setup is only referenced by id
                $this->tearDownStoreApi();
            } finally {
                try {
                    if ($this->setups !== []) {
                        static::repository('mn_recommendation_setup')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->setups), static::adminContext());
                        $this->setups = [];
                    }
                } finally {
                    parent::tearDown();
                }
            }
        }
    }

    public function testAVariantOrderedOnTheSameTokenWithin24HoursIsAttributedAndTheOrderEndpointShowsIt(): void
    {
        $token = $this->storeApiLogin($this->channel, $this->customer);
        // the parent was clicked; uppercase ids are accepted (LRN-0001)
        $this->click($token, strtoupper($this->setupS), strtoupper($this->parentId), 23 * self::HOUR);

        $orderId = $this->order($token, $this->variantA);

        static::assertSame([[$this->variantA, $this->setupS, 'cart']], $this->origins($orderId));
        $lines = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/statistics/order/' . $orderId));
        static::assertCount(1, $lines);
        $line = reset($lines);
        static::assertIsArray($line);
        static::assertSame(['setupId' => $this->setupS, 'setupName' => 'MN-REC API attribution S', 'deleted' => false, 'placement' => 'cart', 'pageType' => ''], $line);
    }

    public function testWithoutConsentTheSameTokenAfter25HoursIsNotAttributed(): void
    {
        $token = $this->storeApiLogin($this->channel, $this->customer);
        $this->click($token, $this->setupS, $this->variantA, 25 * self::HOUR);

        static::assertSame([], $this->origins($this->order($token, $this->variantA)));
    }

    public function testWithoutConsentANewTokenOfTheSameCustomerIsNotAttributed(): void
    {
        $first = $this->storeApiLogin($this->channel, $this->customer);
        $this->click($first, $this->setupS, $this->variantA, self::HOUR);

        $second = $this->newTokenOfTheCustomer($first);

        static::assertSame([], $this->origins($this->order($second, $this->variantA)));
    }

    public function testANewTokenWithoutAConsentStatementIsNotAttributedFromTheCustomersConsentingSession(): void
    {
        // the first session gave statistics consent, so it is linked to the customer
        $first = $this->storeApiLogin($this->channel, $this->customer);
        $this->consent($first, true, self::HOUR);
        $this->click($first, $this->setupS, $this->variantA, self::HOUR);
        static::assertSame($this->customer['id'], static::service(ApiSessionStore::class)->load($first, $this->channel['id'])->getCustomerId());

        // the new session never states consent: only its own (empty) visit counts
        $second = $this->newTokenOfTheCustomer($first);
        static::assertFalse(static::service(ApiSessionStore::class)->load($second, $this->channel['id'])->hasStatisticsConsent());

        static::assertSame([], $this->origins($this->order($second, $this->variantA)));
    }

    public function testWithConsentANewTokenOfTheSameCustomerIsAttributedAfter6Days(): void
    {
        $first = $this->storeApiLogin($this->channel, $this->customer);
        $this->consent($first, true, 6 * self::DAY);
        $this->click($first, $this->setupS, $this->variantA, 6 * self::DAY);

        $second = $this->newTokenOfTheCustomer($first);
        $this->consent($second, true);

        static::assertSame([[$this->variantA, $this->setupS, 'cart']], $this->origins($this->order($second, $this->variantA)));
    }

    public function testWithConsentANewTokenOfTheSameCustomerIsNotAttributedAfter8Days(): void
    {
        $first = $this->storeApiLogin($this->channel, $this->customer);
        $this->consent($first, true, 8 * self::DAY);
        $this->click($first, $this->setupS, $this->variantA, 8 * self::DAY);

        $second = $this->newTokenOfTheCustomer($first);
        $this->consent($second, true);

        static::assertSame([], $this->origins($this->order($second, $this->variantA)));
    }

    public function testTheMostRecentInteractionWins(): void
    {
        $token = $this->storeApiLogin($this->channel, $this->customer);
        $this->click($token, $this->setupS, $this->variantA, 2 * self::HOUR);
        // a later click in T on another variant of the same product
        $this->click($token, $this->setupT, $this->variantB, self::HOUR);

        static::assertSame([[$this->variantA, $this->setupT, 'cart']], $this->origins($this->order($token, $this->variantA)));
    }

    public function testAnAdministrationOrderThroughTheSalesChannelProxyIsNotAttributed(): void
    {
        $token = $this->storeApiLogin($this->channel, $this->customer);
        $this->click($token, $this->setupS, $this->variantA, self::HOUR);
        $this->fillStoreApiCart($this->channel, $token, [$this->variantA]);

        $order = static::json(static::adminApi('POST', '/api/_proxy-order/' . $this->channel['id'], [], ['sw-context-token' => $token]));

        $orderId = $order['id'] ?? null;
        static::assertIsString($orderId);
        static::assertSame([], $this->origins($orderId));
    }

    public function testNothingIsAttributedWhenCountingIsOff(): void
    {
        $token = $this->storeApiLogin($this->channel, $this->customer);
        $this->click($token, $this->setupS, $this->variantA, self::HOUR);
        $this->switchCounting(false);

        static::assertSame([], $this->origins($this->order($token, $this->variantA)));
    }

    public function testRecentlyViewedConsentAloneKeepsAttributionToTheSameVisit(): void
    {
        $first = $this->storeApiLogin($this->channel, $this->customer);
        $this->consent($first, false, 25 * self::HOUR);
        $this->click($first, $this->setupS, $this->variantA, 25 * self::HOUR);

        static::assertSame([], $this->origins($this->order($first, $this->variantA)), 'the same token after 25 hours');

        $this->click($first, $this->setupS, $this->variantA, self::HOUR);
        $second = $this->newTokenOfTheCustomer($first);
        $this->consent($second, false);

        static::assertSame([], $this->origins($this->order($second, $this->variantA)), 'a new token an hour later');
    }

    /**
     * Reports a click from the cart placement, $ago seconds ago (server time).
     */
    private function click(string $token, string $setupId, string $productId, int $ago): void
    {
        Clock::set(new MockClock(new \DateTimeImmutable('@' . (time() - $ago))));
        try {
            $response = $this->storeApi(
                $this->channel,
                'POST',
                '/store-api/mn-recommendations/events',
                ['events' => [['type' => 'click', 'setupId' => $setupId, 'placement' => 'cart', 'productId' => $productId]]],
                $token,
                headers: ['user-agent' => self::BROWSER],
            );
        } finally {
            Clock::set(new NativeClock());
        }
        static::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * States consent for the token as the consent route does: statistics, or recently viewed only.
     */
    private function consent(string $token, bool $statistics, int $ago = 0): void
    {
        Clock::set(new MockClock(new \DateTimeImmutable('@' . (time() - $ago))));
        try {
            static::service(ApiSessionStore::class)->setConsent($token, $this->channel['id'], $this->customer['id'], !$statistics, $statistics);
        } finally {
            Clock::set(new NativeClock());
        }
    }

    /**
     * Logs out and in again: the customer's next session has another context token.
     */
    private function newTokenOfTheCustomer(string $token): string
    {
        $logout = $this->storeApi($this->channel, 'POST', '/store-api/account/logout', [], $token);
        static::assertSame(200, $logout->getStatusCode(), (string) $logout->getContent());

        $second = $this->storeApiLogin($this->channel, $this->customer, self::contextToken($logout));
        static::assertNotSame($token, $second);

        return $second;
    }

    /**
     * Places an order of the product through the Store API checkout; returns its id.
     */
    private function order(string $token, string $productId): string
    {
        $this->fillStoreApiCart($this->channel, $token, [$productId]);
        $order = static::json($this->storeApi($this->channel, 'POST', '/store-api/checkout/order', [], $token, headers: ['user-agent' => self::BROWSER]));
        $orderId = $order['id'] ?? null;
        static::assertIsString($orderId);

        return $orderId;
    }

    /**
     * Origins of an order: product id, setup id, placement; by product id.
     *
     * @return list<array{string, string, string}>
     */
    private function origins(string $orderId): array
    {
        /** @var list<array{string, string, string}> $rows */
        $rows = static::connection()->fetchAllNumeric(
            'SELECT LOWER(HEX(li.product_id)), LOWER(HEX(o.setup_id)), o.placement
             FROM mn_recommendation_order_line_origin o
             INNER JOIN order_line_item li ON li.id = o.order_line_item_id AND li.version_id = o.order_line_item_version_id
             WHERE o.order_id = :order AND o.order_version_id = :version
             ORDER BY li.product_id',
            ['order' => Uuid::fromHexToBytes($orderId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );

        return $rows;
    }

    private function switchCounting(bool $enabled): void
    {
        // the value goes with the channel (foreign key)
        static::service(SystemConfigService::class)->set(TrackingConventions::CONFIG_KEY, $enabled, $this->channel['id']);
    }

    private function createSetup(string $name): string
    {
        $id = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $id,
            'name' => $name,
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => []],
            'active' => true,
        ]], static::adminContext());
        $this->setups[] = $id;

        return $id;
    }
}
