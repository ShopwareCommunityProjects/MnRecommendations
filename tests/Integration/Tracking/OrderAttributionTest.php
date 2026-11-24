<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\OrderAttribution;
use Mn\Recommendations\Tracking\OrderAttributionSubscriber;
use Mn\Recommendations\Tracking\OriginCookie;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Psr\Log\AbstractLogger;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Order attribution on order placement (FEAT-0004 T5: R4, R5 stored values,
 * R9 server backstop, R12, R23, R24). Orders are placed through the cart
 * service with the origin cookie on the main request, built as PHP builds
 * it: the raw Cookie header plus url-decoded values in $request->cookies.
 *
 * The test owns its data (LRN-0003): a customer, products with a variant,
 * two setups, and per case a currency or a net-price customer group; the
 * orders (and with them the origin rows) are deleted afterwards, the setting
 * is restored.
 */
class OrderAttributionTest extends IntegrationTestCase
{
    use TrackingRequestTrait;

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /** @var list<array{string, string}> entity name, id; deleted in reverse order */
    private array $created = [];

    /** @var list<string> */
    private array $orders = [];

    private string $customerId = '';

    private string $setupA = '';

    private string $setupB = '';

    private string $parentId = '';

    private string $variantId = '';

    private string $otherVariantId = '';

    /** a product without variants */
    private string $productId = '';

    private string $otherProductId = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepTrackingSetting();
        $this->switchTracking(true, static::salesChannelId());

