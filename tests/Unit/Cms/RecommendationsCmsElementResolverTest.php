<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Cms;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Cms\RecommendationsElementData;
use Mn\Recommendations\Cms\RecommendationsElementItem;
use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupCollection;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Mn\Recommendations\Tests\Unit\Assignment\StaticAssignmentSource;
use Mn\Recommendations\Tests\Unit\Core\Double\FakeType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Content\Cms\DataResolver\FieldConfigCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\EntityResolverContext;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\LandingPage\LandingPageDefinition;
use Shopware\Core\Content\LandingPage\LandingPageEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Symfony\Component\HttpFoundation\Request;

/**
 * The element resolver decides per setup: nothing, a placeholder for the
 * widget route, or a directly rendered result (R16, R20, R29).
 */
class RecommendationsCmsElementResolverTest extends TestCase
{
    private const PRODUCT = StaticAssignmentSource::SHIRT;

    private SalesChannelContext $context;

    /** @var array<string, SetupEntity> */
    private array $setups = [];

    /** @var list<RecommendationRequest> */
    private array $recommendRequests = [];

    /** @var list<string> */
    private array $tags = [];

    /** @var array<string, list<string>> setup id => product ids of the direct result */
    private array $results = [];

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
    }

    public function testProductPagePassesTheCurrentProductAsSource(): void
    {
        $setup = $this->createSetup('alsoBought');
        $this->results[$setup] = [Uuid::randomHex()];

        $data = $this->enrich($this->fixed($setup), $this->productPage(self::PRODUCT));

        static::assertCount(1, $this->recommendRequests);
        $request = $this->recommendRequests[0];
        static::assertSame($setup, $request->getSetupId());
        static::assertSame(RecommendationsCmsElementResolver::PLACEMENT, $request->getPlacement());
        static::assertSame(self::PRODUCT, $request->getCurrentProductId());
        static::assertSame([self::PRODUCT], $request->getSourceProductIds());
        static::assertCount(1, $data->getItems());
        static::assertSame(RecommendationsElementItem::MODE_DIRECT, $data->getItems()[0]->getMode());
    }

    public function testVariantPagePassesTheParentAsSourceAndTheVariantAsCurrentProduct(): void
    {
        $setup = $this->createSetup('alsoBought');
        $this->results[$setup] = [Uuid::randomHex()];

        $this->enrich($this->fixed($setup), $this->productPage(StaticAssignmentSource::VARIANT, StaticAssignmentSource::PARENT));

        static::assertSame(StaticAssignmentSource::VARIANT, $this->recommendRequests[0]->getCurrentProductId());
        static::assertSame([StaticAssignmentSource::PARENT], $this->recommendRequests[0]->getSourceProductIds());
    }

    public function testShopperSpecificTypeRendersAPlaceholder(): void
    {
        $setup = $this->createSetup('recentlyViewed');

        $data = $this->enrich($this->fixed($setup), $this->productPage(self::PRODUCT));

        static::assertSame([], $this->recommendRequests, 'nothing shopper-specific is rendered into the cached page');
        $item = $data->getItems()[0];
        static::assertTrue($item->isPlaceholder());
        static::assertSame($setup, $item->getSetupId());
        static::assertSame(self::PRODUCT, $item->getProductId());
        static::assertSame(RecommendationsCmsElementResolver::RECENTLY_VIEWED_CONSENT_COOKIE, $item->getRequiresCookie());
        static::assertContains(RecommendationCacheInvalidator::setupTag($setup), $this->tags);
    }

    public function testExcludeInCartRendersAPlaceholder(): void
    {
        $setup = $this->createSetup('ruleBased', excludeInCart: true);

        $data = $this->enrich($this->fixed($setup), $this->productPage(self::PRODUCT));

        static::assertSame([], $this->recommendRequests);
        $item = $data->getItems()[0];
        static::assertTrue($item->isPlaceholder());
        static::assertNull($item->getRequiresCookie(), 'only recently viewed needs the consent cookie');
    }

    public function testOtherwiseTheResultIsRenderedDirectly(): void
    {
        $setup = $this->createSetup('ruleBased');
        $products = [Uuid::randomHex(), Uuid::randomHex()];
        $this->results[$setup] = $products;

        $data = $this->enrich($this->fixed($setup), $this->productPage(self::PRODUCT));

        $item = $data->getItems()[0];
        static::assertFalse($item->isPlaceholder());
        static::assertNotNull($item->getResult());
        static::assertSame($products, array_values($item->getResult()->getProducts()->getIds()));
    }

    public function testUppercaseSetupIdFromTheSlotConfigIsAccepted(): void
    {
        $setup = $this->createSetup('ruleBased');
        $this->results[$setup] = [Uuid::randomHex()];

        $data = $this->enrich($this->fixed(strtoupper($setup)), $this->productPage(self::PRODUCT));

        static::assertCount(1, $data->getItems());
        static::assertSame($setup, $data->getItems()[0]->getSetupId());
        static::assertSame($setup, $this->recommendRequests[0]->getSetupId());
    }

    public function testAssignedModeRendersTheEffectiveSetupsInOrder(): void
    {
        $own = $this->createSetup('ruleBased', id: StaticAssignmentSource::U);
        $this->results[$own] = [Uuid::randomHex()];

        $data = $this->enrich($this->assigned(), $this->productPage(StaticAssignmentSource::OWN));

        static::assertSame([$own], array_map(static fn (RecommendationsElementItem $item): string => $item->getSetupId(), $data->getItems()));
        static::assertContains(RecommendationCacheInvalidator::ASSIGNMENTS_TAG, $this->tags);
    }

    public function testAssignedModeRendersEachEffectiveSetupAndSkipsInactiveOnes(): void
    {
        $s = $this->createSetup('ruleBased', id: StaticAssignmentSource::S);
        $t = $this->createSetup('recentlyViewed', id: StaticAssignmentSource::T);
        $inactive = $this->createSetup('ruleBased', id: StaticAssignmentSource::V, active: false);
        $this->results[$s] = [Uuid::randomHex()];

        $data = $this->enrich(
            $this->assigned(),
            $this->productPage(self::PRODUCT),
            [StaticAssignmentSource::SHIRTS => [$t, $inactive, $s]],
        );

        static::assertSame(
            [[$t, RecommendationsElementItem::MODE_PLACEHOLDER], [$s, RecommendationsElementItem::MODE_DIRECT]],
            array_map(static fn (RecommendationsElementItem $item): array => [$item->getSetupId(), $item->getMode()], $data->getItems()),
        );
    }

    public function testAssignedModeIgnoresASetupIdLeftFromFixedMode(): void
    {
        $stale = $this->createSetup('ruleBased');
        $own = $this->createSetup('ruleBased', id: StaticAssignmentSource::U);
        $this->results[$stale] = [Uuid::randomHex()];
        $this->results[$own] = [Uuid::randomHex()];

        $data = $this->enrich($this->assigned($stale), $this->productPage(StaticAssignmentSource::OWN));
        static::assertSame([$own], array_map(static fn (RecommendationsElementItem $item): string => $item->getSetupId(), $data->getItems()));

        // no assignments: nothing, not the stale fixed setup
        static::assertTrue($this->enrich($this->assigned($stale), $this->productPage(StaticAssignmentSource::LOOSE))->isEmpty());
        static::assertTrue($this->enrich($this->assigned($stale), $this->listingPage())->isEmpty());
    }

    public function testAssignedModeWithoutAssignmentsOrWithoutProductRendersNothing(): void
    {
        $this->createSetup('ruleBased', id: StaticAssignmentSource::S);

        static::assertTrue($this->enrich($this->assigned(), $this->productPage(StaticAssignmentSource::LOOSE))->isEmpty());
        static::assertTrue($this->enrich($this->assigned(), $this->listingPage())->isEmpty());
    }

    public function testEmptyResultRendersNothing(): void
    {
        $setup = $this->createSetup('ruleBased');
        $this->results[$setup] = [];

        $data = $this->enrich($this->fixed($setup), $this->productPage(self::PRODUCT));

        static::assertCount(1, $this->recommendRequests);
        static::assertTrue($data->isEmpty());
    }

    public function testInactiveSetupUnknownTypeAndMissingSetupRenderNothing(): void
    {
        $inactive = $this->createSetup('ruleBased', active: false);
        $unknown = $this->createSetup('uninstalledType');

        foreach ([$inactive, $unknown, Uuid::randomHex(), 'not-a-uuid'] as $setupId) {
            static::assertTrue($this->enrich($this->fixed($setupId), $this->productPage(self::PRODUCT))->isEmpty(), $setupId);
        }
        static::assertSame([], $this->recommendRequests);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sourceLessPages(): iterable
    {
        yield 'listing' => ['listing'];
        yield 'landing' => ['landing'];
        yield 'shop page' => ['plain'];
    }

    #[DataProvider('sourceLessPages')]
    public function testSourceLessPagesShowNothingForProductBasedTypesAndAPlaceholderForRecentlyViewed(string $page): void
    {
        $alsoBought = $this->createSetup('alsoBought');
        $ruleBased = $this->createSetup('ruleBased');
        $recentlyViewed = $this->createSetup('recentlyViewed');
        $context = match ($page) {
            'listing' => $this->listingPage(),
            'landing' => $this->entityPage(new LandingPageDefinition(), new LandingPageEntity()),
            default => new ResolverContext($this->context, new Request()),
        };

        static::assertTrue($this->enrich($this->fixed($alsoBought), $context)->isEmpty());
        static::assertTrue($this->enrich($this->fixed($ruleBased), $context)->isEmpty());
        static::assertSame([], $this->recommendRequests);

        $item = $this->enrich($this->fixed($recentlyViewed), $context)->getItems()[0];
        static::assertTrue($item->isPlaceholder());
        static::assertNull($item->getProductId());
    }

    public function testRecentlyViewedSetupSetsTheSuppressionAttribute(): void
    {
        $recentlyViewed = $this->createSetup('recentlyViewed');
        $ruleBased = $this->createSetup('ruleBased');
        $this->results[$ruleBased] = [Uuid::randomHex()];

        $other = $this->productPage(self::PRODUCT);
        $this->enrich($this->fixed($ruleBased), $other);
        static::assertFalse($other->getRequest()->attributes->has(RecommendationsCmsElementResolver::RECENTLY_VIEWED_ATTRIBUTE));

        $listing = $this->listingPage();
        $this->enrich($this->fixed($recentlyViewed), $listing);
        static::assertTrue($listing->getRequest()->attributes->get(RecommendationsCmsElementResolver::RECENTLY_VIEWED_ATTRIBUTE));
    }

    public function testInactiveRecentlyViewedSetupDoesNotSuppressTheAutomaticBlock(): void
    {
        $setup = $this->createSetup('recentlyViewed', active: false);
        $page = $this->listingPage();

        $this->enrich($this->fixed($setup), $page);

        static::assertFalse($page->getRequest()->attributes->has(RecommendationsCmsElementResolver::RECENTLY_VIEWED_ATTRIBUTE));
    }

    public function testLayoutOptionsFromTheSlotConfigWithDefaults(): void
    {
        $setup = $this->createSetup('recentlyViewed');

        $data = $this->enrich($this->fixed($setup, ['boxLayout' => 'minimal', 'displayMode' => 'cover', 'elMinWidth' => '250px']), $this->listingPage());
        static::assertSame(['boxLayout' => 'minimal', 'displayMode' => 'cover', 'elMinWidth' => '250px'], $data->getLayout()->toArray());

        $data = $this->enrich($this->fixed($setup, ['boxLayout' => '"><script>', 'elMinWidth' => 'calc(1px)']), $this->listingPage());
        static::assertSame(['boxLayout' => 'standard', 'displayMode' => 'standard', 'elMinWidth' => '300px'], $data->getLayout()->toArray());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array{v: int, size: string, parts: list<string>}|null}>
     */
    public static function boxSettingsConfigs(): iterable
    {
        yield 'key missing (element saved before box settings)' => [[], null];
        yield 'value null (element opened in the editor, not customised)' => [['boxSettings' => null], null];
        yield 'saved settings' => [
            ['boxSettings' => ['v' => 1, 'size' => 'compact', 'parts' => ['price', 'name', 'image']]],
            ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']],
        ];
        yield 'another version is never reinterpreted' => [['boxSettings' => ['v' => 2, 'size' => 'compact', 'parts' => ['image']]], null];
        yield 'not an object' => [['boxSettings' => 'compact'], null];
        yield 'invalid values are repaired' => [
            ['boxSettings' => ['v' => 1, 'size' => 'tiny', 'parts' => ['price', 'unknown']]],
            ['v' => 1, 'size' => 'normal', 'parts' => ['name', 'price']],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array{v: int, size: string, parts: list<string>}|null $expected
     */
    #[DataProvider('boxSettingsConfigs')]
    public function testBoxSettingsFromTheSlotConfig(array $config, ?array $expected): void
    {
        $setup = $this->createSetup('recentlyViewed');

        $data = $this->enrich($this->fixed($setup, ['boxLayout' => 'minimal', ...$config]), $this->listingPage());

        static::assertSame($expected, $data->getLayout()->boxSettings?->toArray());
        static::assertSame('minimal', $data->getLayout()->boxLayout, 'the legacy options are read as before');
    }

    public function testElementTypeAndNoCriteria(): void
    {
        $resolver = $this->resolver(new StaticAssignmentSource());

        static::assertSame('mn-recommendations', $resolver->getType());
        static::assertNull($resolver->collect($this->fixed(Uuid::randomHex()), $this->listingPage()));
    }

    /**
     * @param array<string, list<string>> $categoryAssignments
     */
    private function enrich(CmsSlotEntity $slot, ResolverContext $resolverContext, array $categoryAssignments = []): RecommendationsElementData
    {
        $this->resolver(new StaticAssignmentSource($categoryAssignments))->enrich($slot, $resolverContext, new ElementDataCollection());
        $data = $slot->getData();
        static::assertInstanceOf(RecommendationsElementData::class, $data);

        return $data;
    }

    private function resolver(StaticAssignmentSource $source): RecommendationsCmsElementResolver
    {
        $setupLoader = $this->createMock(SetupLoader::class);
        $setupLoader->method('loadMany')->willReturnCallback(function (array $ids): SetupCollection {
            $collection = new SetupCollection();
            foreach ($ids as $id) {
                if (isset($this->setups[strtolower($id)])) {
                    $collection->add($this->setups[strtolower($id)]);
                }
            }

            return $collection;
        });

        $service = $this->createMock(RecommendationService::class);
        $service->method('recommend')->willReturnCallback(function (RecommendationRequest $request): RecommendationResult {
            $this->recommendRequests[] = $request;
            $products = new ProductCollection();
            foreach ($this->results[$request->getSetupId()] ?? [] as $id) {
                $product = new SalesChannelProductEntity();
                $product->setId($id);
                $products->add($product);
            }

            return new RecommendationResult($request->getPlacement(), $this->setups[$request->getSetupId()], $products);
        });

        $tagCollector = $this->createMock(CacheTagCollector::class);
        $tagCollector->method('addTag')->willReturnCallback(function (string ...$tags): void {
            array_push($this->tags, ...$tags);
        });

        $types = new TypeRegistry([
            new FakeType('recentlyViewed', shopperSpecific: true),
            new FakeType('alsoBought', requiresSource: true),
            new FakeType('ruleBased', requiresSource: true),
        ]);

        // the Store API branch is covered by tests/Integration/StoreApi/CmsElementTest
        return new RecommendationsCmsElementResolver($service, $setupLoader, $types, new AssignmentResolver($source), $tagCollector, $this->createMock(ResultPresenter::class));
    }

    private function createSetup(string $type, bool $active = true, bool $excludeInCart = false, ?string $id = null): string
    {
        $setup = new SetupEntity();
        $setup->setId($id ?? Uuid::randomHex());
        $setup->setType($type);
        $setup->setName($type);
        $setup->setActive($active);
        $setup->setExcludeInCart($excludeInCart);
        $setup->setExcludeOutOfStock(false);
        $setup->setMaxProducts(8);
        $this->setups[$setup->getId()] = $setup;

        return $setup->getId();
    }

    /**
     * @param array<string, mixed> $layout
     */
    private function fixed(string $setupId, array $layout = []): CmsSlotEntity
    {
        return $this->slot(['source' => 'fixed', 'setupId' => $setupId, ...$layout]);
    }

    private function assigned(?string $staleSetupId = null): CmsSlotEntity
    {
        return $this->slot(['source' => 'assigned', 'setupId' => $staleSetupId]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function slot(array $values): CmsSlotEntity
    {
        $config = new FieldConfigCollection();
        foreach ($values as $name => $value) {
            $config->add(new FieldConfig($name, FieldConfig::SOURCE_STATIC, $value));
        }
        $slot = new CmsSlotEntity();
        $slot->setId(Uuid::randomHex());
        $slot->setType('mn-recommendations');
        $slot->setFieldConfig($config);

        return $slot;
    }

    private function productPage(string $productId, ?string $parentId = null): EntityResolverContext
    {
        $product = new SalesChannelProductEntity();
        $product->setId($productId);
        if ($parentId !== null) {
            $product->setParentId($parentId);
        }

        return $this->entityPage(new ProductDefinition(), $product);
    }

    private function listingPage(): EntityResolverContext
    {
        $category = new CategoryEntity();
        $category->setId(Uuid::randomHex());

        return $this->entityPage(new CategoryDefinition(), $category);
    }

    private function entityPage(EntityDefinition $definition, Entity $entity): EntityResolverContext
    {
        return new EntityResolverContext($this->context, new Request(), $definition, $entity);
    }
}
