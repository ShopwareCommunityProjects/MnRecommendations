<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Type\RecentlyViewed;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\DbalRecentlyViewedStore;
use Mn\Recommendations\Type\RecentlyViewed\GuestHistoryCookie;
use Mn\Recommendations\Type\RecentlyViewed\PurgeRecentlyViewedTaskHandler;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Recently viewed against a real shop (R1–R6): the consent entry, the record
 * and clear routes through the storefront kernel, the login merge, the
 * pipeline result and the purge task.
 *
 * Storefront requests run in-process with a mock session per "device"
 * (native sessions can't start once PHPUnit has written output), with fresh
 * services per request. Each test logs in its own customer (created and
 * deleted by the test), so runs at the same time don't share a stored list.
 *
 *   MN_RECOMMENDATIONS_RV_*  printed by tests/ci/seed/recently-viewed.php
 */
class RecentlyViewedStorefrontTest extends IntegrationTestCase
{
    private const CUSTOMER_PASSWORD = 'shopware-ci-rv';

    private const ROUTE = '/mn-recommendations/recently-viewed';

    private Session $session;

    private ?string $customerId = null;

    private string $customerEmail = '';

    protected function setUp(): void
    {
        parent::setUp();
        self::env('MN_RECOMMENDATIONS_RV_URL');
        $this->session = new Session(new MockArraySessionStorage());
        $this->createCustomer();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->customerId !== null) {
                // the stored list goes with the customer (foreign key cascade)
                $customer = ['id' => Uuid::fromHexToBytes($this->customerId)];
                static::connection()->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', $customer);
                static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE customer_id = :id', $customer);
                static::repository('customer')->delete([['id' => $this->customerId]], static::adminContext());
                $this->customerId = null;
            }
            if (isset($this->session)) {
                static::repository('product')->update([['id' => self::product('B'), 'active' => true]], static::adminContext());
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testConsentEntryInEnglishAndGerman(): void
    {
        static::assertSame('Recently viewed products', $this->consentEntryName(self::env('MN_RECOMMENDATIONS_RV_URL')));

        $german = getenv('MN_RECOMMENDATIONS_RV_URL_DE');
        if (!\is_string($german) || $german === '') {
            static::markTestIncomplete('No German storefront domain in the base sales channel; English checked only.');
        }
        static::assertSame('Zuletzt angesehene Produkte', $this->consentEntryName($german));
    }

    public function testGuestWithoutConsentGetsNothingRecorded(): void
    {
        $response = $this->storefront('POST', self::ROUTE, ['productId' => self::product('A')]);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertNull(self::historyCookie($response));
    }

    public function testGuestHistoryIsNewestFirstAndUnavailableProductsDisappear(): void
    {
        // R1: A, B, C viewed, now on D → C, B, A
        $cookies = $this->viewAsGuest(['A', 'B', 'C', 'D']);
        static::assertSame([self::product('D'), self::product('C'), self::product('B'), self::product('A')], GuestHistoryCookie::decode($cookies[GuestHistoryCookie::NAME], self::nowMs())->getProductIds());

        static::assertSame([self::product('C'), self::product('B'), self::product('A')], $this->recommendOn('D', $cookies));

        // R2: the same cookie without consent shows nothing
        static::assertSame([], $this->recommendOn('D', [GuestHistoryCookie::NAME => $cookies[GuestHistoryCookie::NAME]]));

        // R6: B deactivated → gone on the next view
        static::repository('product')->update([['id' => self::product('B'), 'active' => false]], static::adminContext());
        static::assertSame([self::product('C'), self::product('A')], $this->recommendOn('D', $cookies));
    }

    public function testDeleteExpiresTheGuestCookie(): void
    {
        $cookies = $this->viewAsGuest(['A']);

        $response = $this->storefront('DELETE', self::ROUTE, [], $cookies);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertTrue(self::historyCookie($response)?->isCleared());
    }

    public function testLoginMergesTheGuestListRecordsForTheCustomerAndDeleteClearsIt(): void
    {
        // the customer viewed B and C earlier on another device
        $earlier = self::nowMs() - 3_600_000;
        $this->store()->replace($this->customerIdRv(), RecentlyViewedList::fromEntries([
            self::product('B') => $earlier,
            self::product('C') => $earlier - 1000,
        ], self::nowMs()));

        // as a guest on this device: B, then A
        $cookies = $this->viewAsGuest(['B', 'A']);

        // R5: login merges (A, B) with (B, C) → A, B, C and expires the guest cookie
        $login = $this->storefront('POST', '/account/login', ['username' => $this->customerEmail, 'password' => self::CUSTOMER_PASSWORD], $cookies, xhr: false);
        static::assertLessThan(400, $login->getStatusCode());
        static::assertTrue(self::hasCookie($login, 'sw-states', 'logged-in'), 'the customer is logged in');
        static::assertTrue(self::historyCookie($login)?->isCleared(), 'the guest cookie is expired on login');
        static::assertSame([self::product('A'), self::product('B'), self::product('C')], $this->storedIds());

        // logged in: a view goes to the table, not into a cookie
        $consent = [ConsentCookie::NAME => ConsentCookie::VALUE];
        $record = $this->storefront('POST', self::ROUTE, ['productId' => self::product('D')], $consent);
        static::assertSame(Response::HTTP_NO_CONTENT, $record->getStatusCode());
        static::assertNull(self::historyCookie($record));
        static::assertSame([self::product('D'), self::product('A'), self::product('B'), self::product('C')], $this->storedIds());

        // without consent nothing is written
        $this->storefront('POST', self::ROUTE, ['productId' => self::product('C')]);
        static::assertSame(self::product('D'), $this->storedIds()[0]);

        // R4: on another device (no cookie but consent) the customer sees the same list
        $customerContext = $this->salesChannelContext($this->customerIdRv());
        $result = static::service(RecommendationService::class)->recommend(
            RecommendationRequest::forProduct(self::env('MN_RECOMMENDATIONS_RV_SETUP_ID'), 'mn-recommendations', self::product('A'))->withRequest(new Request(cookies: $consent)),
            $customerContext,
        );
        static::assertSame([self::product('D'), self::product('B'), self::product('C')], array_values($result->getProducts()->getIds()));

        // resolved Q6: DELETE clears the stored list and the cookie
        $delete = $this->storefront('DELETE', self::ROUTE);
        static::assertSame(Response::HTTP_NO_CONTENT, $delete->getStatusCode());
        static::assertTrue(self::historyCookie($delete)?->isCleared());
        static::assertSame([], $this->storedIds());
    }

    public function testStoreRecordUpsertsOneRowAndTrims(): void
    {
        $store = $this->store();
        $customer = $this->customerIdRv();
        $now = self::nowMs();
        $since = $now - RecentlyViewedList::MAX_AGE_MS;

        // a row 31 days old is trimmed by the next view
        static::connection()->insert(DbalRecentlyViewedStore::TABLE, [
            'customer_id' => Uuid::fromHexToBytes($customer),
            'product_id' => Uuid::fromHexToBytes(self::product('A')),
            'viewed_at' => DbalRecentlyViewedStore::toDateTime($now - RecentlyViewedList::MAX_AGE_MS - 86_400_000),
        ]);

        // 22 views (ids need no product row): the 20 newest stay, newest first
        $ids = [];
        for ($i = 0; $i < 22; ++$i) {
            $ids[] = $id = Uuid::randomHex();
            $store->record($customer, $id, $now - 22 + $i, $since, RecentlyViewedList::MAX_ENTRIES);
        }
        $expected = array_reverse(\array_slice($ids, 2));
        static::assertSame($expected, $this->storedIds());

        // two tabs: a view recorded with an older time than the stored one neither
        // moves the product back nor touches the other rows
        $store->record($customer, $ids[21], $now - 1000, $since, RecentlyViewedList::MAX_ENTRIES);
        $afterOlderView = $this->storedIds();
        static::assertSame($expected, $afterOlderView);

        // a repeated view moves the product to the front without a duplicate
        $store->record($customer, $ids[5], $now + 1, $since, RecentlyViewedList::MAX_ENTRIES);
        $stored = $this->storedIds();
        static::assertSame($ids[5], $stored[0]);
        static::assertCount(20, $stored);
        static::assertCount(20, array_unique($stored));
    }

    public function testPurgeTaskDeletesRowsAndStoreApiSessionsOlderThanThirtyDays(): void
    {
        $old = self::nowMs() - RecentlyViewedList::MAX_AGE_MS - 86_400_000;
        foreach (['A' => $old, 'B' => self::nowMs()] as $name => $viewedAt) {
            static::connection()->insert(DbalRecentlyViewedStore::TABLE, [
                'customer_id' => Uuid::fromHexToBytes($this->customerIdRv()),
                'product_id' => Uuid::fromHexToBytes(self::product($name)),
                'viewed_at' => DbalRecentlyViewedStore::toDateTime($viewedAt),
            ]);
        }

        // Store API sessions of the test's customer (deleted with it): one untouched for 31 days, one current
        $oldToken = Uuid::randomHex();
        $currentToken = Uuid::randomHex();
        $sessions = static fn (int $ageMs): ApiSessionStore => new ApiSessionStore(static::connection(), new NullLogger(), new MockClock(
            (\DateTimeImmutable::createFromFormat('U', (string) intdiv(self::nowMs() - $ageMs, 1000)) ?: throw new \LogicException()),
        ));
        $sessions(RecentlyViewedList::MAX_AGE_MS + 86_400_000)->setConsent($oldToken, static::salesChannelId(), $this->customerIdRv(), true, true);
        $sessions(0)->setConsent($currentToken, static::salesChannelId(), $this->customerIdRv(), true, true);

        static::service(PurgeRecentlyViewedTaskHandler::class)->run();

        $remaining = static::connection()->fetchFirstColumn(
            'SELECT LOWER(HEX(product_id)) FROM ' . DbalRecentlyViewedStore::TABLE . ' WHERE customer_id = :customer',
            ['customer' => Uuid::fromHexToBytes($this->customerIdRv())],
        );
        static::assertSame([self::product('B')], $remaining);

        $remainingSessions = static::connection()->fetchFirstColumn(
            'SELECT token_hash FROM ' . ApiSessionStore::TABLE . ' WHERE customer_id = :customer',
            ['customer' => Uuid::fromHexToBytes($this->customerIdRv())],
        );
        static::assertSame([ApiSessionStore::hashToken($currentToken)], $remainingSessions, 'the purge task also purges the Store API sessions');
    }

    /**
     * Records the products as a guest with consent, one request each, and
     * returns the cookies the browser then holds.
     *
     * @param list<string> $names
     *
     * @return array<string, string>
     */
    private function viewAsGuest(array $names): array
    {
        $cookies = [ConsentCookie::NAME => ConsentCookie::VALUE];
        foreach ($names as $name) {
            $response = $this->storefront('POST', self::ROUTE, ['productId' => self::product($name)], $cookies);
            static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
            $cookie = self::historyCookie($response);
            static::assertNotNull($cookie);
            $cookies[GuestHistoryCookie::NAME] = (string) $cookie->getValue();
            usleep(2000);
        }

        return $cookies;
    }

    /**
     * @param array<string, string> $cookies
     *
     * @return list<string>
     */
    private function recommendOn(string $current, array $cookies): array
    {
        $result = static::service(RecommendationService::class)->recommend(
            RecommendationRequest::forProduct(self::env('MN_RECOMMENDATIONS_RV_SETUP_ID'), 'mn-recommendations', self::product($current))
                ->withRequest(new Request(cookies: $cookies)),
            $this->salesChannelContext(),
        );

        return array_values($result->getProducts()->getIds());
    }

    /**
     * @param array<string, string> $parameters
     * @param array<string, string> $cookies
     */
    private function storefront(string $method, string $path, array $parameters = [], array $cookies = [], ?string $baseUrl = null, bool $xhr = true): Response
    {
        // Each request starts with fresh services, as in production: kernel->handle() doesn't
        // reset them, so memoized core services (domains, contexts) of an earlier test or
        // request would leak into this one and make the result depend on the test order.
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();

        $request = Request::create(
            rtrim($baseUrl ?? self::env('MN_RECOMMENDATIONS_RV_URL'), '/') . $path,
            $method,
            $parameters,
            $cookies,
            [],
            $xhr ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : [],
        );
        $request->setSession($this->session);

        return static::kernel()->handle($request);
    }

    private function consentEntryName(string $baseUrl): ?string
    {
        $groups = static::json($this->storefront('GET', '/cookie/groups', baseUrl: $baseUrl));
        static::assertIsArray($groups['elements'] ?? null);
        foreach ($groups['elements'] as $group) {
            static::assertIsArray($group);
            foreach ((array) ($group['entries'] ?? []) as $entry) {
                static::assertIsArray($entry);
                if (($entry['cookie'] ?? null) === ConsentCookie::NAME) {
                    static::assertFalse($group['isRequired'] ?? true, 'the entry is optional');
                    static::assertIsString($entry['name'] ?? null);

                    return $entry['name'];
                }
            }
        }

        return null;
    }

    private static function historyCookie(Response $response): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === GuestHistoryCookie::NAME) {
                return $cookie;
            }
        }

        return null;
    }

    private static function hasCookie(Response $response, string $name, string $value): bool
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name && $cookie->getValue() === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function storedIds(): array
    {
        return array_keys($this->store()->fetch($this->customerIdRv(), 0, 100));
    }

    private function store(): DbalRecentlyViewedStore
    {
        return new DbalRecentlyViewedStore(static::connection());
    }

    /**
     * A customer of the base channel for this test only, deleted in tearDown.
     */
    private function createCustomer(): void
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

        $id = Uuid::randomHex();
        $addressId = Uuid::randomHex();
        $this->customerEmail = 'mn-recommendations-rv-' . $id . '@example.com';
        $address = ['id' => $addressId, 'salutationId' => $salutationId, 'firstName' => 'Recently', 'lastName' => 'Viewed', 'street' => 'Teststraße 1', 'zipcode' => '10115', 'city' => 'Berlin', 'countryId' => $channel['country_id']];
        static::repository('customer')->create([[
            'id' => $id,
            'salesChannelId' => static::salesChannelId(),
            'groupId' => $channel['customer_group_id'],
            'customerNumber' => 'MN-REC-RV-' . $id,
            'salutationId' => $salutationId,
            'firstName' => 'Recently',
            'lastName' => 'Viewed',
            'email' => $this->customerEmail,
            'password' => self::CUSTOMER_PASSWORD,
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [$address],
            ...$payment,
        ]], static::adminContext());
        $this->customerId = $id;
    }

    private static function product(string $name): string
    {
        return self::env('MN_RECOMMENDATIONS_RV_PRODUCT_' . $name . '_ID');
    }

    private function customerIdRv(): string
    {
        static::assertNotNull($this->customerId);

        return $this->customerId;
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!\is_string($value) || $value === '') {
            static::markTestSkipped('Set ' . $name . ' (see tests/ci/seed/recently-viewed.php).');
        }

        return $value;
    }

    private static function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
