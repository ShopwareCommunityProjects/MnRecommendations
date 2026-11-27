<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Placement\Cart;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\ProductFilter;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupCollection;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Placement\Cart\PlacementPageSubscriber;
use Mn\Recommendations\Placement\Cart\PlacementRecommendations;
use Mn\Recommendations\Tests\Unit\Core\Double\InMemoryProductRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilterFactory;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPage;
use Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPage;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Offcanvas\OffcanvasCartPage;
use Shopware\Storefront\Page\Checkout\Offcanvas\OffcanvasCartPageLoadedEvent;
use Shopware\Storefront\Page\Page;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The subscriber with the real pipeline over in-memory products and placement
 * settings rows: which placements add the page extension, and with which
 * sources and exclusions.
 */
class PlacementPageSubscriberTest extends TestCase
{
    private SalesChannelContext $context;

    private SetupEntity $setup;

    /** @var list<array{product: \Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity, visibilities: array<string, int>}> */
    private array $products = [];

    /** @var list<array<string, mixed>> */
    private array $placementRows = [];

    private int $settingsQueries = 0;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->setup = new SetupEntity();
        $this->setup->setId(Uuid::randomHex());
        $this->setup->setName('cart setup');
        $this->setup->setType(RecordingType::NAME);
        $this->setup->setMaxProducts(8);
        $this->setup->setActive(true);
        $this->setup->setExcludeOutOfStock(false);
        $this->setup->setExcludeInCart(true);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function placements(): iterable
    {
        yield 'cart page' => [CartPlacement::NAME];
        yield 'off-canvas cart' => [OffcanvasCartPlacement::NAME];
        yield 'confirm page' => [CheckoutPlacement::NAME];
    }

    #[DataProvider('placements')]
    public function testActivePlacementAddsTheExtensionWithTheCartAsSourceAndExclusion(string $placement): void
    {
        $simple = $this->addProduct();
        $parent = $this->addProduct(childCount: 2);
        $variant = $this->addProduct(parentId: $parent);
        $sibling = $this->addProduct(parentId: $parent);
        $first = $this->addProduct();
        $second = $this->addProduct();
        $type = new RecordingType([$simple, $sibling, $first, $parent, $variant, $second]);
        $this->placementRows[] = ['placement' => $placement, 'setup_id' => $this->setup->getId(), 'active' => 1];
        $cart = $this->cart([$simple => null, $variant => $parent]);

        $page = $this->dispatch($placement, $cart, $type);

        $extension = $page->getExtension(PlacementPageSubscriber::EXTENSION);
        static::assertInstanceOf(PlacementRecommendations::class, $extension);
        $result = $extension->getResult();
        static::assertSame($placement, $result->getPlacement());
        static::assertSame($this->setup->getId(), $result->getSetupId());
        static::assertSame([$first, $second], array_values($result->getProducts()->getIds()), 'cart products and their variant families are not shown');

        static::assertCount(1, $type->requests);
        $request = $type->requests[0];
        static::assertSame([$simple, $parent], $request->getSourceProductIds(), 'the cart products, variants normalized to their parent');
        static::assertSame($cart, $request->getCart(), 'the page cart is used, no extra cart load');
        static::assertSame($placement, $request->getPlacement());
        static::assertSame($this->setup->getId(), $request->getSetupId());
    }

    public function testEachPageReadsOnlyItsOwnPlacement(): void
    {
        $product = $this->addProduct();
        $other = $this->addProduct();
        $this->placementRows[] = ['placement' => CartPlacement::NAME, 'setup_id' => $this->setup->getId(), 'active' => 1];

        static::assertTrue($this->dispatch(CartPlacement::NAME, $this->cart([$product => null]), new RecordingType([$other]))->hasExtension(PlacementPageSubscriber::EXTENSION));
        static::assertFalse($this->dispatch(OffcanvasCartPlacement::NAME, $this->cart([$product => null]), new RecordingType([$other]))->hasExtension(PlacementPageSubscriber::EXTENSION));
        static::assertFalse($this->dispatch(CheckoutPlacement::NAME, $this->cart([$product => null]), new RecordingType([$other]))->hasExtension(PlacementPageSubscriber::EXTENSION));
    }

