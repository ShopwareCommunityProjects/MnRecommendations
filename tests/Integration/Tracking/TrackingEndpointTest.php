<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Doctrine\DBAL\ArrayParameterType;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

/**
 * The counting endpoint POST /mn-recommendations/track through the storefront
 * kernel (FEAT-0004 R6, R7, R8, R21, R23, R24): what is stored in the daily
 * totals and what is dropped. The test switches counting on for its sales
 * channel, creates its own setups and deletes their rows and the setting
 * afterwards (the setting is restored to its earlier value).
 */
class TrackingEndpointTest extends IntegrationTestCase
{
    use TrackingRequestTrait;

    /** @var list<string> */
    private array $setups = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepTrackingSetting();
        $this->switchTracking(true, static::salesChannelId());
    }

    protected function tearDown(): void
    {
        try {
            if ($this->setups !== []) {
                static::connection()->executeStatement(
                    'DELETE FROM mn_recommendation_daily_stat WHERE setup_id IN (:ids)',
                    ['ids' => Uuid::fromHexToBytesList($this->setups)],
                    ['ids' => ArrayParameterType::BINARY],
                );
                static::repository('mn_recommendation_setup')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->setups), static::adminContext());
                $this->setups = [];
            }
        } finally {
            try {
                $this->restoreTrackingSetting();
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testTwoBeaconsOfOneDayAddUpInOneRowWithOnlyDimensionsAndCounters(): void
    {
        $setup = $this->createSetup();
        $beacon = self::beacon([['i', strtoupper($setup), 'mn-recommendations', 'product'], ['c', $setup, 'mn-recommendations', 'product']]);

        $first = $this->track($beacon);
        // R21: never stored by a cache; the identical second beacon reaches the controller too
        $second = $this->track($beacon);
        $this->track(self::beacon([['a', $setup, 'mn-recommendations', 'product'], ['i', $setup, 'cart', 'product']]));

        foreach ([$first, $second] as $response) {
            static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
            static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        $router = static::container()->get('router');
        \assert($router instanceof RouterInterface);
        $route = $router->getRouteCollection()->get('frontend.mn-recommendations.track');
        static::assertNotNull($route);
        static::assertFalse($route->getDefault('_httpCache'));

        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        static::assertSame([
            ['day' => $today, 'sales_channel_id' => static::salesChannelId(), 'setup_id' => $setup, 'placement' => 'cart', 'page_type' => '', 'impressions' => 1, 'clicks' => 0, 'add_to_cart' => 0],
            ['day' => $today, 'sales_channel_id' => static::salesChannelId(), 'setup_id' => $setup, 'placement' => 'mn-recommendations', 'page_type' => 'product', 'impressions' => 2, 'clicks' => 2, 'add_to_cart' => 1],
        ], $this->rows());

        // R8: the table holds dimensions and counters only, nothing about the shopper
        static::assertSame(
            ['add_to_cart', 'clicks', 'day', 'impressions', 'page_type', 'placement', 'sales_channel_id', 'setup_id'],
            static::connection()->fetchFirstColumn(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY COLUMN_NAME',
                ['table' => TrackingConventions::TABLE_DAILY_STAT],
            ),
        );
    }

    public function testCrawlersAndAnEmptyUserAgentAreNotCounted(): void
    {
        $setup = $this->createSetup();
        $beacon = self::beacon([['i', $setup, 'cart', '']]);

        foreach (['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 (X11; Linux x86_64) HeadlessChrome/131.0.0.0 Safari/537.36', ''] as $userAgent) {
            static::assertSame(Response::HTTP_NO_CONTENT, $this->track($beacon, $userAgent)->getStatusCode());
        }

        static::assertSame([], $this->rows());
    }

    public function testUnknownPlacementsAndUnknownSetupsAreDropped(): void
    {
        $setup = $this->createSetup();

        $this->track(self::beacon([
            ['i', $setup, 'notRegisteredPlacement', ''],
            ['i', Uuid::randomHex(), 'cart', ''],
            ['c', $setup, 'offcanvasCart', ''],
        ]));

        static::assertSame([['offcanvasCart', 0, 1]], array_map(
            static fn (array $row): array => [$row['placement'], $row['impressions'], $row['clicks']],
            $this->rows(),
        ));
    }

    public function testMalformedAndOversizedBodiesGive204WithoutErrors(): void
    {
        $setup = $this->createSetup();
        $event = ['i', $setup, 'cart', ''];
        $exceptions = [];
        $listener = static function (ExceptionEvent $event) use (&$exceptions): void {
            $exceptions[] = $event->getThrowable();
        };
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(KernelEvents::EXCEPTION, $listener);

        try {
            foreach ([
                'garbage' => '<html>',
                'empty' => '',
                'bad version' => (string) json_encode(['v' => 2, 'e' => [self::event($event)]]),
                'deeply nested' => str_repeat('[', 5000) . str_repeat(']', 5000),
                '51 events' => self::beacon(array_fill(0, 51, $event)),
                'over 16 KB' => (string) json_encode(['v' => 1, 'e' => [self::event($event)], 'pad' => str_repeat('x', 17000)]),
            ] as $name => $body) {
                static::assertSame(Response::HTTP_NO_CONTENT, $this->track($body)->getStatusCode(), $name);
            }
        } finally {
            $dispatcher->removeListener(KernelEvents::EXCEPTION, $listener);
        }

        static::assertSame([], $exceptions, 'no exception reaches the kernel (and its error log)');
        static::assertSame([], $this->rows());
    }

    public function testNothingIsStoredWhenCountingIsOffForTheSalesChannel(): void
    {
        $setup = $this->createSetup();
        // on for all sales channels, off for this one: the sales channel's value wins
        $this->switchTracking(true, null);
        $this->switchTracking(false, static::salesChannelId());

        static::assertSame(Response::HTTP_NO_CONTENT, $this->track(self::beacon([['i', $setup, 'cart', '']]))->getStatusCode());

        static::assertSame([], $this->rows());
    }

    private function createSetup(): string
    {
        $id = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $id,
            'name' => 'MN-REC tracking endpoint',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => []],
            'active' => true,
        ]], static::adminContext());
        $this->setups[] = $id;

        return $id;
    }

    /**
     * The daily rows of the test's setups, ordered by placement.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        if ($this->setups === []) {
            return [];
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = static::connection()->fetchAllAssociative(
            'SELECT `day`, LOWER(HEX(sales_channel_id)) AS sales_channel_id, LOWER(HEX(setup_id)) AS setup_id, placement, page_type,
                    CAST(impressions AS SIGNED) AS impressions, CAST(clicks AS SIGNED) AS clicks, CAST(add_to_cart AS SIGNED) AS add_to_cart
             FROM mn_recommendation_daily_stat WHERE setup_id IN (:ids) ORDER BY placement, page_type',
            ['ids' => Uuid::fromHexToBytesList($this->setups)],
            ['ids' => ArrayParameterType::BINARY],
        );

        return array_map(static fn (array $row): array => [
            ...$row,
            'impressions' => (int) $row['impressions'],
            'clicks' => (int) $row['clicks'],
            'add_to_cart' => (int) $row['add_to_cart'],
        ], $rows);
    }
}
