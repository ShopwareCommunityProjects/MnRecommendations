<?php declare(strict_types=1);

namespace Mn\Recommendations\Assignment;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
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
        if (!Uuid::isValid($productId)) {
            return null;
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(product.parent_id)) AS parent_id,
                    LOWER(HEX(assignment.product_id)) AS product_id,
                    LOWER(HEX(assignment.setup_id)) AS setup_id
             FROM product
             LEFT JOIN mn_recommendation_product_assignment assignment
                 ON assignment.product_version_id = product.version_id
                 AND (assignment.product_id = product.id OR assignment.product_id = product.parent_id)
             WHERE product.id = :id AND product.version_id = :version
             ORDER BY assignment.position, assignment.created_at',
            ['id' => Uuid::fromHexToBytes($productId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
        );
        if ($rows === []) {
            return null;
        }

        $parentId = \is_string($rows[0]['parent_id']) ? $rows[0]['parent_id'] : null;
        $own = [];
        $parent = [];
        foreach ($rows as $row) {
            if (!\is_string($row['setup_id'])) {
                continue;
            }
            if ($row['product_id'] === $productId) {
                $own[] = $row['setup_id'];
            } else {
                $parent[] = $row['setup_id'];
            }
        }

        return ['parentId' => $parentId, 'own' => $own, 'parent' => $parent];
    }

    public function categoryPath(string $productId, SalesChannelContext $context): array
    {
        $productId = strtolower($productId);
        if (!Uuid::isValid($productId)) {
            return [];
        }

        $criteria = new Criteria([$productId]);
        $criteria->setTitle('mn-recommendations::assignment::product-category');
        $criteria->addAssociation('mainCategories.category');
        $criteria->getAssociation('mainCategories')->addFilter(new EqualsFilter('salesChannelId', $context->getSalesChannelId()));

        // With inheritance, a variant uses its parent's categories and main categories.
        $product = $context->getContext()->enableInheritance(
            fn (): ?ProductEntity => $this->productRepository->search($criteria, $context->getContext())->getEntities()->first(),
        );
        if ($product === null) {
            return [];
        }

        $category = $this->breadcrumbBuilder->getProductSeoCategory($product, $context);
        if ($category === null) {
            return [];
        }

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
}
