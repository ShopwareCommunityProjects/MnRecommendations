<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Doctrine\DBAL\ArrayParameterType;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Store API helpers for integration suites (FEAT-0008). Use in a subclass
 * of IntegrationTestCase and call tearDownStoreApi() in tearDown(), inside
 * `finally` before parent::tearDown():
 *
 *   protected function tearDown(): void
 *   {
 *       try {
 *           $this->tearDownStoreApi();
 *       } finally {
 *           parent::tearDown();
 *       }
 *   }
 *
 * - storeApi(): an in-kernel Store API request with `sw-access-key`,
 *   `sw-context-token` and `sw-language-id`; services are reset before each
 *   request, like a new PHP process.
 * - createHeadlessChannel(): a throwaway sales channel of type Headless with
 *   the base channel's language, currency, payment, shipping, country,
 *   customer group and navigation; optionally German as a second language.
 *   Deleted in tearDownStoreApi() with its orders, customers, carts and
 *   contexts; product visibilities, placement settings, API sessions and
 *   config values go with it (foreign keys).
 * - createStoreApiCustomer(), storeApiLogin(): a registered customer of the
 *   channel and its login; the new context token is returned.
 * - createVariantFamily(), fillStoreApiCart(): products visible in the
 *   channel and the cart. A variant family's parent is never purchasable
 *   (CartService drops it silently, LRN-0034): put variants into the cart.
 *   fillStoreApiCart() fails when a product doesn't land in the cart.
 *
 * Every suite owns its data and cleans up (LRN-0003).
 *
 * Time: ApiSessionStore reads Symfony's global clock, so a test sets the
 * time for the routes with Clock::set(new MockClock(...)) and restores it
 * with Clock::set(new NativeClock()) in `finally`.
 *
 * @phpstan-type HeadlessChannel array{id: string, accessKey: string, languageId: string, germanLanguageId: string|null}
 * @phpstan-type StoreApiCustomer array{id: string, email: string, password: string}
 */
trait StoreApiTestTrait
{
    /** @var list<string> sales channel ids created by this test */
    private array $storeApiChannelIds = [];

    /** @var list<string> customer ids created by this test */
    private array $storeApiCustomerIds = [];

    /** @var list<string> product ids (parents first) created by this test */
    private array $storeApiProductIds = [];

    /** @var list<string> property group ids created by this test */
    private array $storeApiPropertyGroupIds = [];

