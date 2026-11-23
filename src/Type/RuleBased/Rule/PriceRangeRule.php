<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased\Rule;

use Mn\Recommendations\Type\RuleBased\RuleConfig;
use Mn\Recommendations\Type\RuleBased\SourceProduct;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;

/**
 * Products priced relative to the source product's calculated price (the
 * price the shopper sees, in the context's currency, gross or net and
 * customer-group price): within -percentBelow % and +percentAbove %
 * (bounds included), cheaper only, or more expensive only. Candidates are
 * compared by their cheapest price, like Shopware's listing price filter.
 *
 * @internal
 */
final class PriceRangeRule implements RuleInterface
{
    public function __construct(
        public readonly string $mode,
        public readonly float $percentBelow = 0.0,
        public readonly float $percentAbove = 0.0,
    ) {
    }

    public function filter(SourceProduct $source): Filter
    {
        $price = $source->price;

        return match ($this->mode) {
            RuleConfig::PRICE_CHEAPER_ONLY => new RangeFilter('product.cheapestPrice', [RangeFilter::LT => $price]),
            RuleConfig::PRICE_MORE_EXPENSIVE_ONLY => new RangeFilter('product.cheapestPrice', [RangeFilter::GT => $price]),
            default => new RangeFilter('product.cheapestPrice', [
                RangeFilter::GTE => round($price * (1 - $this->percentBelow / 100), 2),
                RangeFilter::LTE => round($price * (1 + $this->percentAbove / 100), 2),
            ]),
        };
    }
}
