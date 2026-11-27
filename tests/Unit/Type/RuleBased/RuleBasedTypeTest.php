<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RuleBased;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Type\RuleBased\CandidateSearch;
use Mn\Recommendations\Type\RuleBased\OpenSearchUsage;
use Mn\Recommendations\Type\RuleBased\PriceRuleIds;
use Mn\Recommendations\Type\RuleBased\ResponseCacheGuard;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Mn\Recommendations\Type\RuleBased\RuleSet;
use Mn\Recommendations\Type\RuleBased\SourceProduct;
use Mn\Recommendations\Type\RuleBased\SourceProductLoader;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotEqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\FrameworkException;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The rule-based type: one search per source, interleaved round-robin and
 * deduplicated (resolved Q8); invalid configs recommend nothing. A placement
 * emptied by an OpenSearch failure marks the response `_noStore` (FEAT-0009 R6).
 */
class RuleBasedTypeTest extends TestCase
{
    private const SOURCE_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SOURCE_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const SOURCE_C = 'cccccccccccccccccccccccccccccccc';
    private const CONFIG = ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]];
    private const PRICE_CONFIG = ['v' => 1, 'rules' => [['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 20]]];

    private SalesChannelContext $context;

    /** @var list<Criteria> */
    private array $searches = [];

    /** @var list<list<string>> the context's rule ids during each search */
    private array $ruleIdsDuringSearches = [];

    /** @var list<string> rules with product prices (PriceRuleIds) */
    private array $priceRules = [];

    private bool $searchFails = false;

    /** the search for this manufacturer throws */
    private ?string $failingManufacturer = null;

    /** core's OpenSearch switch is on (ElasticsearchHelper::allowSearch()) */
    private bool $openSearch = false;

    private int $priceRuleQueries = 0;

    /** the requests ResponseCacheGuard marks */
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->requestStack = new RequestStack();
    }

    public function testDescribesItself(): void
    {
        $type = $this->type([], []);
        static::assertSame('ruleBased', $type->getName());
        static::assertFalse($type->isShopperSpecific());
        static::assertTrue($type->requiresSourceProduct());
        static::assertTrue($type->isAvailable($this->context));
    }

    public function testOneSourceReturnsItsSearchInOrder(): void
    {
        $type = $this->type(['m-a' => ['p1', 'p2', 'p3']], [self::SOURCE_A => 'm-a']);

        $candidates = $type->getCandidates(RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A), $this->setupEntity(), 24, $this->context);

        static::assertSame(['p1', 'p2', 'p3'], $candidates->getIds());
        static::assertCount(1, $this->searches);
        $criteria = $this->searches[0];
        static::assertSame(24, $criteria->getLimit());
        static::assertEquals([
            new ProductAvailableFilter($this->context->getSalesChannelId()),
            new MultiFilter(MultiFilter::CONNECTION_AND, [new EqualsFilter('product.manufacturerId', 'm-a')]),
            new NotFilter(NotFilter::CONNECTION_OR, [
                new EqualsAnyFilter('product.id', [self::SOURCE_A]),
                new EqualsAnyFilter('product.parentId', [self::SOURCE_A]),
            ]),
            new NotEqualsFilter('product.displayGroup', null),
        ], $criteria->getFilters());
        static::assertEquals([
            new FieldSorting('product.sales', FieldSorting::DESCENDING),
            new FieldSorting('product.productNumber', FieldSorting::ASCENDING),
        ], $criteria->getSorting(), 'top sellers first');
        static::assertCount(1, $criteria->getGroupFields(), 'one product per variant display group');
    }

    public function testAVariantSourceExcludesItsParentAndSiblingVariants(): void
    {
        $parent = 'dddddddddddddddddddddddddddddddd';
        $type = $this->type(['m-a' => ['p1']], [self::SOURCE_A => 'm-a'], strtoupper($parent));

        $type->getCandidates(RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A), $this->setupEntity(), 24, $this->context);

        static::assertEquals(new NotFilter(NotFilter::CONNECTION_OR, [
            new EqualsAnyFilter('product.id', [self::SOURCE_A, $parent]),
            new EqualsAnyFilter('product.parentId', [self::SOURCE_A, $parent]),
        ]), $this->searches[0]->getFilters()[2]);
    }

    public function testSeveralSourcesInterleaveRoundRobinWithoutDuplicates(): void
    {
        $type = $this->type(
            ['m-a' => ['a1', 'shared', 'a3', 'a4'], 'm-b' => ['b1', 'b2'], 'm-c' => ['shared', 'c2', 'c3']],
            [self::SOURCE_A => 'm-a', self::SOURCE_B => 'm-b', self::SOURCE_C => 'm-c'],
        );
        $request = (new RecommendationRequest('setup', 'cart'))->withSourceProductIds([self::SOURCE_A, self::SOURCE_B, self::SOURCE_C]);

        $candidates = $type->getCandidates($request, $this->setupEntity(), 24, $this->context);

        // round 1: a1 b1 shared; round 2: (shared taken) b2 c2; round 3: a3 c3; round 4: a4
        static::assertSame(['a1', 'b1', 'shared', 'b2', 'c2', 'a3', 'c3', 'a4'], $candidates->getIds());
        static::assertCount(3, $this->searches, 'one search per source, in cart order');

        $limited = $type->getCandidates($request, $this->setupEntity(), 4, $this->context);
        static::assertSame(['a1', 'b1', 'shared', 'b2'], $limited->getIds());
    }

    public function testSourcesThatCantMatchAreSkipped(): void
    {
        // SOURCE_B has no manufacturer, SOURCE_C can't be loaded
        $type = $this->type(['m-a' => ['a1', 'a2']], [self::SOURCE_A => 'm-a', self::SOURCE_B => null]);
        $request = (new RecommendationRequest('setup', 'cart'))->withSourceProductIds([self::SOURCE_B, self::SOURCE_C, self::SOURCE_A]);

        static::assertSame(['a1', 'a2'], $type->getCandidates($request, $this->setupEntity(), 24, $this->context)->getIds());
        static::assertCount(1, $this->searches);
    }

    public function testInvalidOrMissingConfigRecommendsNothingWithoutSearching(): void
    {
        $type = $this->type(['m-a' => ['a1']], [self::SOURCE_A => 'm-a']);
        $request = RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A);

        foreach ([null, [], ['v' => 1, 'rules' => []], ['v' => 1, 'rules' => [['type' => 'unknown']]]] as $config) {
            static::assertTrue($type->getCandidates($request, $this->setupEntity($config), 24, $this->context)->isEmpty());
        }
        static::assertTrue($type->getCandidates(new RecommendationRequest('setup', 'cms'), $this->setupEntity(), 24, $this->context)->isEmpty(), 'no source');
        static::assertSame([], $this->searches);
    }

    public function testOnlyTheFirstSourcesAreSearched(): void
    {
        $sources = [];
        $manufacturers = [];
        for ($i = 0; $i < RuleBasedType::MAX_SOURCES + 5; ++$i) {
            $id = str_pad((string) $i, 32, '0', \STR_PAD_LEFT);
            $sources[] = $id;
            $manufacturers[$id] = 'm-' . $i;
        }
        $type = $this->type([], $manufacturers);

        $type->getCandidates((new RecommendationRequest('setup', 'cart'))->withSourceProductIds($sources), $this->setupEntity(), 24, $this->context);

        static::assertCount(RuleBasedType::MAX_SOURCES, $this->searches);
    }

    public function testTheSearchSeesOnlyThePriceRulesAndTheContextIsRestored(): void
    {
        // R28: rules without product prices only add NULL terms to the cheapest-price COALESCE
        $this->priceRules = ['0190000000000000000000000000p002', '0190000000000000000000000000p001'];
        $original = ['0190000000000000000000000000r001', '0190000000000000000000000000p001', '0190000000000000000000000000r002', '0190000000000000000000000000p002'];
        $this->context->getContext()->setRuleIds($original);
        $type = $this->type(['m-a' => ['p1']], [self::SOURCE_A => 'm-a']);

        $ids = $type->getCandidates(RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A), $this->setupEntity(self::PRICE_CONFIG), 24, $this->context)->getIds();

        static::assertSame(['p1'], $ids);
        static::assertSame([['0190000000000000000000000000p001', '0190000000000000000000000000p002']], $this->ruleIdsDuringSearches, 'only price rules, in the context\'s order');
        static::assertSame($original, array_values($this->context->getContext()->getRuleIds()));
    }

    public function testTheRuleIdsAreRestoredWhenTheSearchThrows(): void
    {
        $this->priceRules = ['0190000000000000000000000000p001'];
        $original = ['0190000000000000000000000000r001', '0190000000000000000000000000p001'];
        $this->context->getContext()->setRuleIds($original);
        $this->searchFails = true;
        [$main, $sub] = $this->mainAndSubRequest();
        $type = $this->type(['m-a' => ['p1']], [self::SOURCE_A => 'm-a']);

        try {
            $type->getCandidates(RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A), $this->setupEntity(self::PRICE_CONFIG), 24, $this->context);
            static::fail('the search error is passed on');
        } catch (\RuntimeException $exception) {
            static::assertSame('search failed', $exception->getMessage());
        }

        static::assertSame([['0190000000000000000000000000p001']], $this->ruleIdsDuringSearches);
        static::assertSame($original, array_values($this->context->getContext()->getRuleIds()));
        static::assertFalse($this->searches[0]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE), 'precondition: the database path');
        static::assertFalse($main->attributes->has(PlatformRequest::ATTRIBUTE_NO_STORE), 'a database error isn\'t an outage: the response isn\'t marked');
        static::assertFalse($sub->attributes->has(PlatformRequest::ATTRIBUTE_NO_STORE));
    }

    public function testWithLockedRulesTheSearchRunsUnNarrowed(): void
    {
        $this->priceRules = ['0190000000000000000000000000p001'];
        $original = ['0190000000000000000000000000r001', '0190000000000000000000000000p001'];
        $this->context->getContext()->setRuleIds($original);
        $this->context->getContext()->lockRules();
        $type = $this->type(['m-a' => ['p1']], [self::SOURCE_A => 'm-a']);

        $ids = $type->getCandidates(RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A), $this->setupEntity(self::PRICE_CONFIG), 24, $this->context)->getIds();

        static::assertSame(['p1'], $ids);
        static::assertSame([$original], $this->ruleIdsDuringSearches);
        static::assertSame($original, array_values($this->context->getContext()->getRuleIds()));
        $this->expectExceptionObject(FrameworkException::contextRulesLocked());
        $this->context->getContext()->setRuleIds([]);
    }

    public function testWithoutPriceRangeTheContextsRuleIdsAreUntouched(): void
    {
        // only priceRange filters on cheapestPrice: other setups search with the context as it is
        $this->priceRules = ['0190000000000000000000000000p001'];
        $original = ['0190000000000000000000000000r001', '0190000000000000000000000000p001'];
        $this->context->getContext()->setRuleIds($original);
        $type = $this->type(['m-a' => ['p1']], [self::SOURCE_A => 'm-a']);

        $ids = $type->getCandidates(RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A), $this->setupEntity(), 24, $this->context)->getIds();

        static::assertSame(['p1'], $ids);
        static::assertSame([$original], $this->ruleIdsDuringSearches, 'the search sees all rule ids');
        static::assertSame($original, array_values($this->context->getContext()->getRuleIds()));
        static::assertSame(0, $this->priceRuleQueries, 'the price rule ids aren\'t even loaded');
    }

    public function testWhenOpenSearchFailsForOneSourceThePlacementIsEmpty(): void
    {
        // FEAT-0009 R6: core threw (no fallback), so no partial list from the sources searched before
        $this->openSearch = true;
        $this->failingManufacturer = 'm-b';
        [$main, $sub] = $this->mainAndSubRequest();
        $type = $this->type(
            ['m-a' => ['a1', 'a2'], 'm-b' => ['b1'], 'm-c' => ['c1']],
            [self::SOURCE_A => 'm-a', self::SOURCE_B => 'm-b', self::SOURCE_C => 'm-c'],
        );
        $request = (new RecommendationRequest('setup', 'cart'))->withSourceProductIds([self::SOURCE_A, self::SOURCE_B, self::SOURCE_C]);

        $candidates = $type->getCandidates($request, $this->setupEntity(), 24, $this->context);

        static::assertTrue($candidates->isEmpty());
        static::assertCount(2, $this->searches, 'the third source isn\'t searched after the failure');
        static::assertTrue($this->searches[0]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE), 'precondition: the OpenSearch path');
        static::assertTrue($main->attributes->has(PlatformRequest::ATTRIBUTE_NO_STORE), 'the response with the emptied placement isn\'t stored in the HTTP cache (main request)');
        static::assertTrue($sub->attributes->has(PlatformRequest::ATTRIBUTE_NO_STORE), 'and the current request (a sub request, e.g. an ESI fragment)');
    }

    public function testASuccessfulOpenSearchSearchMarksNothing(): void
    {
        $this->openSearch = true;
        [$main, $sub] = $this->mainAndSubRequest();
        $type = $this->type(['m-a' => ['a1']], [self::SOURCE_A => 'm-a']);

        static::assertSame(['a1'], $type->getCandidates(RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A), $this->setupEntity(), 24, $this->context)->getIds());
        static::assertTrue($this->searches[0]->hasState(Criteria::STATE_ELASTICSEARCH_AWARE), 'precondition: the OpenSearch path');
        static::assertFalse($main->attributes->has(PlatformRequest::ATTRIBUTE_NO_STORE), 'the response stays cacheable');
        static::assertFalse($sub->attributes->has(PlatformRequest::ATTRIBUTE_NO_STORE));
    }

    public function testWithoutARequestAnOpenSearchFailureStillReturnsAnEmptyResult(): void
    {
        // CLI or scheduled task: nothing to mark
        $this->openSearch = true;
        $this->failingManufacturer = 'm-a';
        $type = $this->type(['m-a' => ['a1']], [self::SOURCE_A => 'm-a']);

        static::assertTrue($type->getCandidates(RecommendationRequest::forProduct('setup', 'cms', self::SOURCE_A), $this->setupEntity(), 24, $this->context)->isEmpty());
        static::assertCount(1, $this->searches, 'precondition: the search ran and failed');
        static::assertNull($this->requestStack->getMainRequest());
    }

    public function testInterleave(): void
    {
        static::assertSame([], RuleBasedType::interleave([], 5));
        static::assertSame([], RuleBasedType::interleave([[], []], 5));
        static::assertSame(['a', 'x', 'b', 'c'], RuleBasedType::interleave([['a', 'b', 'c'], ['x', 'a']], 10));
        static::assertSame(['a', 'x'], RuleBasedType::interleave([['a', 'b', 'c'], ['x', 'y']], 2));
    }

    /**
     * @param array<string, list<string>> $resultsByManufacturer candidate ids per manufacturer filter value
     * @param array<string, string|null> $manufacturerBySource loadable sources and their manufacturer
     * @param string|null $parentId the parent of every source (variant sources)
     */
    private function type(array $resultsByManufacturer, array $manufacturerBySource, ?string $parentId = null): RuleBasedType
    {
        $loader = $this->createStub(SourceProductLoader::class);
        $loader->method('load')->willReturnCallback(static function (array $ids, RuleSet $rules) use ($manufacturerBySource, $parentId): array {
            $sources = [];
            foreach ($ids as $id) {
                if (\array_key_exists($id, $manufacturerBySource)) {
                    $sources[$id] = new SourceProduct($id, 100.0, manufacturerId: $manufacturerBySource[$id], parentId: $parentId);
                }
            }

            return $sources;
        });

        $repository = $this->createStub(SalesChannelRepository::class);
        $repository->method('searchIds')->willReturnCallback(function (Criteria $criteria, SalesChannelContext $context) use ($resultsByManufacturer): IdSearchResult {
            $this->searches[] = $criteria;
            $this->ruleIdsDuringSearches[] = array_values($context->getContext()->getRuleIds());
            if ($this->searchFails) {
                throw new \RuntimeException('search failed');
            }
            $rules = $criteria->getFilters()[1];
            \assert($rules instanceof MultiFilter);
            $manufacturer = $rules->getQueries()[0];
            \assert($manufacturer instanceof EqualsFilter);
            if ($manufacturer->getValue() === $this->failingManufacturer) {
                throw new \RuntimeException('OpenSearch failed');
            }
            $ids = \array_slice($resultsByManufacturer[(string) $manufacturer->getValue()] ?? [], 0, (int) $criteria->getLimit());

            $data = [];
            foreach ($ids as $id) {
                $data[$id] = ['primaryKey' => $id, 'data' => []];
            }

            $result = new IdSearchResult(\count($ids), $data, $criteria, $context->getContext());
            if ($criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE)) {
                $result->addState(CandidateSearch::OPENSEARCH_RESULT_STATE);
            }

            return $result;
        });

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(function (): array {
            ++$this->priceRuleQueries;

            return $this->priceRules;
        });

        $helper = $this->createStub(ElasticsearchHelper::class);
        $helper->method('allowSearch')->willReturnCallback(fn ($definition, $context, Criteria $criteria): bool => $this->openSearch && $criteria->hasState(Criteria::STATE_ELASTICSEARCH_AWARE));

        return new RuleBasedType(
            $loader,
            new CandidateSearch($repository, new PriceRuleIds($connection, 100), new OpenSearchUsage($helper, new ProductDefinition()), new NullLogger()),
            new ResponseCacheGuard($this->requestStack),
        );
    }

    /**
     * A main request with a sub request on top (the current request), both on the stack.
     *
     * @return array{Request, Request}
     */
    private function mainAndSubRequest(): array
    {
        $main = new Request();
        $sub = new Request();
        $this->requestStack->push($main);
        $this->requestStack->push($sub);

        return [$main, $sub];
    }

    /**
     * @param array<string, mixed>|null $config
     */
    private function setupEntity(?array $config = self::CONFIG): SetupEntity
    {
        $setup = new SetupEntity();
        $setup->setId('setup');
        $setup->setType('ruleBased');
        $setup->setConfig($config);

        return $setup;
    }
}
