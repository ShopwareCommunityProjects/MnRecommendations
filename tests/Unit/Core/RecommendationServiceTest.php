<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\Event\RecommendationCriteriaEvent;
use Mn\Recommendations\Core\Event\RecommendationsLoadedEvent;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\ProductFilter;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupCollection;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Tests\Unit\Core\Double\FakePlacement;
use Mn\Recommendations\Tests\Unit\Core\Double\FakeType;
use Mn\Recommendations\Tests\Unit\Core\Double\InMemoryProductRepository;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilterFactory;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The pipeline with fake types and an in-memory product repository: order,
 * limit, hard filters, exclusions, events and cache tags.
 */
class RecommendationServiceTest extends TestCase
{
    private const ALL = ProductVisibilityDefinition::VISIBILITY_ALL;

    private const COMPACT_JSON = '{"v": 1, "size": "compact", "parts": ["image", "name", "price"]}';

    private const COMPACT = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']];

    private SalesChannelContext $context;

    private string $channel;

    private EventDispatcher $dispatcher;

    private RequestStack $requestStack;

    /** @var list<string> */
    private array $tags = [];

    /** @var array<string, SetupEntity> */
    private array $setups = [];

    /** @var array<string, string> setup name => id */
    private array $setupIds = [];

    /** @var list<RecommendationTypeInterface> */
    private array $types = [];

    /** @var list<array{placement: string, setup_id: ?string, active: int, box_settings?: ?string}> */
    private array $placementRows = [];

    /** @var list<array{product: \Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity, visibilities: array<string, int>}> */
    private array $products = [];

    /** @var array<string, mixed> */
    private array $config = [];

    private InMemoryProductRepository $repository;

