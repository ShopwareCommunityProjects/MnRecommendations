<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\DbalRecentlyViewedStore;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedType;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Store API login (FEAT-0008 T3; R9, R10, R13): the guest token's list
 * merges into the customer's stored list, which is the same on every token
 * of the customer and in the storefront; consent and origins move to the
 * new token, the customer is linked only with statistics consent, and a
 * token without a consent statement leaves the new token's consent alone.
 *
 * Core's CartRestorer gives a customer who already has a context token that
 * token again on login, so the "new" token is the customer's earlier one;
 * the tests assert this. A guest account (checkout without registration)
 * keeps its guest list on the new token and is never linked.
 *
 * The storefront half of R9 runs the storefront's path of the pipeline
 * (RecommendationService with the consent cookie, no Store API scope) in
 * the base storefront channel, not a full storefront page request.
 *
 * Runs in a throwaway headless channel with its own customer and products.
 */
class RecentlyViewedLoginTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    /** @var array{id: string, accessKey: string, languageId: string, germanLanguageId: string|null} */
    private array $channel;

    private ?string $setupId = null;

    /** The guest account the register route created (not a StoreApiTestTrait customer). */
    private ?string $guestAccountId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->channel = $this->createHeadlessChannel();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->setupId !== null) {
                static::repository('mn_recommendation_setup')->delete([['id' => $this->setupId]], static::adminContext());
                $this->setupId = null;
            }
            if ($this->guestAccountId !== null) {
                $id = ['id' => Uuid::fromHexToBytes($this->guestAccountId)];
                static::connection()->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', $id);
                static::connection()->executeStatement('DELETE FROM sales_channel_api_context WHERE customer_id = :id', $id);
                static::repository('customer')->delete([['id' => $this->guestAccountId]], static::adminContext());
                $this->guestAccountId = null;
            }
            $this->tearDownStoreApi();
        } finally {
            parent::tearDown();
        }
    }

    public function testGuestViewsMergeIntoTheCustomersListOnEveryTokenAndInTheStorefront(): void
    {
        $products = [];
        for ($i = 0; $i < 5; ++$i) {
            $products[] = $this->createVariantFamily($this->channel, 1)['parentId'];
        }
        // the same products in the base storefront channel (the visibilities go with the products)
        $this->makeVisibleIn(['id' => static::salesChannelId(), 'accessKey' => '', 'languageId' => '', 'germanLanguageId' => null], $products);
        $customer = $this->createStoreApiCustomer($this->channel);

        // earlier, on device B: the customer viewed 3 and 4
        $tokenB = $this->storeApiLogin($this->channel, $customer);
        $this->consent($tokenB, ['recentlyViewed' => true]);
        $this->record($tokenB, $products[3]);
        $this->record($tokenB, $products[4]);

        // now, as a guest on this device: 0, 1, 2
        $guest = static::contextToken($this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_CONSENT));
        $this->consent($guest, ['recentlyViewed' => true]);
        foreach ([0, 1, 2] as $i) {
            $this->record($guest, $products[$i]);
        }

        $new = $this->storeApiLogin($this->channel, $customer, $guest);

        // core's CartRestorer gives the customer token B again, so "the new token" and "token B" are one token here
        static::assertSame($tokenB, $new);

        // all 5, by view time, on that token
        $expected = [$products[2], $products[1], $products[0], $products[4], $products[3]];
        static::assertSame($expected, $this->read($new));

        // the guest token's row is gone, and the new token holds no guest list (the customer's list is stored)
        $sessions = static::service(ApiSessionStore::class);
        static::assertFalse($sessions->load($guest, $this->channel['id'])->isStored());
        static::assertTrue($sessions->load($new, $this->channel['id'])->getGuestList()->isEmpty());

        // in a storefront of the same shop, with the consent cookie: the same list
        $this->setupId = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $this->setupId,
            'name' => 'MnRecommendations Store API login merge',
            'type' => RecentlyViewedType::NAME,
            'active' => true,
            'maxProducts' => 20,
        ]], static::adminContext());
        $storefront = static::service(RecommendationService::class)->recommend(
            (new RecommendationRequest($this->setupId, StoreApiConventions::ELEMENT_PLACEMENT))->withRequest(new Request(cookies: [ConsentCookie::NAME => ConsentCookie::VALUE])),
            $this->salesChannelContext($customer['id']),
        );
        static::assertSame($expected, array_values(array_map(strval(...), $storefront->getProducts()->getIds())));
    }

    public function testLoginCarriesConsentAndOriginsAndLinksTheCustomerOnlyWithStatisticsConsent(): void
    {
        $customer = $this->createStoreApiCustomer($this->channel);
        $sessions = static::service(ApiSessionStore::class);
        $origin = static fn (string $productId): array => ['productId' => $productId, 'setupId' => Uuid::randomHex(), 'placement' => 'cart', 'pageType' => ''];

        // 1. recently-viewed consent only: carried over, the customer is not linked
        $guest = $this->guestToken();
        $this->consent($guest, ['recentlyViewed' => true, 'statistics' => false]);
        $sessions->addOrigins($guest, $this->channel['id'], [$first = $origin(Uuid::randomHex())]);
        $new = $this->storeApiLogin($this->channel, $customer, $guest);
        $session = $sessions->load($new, $this->channel['id']);
        static::assertTrue($session->hasRecentlyViewedConsent());
        static::assertFalse($session->hasStatisticsConsent());
        static::assertNull($session->getCustomerId());
        static::assertSame([$first['productId']], array_column($session->getOrigins(), 'productId'), 'the origins move to the new token');
        static::assertSame([true, false], $this->consent($new));

        // 2. statistics consent: carried over and the customer is linked
        $guest = $this->guestToken();
        $this->consent($guest, ['recentlyViewed' => false, 'statistics' => true]);
        $sessions->addOrigins($guest, $this->channel['id'], [$second = $origin(Uuid::randomHex())]);
        $new = $this->storeApiLogin($this->channel, $customer, $guest);
        $session = $sessions->load($new, $this->channel['id']);
        static::assertFalse($session->hasRecentlyViewedConsent(), 'the guest token\'s statement wins, also a withdrawal');
        static::assertTrue($session->hasStatisticsConsent());
        static::assertSame($customer['id'], $session->getCustomerId());
        static::assertContains($second['productId'], array_column($session->getOrigins(), 'productId'));

        // 3. a guest token without a statement (origins only): the new token keeps its own consent
        $this->consent($new, ['recentlyViewed' => true, 'statistics' => true]);
        $customerToken = $new;
        $guest = $this->guestToken();
        $sessions->addOrigins($guest, $this->channel['id'], [$third = $origin(Uuid::randomHex())]);
        $new = $this->storeApiLogin($this->channel, $customer, $guest);
        // CartRestorer gives the customer's token again: its own statement stays
        static::assertSame($customerToken, $new);
        $session = $sessions->load($new, $this->channel['id']);
        static::assertTrue($session->hasRecentlyViewedConsent());
        static::assertTrue($session->hasStatisticsConsent());
        static::assertSame($customer['id'], $session->getCustomerId());
        static::assertContains($third['productId'], array_column($session->getOrigins(), 'productId'));
        static::assertFalse($sessions->load($guest, $this->channel['id'])->isStored());
    }

    public function testAGuestAccountKeepsItsListOnTheNewTokenAndIsNeverLinked(): void
    {
        // before the first request: the channel's cached context then has the domain
        $storefrontUrl = $this->frontendDomain();
        $products = [];
        for ($i = 0; $i < 3; ++$i) {
            $products[] = $this->createVariantFamily($this->channel, 1)['parentId'];
        }

        $guest = $this->guestToken();
        $this->consent($guest, ['recentlyViewed' => true, 'statistics' => true]);
        foreach ($products as $productId) {
            $this->record($guest, $productId);
        }

        // checkout without registration: a guest account, logged in by the register route
        $country = static::connection()->fetchOne('SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($this->channel['id'])]);
        static::assertIsString($country);
        $email = 'mn-recommendations-api-guest-' . Uuid::randomHex() . '@example.com';
        $register = $this->storeApi($this->channel, 'POST', '/store-api/account/register', [
            'guest' => true,
            'email' => $email,
            'firstName' => 'Guest',
            'lastName' => 'Account',
            'acceptedDataProtection' => true,
            'storefrontUrl' => $storefrontUrl,
            'billingAddress' => ['firstName' => 'Guest', 'lastName' => 'Account', 'street' => 'Teststraße 1', 'zipcode' => '10115', 'city' => 'Berlin', 'countryId' => $country],
        ], $guest);
        $guestAccountId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM customer WHERE email = :email', ['email' => $email]);
        if (\is_string($guestAccountId)) {
            $this->guestAccountId = $guestAccountId;
        }
        static::assertSame(200, $register->getStatusCode(), (string) $register->getContent());
        static::assertIsString($guestAccountId);
        $new = static::contextToken($register);
        static::assertNotSame($guest, $new);

        // the same 3, newest first, on the new token; nothing in the customers' table
        static::assertSame(array_reverse($products), $this->read($new));
        static::assertSame(0, (int) static::connection()->fetchOne(
            'SELECT COUNT(*) FROM ' . DbalRecentlyViewedStore::TABLE . ' WHERE customer_id = :id',
            ['id' => Uuid::fromHexToBytes($guestAccountId)],
        ));

        // the old row is gone; statistics consent moved, but a guest account is never linked
        $sessions = static::service(ApiSessionStore::class);
        static::assertFalse($sessions->load($guest, $this->channel['id'])->isStored());
        $session = $sessions->load($new, $this->channel['id']);
        static::assertTrue($session->hasStatisticsConsent());
        static::assertNull($session->getCustomerId());
    }

    /**
     * The headless frontend's URL as a domain of the test channel, as a
     * headless shop registers it. The register route checks `storefrontUrl`
     * against the channel's domains: Shopware 6.7.14 on every registration,
     * 6.7.16 only with double opt-in. Without a domain 6.7.14 answers 400
     * (NO_SUCH_CHOICE_ERROR, no choices). Goes with the channel. Created
     * before the channel's first request, so no cached context lacks it.
     */
    private function frontendDomain(): string
    {
        $url = 'http://mn-recommendations-headless-' . substr($this->channel['id'], 0, 12) . '.test';
        $snippetSetId = static::connection()->fetchOne('SELECT LOWER(HEX(snippet_set_id)) FROM sales_channel_domain WHERE sales_channel_id = :id ORDER BY created_at LIMIT 1', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        $currencyId = static::connection()->fetchOne('SELECT LOWER(HEX(currency_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($this->channel['id'])]);
        static::assertIsString($snippetSetId);
        static::assertIsString($currencyId);
        static::repository('sales_channel_domain')->create([[
            'salesChannelId' => $this->channel['id'],
            'url' => $url,
            'languageId' => $this->channel['languageId'],
            'currencyId' => $currencyId,
            'snippetSetId' => $snippetSetId,
        ]], static::adminContext());

        return $url;
    }

    private function guestToken(): string
    {
        return static::contextToken($this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_CONSENT));
    }

    /**
     * States consent (with a body) or reads it; returns [recentlyViewed, statistics].
     *
     * @param array<string, bool>|null $body
     *
     * @return array{mixed, mixed}
     */
    private function consent(string $token, ?array $body = null): array
    {
        $response = $body === null
            ? $this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_CONSENT, token: $token)
            : $this->storeApi($this->channel, 'POST', StoreApiConventions::PATH_CONSENT_UPDATE, $body, $token);
        $data = static::json($response);

        return [$data[StoreApiConventions::CONSENT_RECENTLY_VIEWED] ?? null, $data[StoreApiConventions::CONSENT_STATISTICS] ?? null];
    }

    private function record(string $token, string $productId): void
    {
        $response = $this->storeApi($this->channel, 'POST', StoreApiConventions::PATH_RECENTLY_VIEWED_RECORD, ['productId' => $productId], $token);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        // distinct view times (ms), so the merge order is defined
        usleep(2000);
    }

    /**
     * @return list<string>
     */
    private function read(string $token): array
    {
        $data = static::json($this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_RECENTLY_VIEWED, token: $token));
        static::assertTrue($data['consent'] ?? null);
        static::assertIsArray($data['products'] ?? null);

        return array_values(array_map(static fn (mixed $product): string => \is_array($product) && \is_string($product['id'] ?? null) ? $product['id'] : '', $data['products']));
    }
}
