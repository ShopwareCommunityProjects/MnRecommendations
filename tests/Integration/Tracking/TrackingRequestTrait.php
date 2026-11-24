<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Shared by the tracking integration tests: beacons to the counting endpoint
 * through the storefront kernel, and the setting "Count recommendation
 * statistics", restored to its earlier values after the test.
 *
 * @phpstan-require-extends \Mn\Recommendations\Tests\Integration\IntegrationTestCase
 */
trait TrackingRequestTrait
{
    /** @var array<string, mixed>|null earlier values by sales channel id ('' = all sales channels) */
    private ?array $keptTrackingSetting = null;

    private ?string $trackingStorefrontUrl = null;

    /**
     * Remembers the setting for all sales channels and the test's sales channels.
     */
    private function keepTrackingSetting(): void
    {
        $this->keptTrackingSetting = [];
        /** @var array<string, string> $rows */
        $rows = static::connection()->fetchAllKeyValue(
            'SELECT COALESCE(LOWER(HEX(sales_channel_id)), \'\'), configuration_value FROM system_config WHERE configuration_key = :key',
            ['key' => TrackingConventions::CONFIG_KEY],
        );
        foreach ($rows as $channel => $json) {
            $decoded = json_decode($json, true);
            $this->keptTrackingSetting[$channel] = \is_array($decoded) ? ($decoded['_value'] ?? null) : null;
        }
    }

    private function restoreTrackingSetting(): void
    {
        if ($this->keptTrackingSetting === null) {
            return;
        }
        $config = static::service(SystemConfigService::class);
        /** @var list<string> $current */
        $current = static::connection()->fetchFirstColumn(
            'SELECT COALESCE(LOWER(HEX(sales_channel_id)), \'\') FROM system_config WHERE configuration_key = :key',
            ['key' => TrackingConventions::CONFIG_KEY],
        );
        foreach (array_unique([...$current, ...array_map('strval', array_keys($this->keptTrackingSetting))]) as $channel) {
            // null deletes the row (inherit / not set)
            $config->set(TrackingConventions::CONFIG_KEY, $this->keptTrackingSetting[$channel] ?? null, $channel === '' ? null : $channel);
        }
        $this->keptTrackingSetting = null;
    }

    private function switchTracking(bool $enabled, ?string $salesChannelId): void
    {
        static::service(SystemConfigService::class)->set(TrackingConventions::CONFIG_KEY, $enabled, $salesChannelId);
    }

    /**
     * POSTs a beacon body as navigator.sendBeacon does (text/plain, no X-Requested-With).
     */
    private function track(string $body, string $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36'): Response
    {
        // fresh services per request, as in production
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();

        $request = Request::create(
            $this->trackingStorefrontUrl() . '/mn-recommendations/track',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_USER_AGENT' => $userAgent],
            $body,
        );
        $request->setSession(new Session(new MockArraySessionStorage()));

        return static::kernel()->handle($request);
    }

    /**
     * @param list<array{string, string, string, string}> $events type, setup id, placement, page type
     */
    private static function beacon(array $events): string
    {
        return (string) json_encode(['v' => 1, 'e' => array_map(self::event(...), $events)], \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array{string, string, string, string} $event
     *
     * @return array{t: string, s: string, p: string, g: string}
     */
    private static function event(array $event): array
    {
        return ['t' => $event[0], 's' => $event[1], 'p' => $event[2], 'g' => $event[3]];
    }

    private function trackingStorefrontUrl(): string
    {
        if ($this->trackingStorefrontUrl === null) {
            $url = static::connection()->fetchOne(
                'SELECT url FROM sales_channel_domain WHERE sales_channel_id = :id ORDER BY created_at LIMIT 1',
                ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
            );
            static::assertIsString($url, 'the sales channel has a domain');
            $this->trackingStorefrontUrl = rtrim($url, '/');
        }

        return $this->trackingStorefrontUrl;
    }
}
