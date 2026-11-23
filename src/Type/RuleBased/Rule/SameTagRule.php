<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased\Rule;

use Mn\Recommendations\Type\RuleBased\SourceProduct;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;

/**
 * Products sharing at least one tag with the source product.
 *
 * @internal
 */
final class SameTagRule implements RuleInterface
{
    public function filter(SourceProduct $source): ?Filter
    {
        return $source->tagIds === [] ? null : new EqualsAnyFilter('product.tagIds', $source->tagIds);
    }
}
