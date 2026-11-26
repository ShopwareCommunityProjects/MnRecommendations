<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Whether core's OpenSearch searcher may serve a rule-based candidate search,
 * and the per-request breaker for failed OpenSearch searches (FEAT-0009 R2,
 * R6).
 *
 * allows() asks core's own check (ElasticsearchHelper::allowSearch(), as
 * core's ElasticsearchEntitySearcher does) for the criteria with the
 * `elasticsearchAware` state, so the decision follows core's switch
 * (SHOPWARE_ES_ENABLED) and nothing else. `shopware/elasticsearch` is an
 * optional package: without it the helper is null and OpenSearch is never
 * used. The helper's class is only referenced as a type, never resolved at
 * runtime when it's null.
 *
 * The breaker is closed at the start of every request (kernel.reset). Once
 * an OpenSearch search failed it stays open for the rest of the request:
 * FALLBACK when core fell back to the database, NO_FALLBACK when core threw.
 *
 * @internal
 */
class OpenSearchUsage implements ResetInterface
{
    /** core fell back to the database: search the database directly */
    public const FALLBACK = 'fallback';

    /** core threw: don't search at all */
    public const NO_FALLBACK = 'noFallback';

    /** @var self::FALLBACK|self::NO_FALLBACK|null null: closed */
    private ?string $breaker = null;

    public function __construct(
        private readonly ?ElasticsearchHelper $helper,
        private readonly EntityDefinition $productDefinition,
    ) {
    }

    public function allows(Criteria $criteria, SalesChannelContext $context): bool
    {
        if ($this->helper === null) {
            return false;
        }

        $aware = clone $criteria;
        $aware->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        return $this->helper->allowSearch($this->productDefinition, $context->getContext(), $aware);
    }

    /**
     * @return self::FALLBACK|self::NO_FALLBACK|null null while the breaker is closed
     */
    public function breaker(): ?string
    {
        return $this->breaker;
    }

    /**
     * @param self::FALLBACK|self::NO_FALLBACK $mode
     */
    public function open(string $mode): void
    {
        $this->breaker = $mode;
    }

    public function reset(): void
    {
        $this->breaker = null;
    }
}
