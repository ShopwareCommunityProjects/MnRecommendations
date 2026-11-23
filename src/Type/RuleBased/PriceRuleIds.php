<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Doctrine\DBAL\Connection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The rule ids that can change a product's cheapest price, for the candidate
 * search of RuleBasedType (R28).
 *
 * A filter on `cheapestPrice` makes Shopware build a COALESCE over the
 * context's rule ids (CheapestPriceAccessorBuilder: the first
 * `dal.max_rule_prices` ids, in the context's order, then `default`). A rule
 * without any advanced price (`product_price`) has no entry in the cheapest
 * price accessor, so its term is always NULL: dropping it changes no result,
 * but a shopper matching many rules otherwise pays for each of them on every
 * row. narrow() keeps exactly the terms that can match: core's cut-off first,
 * then only rules with product prices, in the context's order.
 *
 * The price rule ids are loaded once per request (reset between requests).
 *
 * @internal
 */
class PriceRuleIds implements ResetInterface
{
    /** @var array<string, true>|null lowercase rule id => true */
    private ?array $priceRuleIds = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly int $maxRulePrices,
    ) {
    }

    /**
     * The context's rule ids the cheapest price accessor can use: the first
     * `dal.max_rule_prices` of them (as in core), of those only rules with
     * product prices, in the given order.
     *
     * @param array<string> $ruleIds the context's rule ids, in the context's order
     *
     * @return list<string>
     */
    public function narrow(array $ruleIds): array
    {
        $ruleIds = \array_slice(array_values($ruleIds), 0, max(0, $this->maxRulePrices));
        if ($ruleIds === []) {
            return [];
        }

        $priceRuleIds = $this->priceRuleIds();

        return array_values(array_filter($ruleIds, static fn (string $id): bool => isset($priceRuleIds[strtolower($id)])));
    }

    public function reset(): void
    {
        $this->priceRuleIds = null;
    }

    /**
     * @return array<string, true>
     */
    private function priceRuleIds(): array
    {
        if ($this->priceRuleIds === null) {
            $ids = $this->connection->fetchFirstColumn('SELECT DISTINCT LOWER(HEX(rule_id)) FROM product_price');
            $this->priceRuleIds = array_fill_keys(array_map(strtolower(...), array_filter($ids, \is_string(...))), true);
        }

        return $this->priceRuleIds;
    }
}
