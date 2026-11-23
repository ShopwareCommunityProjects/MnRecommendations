<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased\Rule;

use Mn\Recommendations\Type\RuleBased\SourceProduct;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;

/**
 * Products in the source product's main category for the sales channel or
 * one of its subcategories (product.categoriesRo is the denormalized category
 * tree, the field Shopware's listing filters on).
 *
 * @internal
 */
final class SameCategoryRule implements RuleInterface
{
    public function filter(SourceProduct $source): ?Filter
    {
        return $source->mainCategoryId === null ? null : new EqualsFilter('product.categoriesRo.id', $source->mainCategoryId);
    }
}
