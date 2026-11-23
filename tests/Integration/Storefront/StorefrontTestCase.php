<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Storefront;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Storefront requests through the kernel (with Shopware's HTTP cache layer),
 * with the test type WidgetFakeType registered in the shop's TypeRegistry.
 * Data created with create() is deleted after each test.
 */
abstract class StorefrontTestCase extends IntegrationTestCase
{
    /** @var list<array{string, string}> entity and id, deleted after the test */
    private array $created = [];

    private static ?string $storefrontUrl = null;

    protected function setUp(): void
    {
        parent::setUp();
        $registry = static::service(TypeRegistry::class);
        if (!$registry->has(WidgetFakeType::NAME)) {
            $types = new \ReflectionProperty(TypeRegistry::class, 'types');
            $types->setValue($registry, [
                ...$registry->all(),
                WidgetFakeType::NAME => new WidgetFakeType(),
                WidgetFakeType::DIRECT_NAME => new WidgetFakeType(WidgetFakeType::DIRECT_NAME, false),
            ]);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as [$entity, $id]) {
            static::repository($entity)->delete([['id' => $id]], static::adminContext());
        }
        $this->created = [];
        parent::tearDown();
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $server
     */
    protected function storefront(string $path, array $query = [], array $server = []): Response
    {
        // each storefront request starts with fresh per-request memoization, as in production
        static::service(PlacementSettings::class)->reset();
        static::service(SetupLoader::class)->reset();
        static::service(AssignmentResolver::class)->reset();

        return static::kernel()->handle(Request::create(self::storefrontUrl() . $path, 'GET', $query, [], [], $server));
    }

    protected static function storefrontUrl(): string
    {
        if (self::$storefrontUrl === null) {
            $url = static::connection()->fetchOne(
                'SELECT url FROM sales_channel_domain WHERE sales_channel_id = :id ORDER BY created_at LIMIT 1',
                ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
            );
            static::assertIsString($url, 'the sales channel has a domain');
            self::$storefrontUrl = rtrim($url, '/');
        }

        return self::$storefrontUrl;
    }

    /**
     * A setup of a test type showing the given products (WidgetFakeType::NAME is shopper-specific).
     *
     * @param list<string> $productIds
     */
    protected function createSetup(array $productIds, ?string $heading = null, string $type = WidgetFakeType::NAME): string
    {
        return $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC storefront test',
            'type' => $type,
            'config' => ['v' => 1, 'ids' => $productIds],
            'maxProducts' => 8,
            'active' => true,
            'heading' => $heading,
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    protected function createProduct(array $extra = []): string
    {
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($taxId);
        $number = 'MN-REC-SF-' . Uuid::randomHex();

        return $this->create('product', [
            'productNumber' => $number,
            'name' => $number,
            'stock' => 10,
            'active' => true,
            'taxId' => $taxId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => 16.8, 'linked' => true]],
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            ...$extra,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function create(string $entity, array $data): string
    {
        $id = Uuid::randomHex();
        static::repository($entity)->create([['id' => $id, ...$data]], static::adminContext());
        $this->created[] = [$entity, $id];

        return $id;
    }
}
