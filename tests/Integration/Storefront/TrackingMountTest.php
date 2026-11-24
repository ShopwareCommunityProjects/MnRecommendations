<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Storefront;

use Mn\Recommendations\Tests\Integration\Tracking\TrackingRequestTrait;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * The tracking mount in base.html.twig (FEAT-0004 R21, R24), through the storefront kernel
 * with Shopware's HTTP cache layer, in one kernel process (LRN-0005): pages served from the
 * HTTP cache carry the mount with the page type of their route, and saving the setting
 * "Count recommendation statistics" reaches pages cached before, both for all sales channels
 * and for the sales channel. The setting is restored afterwards.
 */
class TrackingMountTest extends StorefrontTestCase
{
    use TrackingRequestTrait;

    private const MOUNT = 'data-mn-recommendation-tracking="true"';

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepTrackingSetting();
    }

    protected function tearDown(): void
    {
        try {
            $this->restoreTrackingSetting();
        } finally {
            parent::tearDown();
        }
    }

    public function testCachedProductAndCategoryPagesCarryTheMountWithTheirPageType(): void
    {
        $this->switchTracking(true, static::salesChannelId());
        $product = $this->createProduct();
        $category = $this->createCategory();

        static::assertSame(['url' => '/mn-recommendations/track', 'pageType' => 'product'], self::mountOptions($this->page('/detail/' . $product)));

        // the second request is a hit: a change without DAL events stays invisible, the mount is there
        $this->renameWithoutEvents($product, 'MN-REC renamed without events');
        $cached = $this->page('/detail/' . $product);
        static::assertStringNotContainsString('MN-REC renamed without events', $cached, 'served from the HTTP cache');
        static::assertSame(['url' => '/mn-recommendations/track', 'pageType' => 'product'], self::mountOptions($cached));

        static::assertSame(['url' => '/mn-recommendations/track', 'pageType' => 'category'], self::mountOptions($this->page('/navigation/' . $category)));
    }

    public function testSavingTheSettingReachesPagesCachedBefore(): void
    {
        // unset for the sales channel, off for all sales channels
        $this->switchTracking(false, null);
        $this->clearChannelValue();
        $product = $this->createProduct();
        $url = '/detail/' . $product;

        static::assertStringNotContainsString(self::MOUNT, $this->page($url));
        $this->renameWithoutEvents($product, 'MN-REC renamed without events');
        static::assertStringNotContainsString('MN-REC renamed without events', $this->page($url), 'served from the HTTP cache');

        // on for all sales channels (as the plugin configuration page saves it)
        $this->switchTracking(true, null);
        static::assertStringContainsString(self::MOUNT, $this->page($url), 'the global value reaches the cached page');

        // the sales channel overrides it with off
        $this->switchTracking(false, static::salesChannelId());
        static::assertStringNotContainsString(self::MOUNT, $this->page($url), 'the sales channel value reaches the cached page');

        // and on again
        $this->switchTracking(true, static::salesChannelId());
        static::assertStringContainsString(self::MOUNT, $this->page($url));
    }

    /**
     * @return array<string, mixed>
     */
    private static function mountOptions(string $html): array
    {
        if (preg_match('/' . preg_quote(self::MOUNT, '/') . ' data-mn-recommendation-tracking-options="([^"]*)"/', $html, $match) !== 1) {
            static::fail('the page has no tracking mount');
        }
        $options = json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($options);
        // the route is generated with the sales channel's base path
        if (\is_string($options['url'] ?? null)) {
            $options['url'] = substr($options['url'], \strlen((string) parse_url(static::storefrontUrl(), \PHP_URL_PATH)));
        }

        return $options;
    }

    private function page(string $path): string
    {
        $response = $this->request($path);
        for ($i = 0; $i < 3 && $response->isRedirection(); ++$i) {
            $location = (string) $response->headers->get('Location');
            $response = $this->request(str_starts_with($location, static::storefrontUrl()) ? substr($location, \strlen(static::storefrontUrl())) : $location);
        }
        static::assertSame(200, $response->getStatusCode(), $path);

        return (string) $response->getContent();
    }

    private function request(string $path): Response
    {
        // Twig keeps its globals (among them core's activeRoute, the page type's source) until
        // kernel.reset, which runs after every request in production; a full reset here would
        // also empty the in-process HTTP cache
        $twig = static::container()->get('twig');
        \assert($twig instanceof Environment);
        $twig->resetGlobals();

        return $this->storefront($path);
    }

    private function createCategory(): string
    {
        $root = static::connection()->fetchOne(
            'SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertIsString($root);

        return $this->create('category', ['name' => 'MN-REC tracking mount category', 'parentId' => $root, 'active' => true, 'visible' => false]);
    }

    private function renameWithoutEvents(string $productId, string $name): void
    {
        static::connection()->executeStatement(
            'UPDATE product_translation SET name = :name WHERE product_id = :id',
            ['name' => $name, 'id' => Uuid::fromHexToBytes($productId)],
        );
    }

    private function clearChannelValue(): void
    {
        // null deletes the sales channel's row: it inherits the value for all sales channels
        static::service(SystemConfigService::class)->set(TrackingConventions::CONFIG_KEY, null, static::salesChannelId());
    }
}
