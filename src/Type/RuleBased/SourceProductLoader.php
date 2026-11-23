<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Loads what the rules need about the source products, in one product search
 * plus, for shared-property rules, two small queries:
 * - main category: the product's main category for the sales channel, else
 *   Shopware's SEO category choice (only if a same-category rule is used);
 * - price: the calculated price for the context (customer-group price if any);
 * - option ids per configured property group, including the variants'
 *   options of a parent product (a T-shirt's colours are on its variants).
 *
 * @internal
 */
class SourceProductLoader
{
    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly CategoryBreadcrumbBuilder $breadcrumbBuilder,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param list<string> $productIds
     *
     * @return array<string, SourceProduct> by product id; products that can't be loaded are missing
     */
    public function load(array $productIds, RuleSet $rules, SalesChannelContext $context): array
    {
        $productIds = array_values(array_filter($productIds, static fn (string $id): bool => Uuid::isValid($id)));
        if ($productIds === []) {
            return [];
        }

        $criteria = new Criteria($productIds);
        $criteria->setTitle('mn-recommendations::rule-based::sources');
        if ($rules->needsMainCategory()) {
            $criteria->addAssociation('mainCategories.category');
            $criteria->getAssociation('mainCategories')->addFilter(new EqualsFilter('salesChannelId', $context->getSalesChannelId()));
        }

        // With inheritance, a variant uses its parent's manufacturer, tags, properties and categories.
        $products = $context->getContext()->enableInheritance(
            fn (): ProductCollection => $this->productRepository->search($criteria, $context)->getEntities(),
        );

        $groupIds = $rules->propertyGroupIds();
        $optionIds = $groupIds === [] ? [] : $this->optionIdsByGroup($products, $groupIds);

        $sources = [];
        foreach ($products as $product) {
            \assert($product instanceof SalesChannelProductEntity);
            $id = $product->getId();
            $sources[$id] = new SourceProduct(
                id: $id,
                price: self::price($product),
                mainCategoryId: $rules->needsMainCategory() ? $this->breadcrumbBuilder->getProductSeoCategory($product, $context)?->getId() : null,
                manufacturerId: $product->getManufacturerId(),
                tagIds: array_values($product->getTagIds() ?? []),
                optionIdsByGroup: $optionIds[$id] ?? [],
                parentId: $product->getParentId(),
            );
        }

        return $sources;
    }

    /**
     * The unit price for one item: the customer-group (advanced) price if
     * the context has one, else the product's price.
     */
    private static function price(SalesChannelProductEntity $product): float
    {
        $advanced = $product->getCalculatedPrices()->first();

        return $advanced !== null ? $advanced->getUnitPrice() : $product->getCalculatedPrice()->getUnitPrice();
    }

    /**
     * @param list<string> $groupIds
     *
     * @return array<string, array<string, list<string>>> product id => group id => option ids
     */
    private function optionIdsByGroup(ProductCollection $products, array $groupIds): array
    {
        $byProduct = [];
        foreach ($products as $product) {
            foreach ([...($product->getPropertyIds() ?? []), ...($product->getOptionIds() ?? [])] as $optionId) {
                $byProduct[$product->getId()][strtolower($optionId)] = true;
            }
        }

        $parentIds = array_values($products->getIds());
        $variantOptions = $this->connection->fetchAllAssociative(
            '# mn-recommendations::rule-based::variant-options
            SELECT LOWER(HEX(variant.parent_id)) AS parent_id, LOWER(HEX(product_option.property_group_option_id)) AS option_id
            FROM product variant
            INNER JOIN product_option
                ON product_option.product_id = variant.id AND product_option.product_version_id = variant.version_id
            WHERE variant.parent_id IN (:parentIds) AND variant.version_id = :version',
            ['parentIds' => Uuid::fromHexToBytesList($parentIds), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['parentIds' => ArrayParameterType::BINARY],
        );
        foreach ($variantOptions as $row) {
            $byProduct[(string) $row['parent_id']][(string) $row['option_id']] = true;
        }

        $allOptionIds = [];
        foreach ($byProduct as $options) {
            $allOptionIds += $options;
        }
        if ($allOptionIds === []) {
            return [];
        }

        $groupOfOption = $this->connection->fetchAllKeyValue(
            '# mn-recommendations::rule-based::option-groups
            SELECT LOWER(HEX(id)), LOWER(HEX(property_group_id)) FROM property_group_option
            WHERE id IN (:optionIds) AND property_group_id IN (:groupIds)',
            ['optionIds' => Uuid::fromHexToBytesList(array_map('strval', array_keys($allOptionIds))), 'groupIds' => Uuid::fromHexToBytesList($groupIds)],
            ['optionIds' => ArrayParameterType::BINARY, 'groupIds' => ArrayParameterType::BINARY],
        );

        $result = [];
        foreach ($byProduct as $productId => $options) {
            foreach (array_keys($options) as $optionId) {
                $groupId = $groupOfOption[(string) $optionId] ?? null;
                if (\is_string($groupId)) {
                    $result[(string) $productId][$groupId][] = (string) $optionId;
                }
            }
        }

        return $result;
    }
}
