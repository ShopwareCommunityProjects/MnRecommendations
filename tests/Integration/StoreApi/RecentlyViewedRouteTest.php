<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedType;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Recently viewed through the Store API (FEAT-0008 T3; R7, R8): read,
 * record and clear on a guest context token, the storefront's list rules
 * (20 newest, 30 days, offline products and the current product never
 * shown), parity with a `recentlyViewed` setup through the pipeline (the
 * type's Store API branch, LRN-0007) and the error cases.
 *
 * Runs in a throwaway headless channel with its own products and setup.
 */
class RecentlyViewedRouteTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    /** @var array{id: string, accessKey: string, languageId: string, germanLanguageId: string|null} */
    private array $channel;

    private ?string $setupId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->channel = $this->createHeadlessChannel();
    }

    protected function tearDown(): void
    {
        try {
            Clock::set(new NativeClock());
            if ($this->setupId !== null) {
                static::repository('mn_recommendation_setup')->delete([['id' => $this->setupId]], static::adminContext());
                $this->setupId = null;
            }
            $this->tearDownStoreApi();
        } finally {
            parent::tearDown();
        }
    }

    public function testTwentyNewestWithoutOldOfflineAndCurrentProductsAndEmptyAfterClear(): void
    {
        // 22 products: 0 viewed 31 days ago, 1..21 viewed in order (21 newest), 5 goes offline, 12 is the current product Q
        $products = $this->createProducts(22);
        $token = $this->guestToken();
        static::assertSame(['recentlyViewed' => true, 'statistics' => false], self::consent(static::json($this->storeApi($this->channel, 'POST', StoreApiConventions::PATH_CONSENT_UPDATE, ['recentlyViewed' => true], $token))));

        $now = new \DateTimeImmutable('@' . time());
        Clock::set(new MockClock($now->modify('-31 days')));
        $this->record($token, $products[0]);
        foreach (\array_slice($products, 1) as $i => $productId) {
            Clock::set(new MockClock($now->modify('-' . (21 - $i) . ' seconds')));
            // uppercase ids are accepted (LRN-0001)
            $this->record($token, $i % 2 === 0 ? strtoupper($productId) : $productId);
        }
        Clock::set(new MockClock($now));
        static::repository('product')->update([['id' => $products[5], 'active' => false]], static::adminContext());
        $current = $products[12];

        $response = $this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_RECENTLY_VIEWED, token: $token, query: ['productId' => strtoupper($current)]);
        $read = static::json($response);
        static::assertSame(StoreApiConventions::ALIAS_RECENTLY_VIEWED, $read['apiAlias'] ?? null);
        static::assertTrue($read['consent'] ?? null);
        self::assertNoStore($response);

        // the list keeps the 20 newest views (2..21; 0 is too old, 1 is the 21st); 5 is offline, 12 the current product
        $expected = array_values(array_diff(array_reverse(\array_slice($products, 2)), [$products[5], $current]));
        $ids = self::productIds($read);
        static::assertSame($expected, $ids);
        static::assertLessThanOrEqual(20, \count($ids));
        static::assertNotContains($products[0], $ids, 'the view 31 days old');

        // the same read through POST with the id in the body
        static::assertSame($expected, self::productIds(static::json($this->storeApi($this->channel, 'POST', StoreApiConventions::PATH_RECENTLY_VIEWED, ['productId' => $current], $token))));

        // parity: a `recentlyViewed` setup through the pipeline, with the type's Store API branch, shows the same products
        static::assertSame($expected, $this->pipelineIds($token, $current));

        // clear: 204, then empty (consent stays)
        $clear = $this->storeApi($this->channel, 'DELETE', StoreApiConventions::PATH_RECENTLY_VIEWED_CLEAR, token: $token);
        static::assertSame(Response::HTTP_NO_CONTENT, $clear->getStatusCode());
        $afterClear = static::json($this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_RECENTLY_VIEWED, token: $token));
        static::assertSame([], self::productIds($afterClear));
        static::assertTrue($afterClear['consent'] ?? null);
        static::assertTrue(static::service(ApiSessionStore::class)->load($token, $this->channel['id'])->getGuestList()->isEmpty());
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>|null, array<string, scalar>, int, string|null}>
     */
    public static function errorCases(): iterable
    {
        yield 'read: malformed productId' => ['GET', StoreApiConventions::PATH_RECENTLY_VIEWED, null, ['productId' => 'not-an-id'], 400, StoreApiConventions::ERROR_INVALID_ID];
        yield 'read: productId that is not a string' => ['POST', StoreApiConventions::PATH_RECENTLY_VIEWED, ['productId' => ['a']], [], 400, StoreApiConventions::ERROR_INVALID_ID];
        yield 'read: unknown productId' => ['GET', StoreApiConventions::PATH_RECENTLY_VIEWED, null, ['productId' => strtoupper(Uuid::randomHex())], 200, null];
        yield 'record: malformed productId' => ['POST', StoreApiConventions::PATH_RECENTLY_VIEWED_RECORD, ['productId' => 'x'], [], 204, null];
        yield 'record: no body' => ['POST', StoreApiConventions::PATH_RECENTLY_VIEWED_RECORD, null, [], 204, null];
        yield 'record: productId that is not a string' => ['POST', StoreApiConventions::PATH_RECENTLY_VIEWED_RECORD, ['productId' => 42], [], 204, null];
        yield 'clear without consent' => ['DELETE', StoreApiConventions::PATH_RECENTLY_VIEWED_CLEAR, null, [], 204, null];
    }

    /**
     * R7: documented errors or empty results, never a server error.
     *
     * @param array<string, mixed>|null $body
     * @param array<string, scalar> $query
     *
     * @dataProvider errorCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('errorCases')]
    public function testErrorCases(string $method, string $path, ?array $body, array $query, int $status, ?string $code): void
    {
        $response = $this->storeApi($this->channel, $method, $path, $body, $this->guestToken(), query: $query);

        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());
        if ($code !== null) {
            $errors = static::json($response, $status)['errors'] ?? null;
            static::assertIsArray($errors);
            static::assertIsArray($errors[0] ?? null);
            static::assertSame($code, $errors[0]['code'] ?? null);
        }
        if ($status === 200) {
            static::assertSame([], self::productIds(static::json($response)));
        }
    }

    /**
     * Products visible in the channel: parents of one-variant families (the parent is shown while its variant is available).
     *
     * @return list<string>
     */
    private function createProducts(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $this->createVariantFamily($this->channel, 1)['parentId'];
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private static function productIds(array $data): array
    {
        static::assertIsArray($data['products'] ?? null);
        $ids = [];
        foreach ($data['products'] as $product) {
            static::assertIsArray($product);
            static::assertSame('product', $product['apiAlias'] ?? null);
            static::assertIsString($product['id'] ?? null);
            $ids[] = $product['id'];
        }

        return $ids;
    }

    private function guestToken(): string
    {
        return static::contextToken($this->storeApi($this->channel, 'GET', StoreApiConventions::PATH_CONSENT));
    }

    private function record(string $token, string $productId): void
    {
        $response = $this->storeApi($this->channel, 'POST', StoreApiConventions::PATH_RECENTLY_VIEWED_RECORD, ['productId' => $productId], $token);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * What a `recentlyViewed` setup (20 products) shows on the current product for the token.
     *
     * @return list<string>
     */
    private function pipelineIds(string $token, string $current): array
    {
        $this->setupId = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $this->setupId,
            'name' => 'MnRecommendations Store API recently viewed parity',
            'type' => RecentlyViewedType::NAME,
            'active' => true,
            'maxProducts' => 20,
        ]], static::adminContext());

        $request = new Request();
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StoreApiRouteScope::ID]);
        $context = static::service(SalesChannelContextFactory::class)->create($token, $this->channel['id']);

        $result = static::service(RecommendationService::class)->recommend(
            RecommendationRequest::forProduct($this->setupId, StoreApiConventions::ELEMENT_PLACEMENT, $current)->withRequest($request),
            $context,
        );

        return array_values(array_map(strval(...), $result->getProducts()->getIds()));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{recentlyViewed: mixed, statistics: mixed}
     */
    private static function consent(array $data): array
    {
        return ['recentlyViewed' => $data['recentlyViewed'] ?? null, 'statistics' => $data['statistics'] ?? null];
    }

    private static function assertNoStore(Response $response): void
    {
        $cacheControl = (string) $response->headers->get('Cache-Control');
        static::assertStringContainsString('no-store', $cacheControl);
        static::assertStringContainsString('private', $cacheControl);
    }
}
