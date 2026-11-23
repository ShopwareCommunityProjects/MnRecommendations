<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased\Rule;

use Mn\Recommendations\Type\RuleBased\SourceProduct;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;

/**
 * Products sharing a value of one property group with the source product
 * (e.g. colour: red), as a property or as a variant option, like Shopware's
 * listing property filter.
 *
 * @internal
 */
final class SharedPropertyRule implements RuleInterface
{
    public readonly string $propertyGroupId;

    public function __construct(string $propertyGroupId)
    {
        $this->propertyGroupId = strtolower($propertyGroupId);
    }

    public function filter(SourceProduct $source): ?Filter
    {
        $optionIds = $source->optionIdsInGroup($this->propertyGroupId);
        if ($optionIds === []) {
            return null;
        }

        return new MultiFilter(MultiFilter::CONNECTION_OR, [
            new EqualsAnyFilter('product.optionIds', $optionIds),
            new EqualsAnyFilter('product.propertyIds', $optionIds),
        ]);
    }
}
