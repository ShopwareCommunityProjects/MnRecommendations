<?php declare(strict_types=1);

namespace Mn\Recommendations\Assignment;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Assignments from the plugin tables (live version), the product's category
 * through Shopware's CategoryBreadcrumbBuilder (main category for the sales
 * channel, else the SEO category choice).
 *
 * @internal
 */
class DbalAssignmentSource implements AssignmentSource
{
    /**
     * @param EntityRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $productRepository,
        private readonly CategoryBreadcrumbBuilder $breadcrumbBuilder,
    ) {
    }

    public function productAssignments(string $productId): ?array
    {
        $productId = strtolower($productId);

        return $this->productAssignmentsMany([$productId])[$productId] ?? null;
    }

    public function productAssignmentsMany(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map(strtolower(...), $productIds), Uuid::isValid(...))));
        if ($productIds === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(product.id)) AS id,
                    LOWER(HEX(product.parent_id)) AS parent_id,
                    LOWER(HEX(assignment.product_id)) AS product_id,
                    LOWER(HEX(assignment.setup_id)) AS setup_id
             FROM product
             LEFT JOIN mn_recommendation_product_assignment assignment
                 ON assignment.product_version_id = product.version_id
                 AND (assignment.product_id = product.id OR assignment.product_id = product.parent_id)
             WHERE product.id IN (:ids) AND product.version_id = :version
             ORDER BY assignment.position, assignment.created_at',
            ['ids' => Uuid::fromHexToBytesList($productIds), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['ids' => ArrayParameterType::BINARY],
        );

        $assignments = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $assignments[$id] ??= ['parentId' => \is_string($row['parent_id']) ? $row['parent_id'] : null, 'own' => [], 'parent' => []];
            if (!\is_string($row['setup_id'])) {
                continue;
            }
            if ($row['product_id'] === $id) {
                $assignments[$id]['own'][] = $row['setup_id'];
            } else {
                $assignments[$id]['parent'][] = $row['setup_id'];
            }
        }

        return $assignments;
    }

    public function categoryPath(string $productId, SalesChannelContext $context): array
    {
        $productId = strtolower($productId);
        if (!Uuid::isValid($productId)) {
            return [];
        }

        $product = $this->loadProducts([$productId], false, $context)->get($productId);
        if ($product === null) {
            return [];
        }

        $category = $this->breadcrumbBuilder->getProductSeoCategory($product, $context);

        return $category === null ? [] : self::path($category);
    }

    /**
     * One product search (with the main categories for the sales channel and
     * all categories of each product), then the choice of
     * CategoryBreadcrumbBuilder::getProductSeoCategory() made in PHP:
     *
     * 1. the main category for the sales channel, if it is one of the
     *    product's categories and available (active, below the channel's
     *    navigation, service or footer category);
     * 2. else the product's available categories, visible ones first, then
     *    the deepest.
     *
     * Core's second main-category lookup (getMainCategory()) can't find
     * another one: a product has at most one main category per sales
     * channel. Where this can't decide like core, core decides for that
     * product: a tie in step 2 (core's order is then the database's), a
     * product without categories but with product streams, or a category
     * that wasn't loaded.
     */
    public function categoryPaths(array $productIds, SalesChannelContext $context): array
    {
        $productIds = array_values(array_unique(array_filter(array_map(strtolower(...), $productIds), Uuid::isValid(...))));
        if ($productIds === []) {
            return [];
        }

        $paths = [];
        foreach ($this->loadProducts($productIds, true, $context) as $product) {
            $category = $this->seoCategory($product, $context);
            if ($category !== null) {
                $paths[$product->getId()] = self::path($category);
            }
        }

        return $paths;
    }

    public function categoryAssignments(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(category_id)) AS category_id, LOWER(HEX(setup_id)) AS setup_id
             FROM mn_recommendation_category_assignment
             WHERE category_id IN (:ids) AND category_version_id = :version
             ORDER BY position, created_at',
            ['ids' => Uuid::fromHexToBytesList($categoryIds), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['ids' => ArrayParameterType::BINARY],
        );

        $assignments = [];
        foreach ($rows as $row) {
            $assignments[(string) $row['category_id']][] = (string) $row['setup_id'];
        }

