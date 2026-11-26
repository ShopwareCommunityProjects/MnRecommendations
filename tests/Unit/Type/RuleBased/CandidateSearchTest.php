<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RuleBased;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Type\RuleBased\CandidateSearch;
use Mn\Recommendations\Type\RuleBased\CandidateSearchUnavailable;
use Mn\Recommendations\Type\RuleBased\OpenSearchUsage;
use Mn\Recommendations\Type\RuleBased\PriceRuleIds;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\ElasticsearchEntitySearcher;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;

/**
 * FEAT-0009: the rule-based candidate search follows core's OpenSearch switch
 * (R1, R2), stays exactly today's search without it (R9, I2), and handles
 * OpenSearch failures like core with at most one failed call per request (R6).
 */
class CandidateSearchTest extends TestCase
{
    private const SOURCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const PRICE_RULE = '0190000000000000000000000000p001';
    private const OTHER_RULE = '0190000000000000000000000000r001';

    private SalesChannelContext $context;

    /** core's OpenSearch switch (ElasticsearchHelper::allowSearch()) */
    private bool $searchEnabled = true;

    /** @var list<Criteria> the criteria passed to the repository */
    private array $searches = [];

    /** @var list<list<string>> the context's rule ids during each search */
    private array $ruleIdsDuringSearches = [];

    /**
     * What the repository does with the criteria: 'elastic' (served by
     * OpenSearch when the criteria carry the state), 'fallback' (core
     * fell back to the database), 'throw'.
     */
    private string $repository = 'elastic';

