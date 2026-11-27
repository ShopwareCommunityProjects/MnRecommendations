<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Type\RuleBased\Rule\PriceRangeRule;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Grouping\FieldGrouping;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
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
 * Which engine serves the candidate searches (FEAT-0009): the one core uses
 * for the storefront product search. When core's OpenSearch switch is on
 * (SHOPWARE_ES_ENABLED), CandidateSearch runs them through core's OpenSearch
 * searcher, so large catalogues don't load the database; otherwise they run
 * on the database exactly as before. criteria() is the same on both paths.
 * If OpenSearch fails and core doesn't fall back to the database, the whole
 * result is empty, and ResponseCacheGuard marks the response `_noStore`, so
 * the emptied placement never goes into the HTTP cache (FEAT-0009 R6; core's
 * database fallback returns real results and leaves the response cacheable).
 * The final product load of the pipeline (ProductFilter)
 * always stays on the database, so a stale index never shows offline,
 * inactive, invisible or excluded out-of-stock products.
 *
 * @internal
 */
class RuleBasedType implements RecommendationTypeInterface
{
    public const NAME = 'ruleBased';

    public const MAX_SOURCES = 10;

    /** the title of every candidate search (criteria()); tests and the perf harness filter on it */
    public const CANDIDATES_TITLE = 'mn-recommendations::rule-based::candidates';

    public function __construct(
        private readonly SourceProductLoader $sourceLoader,
        private readonly CandidateSearch $candidateSearch,
        private readonly ResponseCacheGuard $responseCacheGuard,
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
        try {
            foreach ($sourceIds as $sourceId) {
                $source = $sources[$sourceId] ?? null;
                $filter = $source !== null ? $rules->filter($source) : null;
                if ($filter !== null) {
                    $lists[] = $this->search($filter, $excluded, $limit, $filtersOnPrice, $context);
                }
            }
        } catch (CandidateSearchUnavailable) {
            // OpenSearch failed without core's fallback (CandidateSearch logged a warning): the placement shows nothing,
            // and the response isn't stored in the HTTP cache, so it shows products again once OpenSearch is back (FEAT-0009 R6)
            $this->responseCacheGuard->preventStore();

            return Candidates::empty();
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
     * @throws CandidateSearchUnavailable
     *
     * @return list<string>
     */
    private function search(Filter $rules, array $excluded, int $limit, bool $filtersOnPrice, SalesChannelContext $context): array
    {
        return $this->candidateSearch->searchIds(self::criteria($rules, $excluded, $limit, $context), $filtersOnPrice, $context);
    }

    /**
     * @param list<string> $excluded
     */
    public static function criteria(Filter $rules, array $excluded, int $limit, SalesChannelContext $context): Criteria
    {
        $criteria = new Criteria();
        $criteria->setTitle(self::CANDIDATES_TITLE);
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