        return $assignments;
    }

    /**
     * The products as categoryPath() has always loaded them (main categories
     * for the sales channel, with inheritance: a variant uses its parent's
     * categories and main categories), optionally with all their categories.
     *
     * @param list<string> $productIds
     */
    private function loadProducts(array $productIds, bool $withCategories, SalesChannelContext $context): ProductCollection
    {
        $criteria = new Criteria($productIds);
        $criteria->setTitle('mn-recommendations::assignment::product-category');
        $criteria->addAssociation('mainCategories.category');
        $criteria->getAssociation('mainCategories')->addFilter(new EqualsFilter('salesChannelId', $context->getSalesChannelId()));
        if ($withCategories) {
            $criteria->addAssociation('categories');
        }

        return $context->getContext()->enableInheritance(
            fn (): ProductCollection => $this->productRepository->search($criteria, $context->getContext())->getEntities(),
        );
    }

    /**
     * CategoryBreadcrumbBuilder::getProductSeoCategory() for a product loaded
     * with its categories (see categoryPaths()).
     */
    private function seoCategory(ProductEntity $product, SalesChannelContext $context): ?CategoryEntity
    {
        $categoryIds = $product->getCategoryIds() ?? [];
        $categories = $product->getCategories();

        $main = $product->getMainCategories()?->filterBySalesChannelId($context->getSalesChannelId())->first()?->getCategory();
        if (
            $main instanceof CategoryEntity
            && \in_array($main->getId(), $categoryIds, true)
            && $this->isAvailable($main, $context)
        ) {
            return $main;
        }

        if ($categoryIds === []) {
            // no categories: core searches the product streams' categories
            return ($product->getStreamIds() ?? []) === [] ? null : $this->breadcrumbBuilder->getProductSeoCategory($product, $context);
        }
        if ($categories === null || \count(array_intersect($categoryIds, $categories->getIds())) !== \count(array_unique($categoryIds))) {
            return $this->breadcrumbBuilder->getProductSeoCategory($product, $context);
        }

        $roots = $this->roots($context);
        $available = [];
        foreach ($categoryIds as $categoryId) {
            $category = $categories->get($categoryId);
            if ($category === null || !$category->getActive()) {
                continue;
            }
            foreach ($roots as $root) {
                if (str_contains((string) $category->getPath(), '|' . $root . '|')) {
                    $available[$categoryId] = $category;
                    break;
                }
            }
        }
        if ($available === []) {
            return null;
        }

        $rank = static fn (CategoryEntity $category): array => [$category->getVisible() ? 1 : 0, $category->getLevel()];
        usort($available, static fn (CategoryEntity $a, CategoryEntity $b): int => $rank($b) <=> $rank($a));
        if (\count($available) > 1 && $rank($available[0]) === $rank($available[1])) {
            // a tie: core's choice depends on the database's order
            return $this->breadcrumbBuilder->getProductSeoCategory($product, $context);
        }

        return $available[0];
    }

    /**
     * As CategoryBreadcrumbBuilder::isCategoryAvailableForCustomer(): active,
     * and the navigation, service or footer category of the sales channel
     * is one of its ancestors.
     */
    private function isAvailable(CategoryEntity $category, SalesChannelContext $context): bool
    {
        if (!$category->getActive()) {
            return false;
        }

        return array_intersect(\array_slice(explode('|', $category->getPath() ?? ''), 1, -1), $this->roots($context)) !== [];
    }

    /**
     * @return list<string>
     */
    private function roots(SalesChannelContext $context): array
    {
        $salesChannel = $context->getSalesChannel();

        return array_values(array_filter([
            $salesChannel->getNavigationCategoryId(),
            $salesChannel->getServiceCategoryId(),
            $salesChannel->getFooterCategoryId(),
        ]));
    }

    /**
     * @return array<string, string|null> category id => name, from the root to the category
     */
    private static function path(CategoryEntity $category): array
    {
        $breadcrumb = $category->getTranslation('breadcrumb');
        $names = \is_array($breadcrumb) ? $breadcrumb : [];
        $ids = array_values(array_filter(explode('|', (string) $category->getPath())));
        $ids[] = $category->getId();

        $path = [];
        foreach ($ids as $id) {
            $name = $names[$id] ?? null;
            $path[$id] = \is_string($name) ? $name : null;
        }
        $ownName = $category->getTranslation('name');
        $path[$category->getId()] = \is_string($ownName) ? $ownName : $path[$category->getId()];

        return $path;
    }
}