    /**
     * A Store API request through the kernel.
     *
     * @param HeadlessChannel $channel
     * @param array<string, mixed>|null $body JSON body (POST, PATCH, DELETE)
     * @param array<string, scalar> $query query parameters (GET)
     * @param array<string, string> $headers extra headers, e.g. ['user-agent' => ...]
     */
    protected function storeApi(array $channel, string $method, string $path, ?array $body = null, ?string $token = null, ?string $languageId = null, array $query = [], array $headers = []): Response
    {
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();

        $server = [
            'HTTP_SW_ACCESS_KEY' => $channel['accessKey'],
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
        ];
        if ($token !== null) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', PlatformRequest::HEADER_CONTEXT_TOKEN))] = $token;
        }
        if ($languageId !== null) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', PlatformRequest::HEADER_LANGUAGE_ID))] = $languageId;
        }
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $request = Request::create($path, $method, $query, [], [], $server, $body === null ? null : json_encode($body, \JSON_THROW_ON_ERROR));

        return static::kernel()->handle($request);
    }

    /**
     * The context token a Store API response carries (a new one when the request had none).
     */
    protected static function contextToken(Response $response): string
    {
        $token = $response->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN);
        static::assertIsString($token, 'the response carries a context token');
        static::assertNotSame('', $token);

        return $token;
    }

    /**
     * A throwaway headless sales channel, deleted in tearDownStoreApi().
     * With $withGerman, German is a second language of the channel (the test
     * is skipped when the shop has no German language).
     *
     * @return HeadlessChannel
     */
    protected function createHeadlessChannel(bool $withGerman = false): array
    {
        $base = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(language_id)) language_id, LOWER(HEX(currency_id)) currency_id, LOWER(HEX(payment_method_id)) payment_method_id,
                    LOWER(HEX(shipping_method_id)) shipping_method_id, LOWER(HEX(country_id)) country_id, LOWER(HEX(customer_group_id)) customer_group_id,
                    LOWER(HEX(navigation_category_id)) navigation_category_id
             FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertIsArray($base);
        /** @var array<string, string> $base */
        $germanLanguageId = null;
        if ($withGerman) {
            $germanLanguageId = static::connection()->fetchOne(
                'SELECT LOWER(HEX(language.id)) FROM language INNER JOIN locale ON locale.id = language.translation_code_id
                 WHERE locale.code = :code ORDER BY language.created_at LIMIT 1',
                ['code' => 'de-DE'],
            );
            if (!\is_string($germanLanguageId)) {
                static::markTestSkipped('The shop has no German language.');
            }
            if ($germanLanguageId === $base['language_id']) {
                static::markTestSkipped('The base sales channel\'s language is German; the suite needs another one.');
            }
        }

        $id = Uuid::randomHex();
        $accessKey = AccessKeyHelper::generateAccessKey('sales-channel');
        $languages = [['id' => $base['language_id']]];
        if ($germanLanguageId !== null) {
            $languages[] = ['id' => $germanLanguageId];
        }

        static::repository('sales_channel')->create([[
            'id' => $id,
            'typeId' => Defaults::SALES_CHANNEL_TYPE_API,
            'name' => 'MnRecommendations headless test ' . substr($id, 0, 8),
            'accessKey' => $accessKey,
            'active' => true,
            'languageId' => $base['language_id'],
            'currencyId' => $base['currency_id'],
            'paymentMethodId' => $base['payment_method_id'],
            'shippingMethodId' => $base['shipping_method_id'],
            'countryId' => $base['country_id'],
            'customerGroupId' => $base['customer_group_id'],
            'navigationCategoryId' => $base['navigation_category_id'],
            'languages' => $languages,
            'currencies' => [['id' => $base['currency_id']]],
            'paymentMethods' => [['id' => $base['payment_method_id']]],
            'shippingMethods' => [['id' => $base['shipping_method_id']]],
            'countries' => [['id' => $base['country_id']]],
        ]], static::adminContext());
        $this->storeApiChannelIds[] = $id;

        return ['id' => $id, 'accessKey' => $accessKey, 'languageId' => $base['language_id'], 'germanLanguageId' => $germanLanguageId];
    }

    /**
     * Makes existing products visible in the channel (search and listing).
     * The visibilities go with the channel.
     *
     * @param HeadlessChannel $channel
     * @param list<string> $productIds parents: their variants inherit the visibility
     */
    protected function makeVisibleIn(array $channel, array $productIds): void
    {
        static::repository('product_visibility')->create(array_map(static fn (string $productId): array => [
            'productId' => $productId,
            'salesChannelId' => $channel['id'],
            'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
        ], $productIds), static::adminContext());
    }

    /**
     * A parent with $variants variants (one property option each), active,
     * in stock and visible in the channel; deleted in tearDownStoreApi().
     *
     * @param HeadlessChannel $channel
     * @param array<string, mixed> $parentData extra product data (e.g. categories, manufacturerId)
     *
     * @return array{parentId: string, variantIds: list<string>}
     */
    protected function createVariantFamily(array $channel, int $variants = 2, float $gross = 19.99, array $parentData = []): array
    {
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position, tax_rate DESC LIMIT 1');
        static::assertIsString($taxId);

        $groupId = Uuid::randomHex();
        $options = [];
        for ($i = 1; $i <= $variants; ++$i) {
            $options[] = ['id' => Uuid::randomHex(), 'name' => 'Option ' . $i];
        }
        static::repository('property_group')->create([[
            'id' => $groupId,
            'name' => 'MnRecommendations Store API test ' . substr($groupId, 0, 8),
            'options' => $options,
        ]], static::adminContext());
        $this->storeApiPropertyGroupIds[] = $groupId;

        $parentId = Uuid::randomHex();
        $number = 'MN-REC-API-' . strtoupper(substr($parentId, 0, 12));
        $children = [];
        $variantIds = [];
        foreach ($options as $i => $option) {
            $variantIds[] = $variantId = Uuid::randomHex();
            $children[] = [
                'id' => $variantId,
                'productNumber' => $number . '.' . ($i + 1),
                'stock' => 100,
                'active' => true,
                'options' => [['id' => $option['id']]],
            ];
        }

        static::repository('product')->create([[
            'id' => $parentId,
            'productNumber' => $number,
            'name' => 'MnRecommendations Store API test ' . substr($parentId, 0, 8),
            'stock' => 100,
            'active' => true,
            'taxId' => $taxId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false]],
            'visibilities' => [['salesChannelId' => $channel['id'], 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            'configuratorSettings' => array_map(static fn (array $option): array => ['optionId' => $option['id']], $options),
            'children' => $children,
            ...$parentData,
        ]], static::adminContext());
        $this->storeApiProductIds[] = $parentId;

        return ['parentId' => $parentId, 'variantIds' => $variantIds];
    }

    /**
     * A registered customer of the channel, deleted in tearDownStoreApi().
     *
     * @param HeadlessChannel $channel
     *
     * @return StoreApiCustomer
     */
    protected function createStoreApiCustomer(array $channel, ?string $customerGroupId = null): array
    {
        $row = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(country_id)) country_id, LOWER(HEX(customer_group_id)) customer_group_id FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes($channel['id'])],
        );
        static::assertIsArray($row);
        $salutationId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        static::assertIsString($salutationId);
        // older 6.7 releases still require a default payment method on the customer (as tests/ci/seed.php)
        $payment = static::service(CustomerDefinition::class)->getField('defaultPaymentMethodId') !== null
            ? ['defaultPaymentMethodId' => static::connection()->fetchOne('SELECT LOWER(HEX(payment_method_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($channel['id'])])]
            : [];

        $id = Uuid::randomHex();
        $addressId = Uuid::randomHex();
        $email = 'mn-recommendations-api-' . $id . '@example.com';
        $password = 'shopware-ci-api';
        static::repository('customer')->create([[
            'id' => $id,
            'salesChannelId' => $channel['id'],
            'groupId' => $customerGroupId ?? $row['customer_group_id'],
            'customerNumber' => 'MN-REC-API-' . $id,
            'salutationId' => $salutationId,
            'firstName' => 'Store',
            'lastName' => 'Api',
            'email' => $email,
            'password' => $password,
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [['id' => $addressId, 'salutationId' => $salutationId, 'firstName' => 'Store', 'lastName' => 'Api', 'street' => 'Teststraße 1', 'zipcode' => '10115', 'city' => 'Berlin', 'countryId' => $row['country_id']]],
            ...$payment,
        ]], static::adminContext());
        $this->storeApiCustomerIds[] = $id;

        return ['id' => $id, 'email' => $email, 'password' => $password];
    }

    /**
     * Logs the customer in through the Store API; returns the new context token.
     *
     * @param HeadlessChannel $channel
     * @param StoreApiCustomer $customer
     * @param string|null $token the current (guest) token, null for a fresh one
     */
    protected function storeApiLogin(array $channel, array $customer, ?string $token = null): string
    {
        $response = $this->storeApi($channel, 'POST', '/store-api/account/login', ['email' => $customer['email'], 'username' => $customer['email'], 'password' => $customer['password']], $token);
        static::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return static::contextToken($response);
    }

    /**
     * Puts one of each product into the token's cart and checks that every
     * one arrived (parents of variant families never do, LRN-0034).
     *
     * @param HeadlessChannel $channel
     * @param list<string> $productIds
     */
    protected function fillStoreApiCart(array $channel, string $token, array $productIds, ?string $languageId = null): void
    {
        $items = array_map(static fn (string $productId): array => ['type' => 'product', 'referencedId' => $productId, 'quantity' => 1], $productIds);
        $response = $this->storeApi($channel, 'POST', '/store-api/checkout/cart/line-item', ['items' => $items], $token, $languageId);
        $cart = static::json($response);

        $inCart = [];
        foreach (\is_array($cart['lineItems'] ?? null) ? $cart['lineItems'] : [] as $lineItem) {
            if (\is_array($lineItem) && \is_string($lineItem['referencedId'] ?? null)) {
                $inCart[] = $lineItem['referencedId'];
            }
        }
        foreach ($productIds as $productId) {
            static::assertContains($productId, $inCart, 'product ' . $productId . ' is in the cart: ' . json_encode($cart['errors'] ?? []));
        }
    }

    /**
     * Deletes everything the helpers created. Call it in tearDown(), inside
     * `finally`. Every step runs even when an earlier one fails (the first
     * failure is rethrown at the end); the channels go last.
     */
    protected function tearDownStoreApi(): void
    {
        $connection = static::connection();
        $context = static::adminContext();
        $channelIds = $this->storeApiChannelIds;
        $customerIds = $this->storeApiCustomerIds;
        $productIds = $this->storeApiProductIds;
        $groupIds = $this->storeApiPropertyGroupIds;
        $this->storeApiChannelIds = $this->storeApiCustomerIds = $this->storeApiProductIds = $this->storeApiPropertyGroupIds = [];
        $channels = array_map(Uuid::fromHexToBytes(...), $channelIds);
        $customers = array_map(Uuid::fromHexToBytes(...), $customerIds);
        $ids = static fn (array $hexIds): array => array_map(static fn (string $id): array => ['id' => $id], $hexIds);

        $steps = [
            'orders' => static function () use ($connection, $context, $channels): void {
                if ($channels === []) {
                    return;
                }
                $orderIds = $connection->fetchFirstColumn(
                    'SELECT LOWER(HEX(id)) FROM `order` WHERE sales_channel_id IN (:ids) AND version_id = :version',
                    ['ids' => $channels, 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
                    ['ids' => ArrayParameterType::BINARY],
                );
                if ($orderIds !== []) {
                    static::repository('order')->delete(array_map(static fn (mixed $id): array => ['id' => (string) $id], $orderIds), $context);
                }
            },
            'customers' => static function () use ($connection, $context, $customers, $customerIds, $ids): void {
                if ($customerIds === []) {
                    return;
                }
                $connection->executeStatement(
                    'DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id IN (:ids))',
                    ['ids' => $customers],
                    ['ids' => ArrayParameterType::BINARY],
                );
                $connection->executeStatement('DELETE FROM sales_channel_api_context WHERE customer_id IN (:ids)', ['ids' => $customers], ['ids' => ArrayParameterType::BINARY]);
                static::repository('customer')->delete($ids($customerIds), $context);
            },
            'products' => static function () use ($context, $productIds, $ids): void {
                if ($productIds !== []) {
                    static::repository('product')->delete($ids($productIds), $context);
                }
            },
            'property groups' => static function () use ($context, $groupIds, $ids): void {
                if ($groupIds !== []) {
                    static::repository('property_group')->delete($ids($groupIds), $context);
                }
            },
            'channels' => static function () use ($connection, $context, $channels, $channelIds, $ids): void {
                if ($channelIds === []) {
                    return;
                }
                // the cart table has no sales channel column: carts are found through their context tokens
                $connection->executeStatement(
                    'DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE sales_channel_id IN (:ids))',
                    ['ids' => $channels],
                    ['ids' => ArrayParameterType::BINARY],
                );
                $connection->executeStatement('DELETE FROM sales_channel_api_context WHERE sales_channel_id IN (:ids)', ['ids' => $channels], ['ids' => ArrayParameterType::BINARY]);
                static::repository('sales_channel')->delete($ids($channelIds), $context);
            },
        ];

        $failure = null;
        foreach ($steps as $name => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                $failure ??= new \RuntimeException('StoreApiTestTrait cleanup of ' . $name . ' failed: ' . $e->getMessage(), 0, $e);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
