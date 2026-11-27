<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Example;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Tags;
use Mn\RecommendationsExample\Placement\CheckoutFinishPlacement;
use Mn\RecommendationsExample\Placement\FinishPageRecommendations;
use Mn\RecommendationsExample\Subscriber\CheckoutFinishSubscriber;
use Mn\RecommendationsExample\Type\NewArrivalsType;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Storefront\Page\Checkout\Finish\CheckoutFinishPage;
use Shopware\Storefront\Page\Checkout\Finish\CheckoutFinishPageLoadedEvent;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\Request;

/**
 * The example plugin (examples/MnRecommendationsExample): its type's candidates
 * and config validation, its placement and the finish page subscriber, its
 * service registration, and that it uses only the documented public contract.
 */
#[CoversNothing]
class ExamplePluginTest extends TestCase
{
    private const EXAMPLE_DIR = __DIR__ . '/../../../examples/MnRecommendationsExample';

    private SalesChannelContext $context;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
    }

    public function testTheTypeIsTheSameForEveryShopperAndNeedsASourceProduct(): void
    {
        $type = new NewArrivalsType(self::repository([]));

        static::assertSame('exampleNewArrivals', $type->getName());
        static::assertFalse($type->isShopperSpecific());
        static::assertTrue($type->requiresSourceProduct());
        static::assertTrue($type->isAvailable($this->context));
    }

    public function testCandidatesAreNewProductsOfTheSourcesCategoriesNewestFirst(): void
    {
        $shirt = Uuid::randomHex();
        $cap = Uuid::randomHex();
        $shirts = Uuid::randomHex();
        $caps = Uuid::randomHex();
        $sale = Uuid::randomHex();
        $newest = Uuid::randomHex();
        $older = Uuid::randomHex();
        /** @var \ArrayObject<int, Criteria> $searches */
        $searches = new \ArrayObject();
        $repository = self::repository(
            [$shirt => [$shirts, $sale], $cap => [$caps, $sale]],
            [$newest, $older],
            $searches,
        );

        $request = (new RecommendationRequest(Uuid::randomHex(), 'cart'))->withSourceProductIds([$shirt, $cap]);
        $candidates = (new NewArrivalsType($repository))->getCandidates($request, self::setupEntity(['v' => 1, 'days' => 14]), 24, $this->context);

        static::assertSame([$newest, $older], $candidates->getIds());

        static::assertCount(1, $searches);
        $criteria = $searches[0];
        static::assertNotNull($criteria);
        static::assertSame(24, $criteria->getLimit());

        $categories = self::filter($criteria, EqualsAnyFilter::class, 'product.categoriesRo.id');
        static::assertEqualsCanonicalizing([$shirts, $sale, $caps], $categories->getValue());

        $createdAt = self::filter($criteria, RangeFilter::class, 'product.createdAt');
        $since = \DateTimeImmutable::createFromFormat(Defaults::STORAGE_DATE_TIME_FORMAT, (string) $createdAt->getParameter(RangeFilter::GTE));
        static::assertInstanceOf(\DateTimeImmutable::class, $since);
        static::assertEqualsWithDelta((new \DateTimeImmutable())->sub(new \DateInterval('P14D'))->getTimestamp(), $since->getTimestamp(), 60);

        // one product per variant display group, like the listing
        $grouping = $criteria->getGroupFields();
        static::assertCount(1, $grouping);
        static::assertInstanceOf(FieldGrouping::class, $grouping[0]);
        static::assertSame('product.displayGroup', $grouping[0]->getField());
        $displayGroup = self::filter($criteria, NotEqualsFilter::class, 'product.displayGroup');
        static::assertNull($displayGroup->getValue());

        $sorting = $criteria->getSorting()[0];
        static::assertSame('product.createdAt', $sorting->getField());
        static::assertSame(FieldSorting::DESCENDING, $sorting->getDirection());
    }

    public function testTheCriteriaCountDaysBackFromNow(): void
    {
        $now = new \DateTimeImmutable('2026-11-23 12:00:00');

        $criteria = NewArrivalsType::criteria(['c1'], 30, 8, $now);

        $createdAt = self::filter($criteria, RangeFilter::class, 'product.createdAt');
        static::assertSame('2026-10-24 12:00:00.000', $createdAt->getParameter(RangeFilter::GTE));
        static::assertSame(8, $criteria->getLimit());
    }

    public function testWithoutSourcesOrCategoriesTheTypeSearchesNothing(): void
    {
        $product = Uuid::randomHex();
        /** @var \ArrayObject<int, Criteria> $searches */
        $searches = new \ArrayObject();
        $repository = self::repository([$product => []], [Uuid::randomHex()], $searches);
        $type = new NewArrivalsType($repository);

        $noSources = $type->getCandidates(new RecommendationRequest(Uuid::randomHex(), 'mn-recommendations'), self::setupEntity(null), 24, $this->context);
        $noCategories = $type->getCandidates(RecommendationRequest::forProduct(Uuid::randomHex(), 'mn-recommendations', $product), self::setupEntity(null), 24, $this->context);

        static::assertTrue($noSources->isEmpty());
        static::assertTrue($noCategories->isEmpty());
        static::assertCount(0, $searches);
    }

    public function testAnEmptyOrInvalidConfigMeansThirtyDays(): void
    {
        static::assertSame(30, NewArrivalsType::days(null));
        static::assertSame(30, NewArrivalsType::days([]));
        static::assertSame(30, NewArrivalsType::days(['days' => 0]));
        static::assertSame(7, NewArrivalsType::days(['v' => 1, 'days' => 7]));
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $errors
     */
    #[DataProvider('configs')]
    public function testValidateConfig(array $config, array $errors): void
    {
        static::assertSame($errors, (new NewArrivalsType(self::repository([])))->validateConfig($config));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function configs(): iterable
    {
        yield 'empty' => [[], []];
        yield 'version and days' => [['v' => 1, 'days' => 365], []];
        yield 'other version' => [['v' => 2], [NewArrivalsType::ERROR_UNSUPPORTED_VERSION]];
        yield 'zero days' => [['v' => 1, 'days' => 0], [NewArrivalsType::ERROR_INVALID_DAYS]];
        yield 'too many days' => [['days' => 366], [NewArrivalsType::ERROR_INVALID_DAYS]];
        yield 'days as string' => [['days' => '30'], [NewArrivalsType::ERROR_INVALID_DAYS]];
        yield 'unknown key' => [['v' => 1, 'weeks' => 2], [NewArrivalsType::ERROR_UNKNOWN_KEY]];
    }

    public function testThePlacementIsSwitchedPerSalesChannelAndAllowsEveryType(): void
    {
        $placement = new CheckoutFinishPlacement();

        static::assertSame('exampleCheckoutFinish', $placement->getName());
        static::assertSame('mn-recommendations.placements.exampleCheckoutFinish.label', $placement->getLabelSnippet());
        static::assertTrue($placement->supportsSalesChannelSwitch());
        static::assertNull($placement->allowedTypes());
    }

    public function testTheOrderedProductsAreTheSourcesInPositionOrderWithVariantsAsParent(): void
    {
        $order = self::order([
            ['position' => 3, 'type' => LineItem::PRODUCT_LINE_ITEM_TYPE, 'productId' => 'CCC', 'parentId' => null],
            ['position' => 1, 'type' => LineItem::PRODUCT_LINE_ITEM_TYPE, 'productId' => 'variant-a', 'parentId' => 'AAA'],
            ['position' => 2, 'type' => LineItem::PROMOTION_LINE_ITEM_TYPE, 'productId' => null, 'parentId' => null],
            ['position' => 4, 'type' => LineItem::PRODUCT_LINE_ITEM_TYPE, 'productId' => 'variant-b', 'parentId' => 'aaa'],
        ]);

        static::assertSame(['aaa', 'ccc'], CheckoutFinishSubscriber::orderedProductIds($order));
    }

    public function testTheFinishPageGetsTheRecommendationsOfThePlacement(): void
    {
        $request = new Request();
        $event = $this->finishPageEvent($request, 'AAA');
        $result = new RecommendationResult(CheckoutFinishPlacement::NAME, self::setupEntity(null), new ProductCollection([self::product(Uuid::randomHex())]));

        $service = $this->createMock(RecommendationService::class);
        $service->expects(static::once())
            ->method('recommendForPlacement')
            ->with(CheckoutFinishPlacement::NAME, ['aaa'], $this->context, null, $request)
            ->willReturn($result);

        (new CheckoutFinishSubscriber($service))->onFinishPage($event);

        $extension = $event->getPage()->getExtension(CheckoutFinishSubscriber::EXTENSION);
        static::assertInstanceOf(FinishPageRecommendations::class, $extension);
        static::assertSame($result, $extension->getResult());
    }

    public function testAnEmptyResultAddsNothingToTheFinishPage(): void
    {
        $event = $this->finishPageEvent(new Request(), 'AAA');

        $service = $this->createMock(RecommendationService::class);
        $service->method('recommendForPlacement')->willReturn(RecommendationResult::empty(CheckoutFinishPlacement::NAME));

        (new CheckoutFinishSubscriber($service))->onFinishPage($event);

        static::assertFalse($event->getPage()->hasExtension(CheckoutFinishSubscriber::EXTENSION));
    }

    public function testAnOrderWithoutProductsAsksNothing(): void
    {
        $event = $this->finishPageEvent(new Request(), null);

        $service = $this->createMock(RecommendationService::class);
        $service->expects(static::never())->method('recommendForPlacement');

        (new CheckoutFinishSubscriber($service))->onFinishPage($event);

        static::assertFalse($event->getPage()->hasExtension(CheckoutFinishSubscriber::EXTENSION));
    }

    public function testTheServicesAreTaggedAsTypeAndPlacement(): void
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator(self::EXAMPLE_DIR . '/src/Resources/config'));
        $loader->load('services.php');

        static::assertArrayHasKey(NewArrivalsType::class, $container->findTaggedServiceIds(Tags::TYPE));
        static::assertArrayHasKey(CheckoutFinishPlacement::class, $container->findTaggedServiceIds(Tags::PLACEMENT));
        static::assertArrayHasKey(CheckoutFinishSubscriber::class, $container->findTaggedServiceIds('kernel.event_subscriber'));
    }

    /**
     * R25: every class of the main plugin the example uses (PHP imports and
     * class references) is marked public and listed in docs/compatibility.md.
     */
    public function testTheExampleUsesOnlyThePublicContract(): void
    {
        $compatibility = (string) file_get_contents(__DIR__ . '/../../../docs/compatibility.md');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::EXAMPLE_DIR . '/src', \FilesystemIterator::SKIP_DOTS));

        $used = [];
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                preg_match_all('/Mn\\\\Recommendations\\\\[A-Za-z\\\\]+/', (string) file_get_contents($file->getPathname()), $matches);
                foreach ($matches[0] as $class) {
                    $used[$class] = true;
                }
            }
        }

        static::assertNotSame([], $used);
        foreach (array_keys($used) as $class) {
            static::assertTrue(class_exists($class) || interface_exists($class), $class . ' does not exist');
            $docComment = (string) (new \ReflectionClass($class))->getDocComment();
            static::assertStringContainsString('Public API: stable within a major version', $docComment, $class . ' is not public API');
            // listed as `Core\Candidates` or `Candidates`
            $shortName = substr($class, (int) strrpos($class, '\\') + 1);
            static::assertSame(1, preg_match('/`(?:[A-Za-z]+\\\\)*' . $shortName . '`/', $compatibility), $class . ' is not listed in docs/compatibility.md');
        }
    }

    /**
     * @param array<string, mixed>|null $config
     */
    private static function setupEntity(?array $config): SetupEntity
    {
        $setup = new SetupEntity();
        $setup->setId(Uuid::randomHex());
        $setup->setName('New arrivals');
        $setup->setType(NewArrivalsType::NAME);
        $setup->setConfig($config);
        $setup->setActive(true);

        return $setup;
    }

    private static function product(string $id): SalesChannelProductEntity
    {
        $product = new SalesChannelProductEntity();
        $product->setId($id);

        return $product;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function filter(Criteria $criteria, string $class, string $field): object
    {
        foreach ($criteria->getFilters() as $filter) {
            if ($filter instanceof $class && method_exists($filter, 'getField') && $filter->getField() === $field) {
                return $filter;
            }
        }

        static::fail(\sprintf('No %s on %s', $class, $field));
    }

    /**
     * @param list<array{position: int, type: string, productId: ?string, parentId: ?string}> $items
     */
    private static function order(array $items): OrderEntity
    {
        $lineItems = new OrderLineItemCollection();
        foreach ($items as $item) {
            $lineItem = new OrderLineItemEntity();
            $lineItem->setId(Uuid::randomHex());
            $lineItem->setPosition($item['position']);
            $lineItem->setType($item['type']);
            if ($item['productId'] !== null) {
                $lineItem->setProductId($item['productId']);
            }
            $lineItem->setPayload($item['parentId'] === null ? [] : ['parentId' => $item['parentId']]);
            $lineItems->add($lineItem);
        }

        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setLineItems($lineItems);

        return $order;
    }

    private function finishPageEvent(Request $request, ?string $productId): CheckoutFinishPageLoadedEvent
    {
        $items = $productId === null ? [] : [['position' => 1, 'type' => LineItem::PRODUCT_LINE_ITEM_TYPE, 'productId' => $productId, 'parentId' => null]];
        $page = new CheckoutFinishPage();
        $page->setOrder(self::order($items));

        return new CheckoutFinishPageLoadedEvent($page, $this->context, $request);
    }

    /**
     * A sales channel product repository returning the source products with
     * their categories, and fixed candidate ids for every id search.
     *
     * @param array<string, list<string>> $categoriesByProduct
     * @param list<string> $candidateIds
     * @param \ArrayObject<int, Criteria>|null $searches records the criteria of every id search
     *
     * @return SalesChannelRepository<ProductCollection>
     */
    private static function repository(array $categoriesByProduct, array $candidateIds = [], ?\ArrayObject $searches = null): SalesChannelRepository
    {
        // extends the (by PHPDoc) final repository like Shopware's own StaticSalesChannelRepository
        /** @var \ArrayObject<int, Criteria> $searches */
        $searches ??= new \ArrayObject();

        return new /** @extends SalesChannelRepository<ProductCollection> */ class($categoriesByProduct, $candidateIds, $searches) extends SalesChannelRepository { // @phpstan-ignore class.extendsFinalByPhpDoc
            /**
             * @param array<string, list<string>> $categoriesByProduct
             * @param list<string> $candidateIds
             * @param \ArrayObject<int, Criteria> $searches
             */
            public function __construct(
                private readonly array $categoriesByProduct,
                private readonly array $candidateIds,
                private readonly \ArrayObject $searches,
            ) {
            }

            /**
             * @return EntitySearchResult<ProductCollection>
             */
            public function search(Criteria $criteria, SalesChannelContext $salesChannelContext): EntitySearchResult
            {
                /** @var ProductCollection $products */
                $products = new ProductCollection();
                foreach ($criteria->getIds() as $id) {
                    if (\is_string($id) && isset($this->categoriesByProduct[$id])) {
                        $product = new SalesChannelProductEntity();
                        // as core's hydrator does; EntitySearchResult asserts the name (zend.assertions=1)
                        $product->internalSetEntityData('product', new FieldVisibility([]));
                        $product->setId($id);
                        $product->setCategoryIds($this->categoriesByProduct[$id]);
                        $products->add($product);
                    }
                }

                return new EntitySearchResult('product', $products->count(), $products, null, $criteria, $salesChannelContext->getContext());
            }

            public function searchIds(Criteria $criteria, SalesChannelContext $salesChannelContext): IdSearchResult
            {
                $this->searches->append($criteria);

                return IdSearchResult::fromIds($this->candidateIds, $criteria, $salesChannelContext->getContext());
            }
        };
    }
}
