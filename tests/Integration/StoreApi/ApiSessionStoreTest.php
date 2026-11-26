<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Mn\Recommendations\Cms\LayoutOptions;
use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\StoreApi\Struct\AssignedRecommendationsStruct;
use Mn\Recommendations\StoreApi\Struct\ConsentStruct;
use Mn\Recommendations\StoreApi\Struct\ElementItemStruct;
use Mn\Recommendations\StoreApi\Struct\ElementStruct;
use Mn\Recommendations\StoreApi\Struct\RecentlyViewedStruct;
use Mn\Recommendations\StoreApi\Struct\RecommendationStruct;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Api\StoreApiResponseListener;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\StoreApiResponse;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * ApiSessionStore semantics (FEAT-0008 T1; R9, R10, R13, R14): hashing,
 * consent transitions, origins, flood window, transfer on login, purge and a
 * missing table. Also the response structs through Shopware's StructEncoder.
 *
 * Runs in a throwaway headless channel with its own customer (StoreApiTestTrait).
 */
class ApiSessionStoreTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    private const START = '2026-11-26 10:00:00';

    private MockClock $clock;

    private ApiSessionStore $store;

    /** @var array{id: string, accessKey: string, languageId: string, germanLanguageId: string|null} */
    private array $channel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new MockClock(new \DateTimeImmutable(self::START, new \DateTimeZone('UTC')));
        $this->store = new ApiSessionStore(static::connection(), new NullLogger(), $this->clock);
        $this->channel = $this->createHeadlessChannel();
    }

    protected function tearDown(): void
    {
        try {
            // the session rows go with the channel and the customers (foreign keys)
            $this->tearDownStoreApi();
        } finally {
            parent::tearDown();
        }
    }

    public function testTheRawTokenIsNeverStored(): void
    {
        $token = 'mn-raw-token-' . Uuid::randomHex();
        $this->store->setConsent($token, $this->channel['id'], null, true, true);
        $this->store->saveGuestList($token, $this->channel['id'], RecentlyViewedList::empty()->record(Uuid::randomHex(), $this->nowMs()));
        $this->store->addOrigins($token, $this->channel['id'], [$this->origin(Uuid::randomHex())]);
        static::assertTrue($this->store->countReport($token, $this->channel['id'], 3));

        $columns = static::connection()->fetchFirstColumn('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table', ['table' => ApiSessionStore::TABLE]);
        static::assertSame(['token_hash'], array_values(array_filter($columns, static fn (mixed $column): bool => str_contains((string) $column, 'token'))));

        $rows = static::connection()->fetchAllAssociative('SELECT * FROM `' . ApiSessionStore::TABLE . '` WHERE sales_channel_id = :channel', ['channel' => Uuid::fromHexToBytes($this->channel['id'])]);
        static::assertCount(1, $rows);
        static::assertSame(hash('sha256', $token, true), $rows[0]['token_hash']);
        foreach ($rows[0] as $column => $value) {
            static::assertStringNotContainsString($token, (string) $value, $column);
            static::assertStringNotContainsString(bin2hex($token), bin2hex((string) $value), $column);
        }
        static::assertTrue($this->store->load($token, $this->channel['id'])->hasStatisticsConsent());
    }

    public function testConsentTransitions(): void
    {
        $customer = $this->createStoreApiCustomer($this->channel);
        $token = Uuid::randomHex();
        $productId = Uuid::randomHex();

        // no statement: no consent, nothing stored
        $session = $this->store->load($token, $this->channel['id']);
        static::assertFalse($session->hasRecentlyViewedConsent());
        static::assertFalse($session->hasStatisticsConsent());
        static::assertFalse($this->store->saveGuestList($token, $this->channel['id'], RecentlyViewedList::empty()->record($productId, $this->nowMs())));
        static::assertTrue($this->store->load($token, $this->channel['id'])->getGuestList()->isEmpty());

        // recently viewed only: the guest list is stored, no customer is linked
        $session = $this->store->setConsent($token, $this->channel['id'], $customer['id'], true, null);
        static::assertTrue($session->hasRecentlyViewedConsent());
        static::assertFalse($session->hasStatisticsConsent());
        static::assertTrue($this->store->saveGuestList($token, $this->channel['id'], RecentlyViewedList::empty()->record($productId, $this->nowMs())));
        static::assertSame([$productId], $this->store->load($token, $this->channel['id'])->getGuestList()->getProductIds());
        static::assertNull($this->customerColumn($token));

        // statistics given by a logged-in customer: the customer is linked; the omitted key stays
        $session = $this->store->setConsent($token, $this->channel['id'], strtoupper($customer['id']), null, true);
        static::assertTrue($session->hasRecentlyViewedConsent());
        static::assertTrue($session->hasStatisticsConsent());
        static::assertSame($customer['id'], $this->customerColumn($token));

        // origins: one from 25 hours ago, one now
        $this->store->addOrigins($token, $this->channel['id'], [$this->origin($old = Uuid::randomHex())]);
        $this->clock->modify('+25 hours');
        $this->store->addOrigins($token, $this->channel['id'], [$this->origin($recent = Uuid::randomHex())]);

        // withdrawing recently viewed empties the guest list
        $session = $this->store->setConsent($token, $this->channel['id'], $customer['id'], false, null);
        static::assertFalse($session->hasRecentlyViewedConsent());
        static::assertTrue($this->store->load($token, $this->channel['id'])->getGuestList()->isEmpty());

        // withdrawing statistics unlinks the customer and keeps only the visit's origins
        $session = $this->store->setConsent($token, $this->channel['id'], $customer['id'], null, false);
        static::assertFalse($session->hasStatisticsConsent());
        static::assertNull($this->customerColumn($token));
        static::assertNull($this->store->load($token, $this->channel['id'])->getCustomerId());
        static::assertSame([$recent], array_column($this->store->load($token, $this->channel['id'])->getOrigins(), 'productId'));
        static::assertNotContains($old, array_column($this->store->load($token, $this->channel['id'])->getOrigins(), 'productId'));
    }

    public function testAtMostTenOriginsTheNewestPerProduct(): void
    {
        $token = Uuid::randomHex();
        $products = [];
        for ($i = 0; $i < 12; ++$i) {
            $products[] = Uuid::randomHex();
        }

        // 12 products one second apart, then product 5 again from another setup
        foreach ($products as $productId) {
            $this->store->addOrigins($token, $this->channel['id'], [$this->origin($productId)]);
            $this->clock->sleep(1);
        }
        $newerSetup = Uuid::randomHex();
        $this->store->addOrigins($token, $this->channel['id'], [$this->origin(strtoupper($products[5]), $newerSetup)]);

        $origins = $this->store->load($token, $this->channel['id'])->getOrigins();
        static::assertCount(10, $origins);
        static::assertSame($products[5], $origins[0]['productId']);
        static::assertSame($newerSetup, $origins[0]['setupId']);
        static::assertSame($this->clock->now()->getTimestamp(), $origins[0]['ts']);
        // then the 9 newest of the rest, newest first: 11, 10, ..., 2 without 5 (0 and 1 are cut)
        $expected = array_values(array_diff(array_reverse(\array_slice($products, 2)), [$products[5]]));
        static::assertSame([$products[5], ...$expected], array_column($origins, 'productId'));

        // within one report the later entry is the newer one
        $token2 = Uuid::randomHex();
        $product = Uuid::randomHex();
        $first = Uuid::randomHex();
        $last = Uuid::randomHex();
        $this->store->addOrigins($token2, $this->channel['id'], [$this->origin($product, $first), $this->origin($product, $last)]);
        static::assertSame([$last], array_column($this->store->load($token2, $this->channel['id'])->getOrigins(), 'setupId'));
    }

    public function testTheFloodWindowAtTheLimitAndOverIt(): void
    {
        $token = Uuid::randomHex();

        static::assertTrue($this->store->countReport($token, $this->channel['id'], 250));
        static::assertTrue($this->store->countReport($token, $this->channel['id'], 50), 'exactly at the limit');
        static::assertFalse($this->store->countReport($token, $this->channel['id'], 1), 'over the limit');
        static::assertSame(StoreApiConventions::REPORT_MAX_EVENTS_PER_WINDOW, $this->store->load($token, $this->channel['id'])->getReportCount(), 'a dropped report is not counted');

        $this->clock->sleep(StoreApiConventions::REPORT_WINDOW_SECONDS - 1);
        static::assertFalse($this->store->countReport($token, $this->channel['id'], 1), 'still the same window');

        $this->clock->sleep(1);
        static::assertTrue($this->store->countReport($token, $this->channel['id'], 1), 'a new window');
        static::assertFalse($this->store->countReport(Uuid::randomHex(), $this->channel['id'], StoreApiConventions::REPORT_MAX_EVENTS_PER_WINDOW + 1), 'one report over the limit');
    }

    public function testTheTransferOnLoginMovesConsentAndOriginsAndEmptiesTheGuestList(): void
    {
        $customer = $this->createStoreApiCustomer($this->channel);

        // a guest token, and a customer token from a separate login: logging in with the guest
        // token would already run the transfer through ApiLoginSubscriber (T3)
        $guestToken = static::contextToken($this->storeApi($this->channel, 'GET', '/store-api/context'));
        $this->store->setConsent($guestToken, $this->channel['id'], null, true, true);
        $this->store->saveGuestList($guestToken, $this->channel['id'], RecentlyViewedList::empty()->record(Uuid::randomHex(), $this->nowMs()));
        $this->store->addOrigins($guestToken, $this->channel['id'], [$this->origin($guestProduct = Uuid::randomHex())]);
        $newToken = $this->storeApiLogin($this->channel, $customer);
        static::assertNotSame($guestToken, $newToken);

        // the new token already remembers an older interaction
        $this->clock->modify('-1 hour');
        $this->store->addOrigins($newToken, $this->channel['id'], [$this->origin($otherProduct = Uuid::randomHex())]);
        $this->clock->modify('+1 hour');

        $this->store->transfer($guestToken, $newToken, $this->channel['id'], $customer['id']);

        $moved = $this->store->load($newToken, $this->channel['id']);
        static::assertTrue($moved->hasRecentlyViewedConsent());
        static::assertTrue($moved->hasStatisticsConsent());
        static::assertSame($customer['id'], $moved->getCustomerId());
        static::assertSame([$guestProduct, $otherProduct], array_column($moved->getOrigins(), 'productId'));
        static::assertTrue($moved->getGuestList()->isEmpty());
        static::assertFalse($this->store->load($guestToken, $this->channel['id'])->isStored(), 'the old row is gone, with its guest list');

        // across sessions: the customer's consenting sessions since a time
        static::assertSame([$guestProduct, $otherProduct], array_column($this->store->originsForCustomer($customer['id'], $this->clock->now()->modify('-7 days')), 'productId'));
        static::assertSame([$guestProduct], array_column($this->store->originsForCustomer($customer['id'], $this->clock->now()->modify('-30 minutes')), 'productId'));

        // the same customer's consenting session in another sales channel: only without a channel filter
        $otherChannel = $this->createHeadlessChannel();
        $this->clock->modify('-30 minutes');
        $this->store->setConsent($otherToken = Uuid::randomHex(), $otherChannel['id'], $customer['id'], null, true);
        $this->store->addOrigins($otherToken, $otherChannel['id'], [$this->origin($otherChannelProduct = Uuid::randomHex())]);
        $this->clock->modify('+30 minutes');
        $since = $this->clock->now()->modify('-7 days');
        static::assertSame([$guestProduct, $otherChannelProduct, $otherProduct], array_column($this->store->originsForCustomer($customer['id'], $since), 'productId'));
        static::assertSame([$guestProduct, $otherProduct], array_column($this->store->originsForCustomer($customer['id'], $since, strtoupper($this->channel['id'])), 'productId'));
        static::assertSame([$otherChannelProduct], array_column($this->store->originsForCustomer($customer['id'], $since, $otherChannel['id']), 'productId'));
    }

    public function testAGuestViewIsRecordedOnTheCurrentListUnderTheLock(): void
    {
        $token = Uuid::randomHex();
        [$a, $b, $c] = [Uuid::randomHex(), Uuid::randomHex(), Uuid::randomHex()];

        // without recently-viewed consent nothing is stored
        static::assertFalse($this->store->recordGuestView($token, $this->channel['id'], $a));
        static::assertFalse($this->store->load($token, $this->channel['id'])->isStored());

        // with consent: newest first, server time, uppercase ids lowercased
        $this->store->setConsent($token, $this->channel['id'], null, true, null);
        static::assertTrue($this->store->recordGuestView($token, $this->channel['id'], strtoupper($a)));
        $this->clock->sleep(1);
        static::assertTrue($this->store->recordGuestView($token, $this->channel['id'], $b));
        $session = $this->store->load($token, $this->channel['id']);
        static::assertSame([$b, $a], $session->getGuestList()->getProductIds());
        static::assertSame($this->nowMs(), $session->getGuestList()->getEntries()[$b]);

        // a clear between a reader's load and its record is not undone: the view goes onto the
        // list as it is in the row now, not onto the list the reader loaded
        $loaded = $this->store->load($token, $this->channel['id']);
        $this->store->saveGuestList($token, $this->channel['id'], RecentlyViewedList::empty());
        static::assertTrue($this->store->recordGuestView($token, $this->channel['id'], $c));
        static::assertSame([$b, $a], $loaded->getGuestList()->getProductIds());
        static::assertSame([$c], $this->store->load($token, $this->channel['id'])->getGuestList()->getProductIds());

        // a withdrawal in between: consent is checked under the lock, nothing comes back
        $this->store->setConsent($token, $this->channel['id'], null, false, null);
        static::assertFalse($this->store->recordGuestView($token, $this->channel['id'], $a));
        static::assertTrue($this->store->load($token, $this->channel['id'])->getGuestList()->isEmpty());
    }

    public function testTheTransferKeepsTheNewTokensConsentWhenTheOldTokenStatedNone(): void
    {
        $customer = $this->createStoreApiCustomer($this->channel);
        $oldToken = Uuid::randomHex();
        $newToken = Uuid::randomHex();

        // B: the customer's session with statistics consent; old: only a report counter and an origin, no statement
        $this->store->setConsent($newToken, $this->channel['id'], $customer['id'], null, true);
        static::assertTrue($this->store->countReport($oldToken, $this->channel['id'], 5));
        $this->store->addOrigins($oldToken, $this->channel['id'], [$this->origin($product = Uuid::randomHex())]);
        static::assertFalse($this->store->load($oldToken, $this->channel['id'])->hasConsentStatement());

        $this->store->transfer($oldToken, $newToken, $this->channel['id'], $customer['id']);

        $session = $this->store->load($newToken, $this->channel['id']);
        static::assertTrue($session->hasStatisticsConsent());
        static::assertFalse($session->hasRecentlyViewedConsent());
        static::assertSame($customer['id'], $session->getCustomerId());
        static::assertSame($customer['id'], $this->customerColumn($newToken));
        static::assertSame([$product], array_column($session->getOrigins(), 'productId'));
        static::assertFalse($this->store->load($oldToken, $this->channel['id'])->isStored());

        // a stated withdrawal on the old token wins over the new token's consent
        $withdrawn = Uuid::randomHex();
        $this->store->setConsent($withdrawn, $this->channel['id'], null, false, false);
        $this->store->transfer($withdrawn, $newToken, $this->channel['id'], $customer['id']);
        static::assertFalse($this->store->load($newToken, $this->channel['id'])->hasStatisticsConsent());
        static::assertNull($this->customerColumn($newToken));
    }

    public function testTheContainersStoreReadsTheGlobalClock(): void
    {
        $token = Uuid::randomHex();
        Clock::set(new MockClock(new \DateTimeImmutable('2026-01-02 03:04:05', new \DateTimeZone('UTC'))));
        try {
            static::service(ApiSessionStore::class)->setConsent($token, $this->channel['id'], null, true, null);
        } finally {
            Clock::set(new NativeClock());
        }

        static::assertSame('2026-01-02 03:04:05.000', static::connection()->fetchOne(
            'SELECT updated_at FROM `' . ApiSessionStore::TABLE . '` WHERE token_hash = :hash',
            ['hash' => ApiSessionStore::hashToken($token)],
        ));
    }

    public function testAWriteThatDeadlocksIsRetried(): void
    {
        $deadlock = new DeadlockException(new class('Deadlock found when trying to get lock') extends \Exception implements \Doctrine\DBAL\Driver\Exception {
            public function getSQLState(): string
            {
                return '40001';
            }
        }, null);
        $logger = new ListLogger();

        // first attempt deadlocks, the second succeeds
        $calls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('fetchAssociative')->willReturn(false);
        $connection->method('executeStatement')->willReturn(1);
        $connection->method('transactional')->willReturnCallback(static function (\Closure $func) use (&$calls, $connection, $deadlock): mixed {
            if (++$calls === 1) {
                throw $deadlock;
            }

            return $func($connection);
        });
        $session = (new ApiSessionStore($connection, $logger, $this->clock))->setConsent('token', $this->channel['id'], null, true, null);
        static::assertTrue($session->hasRecentlyViewedConsent());
        static::assertSame(2, $calls);
        static::assertSame([], $logger->messages);

        // always deadlocking: MAX_ATTEMPTS attempts, then logged and dropped
        $calls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->method('transactional')->willReturnCallback(static function () use (&$calls, $deadlock): never {
            ++$calls;

            throw $deadlock;
        });
        static::assertFalse((new ApiSessionStore($connection, $logger, $this->clock))->countReport('token', $this->channel['id'], 1));
        static::assertSame(ApiSessionStore::MAX_ATTEMPTS, $calls);
        static::assertCount(1, $logger->messages);

        // inside a caller's transaction: no retry (the deadlock has rolled it back)
        $calls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->method('transactional')->willReturnCallback(static function () use (&$calls, $deadlock): never {
            ++$calls;

            throw $deadlock;
        });
        (new ApiSessionStore($connection, $logger, $this->clock))->addOrigins('token', $this->channel['id'], [$this->origin(Uuid::randomHex())]);
        static::assertSame(1, $calls);
    }

    public function testThePurgeDeletesOldRowsAndRowsWithoutConsentAfterADay(): void
    {
        $rows = [
            'consent, 31 days' => ['-31 days', true, false],
            'no consent, 25 hours' => ['-25 hours', false, false],
            'no consent, 23 hours' => ['-23 hours', false, true],
            'consent, 25 hours' => ['-25 hours', true, true],
        ];
        $tokens = array_map(static fn (): string => Uuid::randomHex(), $rows);
        foreach ($rows as $name => [$age, $consent]) {
            $this->clock->modify($age);
            $consent
                ? $this->store->setConsent($tokens[$name], $this->channel['id'], null, true, null)
                : $this->store->countReport($tokens[$name], $this->channel['id'], 1);
            $this->clock->modify('@' . (new \DateTimeImmutable(self::START, new \DateTimeZone('UTC')))->getTimestamp());
        }

        $this->store->purge();

        foreach ($rows as $name => [, , $kept]) {
            static::assertSame($kept, $this->store->load($tokens[$name], $this->channel['id'])->isStored(), $name);
        }
    }

    public function testAMissingTableMeansAnEmptySessionAndWritesAreLoggedAndDropped(): void
    {
        $missing = new TableNotFoundException(new class('Table mn_recommendation_api_session doesn\'t exist') extends \Exception implements \Doctrine\DBAL\Driver\Exception {
            public function getSQLState(): string
            {
                return '42S02';
            }
        }, null);
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willThrowException($missing);
        $connection->method('fetchFirstColumn')->willThrowException($missing);
        $connection->method('transactional')->willThrowException($missing);
        $connection->method('executeStatement')->willThrowException($missing);
        $logger = new ListLogger();
        $store = new ApiSessionStore($connection, $logger, $this->clock);

        $session = $store->load('token', $this->channel['id']);
        static::assertFalse($session->isStored());
        static::assertFalse($session->hasRecentlyViewedConsent());
        static::assertFalse($session->hasStatisticsConsent());
        static::assertSame([], $store->originsForCustomer(Uuid::randomHex(), $this->clock->now()));

        static::assertFalse($store->setConsent('token', $this->channel['id'], null, true, true)->hasRecentlyViewedConsent());
        static::assertFalse($store->countReport('token', $this->channel['id'], 1));
        $store->addOrigins('token', $this->channel['id'], [$this->origin(Uuid::randomHex())]);
        $store->transfer('token', 'new', $this->channel['id'], Uuid::randomHex());
        static::assertSame(0, $store->purge());
        static::assertCount(5, $logger->messages);
        static::assertStringStartsWith('warning MnRecommendations: Store API session setConsent failed', $logger->messages[0]);
    }

    public function testTheResponseStructsEncodeWithTheirApiAlias(): void
    {
        $family = $this->createVariantFamily($this->channel);
        $context = static::service(SalesChannelContextFactory::class)->create(Uuid::randomHex(), $this->channel['id']);
        $repository = static::container()->get('sales_channel.product.repository');
        \assert($repository instanceof SalesChannelRepository);
        $products = $repository->search(new Criteria([$family['variantIds'][0]]), $context)->getEntities();
        \assert($products instanceof ProductCollection);
        static::assertCount(1, $products);

        $boxSettings = BoxSettings::fromArray(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name']]);
        static::assertNotNull($boxSettings);
        $recommendation = new RecommendationStruct(Uuid::randomHex(), 'ruleBased', 'cart', 'Heading', $boxSettings->toArray(), true, $products);
        $element = new ElementStruct('assigned', 'tabs', LayoutOptions::create(null, null, null, $boxSettings), false, [
            ElementItemStruct::direct((string) $recommendation->getSetupId(), 'ruleBased', $recommendation),
            ElementItemStruct::deferred(Uuid::randomHex(), 'recentlyViewed', null),
        ]);

        $encode = fn (Struct $struct): array => $this->encodeLikeTheStoreApi($struct);

        $encoded = $encode($recommendation);
        static::assertSame(['setupId', 'type', 'placement', 'heading', 'boxSettings', 'countingEnabled', 'products', 'apiAlias'], array_keys($encoded));
        static::assertSame(StoreApiConventions::ALIAS_RECOMMENDATION, $encoded['apiAlias']);
        static::assertSame(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name']], $encoded['boxSettings']);
        static::assertIsArray($encoded['products']);
        static::assertTrue(array_is_list($encoded['products']));
        static::assertSame('product', $encoded['products'][0]['apiAlias']);
        static::assertSame($family['variantIds'][0], $encoded['products'][0]['id']);
        static::assertArrayHasKey('calculatedPrice', $encoded['products'][0]);

        $encoded = $encode($element);
        static::assertSame(['source', 'presentation', 'layout', 'countingEnabled', 'items', 'apiAlias'], array_keys($encoded));
        static::assertSame(StoreApiConventions::ALIAS_ELEMENT, $encoded['apiAlias']);
        static::assertSame(['boxLayout', 'displayMode', 'elMinWidth', 'boxSettings'], array_keys($encoded['layout']));
        static::assertSame([StoreApiConventions::ALIAS_ELEMENT_ITEM, StoreApiConventions::ALIAS_ELEMENT_ITEM], array_column($encoded['items'], 'apiAlias'));
        static::assertSame(['setupId', 'type', 'heading', 'mode', 'recommendation', 'apiAlias'], array_keys($encoded['items'][0]));
        static::assertSame(StoreApiConventions::ALIAS_RECOMMENDATION, $encoded['items'][0]['recommendation']['apiAlias']);
        static::assertSame(StoreApiConventions::MODE_DEFERRED, $encoded['items'][1]['mode']);
        static::assertNull($encoded['items'][1]['recommendation']);

        $encoded = $encode(new AssignedRecommendationsStruct($family['parentId'], 'tabs', null, true, [$recommendation]));
        static::assertSame(['productId', 'presentation', 'boxSettings', 'countingEnabled', 'recommendations', 'apiAlias'], array_keys($encoded));
        static::assertSame(StoreApiConventions::ALIAS_ASSIGNED, $encoded['apiAlias']);
        static::assertSame(StoreApiConventions::ALIAS_RECOMMENDATION, $encoded['recommendations'][0]['apiAlias']);

        $encoded = $encode(new RecentlyViewedStruct(false, new ProductCollection()));
        static::assertSame(['consent' => false, 'products' => [], 'apiAlias' => StoreApiConventions::ALIAS_RECENTLY_VIEWED], $encoded);

        $encoded = $encode(new ConsentStruct(true, false));
        static::assertSame(['recentlyViewed' => true, 'statistics' => false, 'apiAlias' => StoreApiConventions::ALIAS_CONSENT], $encoded);
    }

    /**
     * Encodes a struct with Shopware's own Store API response listener
     * (StructEncoder, no includes), as a Store API route's response would be.
     * The encoder is a private service: the listener is taken from the event dispatcher.
     *
     * @return array<string, mixed>
     */
    private function encodeLikeTheStoreApi(Struct $struct): array
    {
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $listener = null;
        foreach ($dispatcher->getListeners(KernelEvents::RESPONSE) as $candidate) {
            if (\is_array($candidate) && $candidate[0] instanceof StoreApiResponseListener) {
                $listener = $candidate[0];
            }
        }
        static::assertNotNull($listener, 'Shopware\'s Store API response listener is registered');

        $event = new ResponseEvent(static::kernel(), new Request(), HttpKernelInterface::MAIN_REQUEST, new StoreApiResponse($struct));
        $listener->encodeResponse($event);
        $data = json_decode((string) $event->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @return array{productId: string, setupId: string, placement: string, pageType: string}
     */
    private function origin(string $productId, ?string $setupId = null): array
    {
        return ['productId' => $productId, 'setupId' => $setupId ?? Uuid::randomHex(), 'placement' => 'cart', 'pageType' => ''];
    }

    private function customerColumn(string $token): ?string
    {
        $value = static::connection()->fetchOne(
            'SELECT LOWER(HEX(customer_id)) FROM `' . ApiSessionStore::TABLE . '` WHERE token_hash = :hash',
            ['hash' => ApiSessionStore::hashToken($token)],
        );

        return \is_string($value) ? $value : null;
    }

    private function nowMs(): int
    {
        return $this->clock->now()->getTimestamp() * 1000;
    }
}
