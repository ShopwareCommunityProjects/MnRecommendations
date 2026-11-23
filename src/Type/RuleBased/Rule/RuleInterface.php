<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased\Rule;

use Mn\Recommendations\Type\RuleBased\SourceProduct;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;

/**
 * One rule of a rule-based setup: a DAL filter on product candidates, built
 * from the source product.
 *
 * @internal
 */
interface RuleInterface
{
    /**
     * The filter candidates must match, or null if no product can match for
     * this source (e.g. "same manufacturer" for a product without one).
     */
    public function filter(SourceProduct $source): ?Filter;
}
