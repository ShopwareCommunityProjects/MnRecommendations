<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RecentlyViewed\DbalRecentlyViewedStore;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Consent through the Store API (FEAT-0008 T3; R10): without a statement
 * nothing is recorded and reading is empty; stated consent records views;
 * withdrawal deletes the guest list and a customer's stored list in the
 * same request; statistics consent links a logged-in customer to the token
 * and withdrawing it unlinks them. The attribution side of R10 is T4's
 * (ApiAttributionTest).
 *
 * Runs in a throwaway headless channel with its own customer and products.
 */
class ConsentTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    /** @var array{id: string, accessKey: string, languageId: string, germanLanguageId: string|null} */
    private array $channel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->channel = $this->createHeadlessChannel();
    }

    protected function tearDown(): void
    {
        try {
            // session rows and stored lists go with the channel and the customer (foreign keys)
            $this->tearDownStoreApi();
        } finally {
            parent::tearDown();
        }
    }

    public function testGuestWithoutStatementWithConsentAndAfterWithdrawal(): void
    {
        [$a, $b] = [$this->createVariantFamily($this->channel, 1)['parentId'], $this->createVariantFamily($this->channel, 1)['parentId']];
        $token = static::contextToken($this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_CONSENT));
        $sessions = static::service(ApiSessionStore::class);

        // no statement: both false, a view stores nothing, reading is empty
        static::assertSame([false, false], $this->consent('GET', null, $token));
        $this->record($token, $a);
        static::assertFalse($sessions->load($token, $this->channel['id'])->isStored(), 'nothing is stored without a statement');
        $read = $this->read($token);
        static::assertFalse($read['consent'] ?? null);
        static::assertSame([], $read['products'] ?? null);

        // consent stated: views are recorded (uppercase id, LRN-0001)
        static::assertSame([true, false], $this->consent('POST', ['recentlyViewed' => true], $token));
        $this->record($token, strtoupper($a));
        $this->record($token, $b);
        static::assertSame([$b, $a], self::ids($this->read($token)));

        // an omitted key stays as it is; an empty body changes nothing
        static::assertSame([true, true], $this->consent('POST', ['statistics' => true], $token));
        static::assertSame([true, true], $this->consent('POST', [], $token));
        static::assertSame([true, true], $this->consent('GET', null, $token));

        // a value that isn't a boolean: 400 with the code, nothing changes
        $invalid = $this->storeApi($this->channel, 'POST', StoreApiConventions::PATH_CONSENT_UPDATE, ['recentlyViewed' => 'false'], $token);
        static::assertSame(Response::HTTP_BAD_REQUEST, $invalid->getStatusCode());
        $errors = static::json($invalid, 400)['errors'] ?? null;
        static::assertIsArray($errors);
        static::assertIsArray($errors[0] ?? null);
        static::assertSame(StoreApiConventions::ERROR_INVALID_PARAMETER, $errors[0]['code'] ?? null);
        static::assertSame([true, true], $this->consent('GET', null, $token));

        // withdrawal: the history is gone in the same request; statistics consent stays
        static::assertSame([false, true], $this->consent('POST', ['recentlyViewed' => false], $token));
        static::assertTrue($sessions->load($token, $this->channel['id'])->getGuestList()->isEmpty());
        static::assertSame([], self::ids($this->read($token)));

        // and no view is recorded any more
        $this->record($token, $a);
        static::assertTrue($sessions->load($token, $this->channel['id'])->getGuestList()->isEmpty());
    }

    public function testCustomerWithdrawalDeletesTheStoredListAndStatisticsConsentLinksTheCustomer(): void
    {
        [$a, $b] = [$this->createVariantFamily($this->channel, 1)['parentId'], $this->createVariantFamily($this->channel, 1)['parentId']];
        $customer = $this->createStoreApiCustomer($this->channel);
        $token = $this->storeApiLogin($this->channel, $customer);
        $sessions = static::service(ApiSessionStore::class);
        $store = new DbalRecentlyViewedStore(static::connection());

        // statistics consent of a logged-in customer links the customer to the token (attribution across sessions)
        static::assertSame([true, true], $this->consent('POST', ['recentlyViewed' => true, 'statistics' => true], $token));
        static::assertSame($customer['id'], $sessions->load($token, $this->channel['id'])->getCustomerId());

        // a customer's views go to the customer's stored list (shared with storefronts), not the token
        $this->record($token, $a);
        usleep(2000);
        $this->record($token, $b);
        static::assertSame([$b, $a], array_keys($store->fetch($customer['id'], 0, 100)));
        static::assertTrue($sessions->load($token, $this->channel['id'])->getGuestList()->isEmpty());
        static::assertSame([$b, $a], self::ids($this->read($token)));

        // withdrawing recently viewed deletes the stored list in the same request
        static::assertSame([false, true], $this->consent('POST', ['recentlyViewed' => false], $token));
        static::assertSame([], $store->fetch($customer['id'], 0, 100));

        // withdrawing statistics unlinks the customer
        static::assertSame([false, false], $this->consent('POST', ['statistics' => false], $token));
        static::assertNull($sessions->load($token, $this->channel['id'])->getCustomerId());
        static::assertSame(0, (int) static::connection()->fetchOne(
            'SELECT COUNT(*) FROM ' . ApiSessionStore::TABLE . ' WHERE customer_id = :id',
            ['id' => Uuid::fromHexToBytes($customer['id'])],
        ));
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{mixed, mixed} [recentlyViewed, statistics]
     */
    private function consent(string $method, ?array $body, string $token): array
    {
        $path = $method === 'GET' ? StoreApiConventions::PATH_CONSENT : StoreApiConventions::PATH_CONSENT_UPDATE;
        $response = $this->storeApi($this->channel, $method, $path, $body, $token);
        $data = static::json($response);
        static::assertSame(StoreApiConventions::ALIAS_CONSENT, $data['apiAlias'] ?? null);
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        return [$data[StoreApiConventions::CONSENT_RECENTLY_VIEWED] ?? null, $data[StoreApiConventions::CONSENT_STATISTICS] ?? null];
    }

    private function record(string $token, string $productId): void
    {
        $response = $this->storeApi($this->channel, 'POST', StoreApiConventions::PATH_RECENTLY_VIEWED_RECORD, ['productId' => $productId], $token);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $token): array
    {
        return static::json($this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_RECENTLY_VIEWED, token: $token));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private static function ids(array $data): array
    {
        static::assertIsArray($data['products'] ?? null);

        return array_values(array_map(static fn (mixed $product): string => \is_array($product) && \is_string($product['id'] ?? null) ? $product['id'] : '', $data['products']));
    }
}
