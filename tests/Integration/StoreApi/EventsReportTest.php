<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Doctrine\DBAL\ArrayParameterType;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\StatisticsReader;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Statistics reports through the Store API (FEAT-0008 T4: R11, R14, R15
 * counting per headless channel): what reaches the daily totals the
 * statistics view reads (StatisticsReader), and what is dropped. Every
 * response is 204.
 *
 * Runs in throwaway headless channels (StoreApiTestTrait); the counting
 * setting is set per channel and goes with the channel; the suite's setups
 * and their daily totals are deleted afterwards.
 *
 * @phpstan-import-type HeadlessChannel from StoreApiTestTrait
 */
class EventsReportTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const PATH = '/store-api/mn-recommendations/events';

    /** @var list<string> */
    private array $setups = [];

    /** @var HeadlessChannel */
    private array $channel;

    private string $setupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->channel = $this->createHeadlessChannel();
        $this->switchCounting($this->channel, true);
        $this->setupId = $this->createSetup();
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
                $this->tearDownStoreApi();
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testReportsCountInTheChannelWithCountingOnAndNotInTheOneWithCountingOff(): void
    {
        $off = $this->createHeadlessChannel();
        $this->switchCounting($off, false);
        $family = $this->createVariantFamily($this->channel);
        [$variantA, $variantB] = $family['variantIds'];
        $events = [
            ...array_fill(0, 3, ['type' => 'impression', 'setupId' => strtoupper($this->setupId), 'placement' => 'cart']),
            ['type' => 'click', 'setupId' => $this->setupId, 'placement' => 'cart', 'productId' => strtoupper($variantA)],
            ['type' => 'click', 'setupId' => $this->setupId, 'placement' => 'cart', 'productId' => $variantB],
            ['type' => 'addToCart', 'setupId' => $this->setupId, 'placement' => 'cart', 'productId' => $variantA],
            // an unregistered placement: neither counted nor remembered for attribution
            ['type' => 'click', 'setupId' => $this->setupId, 'placement' => 'noSuchPlacement', 'productId' => $junkProduct = Uuid::randomHex()],
        ];

        $response = $this->report($this->channel, ['events' => $events]);
        $token = self::contextToken($response);
        $offResponse = $this->report($off, ['events' => $events]);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame(Response::HTTP_NO_CONTENT, $offResponse->getStatusCode(), (string) $offResponse->getContent());
        static::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        static::assertSame([3, 2, 1], $this->figures($this->channel));
        static::assertSame([0, 0, 0], $this->figures($off));

        // the call site report -> addOrigins(): the newest interaction per product, newest first
        $origins = static::service(ApiSessionStore::class)->load($token, $this->channel['id'])->getOrigins();
        static::assertSame([$variantA, $variantB], array_column($origins, 'productId'), 'no origin of an unregistered placement (' . $junkProduct . ')');
        static::assertSame([$this->setupId, $this->setupId], array_column($origins, 'setupId'));
    }

    public function testACrawlerUserAgentIsNotCounted(): void
    {
        $response = $this->report($this->channel, ['events' => [$this->impression()]], 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([0, 0, 0], $this->figures($this->channel));
    }

    public function testAReportThroughTheAdministrationsSalesChannelProxyIsNotCounted(): void
    {
        // LRN-0039: the administration and previews are no report source
        $response = static::adminApi(
            'POST',
            '/api/_proxy/store-api/' . $this->channel['id'] . '/mn-recommendations/events',
            ['events' => [$this->impression()]],
            ['user-agent' => self::BROWSER],
        );

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());
        static::assertSame([0, 0, 0], $this->figures($this->channel));
    }

    public function testInvalidAndOversizedReportsAreDroppedWith204(): void
    {
        $responses = [
            'not JSON (raw body)' => $this->reportRaw('{"events": [', 'text/plain;charset=UTF-8'),
            'no event list' => $this->report($this->channel, ['events' => $this->impression()]),
            '51 events' => $this->report($this->channel, ['events' => array_fill(0, 51, $this->impression())]),
            'more than 16 KB' => $this->report($this->channel, ['events' => array_fill(0, 40, $this->impression() + ['padding' => str_repeat('x', 500)])]),
        ];

        foreach ($responses as $case => $response) {
            static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), $case . ': ' . $response->getContent());
        }
        static::assertSame([0, 0, 0], $this->figures($this->channel));
    }

    public function testAReportOverTheFloodWindowOfTheTokenIsDroppedWhole(): void
    {
        $first = $this->report($this->channel, ['events' => array_fill(0, 50, $this->impression())]);
        $token = self::contextToken($first);
        for ($i = 2; $i <= 6; ++$i) {
            $this->report($this->channel, ['events' => array_fill(0, 50, $this->impression())], token: $token);
        }
        static::assertSame([300, 0, 0], $this->figures($this->channel), 'up to the limit everything counts');

        $over = $this->report($this->channel, ['events' => [$this->impression(), $this->impression()]], token: $token);

        static::assertSame(Response::HTTP_NO_CONTENT, $over->getStatusCode());
        static::assertSame([300, 0, 0], $this->figures($this->channel));
    }

    /**
     * @return array{type: string, setupId: string, placement: string}
     */
    private function impression(): array
    {
        return ['type' => 'impression', 'setupId' => $this->setupId, 'placement' => 'cart'];
    }

    /**
     * @param HeadlessChannel $channel
     * @param array<string, mixed> $body
     */
    private function report(array $channel, array $body, string $userAgent = self::BROWSER, ?string $token = null): Response
    {
        return $this->storeApi($channel, 'POST', self::PATH, $body, $token, headers: ['user-agent' => $userAgent]);
    }

    /**
     * A body as is, with its own content type (core answers malformed `application/json` with 400 before the route).
     */
    private function reportRaw(string $body, string $contentType): Response
    {
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();

        $request = Request::create(self::PATH, 'POST', [], [], [], [
            'HTTP_SW_ACCESS_KEY' => $this->channel['accessKey'],
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => $contentType,
            'HTTP_USER_AGENT' => self::BROWSER,
        ], $body);

        return static::kernel()->handle($request);
    }

    /**
     * Today's impressions, clicks and add to cart of the suite's setup in the channel, as the statistics view reads them.
     *
     * @param HeadlessChannel $channel
     *
     * @return array{int, int, int}
     */
    private function figures(array $channel): array
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
        $setups = static::service(StatisticsReader::class)->read($channel['id'], $this->setupId, $today, $today)['setups'];
        if ($setups === []) {
            return [0, 0, 0];
        }
        static::assertCount(1, $setups);

        return [$setups[0]['impressions'], $setups[0]['clicks'], $setups[0]['addToCart']];
    }

    /**
     * @param HeadlessChannel $channel
     */
    private function switchCounting(array $channel, bool $enabled): void
    {
        // the value goes with the channel (foreign key)
        static::service(SystemConfigService::class)->set(TrackingConventions::CONFIG_KEY, $enabled, $channel['id']);
    }

    private function createSetup(): string
    {
        $id = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $id,
            'name' => 'MN-REC Store API report',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => []],
            'active' => true,
        ]], static::adminContext());
        $this->setups[] = $id;

        return $id;
    }
}