    /**
     * @return iterable<string, array{string, list<array<string, mixed>>}>
     */
    public static function inactiveSettings(): iterable
    {
        foreach (self::placements() as $label => [$placement]) {
            yield $label . ', no row' => [$placement, []];
            yield $label . ', switched off' => [$placement, [['placement' => $placement, 'setup_id' => 'SETUP', 'active' => 0]]];
            yield $label . ', no setup' => [$placement, [['placement' => $placement, 'setup_id' => null, 'active' => 1]]];
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    #[DataProvider('inactiveSettings')]
    public function testInactivePlacementOrMissingRowAddsNothing(string $placement, array $rows): void
    {
        $product = $this->addProduct();
        $other = $this->addProduct();
        $type = new RecordingType([$other]);
        $this->placementRows = array_map(fn (array $row): array => $row['setup_id'] === 'SETUP' ? ['setup_id' => $this->setup->getId()] + $row : $row, $rows);

        $page = $this->dispatch($placement, $this->cart([$product => null]), $type);

        static::assertFalse($page->hasExtension(PlacementPageSubscriber::EXTENSION));
        static::assertSame([], $type->requests, 'the type is not asked');
    }

    #[DataProvider('placements')]
    public function testEmptyResultAddsNothing(string $placement): void
    {
        $inCart = $this->addProduct();
        $this->placementRows[] = ['placement' => $placement, 'setup_id' => $this->setup->getId(), 'active' => 1];
        $type = new RecordingType([$inCart]);

        $page = $this->dispatch($placement, $this->cart([$inCart => null]), $type);

        static::assertCount(1, $type->requests, 'the type was asked');
        static::assertFalse($page->hasExtension(PlacementPageSubscriber::EXTENSION), 'only the cart product came back, so there is nothing to show (R20)');
    }

    #[DataProvider('placements')]
    public function testEmptyCartAsksNothing(string $placement): void
    {
        $other = $this->addProduct();
        $this->placementRows[] = ['placement' => $placement, 'setup_id' => $this->setup->getId(), 'active' => 1];
        $type = new RecordingType([$other]);

        $page = $this->dispatch($placement, $this->cart([]), $type);

        static::assertFalse($page->hasExtension(PlacementPageSubscriber::EXTENSION));
        static::assertSame(0, $this->settingsQueries, 'no placement settings query for an empty cart (R28)');
        static::assertSame([], $type->requests);
    }

    public function testSourceProductIdsIncludeProductsInContainersOnceAndInCartOrder(): void
    {
        $parent = Uuid::randomHex();
        $variantA = Uuid::randomHex();
        $variantB = Uuid::randomHex();
        $simple = Uuid::randomHex();
        $nested = Uuid::randomHex();

        $cart = new Cart(Uuid::randomHex());
        $cart->add($this->lineItem($variantA, $parent));
        $cart->add($this->lineItem(strtoupper($simple)));
        $cart->add($this->lineItem($variantB, $parent));
        $cart->add(new LineItem(Uuid::randomHex(), LineItem::PROMOTION_LINE_ITEM_TYPE, Uuid::randomHex()));
        $container = new LineItem(Uuid::randomHex(), LineItem::CONTAINER_LINE_ITEM);
        $container->addChild($this->lineItem($nested));
        $cart->add($container);

        static::assertSame([$parent, $simple, $nested], PlacementPageSubscriber::sourceProductIds($cart));
    }

    public function testSubscribesToTheThreePages(): void
    {
        static::assertSame(
            [CheckoutCartPageLoadedEvent::class, OffcanvasCartPageLoadedEvent::class, CheckoutConfirmPageLoadedEvent::class],
            array_keys(PlacementPageSubscriber::getSubscribedEvents()),
        );
    }

    private function dispatch(string $placement, Cart $cart, RecordingType $type): Page
    {
        $request = new Request();
        if ($placement === CartPlacement::NAME) {
            $page = new CheckoutCartPage();
            $event = new CheckoutCartPageLoadedEvent($page, $this->context, $request);
        } elseif ($placement === OffcanvasCartPlacement::NAME) {
            $page = new OffcanvasCartPage();
            $event = new OffcanvasCartPageLoadedEvent($page, $this->context, $request);
        } else {
            $page = new CheckoutConfirmPage();
            $event = new CheckoutConfirmPageLoadedEvent($page, $this->context, $request);
        }
        $page->setCart($cart);

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new PlacementPageSubscriber($this->service($type)));
        $dispatcher->dispatch($event);

        return $page;
    }

    private function service(RecordingType $type): RecommendationService
    {
        $repository = new InMemoryProductRepository($this->products);

        $setup = $this->setup;
        $search = static function (Criteria $criteria, Context $context) use ($setup): EntitySearchResult {
            // as core's hydrator does; EntitySearchResult asserts the name (zend.assertions=1)
            $setup->internalSetEntityData(SetupDefinition::ENTITY_NAME, new FieldVisibility([]));
            $found = new SetupCollection(\in_array($setup->getId(), $criteria->getIds(), true) ? [$setup] : []);

            return new EntitySearchResult(SetupDefinition::ENTITY_NAME, $found->count(), $found, null, $criteria, $context);
        };
        /** @var StaticEntityRepository<SetupCollection> $setupRepository */
        $setupRepository = new StaticEntityRepository(array_fill(0, 5, $search));

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(function (): array {
            ++$this->settingsQueries;

            return $this->placementRows;
        });

        $cartService = $this->createMock(CartService::class);
        $cartService->expects(static::never())->method('getCart');

        return new RecommendationService(
            new SetupLoader($setupRepository),
            new TypeRegistry([$type]),
            new PlacementRegistry([new CartPlacement(), new OffcanvasCartPlacement(), new CheckoutPlacement()]),
            new PlacementSettings($connection),
            new ProductFilter($repository, new ProductCloseoutFilterFactory(), new StaticSystemConfigService([])),
            $repository,
            new EventDispatcher(),
            $this->createMock(CacheTagCollector::class),
            $cartService,
            new RequestStack(),
        );
    }

    private function addProduct(?string $parentId = null, int $childCount = 0): string
    {
        $id = Uuid::randomHex();
        $this->products[] = InMemoryProductRepository::product(
            $id,
            [$this->context->getSalesChannelId() => ProductVisibilityDefinition::VISIBILITY_ALL],
            parentId: $parentId,
            childCount: $childCount,
        );

        return $id;
    }

    /**
     * @param array<string, ?string> $products product id => parent id
     */
    private function cart(array $products): Cart
    {
        $cart = new Cart(Uuid::randomHex());
        foreach ($products as $id => $parentId) {
            $cart->add($this->lineItem($id, $parentId));
        }

        return $cart;
    }

    private function lineItem(string $productId, ?string $parentId = null): LineItem
    {
        $lineItem = new LineItem(Uuid::randomHex(), LineItem::PRODUCT_LINE_ITEM_TYPE, $productId);
        if ($parentId !== null) {
            $lineItem->setPayloadValue('parentId', $parentId);
        }

        return $lineItem;
    }
}
