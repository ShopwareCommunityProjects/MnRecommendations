<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\FrameworkException;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Runs one rule-based candidate search (RuleBasedType::criteria()) on the
 * engine core uses for the storefront product search (FEAT-0009).
 *
 * - When core's OpenSearch switch allows it (OpenSearchUsage), the criteria
 *   get the `elasticsearchAware` state, so the product repository runs them
 *   through core's ElasticsearchEntitySearcher (R1, R7).
 * - Otherwise the criteria go to the repository exactly as built: no state,
 *   nothing caught (R9).
 * - Failures follow core (R6): when core fell back to the database, the
 *   rest of the request searches the database directly; when core threw,
 *   this search and every later one in the request throw
 *   CandidateSearchUnavailable without calling OpenSearch again.
 *
 * For `priceRange` setups the context's rule ids are narrowed to rules with
 * product prices during the search (PriceRuleIds, ADR-0009), on both paths.
 *
 * When the breaker opens without fallback, one warning is logged (exception
 * class and message): core logs only OpenSearch's own errors, while this
 * catch also takes errors of criteria or result listeners and of core's
 * database fallback.
 *
 * @internal
 */
class CandidateSearch
{
    /** ElasticsearchEntitySearcher::RESULT_STATE, not referenced: shopware/elasticsearch is optional */
    public const OPENSEARCH_RESULT_STATE = 'loaded-by-elastic';

    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly PriceRuleIds $priceRuleIds,
        private readonly OpenSearchUsage $openSearch,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * The criteria must have a limit of at least 1 and no term: core's
     * OpenSearch searcher answers a limit of 0 and an empty term query
     * without the `loaded-by-elastic` state, which would be misread here as
     * core's fallback to the database. RuleBasedType::criteria() meets both.
     *
     * @return list<string> the candidate ids, in the search's order
     *
     * @throws CandidateSearchUnavailable OpenSearch failed in this request without core's fallback
     */
    public function searchIds(Criteria $criteria, bool $filtersOnPrice, SalesChannelContext $context): array
    {
        $found = $filtersOnPrice
            ? $this->searchWithPriceRules($criteria, $context)
            : $this->search($criteria, $context);

        $ids = [];
        foreach ($found->getIds() as $id) {
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private function search(Criteria $criteria, SalesChannelContext $context): IdSearchResult
    {
        if (!$this->openSearch->allows($criteria, $context)) {
            return $this->productRepository->searchIds($criteria, $context);
        }

        $breaker = $this->openSearch->breaker();
        if ($breaker === OpenSearchUsage::NO_FALLBACK) {
            throw CandidateSearchUnavailable::openSearchFailed();
        }
        if ($breaker === OpenSearchUsage::FALLBACK) {
            // what core would do after its failed attempt, without waiting for OpenSearch again
            return $this->productRepository->searchIds($criteria, $context);
        }

        $aware = clone $criteria;
        $aware->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        try {
            $result = $this->productRepository->searchIds($aware, $context);
        } catch (\Throwable $exception) {
            $this->openSearch->open(OpenSearchUsage::NO_FALLBACK);
            // once per request: later searches throw before reaching this catch
            $this->logger->warning('Rule-based recommendations: the candidate search through OpenSearch failed, placements stay empty for this request.', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            throw CandidateSearchUnavailable::openSearchFailed($exception);
        }

        if (!$result->hasState(self::OPENSEARCH_RESULT_STATE)) {
            // core caught an OpenSearch error, logged it and searched the database instead
            $this->openSearch->open(OpenSearchUsage::FALLBACK);
        }

        return $result;
    }

    /**
     * Runs the candidate search with the context's rule ids narrowed to those
     * that can carry product prices (PriceRuleIds), and restores the
     * original rule ids afterwards, also when the search throws (R28). The
     * result is the same as without narrowing: the other rule ids only add
     * terms to the cheapest-price COALESCE that are always NULL. On
     * OpenSearch the narrowing is needed for parity too: core's OpenSearch
     * price script uses every context rule, without the database's cut-off
     * after `dal.max_rule_prices` rules.
     *
     * Only used for setups with a `priceRange` rule (the only rule filtering
     * on cheapestPrice); other setups search with the context unchanged.
     * For `priceRange` setups, event listeners and subscribers that run
     * during this search (criteria and search events of the product
     * repository and of core's OpenSearch searcher) see the reduced rule
     * ids. With locked rules (Context::lockRules()) the search runs
     * un-narrowed.
     */
    private function searchWithPriceRules(Criteria $criteria, SalesChannelContext $context): IdSearchResult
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
            return $this->search($criteria, $context);
        } finally {
            if ($changed) {
                $shopwareContext->setRuleIds($original);
            }
        }
    }
}