    private ?CartService $cartService = null;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->channel = $this->context->getSalesChannelId();
        $this->dispatcher = new EventDispatcher();
        $this->requestStack = new RequestStack();
    }

    public function testKeepsTheCandidateOrder(): void
    {
        [$a, $b, $c] = $this->visibleProducts(3);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$c, $a, $b]);

        static::assertSame([$c, $a, $b], $this->ids($this->service()->recommend(new RecommendationRequest($this->sid('s1'), 'test'), $this->context)));
    }

    public function testCutsTheListToMaxProductsAndAsksForMoreCandidates(): void
    {
        $ids = $this->visibleProducts(5);
        $this->withSetup('s1', 'fake', maxProducts: 2);
        $this->withSetup('s2', 'fake', maxProducts: 10);
        $type = new FakeType('fake', array_reverse($ids));
        $this->types[] = $type;
        $service = $this->service();

        $result = $service->recommend(new RecommendationRequest($this->sid('s1'), 'test'), $this->context);
        static::assertSame([$ids[4], $ids[3]], $this->ids($result));

        $service->recommend(new RecommendationRequest($this->sid('s2'), 'test'), $this->context);
        static::assertSame([24, 30], $type->limits, 'limit × 3, at least 24');
    }

    public function testNeverReturnsTheCurrentOrSourceProductsOrTheirVariants(): void
    {
        [$current, $source, $excluded, $valid] = $this->visibleProducts(4);
        $variantOfCurrent = $this->addProduct(parentId: $current);
        $variantOfSource = $this->addProduct(parentId: $source);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$current, $variantOfCurrent, $source, $variantOfSource, $excluded, $valid]);

        $request = (new RecommendationRequest($this->sid('s1'), 'test'))
            ->withCurrentProductId($current)
            ->withSourceProductIds([$source])
            ->withExcludeProductIds([$excluded]);

        static::assertSame([$valid], $this->ids($this->service()->recommend($request, $this->context)));
    }

    public function testNeverReturnsTheVariantFamilyOfAVariantCurrentOrSourceProduct(): void
    {
        $parent = $this->addProduct(childCount: 2);
        $current = $this->addProduct(parentId: $parent);
        $sibling = $this->addProduct(parentId: $parent);
        $cartParent = $this->addProduct(childCount: 2);
        $cartVariant = $this->addProduct(parentId: $cartParent);
        $cartSibling = $this->addProduct(parentId: $cartParent);
        [$valid] = $this->visibleProducts(1);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$parent, $sibling, $cartParent, $cartSibling, $valid]);

        $request = (new RecommendationRequest($this->sid('s1'), 'test'))
            ->withCurrentProductId($current)
            ->withSourceProductIds([$current, $cartVariant]);

        static::assertSame([$valid], $this->ids($this->service()->recommend($request, $this->context)), 'parent and sibling variants are dropped');
    }

    public function testNeverReturnsInactiveOrInvisibleProducts(): void
    {
        $inactive = $this->addProduct(active: false);
        $otherChannel = $this->addProduct(visibilities: [Uuid::randomHex() => self::ALL]);
        $linkOnly = $this->addProduct(visibilities: [$this->channel => ProductVisibilityDefinition::VISIBILITY_LINK]);
        $valid = $this->addProduct();
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$inactive, $otherChannel, $linkOnly, $valid]);

        static::assertSame([$valid], $this->ids($this->service()->recommend(new RecommendationRequest($this->sid('s1'), 'test'), $this->context)));
    }

    public function testExcludeOutOfStock(): void
    {
        $inStock = $this->addProduct(availableStock: 3);
        $noStock = $this->addProduct(availableStock: 0);
        $parentWithStock = $this->addProduct(availableStock: 0, childCount: 2);
        $this->addProduct(availableStock: 0, parentId: $parentWithStock);
        $this->addProduct(availableStock: 4, parentId: $parentWithStock);
        $parentWithoutStock = $this->addProduct(availableStock: 5, childCount: 1);
        $this->addProduct(availableStock: 0, parentId: $parentWithoutStock);
        $this->withSetup('on', 'fake', excludeOutOfStock: true);
        $this->withSetup('off', 'fake');
        $this->types[] = new FakeType('fake', [$noStock, $parentWithoutStock, $parentWithStock, $inStock]);
        $service = $this->service();

        static::assertSame([$parentWithStock, $inStock], $this->ids($service->recommend(new RecommendationRequest($this->sid('on'), 'test'), $this->context)));
        static::assertSame(
            [$noStock, $parentWithoutStock, $parentWithStock, $inStock],
            $this->ids($service->recommend(new RecommendationRequest($this->sid('off'), 'test'), $this->context)),
        );
    }

    public function testTheShopSettingHidesCloseoutProductsWithoutStock(): void
    {
        $closeout = $this->addProduct(availableStock: 0, isCloseout: true);
        $backorder = $this->addProduct(availableStock: 0);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$closeout, $backorder]);
        $this->config = [ProductFilter::HIDE_CLOSEOUT_CONFIG => true];

        static::assertSame([$backorder], $this->ids($this->service()->recommend(new RecommendationRequest($this->sid('s1'), 'test'), $this->context)));
    }

    public function testExcludeInCartDropsCartProductsAndTheirParents(): void
    {
        [$parent, $simple, $other] = $this->visibleProducts(3);
        $variant = $this->addProduct(parentId: $parent);
        $this->withSetup('on', 'fake', excludeInCart: true);
        $this->withSetup('off', 'fake');
        $this->types[] = new FakeType('fake', [$parent, $variant, $simple, $other]);
        $cart = $this->cart([$variant => $parent, $simple => null]);
        $service = $this->service();

        $on = (new RecommendationRequest($this->sid('on'), 'test'))->withCart($cart);
        static::assertSame([$other], $this->ids($service->recommend($on, $this->context)));

        $off = (new RecommendationRequest($this->sid('off'), 'test'))->withCart($cart);
        static::assertSame([$parent, $variant, $simple, $other], $this->ids($service->recommend($off, $this->context)));
    }

    public function testExcludeInCartLoadsTheCartOnlyWhenNeeded(): void
    {
        [$inCart, $other] = $this->visibleProducts(2);
        $this->withSetup('on', 'fake', excludeInCart: true);
        $this->withSetup('off', 'fake');
        $this->types[] = new FakeType('fake', [$inCart, $other]);
        $cartService = $this->createMock(CartService::class);
        $cartService->expects(static::once())->method('getCart')->willReturn($this->cart([$inCart => null]));
        $this->cartService = $cartService;
        $service = $this->service();

        static::assertSame([$other], $this->ids($service->recommend(new RecommendationRequest($this->sid('on'), 'test'), $this->context)));
        static::assertSame([$inCart, $other], $this->ids($service->recommend(new RecommendationRequest($this->sid('off'), 'test'), $this->context)));
    }

    public function testAnUnknownTypeReturnsAnEmptyResult(): void
    {
        $this->visibleProducts(1);
        $this->withSetup('s1', 'uninstalled');

        $result = $this->service()->recommend(new RecommendationRequest($this->sid('s1'), 'test'), $this->context);

        static::assertTrue($result->isEmpty());
        static::assertSame($this->sid('s1'), $result->getSetupId());
        static::assertSame([], $this->repository->searches);
    }

    public function testAnInactiveOrMissingSetupReturnsAnEmptyResult(): void
    {
        $ids = $this->visibleProducts(2);
        $this->withSetup('inactive', 'fake', active: false);
        $type = new FakeType('fake', $ids);
        $this->types[] = $type;
        $service = $this->service();

        static::assertTrue($service->recommend(new RecommendationRequest($this->sid('inactive'), 'test'), $this->context)->isEmpty());
        $missing = $service->recommend(new RecommendationRequest(Uuid::randomHex(), 'test'), $this->context);
        static::assertTrue($missing->isEmpty());
        static::assertNull($missing->getSetup());
        static::assertSame([], $type->limits, 'the type is not asked');
    }

    public function testAnUnavailableTypeOrMissingSourceReturnsAnEmptyResult(): void
    {
        [$a, $b] = $this->visibleProducts(2);
        $this->withSetup('unavailable', 'off');
        $this->withSetup('needsSource', 'sourced');
        $this->types[] = new FakeType('off', [$a], available: false);
        $sourced = new FakeType('sourced', [$a], requiresSource: true);
        $this->types[] = $sourced;
        $service = $this->service();

        static::assertTrue($service->recommend(new RecommendationRequest($this->sid('unavailable'), 'test'), $this->context)->isEmpty());
        static::assertTrue($service->recommend(new RecommendationRequest($this->sid('needsSource'), 'test'), $this->context)->isEmpty());
        static::assertSame([], $sourced->limits);

        $forProduct = RecommendationRequest::forProduct($this->sid('needsSource'), 'test', $b);
        static::assertSame([$a], $this->ids($service->recommend($forProduct, $this->context)));
    }

    public function testTheLoadedEventCanReplaceTheResult(): void
    {
        [$a, $b] = $this->visibleProducts(2);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$a, $b]);
        $seen = null;
        $this->dispatcher->addListener(RecommendationsLoadedEvent::class, function (RecommendationsLoadedEvent $event) use (&$seen, $b): void {
            $seen = $event;
            $event->setResult($event->getResult()->withProducts(new ProductCollection(array_filter(
                $event->getResult()->getProducts()->getElements(),
                static fn ($product): bool => $product->getId() === $b,
            ))));
        });

        $result = $this->service()->recommend(new RecommendationRequest($this->sid('s1'), 'pdp'), $this->context);

        static::assertSame([$b], $this->ids($result));
        static::assertInstanceOf(RecommendationsLoadedEvent::class, $seen);
        static::assertSame($this->sid('s1'), $seen->getSetupId());
        static::assertSame('pdp', $seen->getPlacement());
    }

    public function testTheCriteriaEventCanChangeTheCriteria(): void
    {
        [$a, $b] = $this->visibleProducts(2);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$a, $b]);
        $this->dispatcher->addListener(RecommendationCriteriaEvent::class, static function (RecommendationCriteriaEvent $event) use ($a, $b): void {
            static::assertSame([$a, $b], $event->getCriteria()->getIds());
            $event->getCriteria()->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('product.id', $a)]));
        });

        static::assertSame([$b], $this->ids($this->service()->recommend(new RecommendationRequest($this->sid('s1'), 'test'), $this->context)));
    }

    public function testTagsThePageWithTheSetupProductsAndTypeTags(): void
    {
        [$parent, $simple] = $this->visibleProducts(2);
        $variant = $this->addProduct(parentId: $parent);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', candidates: (new Candidates([$simple, $variant]))->withCacheTags('type-tag'));

        $this->service()->recommend(new RecommendationRequest($this->sid('s1'), 'test'), $this->context);

        static::assertEqualsCanonicalizing([
            'mn-recommendation-setup-' . $this->sid('s1'),
            'type-tag',
            'product-' . $simple,
            'product-' . $variant,
            'product-' . $parent,
        ], $this->tags);
    }

    public function testAPlacementWithoutSettingsIsInactive(): void
    {
        [$a] = $this->visibleProducts(1);
        $this->withSetup('s1', 'fake');
        $type = new FakeType('fake', [$a]);
        $this->types[] = $type;
        $this->placementRows = [['placement' => 'cart', 'setup_id' => $this->sid('s1'), 'active' => 0]];
        $service = $this->service();

        static::assertTrue($service->recommendForPlacement('autoRecentlyViewed', [], $this->context)->isEmpty());
        static::assertTrue($service->recommendForPlacement('cart', [], $this->context)->isEmpty());
        static::assertSame([], $type->limits);
        static::assertContains('mn-recommendation-placement-autoRecentlyViewed', $this->tags);
    }

    public function testAnActivePlacementShowsItsSetupWithoutTheSources(): void
    {
        [$inCart, $other] = $this->visibleProducts(2);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$inCart, $other]);
        $this->placementRows = [['placement' => 'cart', 'setup_id' => $this->sid('s1'), 'active' => 1]];
        $request = new Request();
        $this->requestStack->push($request);
        $seen = null;
        $this->dispatcher->addListener(RecommendationsLoadedEvent::class, static function (RecommendationsLoadedEvent $event) use (&$seen): void {
            $seen = $event->getRequest();
        });

        $result = $this->service()->recommendForPlacement('cart', [$inCart], $this->context);

        static::assertSame([$other], $this->ids($result));
        static::assertSame('cart', $result->getPlacement());
        static::assertInstanceOf(RecommendationRequest::class, $seen);
        static::assertSame($request, $seen->getRequest(), 'falls back to the current request');
        static::assertContains('mn-recommendation-placement-cart', $this->tags);
        static::assertContains('mn-recommendation-setup-' . $this->sid('s1'), $this->tags);
    }

    public function testAPlacementShowsOnlyAllowedTypes(): void
    {
        [$a] = $this->visibleProducts(1);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$a]);
        $this->placementRows = [['placement' => 'autoRecentlyViewed', 'setup_id' => $this->sid('s1'), 'active' => 1]];

        $result = $this->service([new FakePlacement('autoRecentlyViewed', ['recentlyViewed'])])
            ->recommendForPlacement('autoRecentlyViewed', [], $this->context);

        static::assertTrue($result->isEmpty());
    }

    public function testAnEmptyPlacementResultCarriesTheBoxSettings(): void
    {
        [$a] = $this->visibleProducts(1);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$a]);
        $this->placementRows = [
            ['placement' => 'cart', 'setup_id' => $this->sid('s1'), 'active' => 0, 'box_settings' => self::COMPACT_JSON],
            ['placement' => 'autoRecentlyViewed', 'setup_id' => $this->sid('s1'), 'active' => 1, 'box_settings' => self::COMPACT_JSON],
        ];
        $service = $this->service([new FakePlacement('autoRecentlyViewed', ['recentlyViewed'])]);

        $inactive = $service->recommendForPlacement('cart', [], $this->context);
        static::assertTrue($inactive->isEmpty());
        static::assertSame(self::COMPACT, $inactive->getBoxSettings()?->toArray(), 'inactive placement');

        $notAllowed = $service->recommendForPlacement('autoRecentlyViewed', [], $this->context);
        static::assertTrue($notAllowed->isEmpty());
        static::assertSame(self::COMPACT, $notAllowed->getBoxSettings()?->toArray(), 'type not allowed');
    }

    public function testANonEmptyPlacementResultCarriesTheBoxSettingsOfItsSalesChannel(): void
    {
        [$a] = $this->visibleProducts(1);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$a]);
        $this->placementRows = [
            ['placement' => 'cart', 'setup_id' => $this->sid('s1'), 'active' => 1, 'box_settings' => self::COMPACT_JSON],
            ['placement' => 'checkout', 'setup_id' => $this->sid('s1'), 'active' => 1, 'box_settings' => null],
        ];
        $service = $this->service();

        $cart = $service->recommendForPlacement('cart', [], $this->context);
        static::assertSame([$a], $this->ids($cart));
        static::assertSame(self::COMPACT, $cart->getBoxSettings()?->toArray());

        $checkout = $service->recommendForPlacement('checkout', [], $this->context);
        static::assertSame([$a], $this->ids($checkout));
        static::assertNull($checkout->getBoxSettings(), 'not customised');

        static::assertNull($service->recommend(new RecommendationRequest($this->sid('s1'), 'cart'), $this->context)->getBoxSettings(), 'only placement results carry them');
    }

    public function testAResultReplacedByALoadedListenerCarriesTheBoxSettings(): void
    {
        [$a, $b] = $this->visibleProducts(2);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$a]);
        $this->placementRows = [['placement' => 'cart', 'setup_id' => $this->sid('s1'), 'active' => 1, 'box_settings' => self::COMPACT_JSON]];
        $replacement = null;
        $this->dispatcher->addListener(RecommendationsLoadedEvent::class, function (RecommendationsLoadedEvent $event) use (&$replacement, $b): void {
            $product = InMemoryProductRepository::product($b, [$this->channel => self::ALL])['product'];
            $other = BoxSettings::fromArray(['v' => 1, 'size' => 'normal', 'parts' => ['image']]);
            // a new result, not a copy: it knows nothing of the placement's settings
            $replacement = new RecommendationResult($event->getPlacement(), $event->getResult()->getSetup(), new ProductCollection([$product]), $other);
            $event->setResult($replacement);
        });

        $result = $this->service()->recommendForPlacement('cart', [], $this->context);

        static::assertInstanceOf(RecommendationResult::class, $replacement);
        static::assertSame([$b], $this->ids($result), 'the listener\'s products');
        static::assertSame(self::COMPACT, $result->getBoxSettings()?->toArray(), 'the placement\'s settings, attached after the event');
    }

    public function testWithoutSavedBoxSettingsTheListenersSettingsAreKept(): void
    {
        [$a] = $this->visibleProducts(1);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$a]);
        $this->placementRows = [['placement' => 'cart', 'setup_id' => $this->sid('s1'), 'active' => 1, 'box_settings' => null]];
        $listenerSettings = BoxSettings::fromArray(['v' => 1, 'size' => 'normal', 'parts' => ['image']]);
        static::assertNotNull($listenerSettings);
        $this->dispatcher->addListener(RecommendationsLoadedEvent::class, static function (RecommendationsLoadedEvent $event) use ($listenerSettings): void {
            $event->setResult($event->getResult()->withBoxSettings($listenerSettings));
        });

        $result = $this->service()->recommendForPlacement('cart', [], $this->context);

        static::assertSame([$a], $this->ids($result));
        static::assertSame($listenerSettings, $result->getBoxSettings(), 'not customised: the listener decides');
    }

    public function testSavedBoxSettingsWinOverTheListenersSettings(): void
    {
        [$a] = $this->visibleProducts(1);
        $this->withSetup('s1', 'fake');
        $this->types[] = new FakeType('fake', [$a]);
        $this->placementRows = [['placement' => 'cart', 'setup_id' => $this->sid('s1'), 'active' => 1, 'box_settings' => self::COMPACT_JSON]];
        $this->dispatcher->addListener(RecommendationsLoadedEvent::class, static function (RecommendationsLoadedEvent $event): void {
            $event->setResult($event->getResult()->withBoxSettings(BoxSettings::fromArray(['v' => 1, 'size' => 'normal', 'parts' => ['image']])));
        });

        static::assertSame(self::COMPACT, $this->service()->recommendForPlacement('cart', [], $this->context)->getBoxSettings()?->toArray());
    }

    /**
     * @param list<FakePlacement> $placements
     */
    private function service(array $placements = []): RecommendationService
    {
        $this->repository = new InMemoryProductRepository($this->products);

        $setups = $this->setups;
        $search = static function (Criteria $criteria, Context $context) use ($setups): EntitySearchResult {
            $found = new SetupCollection();
            foreach ($criteria->getIds() as $id) {
                if (\is_string($id) && isset($setups[$id])) {
                    // as core's hydrator does; EntitySearchResult asserts the name (zend.assertions=1)
                    $setups[$id]->internalSetEntityData(SetupDefinition::ENTITY_NAME, new FieldVisibility([]));
                    $found->add($setups[$id]);
                }
            }

            return new EntitySearchResult(SetupDefinition::ENTITY_NAME, $found->count(), $found, null, $criteria, $context);
        };
        /** @var StaticEntityRepository<SetupCollection> $setupRepository */
        $setupRepository = new StaticEntityRepository(array_fill(0, 20, $search));

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($this->placementRows);

        $tagCollector = $this->createMock(CacheTagCollector::class);
        $tagCollector->method('addTag')->willReturnCallback(function (string ...$tags): void {
            array_push($this->tags, ...$tags);
        });

        return new RecommendationService(
            new SetupLoader($setupRepository),
            new TypeRegistry($this->types),
            new PlacementRegistry($placements),
            new PlacementSettings($connection),
            new ProductFilter($this->repository, new ProductCloseoutFilterFactory(), new StaticSystemConfigService($this->config)),
            $this->repository,
            $this->dispatcher,
            $tagCollector,
            $this->cartService ?? $this->createMock(CartService::class),
            $this->requestStack,
        );
    }

    private function withSetup(
        string $id,
        string $type,
        int $maxProducts = 8,
        bool $active = true,
        bool $excludeOutOfStock = false,
        bool $excludeInCart = false,
    ): void {
        $setup = new SetupEntity();
        $setup->setId($this->sid($id));
        $setup->setName($id);
        $setup->setType($type);
        $setup->setMaxProducts($maxProducts);
        $setup->setActive($active);
        $setup->setExcludeOutOfStock($excludeOutOfStock);
        $setup->setExcludeInCart($excludeInCart);
        $this->setups[$this->sid($id)] = $setup;
    }

    private function sid(string $name): string
    {
        return $this->setupIds[$name] ??= Uuid::randomHex();
    }

    /**
     * @return list<string>
     */
    private function visibleProducts(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $this->addProduct();
        }

        return $ids;
    }

    /**
     * @param array<string, int>|null $visibilities
     */
    private function addProduct(
        bool $active = true,
        ?array $visibilities = null,
        int $availableStock = 10,
        ?string $parentId = null,
        int $childCount = 0,
        bool $isCloseout = false,
    ): string {
        $id = Uuid::randomHex();
        $this->products[] = InMemoryProductRepository::product($id, $visibilities ?? [$this->channel => self::ALL], $active, $availableStock, $parentId, $childCount, $isCloseout);

        return $id;
    }

    /**
     * @param array<string, ?string> $products product id => parent id
     */
    private function cart(array $products): Cart
    {
        $cart = new Cart(Uuid::randomHex());
        foreach ($products as $id => $parentId) {
            $lineItem = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE, $id);
            if ($parentId !== null) {
                $lineItem->setPayloadValue('parentId', $parentId);
            }
            $cart->add($lineItem);
        }

        return $cart;
    }

    /**
     * @return list<string>
     */
    private function ids(RecommendationResult $result): array
    {
        return array_values($result->getProducts()->getIds());
    }
}
