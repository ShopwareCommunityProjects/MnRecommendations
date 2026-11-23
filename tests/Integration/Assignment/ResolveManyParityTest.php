<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Assignment;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Assignment\DbalAssignmentSource;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Seo\SeoUrlRoute\EntityRouteResolver;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * AssignmentResolver::resolveMany() (batched, R28) against resolve() and
 * against Shopware's CategoryBreadcrumbBuilder::getProductSeoCategory(), the
 * category choice the batched lookup copies. Catalogue (created per test):
 *
 *   <navigation root> ── PAR [S] ─┬─ DEEP [S] ── DEEP2 [S] (inactive)
 *                                 ├─ INACTIVE [S] (inactive)
 *                                 ├─ HIDDEN [S] (hidden in the navigation)
 *                                 ├─ SIB1 [S], SIB2 [S] (same level)
 *                                 └─ STREAM [S] (filled by a product stream)
 *   OUTROOT (another root, not the channel's) ── OUT [S]
 *
 *   MAIN          in PAR and DEEP, main category PAR for the channel → PAR
 *   SEVERAL       in PAR and DEEP, no main category                  → DEEP (deepest)
 *   HIDDEN_P      in PAR and HIDDEN                                  → PAR (visible first)
 *   OUTSIDE       in OUT and PAR                                     → PAR
 *   OUTSIDE_ONLY  in OUT only                                        → none
 *   STREAM_P      no categories, in the stream of STREAM             → STREAM (core decides)
 *   VARIANT       variant of SEVERAL, no own categories              → DEEP
 *   TIE           in SIB1 and SIB2                                   → core's choice
 *   MAIN_INACTIVE in PAR and INACTIVE, main category INACTIVE         → PAR (inactive main category skipped)
 *   INACTIVE_DEEP in PAR and DEEP2                                   → PAR (inactive deeper category skipped)
 *
 * Every category has the setup S, so the category resolve() reports is the
 * one the lookup picked.
 */
class ResolveManyParityTest extends IntegrationTestCase
{
    private const SHAPES = ['MAIN', 'SEVERAL', 'HIDDEN_P', 'OUTSIDE', 'OUTSIDE_ONLY', 'STREAM_P', 'VARIANT', 'TIE', 'MAIN_INACTIVE', 'INACTIVE_DEEP'];

    /** @var list<array{string, string}> entity and id, deleted after the test (in reverse order) */
    private array $created = [];

    /** @var array<string, string> name => id */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCatalogue();
        static::service(AssignmentResolver::class)->reset();
    }

    protected function tearDown(): void
    {
        try {
            foreach (array_reverse($this->created) as [$entity, $id]) {
                static::repository($entity)->delete([['id' => $id]], static::adminContext());
            }
            $this->created = [];
            static::service(AssignmentResolver::class)->reset();
        } finally {
            parent::tearDown();
        }
    }

    public function testThePickedCategoryEqualsShopwaresSeoCategory(): void
    {
        $context = $this->salesChannelContext();
        $builder = self::breadcrumbBuilder();
        $recording = self::recordingBreadcrumbBuilder();
        $source = new DbalAssignmentSource(static::connection(), self::productRepository(), $recording);
        $productIds = $this->productIds();

        $paths = $source->categoryPaths(array_values($productIds), $context);
        $fallbacks = $recording->asked;
        sort($fallbacks);
        $expectedFallbacks = [$productIds['STREAM_P'], $productIds['TIE']];
        sort($expectedFallbacks);
        static::assertSame($expectedFallbacks, $fallbacks, 'only the stream-only product and the tie fall back to the core call');

        $expected = ['MAIN' => 'PAR', 'SEVERAL' => 'DEEP', 'HIDDEN_P' => 'PAR', 'OUTSIDE' => 'PAR', 'OUTSIDE_ONLY' => null, 'STREAM_P' => 'STREAM', 'VARIANT' => 'DEEP', 'MAIN_INACTIVE' => 'PAR', 'INACTIVE_DEEP' => 'PAR'];
        foreach ($productIds as $shape => $productId) {
            $core = $builder->getProductSeoCategory($this->loadProduct($productId, $context), $context);
            $path = $paths[$productId] ?? [];
            $picked = $path === [] ? null : array_key_last($path);

            static::assertSame($core?->getId(), $picked, $shape . ': same category as CategoryBreadcrumbBuilder::getProductSeoCategory()');
            static::assertSame($source->categoryPath($productId, $context), $path, $shape . ': same path and names as categoryPath()');
            if (\array_key_exists($shape, $expected)) {
                $name = $expected[$shape];
                static::assertSame($name === null ? null : $this->ids[$name], $picked, $shape . ': the case is what the test means');
            }
        }
        static::assertContains($paths[$productIds['TIE']] === [] ? null : array_key_last($paths[$productIds['TIE']]), [$this->ids['SIB1'], $this->ids['SIB2']]);
    }

    public function testResolveManyEqualsResolve(): void
    {
        $context = $this->salesChannelContext();
        // own, parent, category and no assignment: the seeded catalogue of tests/ci/seed/assignment.php
        $productIds = [...array_values($this->productIds()), ...self::seededProducts()];

        $resolver = static::service(AssignmentResolver::class);
        $many = $resolver->resolveMany($productIds, $context);
        $resolver->reset();

        static::assertSame($productIds, array_keys($many));
        $sources = [];
        foreach ($productIds as $productId) {
            $single = $resolver->resolve($productId, $context);
            static::assertSame($single->jsonSerialize(), $many[$productId]->jsonSerialize(), $productId);
            $sources[$single->source] = true;
        }
        ksort($sources);
        static::assertSame(['category', 'none', 'own', 'parent'], array_keys($sources), 'all four levels are covered');

        $byShape = array_combine(array_keys($this->productIds()), array_map(static fn (string $id): ?string => $many[$id]->categoryId, array_values($this->productIds())));
        static::assertSame($this->ids['PAR'], $byShape['MAIN']);
        static::assertSame($this->ids['DEEP'], $byShape['SEVERAL']);
        static::assertSame($this->ids['DEEP'], $byShape['VARIANT']);
        static::assertSame($this->ids['STREAM'], $byShape['STREAM_P']);
        static::assertSame($this->ids['PAR'], $byShape['MAIN_INACTIVE']);
        static::assertSame($this->ids['PAR'], $byShape['INACTIVE_DEEP']);
        static::assertNull($byShape['OUTSIDE_ONLY']);
    }

    /**
     * @return array<string, string> shape => product id
     */
    private function productIds(): array
    {
        $ids = [];
        foreach (self::SHAPES as $shape) {
            $ids[$shape] = $this->ids['P_' . $shape];
        }

        return $ids;
    }

    /**
     * The product as resolve() loads it for the core call (DbalAssignmentSource::categoryPath()).
     */
    private function loadProduct(string $productId, SalesChannelContext $context): ProductEntity
    {
        $criteria = new Criteria([$productId]);
        $criteria->addAssociation('mainCategories.category');
        $criteria->getAssociation('mainCategories')->addFilter(new EqualsFilter('salesChannelId', $context->getSalesChannelId()));
        $product = $context->getContext()->enableInheritance(
            fn (): ?ProductEntity => self::productRepository()->search($criteria, $context->getContext())->getEntities()->first(),
        );
        static::assertInstanceOf(ProductEntity::class, $product);

        return $product;
    }

    private function createCatalogue(): void
    {
        $navigationId = static::connection()->fetchOne('SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($navigationId);
        static::assertIsString($taxId);

        $this->ids['SETUP'] = $this->create('mn_recommendation_setup', ['name' => 'MN-REC IT parity', 'type' => 'ruleBased', 'maxProducts' => 8, 'active' => true]);

        $this->ids['P_STREAM_P'] = Uuid::randomHex();
        $this->ids['STREAM_DEF'] = $this->create('product_stream', [
            'name' => 'MN-REC IT parity',
            'filters' => [['type' => 'equals', 'field' => 'id', 'value' => $this->ids['P_STREAM_P']]],
        ]);

        $this->ids['PAR'] = $this->create('category', ['parentId' => $navigationId, 'name' => 'MN-REC IT parity', 'active' => true]);
        $this->ids['DEEP'] = $this->create('category', ['parentId' => $this->ids['PAR'], 'name' => 'MN-REC IT parity deep', 'active' => true]);
        $this->ids['DEEP2'] = $this->create('category', ['parentId' => $this->ids['DEEP'], 'name' => 'MN-REC IT parity deep 2', 'active' => false]);
        $this->ids['INACTIVE'] = $this->create('category', ['parentId' => $this->ids['PAR'], 'name' => 'MN-REC IT parity inactive', 'active' => false]);
        $this->ids['HIDDEN'] = $this->create('category', ['parentId' => $this->ids['PAR'], 'name' => 'MN-REC IT parity hidden', 'active' => true, 'visible' => false]);
        $this->ids['SIB1'] = $this->create('category', ['parentId' => $this->ids['PAR'], 'name' => 'MN-REC IT parity sibling 1', 'active' => true]);
        $this->ids['SIB2'] = $this->create('category', ['parentId' => $this->ids['PAR'], 'name' => 'MN-REC IT parity sibling 2', 'active' => true]);
        $this->ids['STREAM'] = $this->create('category', [
            'parentId' => $this->ids['PAR'],
            'name' => 'MN-REC IT parity stream',
            'active' => true,
            'productAssignmentType' => CategoryDefinition::PRODUCT_ASSIGNMENT_TYPE_PRODUCT_STREAM,
            'productStreamId' => $this->ids['STREAM_DEF'],
        ]);
        $this->ids['OUTROOT'] = $this->create('category', ['name' => 'MN-REC IT parity outside root', 'active' => true]);
        $this->ids['OUT'] = $this->create('category', ['parentId' => $this->ids['OUTROOT'], 'name' => 'MN-REC IT parity outside', 'active' => true]);

        foreach (['PAR', 'DEEP', 'DEEP2', 'INACTIVE', 'HIDDEN', 'SIB1', 'SIB2', 'STREAM', 'OUT'] as $category) {
            $this->create('mn_recommendation_category_assignment', ['categoryId' => $this->ids[$category], 'setupId' => $this->ids['SETUP'], 'position' => 0]);
        }

        $product = fn (string $shape, array $categories, array $extra = []): array => [
            'id' => $this->ids['P_' . $shape] ?? Uuid::randomHex(),
            'productNumber' => 'MN-REC-IT-PARITY-' . $shape . '-' . Uuid::randomHex(),
            'name' => 'MN-REC IT parity ' . $shape,
            'stock' => 10,
            'active' => true,
            'taxId' => $taxId,
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 8.4, 'linked' => true]],
            'categories' => array_map(fn (string $category): array => ['id' => $this->ids[$category]], $categories),
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            ...$extra,
        ];
        $products = [
            'MAIN' => $product('MAIN', ['PAR', 'DEEP'], ['mainCategories' => [['categoryId' => $this->ids['PAR'], 'salesChannelId' => static::salesChannelId()]]]),
            'SEVERAL' => $product('SEVERAL', ['PAR', 'DEEP']),
            'HIDDEN_P' => $product('HIDDEN_P', ['PAR', 'HIDDEN']),
            'OUTSIDE' => $product('OUTSIDE', ['OUT', 'PAR']),
            'OUTSIDE_ONLY' => $product('OUTSIDE_ONLY', ['OUT']),
            'STREAM_P' => $product('STREAM_P', []),
            'TIE' => $product('TIE', ['SIB1', 'SIB2']),
            'MAIN_INACTIVE' => $product('MAIN_INACTIVE', ['PAR', 'INACTIVE'], ['mainCategories' => [['categoryId' => $this->ids['INACTIVE'], 'salesChannelId' => static::salesChannelId()]]]),
            'INACTIVE_DEEP' => $product('INACTIVE_DEEP', ['PAR', 'DEEP2']),
        ];
        foreach ($products as $shape => $data) {
            $this->ids['P_' . $shape] = $this->create('product', $data);
        }
        // a variant inherits its parent's categories
        $this->ids['P_VARIANT'] = $this->create('product', [
            'parentId' => $this->ids['P_SEVERAL'],
            'productNumber' => 'MN-REC-IT-PARITY-VARIANT-' . Uuid::randomHex(),
            'stock' => 10,
        ]);

        $streamIds = static::connection()->fetchOne('SELECT stream_ids FROM product WHERE id = :id AND version_id = :version', [
            'id' => Uuid::fromHexToBytes($this->ids['P_STREAM_P']),
            'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
        ]);
        static::assertIsString($streamIds, 'the product stream indexer mapped STREAM_P');
        static::assertStringContainsString($this->ids['STREAM_DEF'], $streamIds);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $entity, array $data): string
    {
        $id = \is_string($data['id'] ?? null) ? $data['id'] : Uuid::randomHex();
        static::repository($entity)->create([['id' => $id, ...$data]], static::adminContext());
        $this->created[] = [$entity, $id];

        return $id;
    }

    /**
     * @return list<string>
     */
    private static function seededProducts(): array
    {
        $ids = [];
        foreach (['SHIRT', 'POLO', 'HENLEY', 'OWN', 'PARENT', 'VARIANT', 'MAIN', 'LOOSE'] as $name) {
            $id = getenv('MN_RECOMMENDATIONS_ASSIGNMENT_PRODUCT_' . $name . '_ID');
            if (!\is_string($id) || $id === '') {
                static::markTestSkipped('Run tests/ci/seed.php and export its variables to run the assignment tests.');
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @return EntityRepository<ProductCollection>
     */
    private static function productRepository(): EntityRepository
    {
        $repository = static::container()->get('product.repository');
        \assert($repository instanceof EntityRepository);

        /** @var EntityRepository<ProductCollection> $repository */
        return $repository;
    }

    /**
     * Shopware's builder (a private service), built like the container does;
     * getProductSeoCategory() doesn't use the route resolver.
     */
    private static function breadcrumbBuilder(): CategoryBreadcrumbBuilder
    {
        $categoryRepository = static::container()->get('category.repository');
        $productRepository = static::container()->get('sales_channel.product.repository');
        \assert($categoryRepository instanceof EntityRepository && $productRepository instanceof SalesChannelRepository);

        return new CategoryBreadcrumbBuilder($categoryRepository, $productRepository, static::connection(), (new \ReflectionClass(EntityRouteResolver::class))->newInstanceWithoutConstructor());
    }

    /**
     * The same builder, recording for which products getProductSeoCategory() is called.
     */
    private static function recordingBreadcrumbBuilder(): RecordingBreadcrumbBuilder
    {
        $categoryRepository = static::container()->get('category.repository');
        $productRepository = static::container()->get('sales_channel.product.repository');
        \assert($categoryRepository instanceof EntityRepository && $productRepository instanceof SalesChannelRepository);

        return new RecordingBreadcrumbBuilder($categoryRepository, $productRepository, static::connection(), (new \ReflectionClass(EntityRouteResolver::class))->newInstanceWithoutConstructor());
    }
}

