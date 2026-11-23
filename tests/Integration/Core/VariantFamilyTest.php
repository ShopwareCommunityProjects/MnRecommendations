<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\ProductFilter;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * For a variant as current or source product, the pipeline drops its whole
 * variant family, the parent and the sibling variants, whatever the type
 * returns (R11, resolved Q4).
 */
class VariantFamilyTest extends IntegrationTestCase
{
    /** @var list<array{string, string}> entity and id, deleted after the test */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as [$entity, $id]) {
            static::repository($entity)->delete([['id' => $id]], static::adminContext());
        }
        $this->created = [];
    }

    public function testTheVariantFamilyOfTheCurrentProductIsNeverRecommended(): void
    {
        $parent = $this->createProduct();
        $current = $this->createProduct($parent);
        $sibling = $this->createProduct($parent);
        $other = $this->createProduct();
        $setupId = $this->create('mn_recommendation_setup', ['name' => 'MN-REC IT variant family', 'type' => 'mnRecommendationsIntegrationFake', 'maxProducts' => 8]);

        $service = $this->pipeline(new FakeIntegrationType([$parent, $sibling, $other]));
        $result = $service->recommend(RecommendationRequest::forProduct($setupId, 'integration', $current), $this->salesChannelContext());

        static::assertSame([$other], array_values($result->getProducts()->getIds()));
        static::assertSame([$current, $parent], static::service(ProductFilter::class)->withParentIds([$current], $this->salesChannelContext()));
    }

    private function pipeline(FakeIntegrationType $type): RecommendationService
    {
        $productRepository = static::container()->get('sales_channel.product.repository');
        \assert($productRepository instanceof SalesChannelRepository);
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $requestStack = static::container()->get('request_stack');
        \assert($requestStack instanceof RequestStack);

        return new RecommendationService(
            static::service(SetupLoader::class),
            new TypeRegistry([$type]),
            static::service(PlacementRegistry::class),
            static::service(PlacementSettings::class),
            static::service(ProductFilter::class),
            $productRepository,
            $dispatcher,
            new CacheTagCollector($requestStack, $dispatcher),
            // not used: the setup doesn't exclude cart products
            $this->createStub(CartService::class),
            $requestStack,
        );
    }

    private function createProduct(?string $parentId = null): string
    {
        $data = ['productNumber' => 'MN-REC-IT-VF-' . Uuid::randomHex(), 'stock' => 10];
        if ($parentId !== null) {
            $data['parentId'] = $parentId;
        } else {
            $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
            static::assertIsString($taxId);
            $data += [
                'name' => 'MN-REC IT variant family',
                'active' => true,
                'taxId' => $taxId,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 8.4, 'linked' => false]],
                'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            ];
        }

        return $this->create('product', $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $entity, array $data): string
    {
        $id = Uuid::randomHex();
        static::repository($entity)->create([['id' => $id, ...$data]], static::adminContext());
        $this->created[] = [$entity, $id];

        return $id;
    }
}
