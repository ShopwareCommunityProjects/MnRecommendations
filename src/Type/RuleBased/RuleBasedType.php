<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Type\RuleBased\Rule\PriceRangeRule;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Framework\FrameworkException;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The `ruleBased` type (R9): products matching all rules of the setup's
 * config (see RuleConfig) relative to a source product, top sellers first.
 *
 * With several source products (cart), each source is searched on its own,
 * in the given order, and the results are interleaved round-robin without
 * duplicates (resolved Q8). Only the first MAX_SOURCES sources are used, so
 * a large cart costs a bounded number of searches (R28).
 *
 * @internal
 */
class RuleBasedType implements RecommendationTypeInterface
{
    public const NAME = 'ruleBased';

    public const MAX_SOURCES = 10;

    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly SourceProductLoader $sourceLoader,
        private readonly SalesChannelRepository $productRepository,
        private readonly PriceRuleIds $priceRuleIds,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function isShopperSpecific(): bool
    {
        return false;
    }

    public function requiresSourceProduct(): bool
    {
        return true;
    }

    public function isAvailable(SalesChannelContext $context): bool
    {
        return true;
    }

    public function getCandidates(RecommendationRequest $request, SetupEntity $setup, int $limit, SalesChannelContext $context): Candidates
    {
        $rules = RuleConfig::parse($setup->getConfig());
        $sourceIds = \array_slice($request->getSourceProductIds(), 0, self::MAX_SOURCES);
        if ($rules === null || $sourceIds === [] || $limit < 1) {
            return Candidates::empty();
        }

        $sources = $this->sourceLoader->load($sourceIds, $rules, $context);
        // A variant source excludes its whole family: its parent, and through it the sibling variants.
        $excluded = $request->getAllExcludedProductIds();
        foreach ($sources as $source) {
            if ($source->parentId !== null) {
                $excluded[] = strtolower($source->parentId);
            }
        }
        $excluded = array_values(array_unique($excluded));

        // only a price rule filters on cheapestPrice, which depends on the context's rule ids
        $filtersOnPrice = false;
        foreach ($rules->rules as $rule) {
            $filtersOnPrice = $filtersOnPrice || $rule instanceof PriceRangeRule;
        }

        $lists = [];
        foreach ($sourceIds as $sourceId) {
            $source = $sources[$sourceId] ?? null;
            $filter = $source !== null ? $rules->filter($source) : null;
            if ($filter !== null) {
                $lists[] = $this->search($filter, $excluded, $limit, $filtersOnPrice, $context);
            }
        }

        return new Candidates(self::interleave($lists, $limit));
    }

    public function validateConfig(array $config): array
    {
        return RuleConfig::validate($config);
    }

    /**
     * Round-robin over the lists (first of each, then second of each, ...),
     * skipping ids already taken, up to $limit ids.
     *
     * @param list<list<string>> $lists
     *
     * @return list<string>
     */
    public static function interleave(array $lists, int $limit): array
    {
        $result = [];
        $longest = $lists === [] ? 0 : max(array_map('count', $lists));
        for ($position = 0; $position < $longest; ++$position) {
            foreach ($lists as $list) {
                if (!isset($list[$position]) || isset($result[$list[$position]])) {
                    continue;
                }
                $result[$list[$position]] = true;
                if (\count($result) >= $limit) {
                    break 2;
                }
            }
        }

        return array_map('strval', array_keys($result));
    }

    /**
     * The candidate search for one source: the rules, active and visible
     * products only, without the current, source and excluded products and
     * their variants, one product per variant display group (like the listing).
     *
     * @param list<string> $excluded
     *
     * @return list<string>
     */
    private function search(Filter $rules, array $excluded, int $limit, bool $filtersOnPrice, SalesChannelContext $context): array
    {
        $criteria = self::criteria($rules, $excluded, $limit, $context);
        $found = $filtersOnPrice
            ? $this->searchIdsWithPriceRules($criteria, $context)
            : $this->productRepository->searchIds($criteria, $context)->getIds();

        $ids = [];
        foreach ($found as $id) {
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Runs the candidate search with the context's rule ids narrowed to those
     * that can carry product prices (PriceRuleIds), and restores the
     * original rule ids afterwards, also when the search throws (R28). The
     * result is the same as without narrowing: the other rule ids only add
     * terms to the cheapest-price COALESCE that are always NULL.
     *
     * Only used for setups with a `priceRange` rule (the only rule filtering
     * on cheapestPrice); other setups search with the context unchanged.
     * For `priceRange` setups, event listeners and subscribers that run
     * during this search (criteria and search events of the product
     * repository) see the reduced rule ids. With locked rules
     * (Context::lockRules()) the search runs un-narrowed.
     *
     * @return array<mixed> the ids of IdSearchResult::getIds()
     */
    private function searchIdsWithPriceRules(Criteria $criteria, SalesChannelContext $context): array
    {
        $shopwareContext = $context->getContext();
        $original = $shopwareContext->getRuleIds();
        $narrowed = $this->priceRuleIds->narrow($original);

        $changed = false;
        if ($narrowed !== $original) {
            try {
                $shopwareContext->setRuleIds($narrowed);
                $changed = true;
            } catch (FrameworkException $exception) {
                if ($exception->getErrorCode() !== 'FRAMEWORK__CONTEXT_RULES_LOCKED') {
                    throw $exception;
                }
            }
        }

        try {
            return $this->productRepository->searchIds($criteria, $context)->getIds();
        } finally {
            if ($changed) {
                $shopwareContext->setRuleIds($original);
            }
        }
    }

    /**
     * @param list<string> $excluded
     */
    public static function criteria(Filter $rules, array $excluded, int $limit, SalesChannelContext $context): Criteria
    {
        $criteria = new Criteria();
        $criteria->setTitle('mn-recommendations::rule-based::candidates');
        $criteria->setLimit($limit);
        $criteria->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_ALL));
        $criteria->addFilter($rules);
        if ($excluded !== []) {
            $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_OR, [
                new EqualsAnyFilter('product.id', $excluded),
                new EqualsAnyFilter('product.parentId', $excluded),
            ]));
        }
        $criteria->addGroupField(new FieldGrouping('product.displayGroup'));
        $criteria->addFilter(new NotEqualsFilter('product.displayGroup', null));
        // Shopware's top-seller sort; the product number makes ties deterministic.
        $criteria->addSorting(new FieldSorting('product.sales', FieldSorting::DESCENDING));
        $criteria->addSorting(new FieldSorting('product.productNumber', FieldSorting::ASCENDING));

        return $criteria;
    }
}
