<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\OpenSearch;

use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntitySearcherSearchedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 *
 * Records the rule-based candidate searches that OpenSearch served (FEAT-0009, R1, R2, R3, R4).
 *
 * Listens to core's ElasticsearchEntitySearcherSearchedEvent, which core's ElasticsearchEntitySearcher
 * dispatches only after OpenSearch answered a search (a search core runs on MySQL, or falls back to
 * MySQL after an error, never dispatches it). Only product searches whose criteria title is
 * RuleBasedType::CANDIDATES_TITLE count; every other OpenSearch search (listings, the source load,
 * other plugins) is ignored.
 *
 * Used through OpenSearchTestCase::recorder(), which starts it and stops it in tearDown().
 */
final class CandidateSearchRecorder
{
    /**
     * @var list<list<string>> the candidate ids OpenSearch returned, one list per search
     */
    private array $searches = [];

    private ?\Closure $listener = null;

    public function __construct(private readonly EventDispatcherInterface $dispatcher)
    {
    }

    /**
     * The criteria title the recorder filters on (T5 asserts it equals RuleBasedType::CANDIDATES_TITLE).
     */
    public static function title(): string
    {
        return RuleBasedType::CANDIDATES_TITLE;
    }

    public function start(): void
    {
        if ($this->listener !== null) {
            return;
        }
        $this->listener = $this->onSearched(...);
        $this->dispatcher->addListener(ElasticsearchEntitySearcherSearchedEvent::class, $this->listener);
    }

    public function stop(): void
    {
        if ($this->listener === null) {
            return;
        }
        $this->dispatcher->removeListener(ElasticsearchEntitySearcherSearchedEvent::class, $this->listener);
        $this->listener = null;
    }

    /**
     * Forgets the recorded searches (for example between the "on" and the "off" run of a case).
     */
    public function reset(): void
    {
        $this->searches = [];
    }

    public function onSearched(ElasticsearchEntitySearcherSearchedEvent $event): void
    {
        if ($event->definition->getEntityName() !== ProductDefinition::ENTITY_NAME || $event->criteria->getTitle() !== self::title()) {
            return;
        }
        $ids = [];
        foreach ($event->result->getIds() as $id) {
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }
        $this->searches[] = $ids;
    }

    /**
     * The number of rule-based candidate searches OpenSearch served since the start (or the last reset).
     */
    public function count(): int
    {
        return \count($this->searches);
    }

    /**
     * The candidate ids of each recorded search, in the order OpenSearch returned them.
     *
     * @return list<list<string>>
     */
    public function searches(): array
    {
        return $this->searches;
    }

    /**
     * Whether any recorded search returned the product (R4: the frozen index still returns it).
     */
    public function returned(string $productId): bool
    {
        $productId = strtolower($productId);
        foreach ($this->searches as $ids) {
            if (\in_array($productId, $ids, true)) {
                return true;
            }
        }

        return false;
    }
}