        $this->setupA = $this->createSetup('MN-REC attribution A');
        $this->setupB = $this->createSetup('MN-REC attribution B');
        $this->parentId = $this->createProduct();
        $this->variantId = $this->create('product', ['parentId' => $this->parentId, 'productNumber' => 'MN-REC-IT-OA-' . Uuid::randomHex(), 'stock' => 100]);
        $this->otherVariantId = $this->create('product', ['parentId' => $this->parentId, 'productNumber' => 'MN-REC-IT-OA-' . Uuid::randomHex(), 'stock' => 100]);
        $this->productId = $this->createProduct();
        $this->otherProductId = $this->createProduct();
        $this->customerId = $this->createCustomer(null);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->orders !== []) {
                // the origin rows go with the order lines (FK cascade)
                static::repository('order')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->orders), static::adminContext());
                $this->orders = [];
            }
            foreach (array_reverse($this->created) as [$entity, $id]) {
                static::repository($entity)->delete([['id' => $id]], static::adminContext());
            }
            $this->created = [];
        } finally {
            try {
                $this->restoreTrackingSetting();
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testAVariantOrderedInTheSameVisitWithoutConsentIsAttributedToTheClickedSetupAndPage(): void
    {
        // click on the parent P in A on a product page a minute ago; uppercase ids from an old writer are accepted (LRN-0001)
        $cookie = self::cookie([[strtoupper($this->parentId), strtoupper($this->setupA), 'mn-recommendations', 'product', 60]]);

        $orderId = $this->placeOrder([$this->variantId], $cookie);

        static::assertSame([[$this->variantId, $this->setupA, 'MN-REC attribution A', 'mn-recommendations', 'product']], $this->origins($orderId));
    }

    public function testWithoutConsentAnEntryTwoDaysOldIsNotAttributed(): void
    {
        $orderId = $this->placeOrder([$this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 2 * 86400]]));

        static::assertSame([], $this->origins($orderId));
    }

    public function testWithConsentAnEntrySixDaysOldIsAttributed(): void
    {
        $orderId = $this->placeOrder([$this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 6 * 86400]]), consent: true);

        static::assertSame([[$this->productId, $this->setupA, 'MN-REC attribution A', 'cart', '']], $this->origins($orderId));
    }

    public function testWithConsentAnEntryEightDaysOldIsNotAttributed(): void
    {
        $orderId = $this->placeOrder([$this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 8 * 86400]]), consent: true);

        static::assertSame([], $this->origins($orderId));
    }

    public function testTheMostRecentInteractionWins(): void
    {
        // clicked in A (parent) an hour ago, later in B (another variant): one origin, B
        $cookie = self::cookie([
            [$this->otherVariantId, $this->setupB, 'offcanvasCart', '', 600],
            [$this->parentId, $this->setupA, 'mn-recommendations', 'category', 3600],
        ]);

        $orderId = $this->placeOrder([$this->variantId], $cookie);

        static::assertSame([[$this->variantId, $this->setupB, 'MN-REC attribution B', 'offcanvasCart', '']], $this->origins($orderId));
    }

    public function testAnEntryOfADeletedSetupIsSkippedAndTheOlderValidEntryWins(): void
    {
        $deleted = $this->createSetup('MN-REC attribution deleted');
        static::repository('mn_recommendation_setup')->delete([['id' => $deleted]], static::adminContext());
        $this->created = array_values(array_filter($this->created, static fn (array $created): bool => $created[1] !== $deleted));

        $cookie = self::cookie([
            [$this->otherVariantId, $deleted, 'cart', '', 60],
            [$this->parentId, $this->setupA, 'cart', '', 600],
        ]);

        $orderId = $this->placeOrder([$this->variantId], $cookie);

        static::assertSame([[$this->variantId, $this->setupA, 'MN-REC attribution A', 'cart', '']], $this->origins($orderId));
    }

    public function testTheEntryAgeIsMeasuredOnTheShoppersClock(): void
    {
        // the shopper's clock is 3 days ahead: the entry is 2 days old on it, so not in the 24 h visit backstop,
        // although on the server's clock it lies in the future
        $orderId = $this->placeOrder([$this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 2 * 86400]], 3 * 86400));

        static::assertSame([], $this->origins($orderId));
    }

    public function testAnOrderPlacedOutsideTheStorefrontIsNotAttributed(): void
    {
        // e.g. an administration order through the sales channel proxy, or a Store API order, with the cookie of the sender
        $orderId = $this->placeOrder([$this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 60]]), consent: true, routeScope: 'api');

        static::assertSame([], $this->origins($orderId));
    }

    public function testALineOfAProductNeverInteractedWithGetsNoOrigin(): void
    {
        $orderId = $this->placeOrder([$this->otherProductId, $this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 60]]));

        static::assertSame([[$this->productId, $this->setupA, 'MN-REC attribution A', 'cart', '']], $this->origins($orderId));
    }

    public function testTheRawCookieHeaderIsReadNotTheDecodedValue(): void
    {
        // a foreign entry whose placement holds an encoded '~': decoded (as in $_COOKIE) it breaks the whole value
        $cookie = self::cookie([[$this->productId, $this->setupA, 'cart', '', 60]]) . '_' . $this->otherProductId . '.' . $this->setupB . '.x%7Ey.-.' . base_convert((string) (time() - 30), 10, 36);

        $orderId = $this->placeOrder([$this->productId], $cookie);

        static::assertSame([[$this->productId, $this->setupA, 'MN-REC attribution A', 'cart', '']], $this->origins($orderId));
    }

    public function testALineInAForeignCurrencyStoresItsGrossTotalAndTheFactor(): void
    {
        $currencyId = $this->createCurrency(1.1);
        $productId = $this->createProduct([['currencyId' => $currencyId, 'gross' => 119.0, 'net' => 100.0, 'linked' => false]]);

        $orderId = $this->placeOrder([$productId], self::cookie([[$productId, $this->setupA, 'cart', '', 60]]), contextOptions: ['currencyId' => $currencyId]);

        static::assertSame([['119.0000', 1.1]], $this->amounts($orderId));
    }

    public function testANetPriceOrderStoresTheGrossLineTotal(): void
    {
        $groupId = $this->create('customer_group', ['name' => 'MN-REC attribution net', 'displayGross' => false]);
        $netCustomer = $this->createCustomer($groupId);

        $orderId = $this->placeOrder([$this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 60]]), customerId: $netCustomer);

        static::assertSame('net', static::connection()->fetchOne('SELECT tax_status FROM `order` WHERE id = :id', ['id' => Uuid::fromHexToBytes($orderId)]));
        static::assertSame([['119.0000', 1.0]], $this->amounts($orderId));
    }

    public function testABrokenCookieDoesNotFailTheOrder(): void
    {
        $orderId = $this->placeOrder([$this->productId], '1~zz!~' . str_repeat('%G1.', 500));

        static::assertSame([], $this->origins($orderId));
    }

    public function testADatabaseFailureDoesNotFailTheOrder(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllKeyValue')->willThrowException(new \RuntimeException('database unavailable'));
        $connection->method('executeStatement')->willThrowException(new \RuntimeException('database unavailable'));
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = $level . ': ' . $message;
            }
        };
        $failing = new OrderAttributionSubscriber(
            static::service(TrackingSwitch::class),
            new OrderAttribution($connection, new OriginCookie(), static::service(PlacementRegistry::class)),
            self::requestStack(),
            $logger,
        );

        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $real = null;
        foreach ($dispatcher->getListeners(CheckoutOrderPlacedEvent::class) as $listener) {
            if (\is_array($listener) && $listener[0] instanceof OrderAttributionSubscriber && \is_callable($listener)) {
                $real = $listener;
            }
        }
        static::assertNotNull($real, 'the subscriber listens to CheckoutOrderPlacedEvent');
        \assert(\is_callable($real));
        $dispatcher->removeListener(CheckoutOrderPlacedEvent::class, $real);
        $dispatcher->addListener(CheckoutOrderPlacedEvent::class, [$failing, 'onOrderPlaced']);

        try {
            $orderId = $this->placeOrder([$this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 60]]));
        } finally {
            $dispatcher->removeListener(CheckoutOrderPlacedEvent::class, [$failing, 'onOrderPlaced']);
            $dispatcher->addListener(CheckoutOrderPlacedEvent::class, $real);
        }

        static::assertNotFalse(static::connection()->fetchOne('SELECT 1 FROM `order` WHERE id = :id', ['id' => Uuid::fromHexToBytes($orderId)]));
        static::assertSame(['warning: MnRecommendations: order attribution failed: database unavailable'], $logger->records);
    }

    public function testNothingIsStoredWhenCountingIsOffForTheSalesChannel(): void
    {
        // on for all sales channels, off for this one: the sales channel's value wins
        $this->switchTracking(true, null);
        $this->switchTracking(false, static::salesChannelId());

        $orderId = $this->placeOrder([$this->productId], self::cookie([[$this->productId, $this->setupA, 'cart', '', 60]]), consent: true);

        static::assertSame([], $this->origins($orderId));
    }

    /**
     * Places an order through the cart service with the origin cookie on the main request.
     *
     * @param list<string> $productIds
     * @param array<string, mixed> $contextOptions
     */
    private function placeOrder(array $productIds, string $cookie, bool $consent = false, array $contextOptions = [], ?string $customerId = null, string $routeScope = 'storefront'): string
    {
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();

        $context = static::service(SalesChannelContextFactory::class)
            ->create(Uuid::randomHex(), static::salesChannelId(), ['customerId' => $customerId ?? $this->customerId, ...$contextOptions]);

        $cartService = static::service(CartService::class);
        $cart = $cartService->getCart($context->getToken(), $context);
        foreach ($productIds as $productId) {
            $item = new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId, 1);
            $item->setStackable(true);
            $item->setRemovable(true);
            $cart = $cartService->add($cart, $item, $context);
        }
        static::assertCount(\count($productIds), $cart->getLineItems(), 'all products are in the cart: ' . json_encode($cart->getErrors()->getElements()));

        // as PHP builds it: the Cookie header raw, $_COOKIE url-decoded
        $header = 'mn-recommendation-origins=' . $cookie . ($consent ? '; mn-recommendation-statistics=1' : '');
        $cookies = ['mn-recommendation-origins' => urldecode($cookie)] + ($consent ? ['mn-recommendation-statistics' => '1'] : []);
        $request = Request::create($this->trackingStorefrontUrl() . '/checkout/order', 'POST', [], $cookies, [], ['HTTP_COOKIE' => $header, 'HTTP_USER_AGENT' => self::BROWSER]);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [$routeScope]);

        $requestStack = self::requestStack();
        $requestStack->push($request);
        try {
            $orderId = $cartService->order($cart, $context, new RequestDataBag());
        } finally {
            $requestStack->pop();
        }
        $this->orders[] = $orderId;

        return $orderId;
    }

    /**
     * Origins of an order: product id, setup id, setup name, placement, page type; by product id.
     *
     * @return list<array{string, string, string, string, string}>
     */
    private function origins(string $orderId): array
    {
        /** @var list<array{string, string, string, string, string}> $rows */
        $rows = static::connection()->fetchAllNumeric(
            'SELECT LOWER(HEX(li.product_id)), LOWER(HEX(o.setup_id)), o.setup_name, o.placement, o.page_type
             FROM mn_recommendation_order_line_origin o
             INNER JOIN order_line_item li ON li.id = o.order_line_item_id AND li.version_id = o.order_line_item_version_id
             WHERE o.order_id = :order AND o.order_version_id = :version AND o.sales_channel_id = :channel
             ORDER BY li.product_id',
            ['order' => Uuid::fromHexToBytes($orderId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
        );

        return $rows;
    }

    private static function requestStack(): RequestStack
    {
        $requestStack = static::container()->get('request_stack');
        \assert($requestStack instanceof RequestStack);

        return $requestStack;
    }

    /**
     * @return list<array{string, float}> line total gross (as stored), currency factor
     */
    private function amounts(string $orderId): array
    {
        $rows = static::connection()->fetchAllNumeric(
            'SELECT line_total_gross, currency_factor FROM mn_recommendation_order_line_origin WHERE order_id = :order',
            ['order' => Uuid::fromHexToBytes($orderId)],
        );

        return array_map(static fn (array $row): array => [(string) $row[0], (float) $row[1]], $rows);
    }

    /**
     * Cookie v1 with the given entries (newest first), lastSeen now.
     *
     * @param list<array{string, string, string, string, int}> $entries product id, setup id, placement, page type, age in seconds
     * @param int $clockOffset seconds the shopper's clock is ahead of the server's
     */
    private static function cookie(array $entries, int $clockOffset = 0): string
    {
        $now = time() + $clockOffset;
        $written = array_map(static fn (array $entry): string => implode('.', [
            $entry[0],
            $entry[1],
            $entry[2],
            $entry[3] === '' ? '-' : $entry[3],
            base_convert((string) ($now - $entry[4]), 10, 36),
        ]), $entries);

        return '1~' . base_convert((string) $now, 10, 36) . '~' . implode('_', $written);
    }

    private function createSetup(string $name): string
    {
        return $this->create('mn_recommendation_setup', [
            'name' => $name,
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => []],
            'active' => true,
        ]);
    }

    /**
     * A product priced 119.00 gross / 100.00 net (19 % tax) in the default currency, plus extra currency prices.
     *
     * @param list<array<string, mixed>> $extraPrices
     */
    private function createProduct(array $extraPrices = []): string
    {
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax WHERE tax_rate = 19 ORDER BY position LIMIT 1');
        static::assertIsString($taxId, 'a 19 % tax exists');

        return $this->create('product', [
            'productNumber' => 'MN-REC-IT-OA-' . Uuid::randomHex(),
            'stock' => 100,
            'name' => 'MN-REC IT order attribution',
            'active' => true,
            'taxId' => $taxId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 119.0, 'net' => 100.0, 'linked' => false], ...$extraPrices],
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]);
    }

    private function createCurrency(float $factor): string
    {
        $rounding = ['decimals' => 2, 'interval' => 0.01, 'roundForNet' => true];
        $id = $this->create('currency', [
            'isoCode' => 'X' . strtoupper(substr(Uuid::randomHex(), 0, 2)),
            'factor' => $factor,
            'symbol' => 'X',
            'shortName' => 'MNX',
            'name' => 'MN-REC attribution currency',
            'itemRounding' => $rounding,
            'totalRounding' => $rounding,
        ]);
        // the mapping row goes with the currency (FK cascade)
        static::repository('sales_channel')->update([['id' => static::salesChannelId(), 'currencies' => [['id' => $id]]]], static::adminContext());

        return $id;
    }

    private function createCustomer(?string $groupId): string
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

        $addressId = Uuid::randomHex();

        return $this->create('customer', [
            'salesChannelId' => static::salesChannelId(),
            'groupId' => $groupId ?? $channel['customer_group_id'],
            'customerNumber' => 'MN-REC-OA-' . Uuid::randomHex(),
            'salutationId' => $salutationId,
            'firstName' => 'Attribution',
            'lastName' => 'Test',
            'email' => 'mn-recommendations-oa-' . Uuid::randomHex() . '@example.com',
            'password' => 'shopware-attribution',
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [[
                'id' => $addressId,
                'salutationId' => $salutationId,
                'firstName' => 'Attribution',
                'lastName' => 'Test',
                'street' => 'Teststraße 1',
                'zipcode' => '10115',
                'city' => 'Berlin',
                'countryId' => $channel['country_id'],
            ]],
            ...$payment,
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
}
