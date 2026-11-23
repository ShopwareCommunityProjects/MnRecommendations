<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased\Rule;

use Mn\Recommendations\Type\RuleBased\SourceProduct;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;

/**
 * Products of the source product's manufacturer.
 *
 * @internal
 */
final class SameManufacturerRule implements RuleInterface
{
    public function filter(SourceProduct $source): ?Filter
    {
        return $source->manufacturerId === null ? null : new EqualsFilter('product.manufacturerId', $source->manufacturerId);
    }
}
