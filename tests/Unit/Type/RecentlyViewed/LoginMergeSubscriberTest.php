<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\GuestHistoryCookie;
use Mn\Recommendations\Type\RecentlyViewed\LoginMergeSubscriber;
use Mn\Recommendations\Type\RecentlyViewed\PurgeRecentlyViewedTask;
use Mn\Recommendations\Type\RecentlyViewed\PurgeRecentlyViewedTaskHandler;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Event\CustomerLoginEvent;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The login merge (R5) and the purge task (R3).
 */
class LoginMergeSubscriberTest extends TestCase
{
    private const NOW = 1_795_000_000_000;

    private const MINUTE = 60_000;

    private StaticRecentlyViewedStore $store;

    private RequestStack $requestStack;

    private RecentlyViewedHistory $history;

    private LoginMergeSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->store = new StaticRecentlyViewedStore();
        $this->requestStack = new RequestStack();
        $clock = new MockClock(\DateTimeImmutable::createFromFormat('U', (string) intdiv(self::NOW, 1000)) ?: throw new \LogicException());
        $this->history = new RecentlyViewedHistory($this->store, $clock);
        $this->subscriber = new LoginMergeSubscriber($this->history, $this->requestStack);
    }

    public function testGuestListIsMergedIntoTheCustomerListAndTheCookieExpired(): void
    {
        // R5: guest (X, Y) + customer (Y, Z) → X, Y, Z
        $this->store->lists['c1'] = [md5('y') => self::NOW - 5 * self::MINUTE, md5('z') => self::NOW - 6 * self::MINUTE];
        $request = self::request([md5('x') => self::NOW - self::MINUTE, md5('y') => self::NOW - 2 * self::MINUTE]);
        $this->requestStack->push($request);

        $this->subscriber->onLogin(self::login('c1'));

        static::assertSame([md5('x'), md5('y'), md5('z')], array_keys($this->store->lists['c1']));

        $response = $this->respond($request);
        $cookies = $response->headers->getCookies();
        static::assertCount(1, $cookies);
        static::assertSame(GuestHistoryCookie::NAME, $cookies[0]->getName());
        static::assertTrue($cookies[0]->isCleared());
    }

    public function testWithoutConsentNothingIsMergedButTheCookieIsExpired(): void
    {
        $request = self::request([md5('x') => self::NOW - self::MINUTE], consent: false);
        $this->requestStack->push($request);

        $this->subscriber->onLogin(self::login('c1'));

        static::assertSame([], $this->store->writes);
        static::assertTrue($this->respond($request)->headers->getCookies()[0]->isCleared());
    }

    public function testNoGuestCookieNoChange(): void
    {
        $request = new Request(cookies: [ConsentCookie::NAME => '1']);
        $this->requestStack->push($request);

        $this->subscriber->onLogin(self::login('c1'));

        static::assertSame([], $this->store->writes);
        static::assertSame([], $this->respond($request)->headers->getCookies());
    }

    public function testGuestAccountsKeepTheirCookie(): void
    {
        $request = self::request([md5('x') => self::NOW - self::MINUTE]);
        $this->requestStack->push($request);

        $this->subscriber->onLogin(self::login('g1', guest: true));

        static::assertSame([], $this->store->writes);
        static::assertSame([], $this->respond($request)->headers->getCookies());
    }

    public function testSubRequestResponsesAreUntouched(): void
    {
        $request = self::request([md5('x') => self::NOW - self::MINUTE]);
        $this->requestStack->push($request);
        $this->subscriber->onLogin(self::login('c1'));

        $response = new Response();
        $this->subscriber->onResponse(new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST, $response));

        static::assertSame([], $response->headers->getCookies());
    }

    public function testPurgeTaskDeletesEntriesOlderThanThirtyDays(): void
    {
        $this->store->lists['c1'] = [
            md5('old') => self::NOW - RecentlyViewedList::MAX_AGE_MS - 1,
            md5('new') => self::NOW - self::MINUTE,
        ];

        /** @var StaticEntityRepository<ScheduledTaskCollection> $tasks */
        $tasks = new StaticEntityRepository([]);
        (new PurgeRecentlyViewedTaskHandler($tasks, new NullLogger(), $this->history))->run();

        static::assertSame([md5('new')], array_keys($this->store->lists['c1']));
        static::assertSame('mn_recommendations.purge_recently_viewed', PurgeRecentlyViewedTask::getTaskName());
        static::assertSame(86_400, PurgeRecentlyViewedTask::getDefaultInterval());
    }

    /**
     * @param array<string, int> $guestEntries
     */
    private static function request(array $guestEntries, bool $consent = true): Request
    {
        $cookies = [GuestHistoryCookie::NAME => GuestHistoryCookie::encode(RecentlyViewedList::fromEntries($guestEntries, self::NOW))];
        if ($consent) {
            $cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        }

        return new Request(cookies: $cookies);
    }

    private static function login(string $customerId, bool $guest = false): CustomerLoginEvent
    {
        $customer = new CustomerEntity();
        $customer->setId($customerId);
        $customer->setGuest($guest);

        return new CustomerLoginEvent(Generator::generateSalesChannelContext(), $customer, 'token');
    }

    private function respond(Request $request): Response
    {
        $response = new Response();
        $this->subscriber->onResponse(new ResponseEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response));

        return $response;
    }
}