    /** @var list<array{string, string, array<mixed>}> level, message, context */
    private array $logs = [];

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
    }

    public function testWhenOpenSearchIsAllowedTheCriteriaAreElasticsearchAware(): void
    {
        $search = $this->candidateSearch($usage = $this->usage());

        static::assertSame(['p1', 'p2'], $search->searchIds($this->criteria(), false, $this->context));

        static::assertCount(1, $this->searches);
        static::assertTrue($this->searches[0]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));
        static::assertNull($usage->breaker(), 'served by OpenSearch: the breaker stays closed');
    }

    public function testWhenOpenSearchIsNotAllowedTheCriteriaAreTodaysCriteria(): void
    {
        $this->searchEnabled = false;
        $criteria = $this->criteria();
        $search = $this->candidateSearch($this->usage());

        static::assertSame(['p1', 'p2'], $search->searchIds($criteria, false, $this->context));

        static::assertCount(1, $this->searches);
        static::assertSame($criteria, $this->searches[0], 'the criteria are passed on as built');
        static::assertEquals($this->criteria(), $this->searches[0], 'and unchanged');
        static::assertFalse($this->searches[0]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));
    }

    public function testWhenOpenSearchThrowsTheSearchIsUnavailableAndOpenSearchIsntCalledAgain(): void
    {
        $this->repository = 'throw';
        $search = $this->candidateSearch($usage = $this->usage());

        try {
            $search->searchIds($this->criteria(), false, $this->context);
            static::fail('the first search is unavailable');
        } catch (CandidateSearchUnavailable $exception) {
            static::assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
        }
        static::assertSame(OpenSearchUsage::NO_FALLBACK, $usage->breaker());

        $this->expectException(CandidateSearchUnavailable::class);
        try {
            $search->searchIds($this->criteria(), false, $this->context);
        } finally {
            static::assertCount(1, $this->searches, 'the second search doesn\'t call the repository');
        }
    }

    public function testWhenCoreFellBackTheNextSearchesGoToTheDatabaseDirectly(): void
    {
        $this->repository = 'fallback';
        $search = $this->candidateSearch($usage = $this->usage());

        static::assertSame(['p1', 'p2'], $search->searchIds($this->criteria(), false, $this->context), 'core\'s fallback result is used');
        static::assertSame(OpenSearchUsage::FALLBACK, $usage->breaker());
        static::assertSame(['p1', 'p2'], $search->searchIds($this->criteria(), false, $this->context));

        static::assertCount(2, $this->searches);
        static::assertTrue($this->searches[0]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE), 'precondition: the first search tried OpenSearch');
        static::assertFalse($this->searches[1]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE), 'the second search runs without the state');
    }

    public function testWhenTheDatabaseSearchThrowsTheErrorIsPassedOn(): void
    {
        $this->searchEnabled = false;
        $this->repository = 'throw';
        $search = $this->candidateSearch($usage = $this->usage());

        try {
            $search->searchIds($this->criteria(), false, $this->context);
            static::fail('the search error is passed on');
        } catch (\RuntimeException $exception) {
            static::assertNotInstanceOf(CandidateSearchUnavailable::class, $exception);
            static::assertSame('search failed', $exception->getMessage());
        }
        static::assertNull($usage->breaker());
    }

    public function testWithoutTheElasticsearchPackageOpenSearchIsNeverUsed(): void
    {
        $usage = new OpenSearchUsage(null, new ProductDefinition());
        $aware = $this->criteria();
        $aware->addState(Criteria::STATE_ELASTICSEARCH_AWARE);

        static::assertFalse($usage->allows($this->criteria(), $this->context));
        static::assertFalse($usage->allows($aware, $this->context));

        static::assertSame(['p1', 'p2'], $this->candidateSearch($usage)->searchIds($this->criteria(), false, $this->context));
        static::assertFalse($this->searches[0]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));
    }

    public function testResetClosesTheBreaker(): void
    {
        $this->repository = 'throw';
        $search = $this->candidateSearch($usage = $this->usage());
        try {
            $search->searchIds($this->criteria(), false, $this->context);
        } catch (CandidateSearchUnavailable) {
        }
        static::assertSame(OpenSearchUsage::NO_FALLBACK, $usage->breaker(), 'precondition: the breaker is open');

        $usage->reset();
        $this->repository = 'elastic';

        static::assertNull($usage->breaker());
        static::assertSame(['p1', 'p2'], $search->searchIds($this->criteria(), false, $this->context));
        static::assertCount(2, $this->searches, 'the next request calls OpenSearch again');
        static::assertTrue($this->searches[1]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));
    }

    public function testOnOpenSearchThePriceRulesAreNarrowedAndRestored(): void
    {
        // the OpenSearch price script uses every context rule: narrowing gives it the database's rules (ADR-0009)
        $original = [self::OTHER_RULE, self::PRICE_RULE];
        $this->context->getContext()->setRuleIds($original);
        $search = $this->candidateSearch($this->usage());

        $search->searchIds($this->criteria(), true, $this->context);

        static::assertTrue($this->searches[0]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE), 'precondition: the OpenSearch path');
        static::assertSame([[self::PRICE_RULE]], $this->ruleIdsDuringSearches);
        static::assertSame($original, array_values($this->context->getContext()->getRuleIds()));
    }

    public function testANoFallbackFailureIsLoggedOncePerRequest(): void
    {
        // the catch also takes errors outside OpenSearch (listeners, core's database fallback), which core doesn't log
        $this->repository = 'throw';
        $search = $this->candidateSearch($usage = $this->usage());

        foreach ([1, 2] as $request) {
            for ($i = 0; $i < 3; ++$i) {
                try {
                    $search->searchIds($this->criteria(), false, $this->context);
                } catch (CandidateSearchUnavailable) {
                }
            }
            static::assertCount($request, $this->logs, 'one warning per request');
            $usage->reset();
        }

        [$level, , $context] = $this->logs[0];
        static::assertSame('warning', $level);
        static::assertSame(['exception' => \RuntimeException::class, 'message' => 'search failed'], $context);
    }

    public function testTheResultStateIsCoresOpenSearchResultState(): void
    {
        static::assertSame(ElasticsearchEntitySearcher::RESULT_STATE, CandidateSearch::OPENSEARCH_RESULT_STATE);
    }

    private function criteria(): Criteria
    {
        $rules = new MultiFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('product.manufacturerId', 'm-a')]);

        return RuleBasedType::criteria($rules, [self::SOURCE], 24, $this->context);
    }

    private function usage(): OpenSearchUsage
    {
        $helper = $this->createStub(ElasticsearchHelper::class);
        $helper->method('allowSearch')->willReturnCallback(fn ($definition, $context, Criteria $criteria): bool => $this->searchEnabled && $criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));

        return new OpenSearchUsage($helper, new ProductDefinition());
    }

    private function candidateSearch(OpenSearchUsage $usage): CandidateSearch
    {
        $repository = $this->createStub(SalesChannelRepository::class);
        $repository->method('searchIds')->willReturnCallback(function (Criteria $criteria, SalesChannelContext $context): IdSearchResult {
            $this->searches[] = $criteria;
            $this->ruleIdsDuringSearches[] = array_values($context->getContext()->getRuleIds());
            if ($this->repository === 'throw') {
                throw new \RuntimeException('search failed');
            }

            $data = [];
            foreach (['p1', 'p2'] as $id) {
                $data[$id] = ['primaryKey' => $id, 'data' => []];
            }
            $result = new IdSearchResult(2, $data, $criteria, $context->getContext());
            if ($this->repository === 'elastic' && $criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE)) {
                $result->addState(CandidateSearch::OPENSEARCH_RESULT_STATE);
            }

            return $result;
        });

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([self::PRICE_RULE]);

        $logger = new class(function (string $level, string $message, array $context): void {
            $this->logs[] = [$level, $message, $context];
        }) extends AbstractLogger {
            /** @param \Closure(string, string, array<mixed>): void $record */
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->record)(\is_string($level) ? $level : '', (string) $message, $context);
            }
        };

        return new CandidateSearch($repository, new PriceRuleIds($connection, 100), $usage, $logger);
    }
}
