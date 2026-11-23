<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Mn\Recommendations\Type\RuleBased\Rule\RuleInterface;
use Mn\Recommendations\Type\RuleBased\Rule\SameCategoryRule;
use Mn\Recommendations\Type\RuleBased\Rule\SharedPropertyRule;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;

/**
 * The rules of a rule-based setup. A candidate must match all of them (R9).
 *
 * @internal
 */
final class RuleSet
{
    /**
     * @param list<RuleInterface> $rules at least one
     */
    public function __construct(public readonly array $rules)
    {
    }

    /**
     * All rules' filters ANDed, or null if a rule can't match anything for
     * this source (then the source yields no candidates).
     */
    public function filter(SourceProduct $source): ?Filter
    {
        if ($this->rules === []) {
            return null;
        }

        $filters = [];
        foreach ($this->rules as $rule) {
            $filter = $rule->filter($source);
            if ($filter === null) {
                return null;
            }
            $filters[] = $filter;
        }

        return new MultiFilter(MultiFilter::CONNECTION_AND, $filters);
    }

    public function needsMainCategory(): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule instanceof SameCategoryRule) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function propertyGroupIds(): array
    {
        $ids = [];
        foreach ($this->rules as $rule) {
            if ($rule instanceof SharedPropertyRule) {
                $ids[$rule->propertyGroupId] = true;
            }
        }

        return array_keys($ids);
    }
}
