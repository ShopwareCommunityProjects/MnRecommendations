<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\StoreApi\RecentlyViewed\ApiRecentlyViewedHistory;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\GuestHistoryCookie;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedType;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The type "recentlyViewed" (R1, R2, R6).
 */
class RecentlyViewedTypeTest extends TestCase
{
    private const NOW = 1_795_000_000_000;

    private StaticRecentlyViewedStore $store;

    private RequestStack $requestStack;

    private RecentlyViewedType $type;

    private ApiRecentlyViewedHistory&MockObject $apiHistory;

    protected function setUp(): void
    {
        $this->store = new StaticRecentlyViewedStore();
        $this->requestStack = new RequestStack();
        $clock = new MockClock(\DateTimeImmutable::createFromFormat('U.v', \sprintf('%d.%03d', intdiv(self::NOW, 1000), self::NOW % 1000)) ?: throw new \LogicException());
        $this->apiHistory = $this->createMock(ApiRecentlyViewedHistory::class);
        $this->type = new RecentlyViewedType(new RecentlyViewedHistory($this->store, $clock), $this->requestStack, $this->apiHistory);
    }

    public function testContract(): void
    {
        static::assertSame('recentlyViewed', $this->type->getName());
        static::assertTrue($this->type->isShopperSpecific());
        static::assertFalse($this->type->requiresSourceProduct());
        static::assertTrue($this->type->isAvailable(Contexts::guest()));
        static::assertSame([], $this->type->validateConfig([]));
        static::assertSame([], $this->type->validateConfig(['v' => 1]));
        static::assertSame([RecentlyViewedType::ERROR_UNSUPPORTED_VERSION], $this->type->validateConfig(['v' => 2]));
        static::assertSame([RecentlyViewedType::ERROR_UNKNOWN_KEY], $this->type->validateConfig(['v' => 1, 'limit' => 5]));
        static::assertSame([RecentlyViewedType::ERROR_UNKNOWN_KEY], $this->type->validateConfig(['rules' => []]));
        static::assertSame([RecentlyViewedType::ERROR_UNSUPPORTED_VERSION, RecentlyViewedType::ERROR_UNKNOWN_KEY], $this->type->validateConfig(['v' => 2, 'x' => 1]));
    }

    public function testGuestListNewestFirstWithoutTheCurrentProduct(): void
    {
        // R1: A, B, C viewed, now on D → C, B, A; on C → B, A (R6)
        $request = self::guestRequest(['a', 'b', 'c', 'd']);

        $onD = $this->candidates(RecommendationRequest::forProduct(md5('s'), 'mn-recommendations', md5('d'))->withRequest($request));
        static::assertSame([md5('c'), md5('b'), md5('a')], $onD);

        $onC = $this->candidates((new RecommendationRequest(md5('s'), 'mn-recommendations'))->withCurrentProductId(md5('c'))->withRequest($request));
        static::assertSame([md5('d'), md5('b'), md5('a')], $onC);
    }

    public function testWithoutConsentNothingIsReturned(): void
    {
        // R2: the cookie may still be there, but without consent it is not read
        $request = self::guestRequest(['a', 'b'], consent: false);

        static::assertSame([], $this->candidates((new RecommendationRequest(md5('s'), 'x'))->withRequest($request)));

        $this->store->lists['c1'] = [md5('a') => self::NOW - 1];
        static::assertSame([], $this->candidates((new RecommendationRequest(md5('s'), 'x'))->withRequest(new Request()), Contexts::customer('c1')));
    }

    public function testCustomerListComesFromTheStore(): void
    {
        $this->store->lists['c1'] = [md5('a') => self::NOW - 3, md5('b') => self::NOW - 2, md5('old') => self::NOW - RecentlyViewedList::MAX_AGE_MS - 1];
        $request = new Request(cookies: [ConsentCookie::NAME => '1', GuestHistoryCookie::NAME => md5('guest') . '.' . self::NOW]);

        static::assertSame([md5('b'), md5('a')], $this->candidates((new RecommendationRequest(md5('s'), 'x'))->withRequest($request), Contexts::customer('c1')));
    }

    public function testFallsBackToTheCurrentRequestAndHonoursTheLimit(): void
    {
        $this->requestStack->push(self::guestRequest(['a', 'b', 'c']));

        $ids = $this->type->getCandidates(new RecommendationRequest(md5('s'), 'x'), new SetupEntity(), 2, Contexts::guest())->getIds();

        static::assertSame([md5('c'), md5('b')], $ids);
    }

    public function testWithoutAnyRequestNothingIsReturned(): void
    {
        static::assertSame([], $this->candidates(new RecommendationRequest(md5('s'), 'x')));
    }

    public function testStorefrontRequestsNeverReadTheStoreApiHistory(): void
    {
        // R21: the cookie path stays as it is
        $this->apiHistory->expects(static::never())->method('consentedProductIds');

        static::assertSame([md5('b'), md5('a')], $this->candidates((new RecommendationRequest(md5('s'), 'x'))->withRequest(self::guestRequest(['a', 'b']))));
    }

    public function testStoreApiRequestsReadTheContextTokensHistoryNotTheCookies(): void
    {
        // FEAT-0008 R8: consent and list of the context token; cookies are ignored
        $request = self::guestRequest(['x', 'y']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, [StoreApiRouteScope::ID]);
        $this->apiHistory->method('consentedProductIds')->willReturnOnConsecutiveCalls([md5('c'), md5('b'), md5('a')], null);

        $onB = (new RecommendationRequest(md5('s'), 'x'))->withCurrentProductId(md5('b'))->withRequest($request);
        static::assertSame([md5('c'), md5('a')], $this->candidates($onB));

        // without consent on the token: nothing, even with the consent cookie
        static::assertSame([], $this->candidates($onB));
    }

    /**
     * @return list<string>
     */
    private function candidates(RecommendationRequest $request, ?SalesChannelContext $context = null): array
    {
        return $this->type->getCandidates($request, new SetupEntity(), 24, $context ?? Contexts::guest())->getIds();
    }

    /**
     * @param list<string> $viewed oldest first
     */
    private static function guestRequest(array $viewed, bool $consent = true): Request
    {
        $list = RecentlyViewedList::empty();
        foreach ($viewed as $i => $name) {
            $list = $list->record(md5($name), self::NOW - 1000 + $i);
        }
        $cookies = [GuestHistoryCookie::NAME => GuestHistoryCookie::encode($list)];
        if ($consent) {
            $cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        }

        return new Request(cookies: $cookies);
    }

}
