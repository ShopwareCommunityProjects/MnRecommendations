<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Type\RuleBased;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Tests\Integration\CoreOpenSearchSwitch;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Event\SalesChannelProcessCriteriaEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The `priceRange` candidate search with the context's rule ids narrowed to
 * rules with product prices (R28) finds exactly what the un-narrowed search
 * finds (R9). The un-narrowed search is the same search with locked rules
 * (Context::lockRules()), where RuleBasedType can't narrow.
 *
 * Catalogue (own manufacturer, created per test), setup "same manufacturer +
 * price ±20 %" for SOURCE at 100 (range 80–120):
 *
 *   IN_ADV   list price 150, advanced price 110 for the group rule: in range only through the advanced price
 *   OUT_ADV  list price 100, advanced price 50 for the group rule: out of range only through the advanced price
 *   PLAIN    105: always in range
 *   FAR      200: never in range
 *
 * Candidates sort by product number (no sales): IN_ADV, OUT_ADV, PLAIN.
 *
 * Pins the database path of ADR-0009 (the narrowing and its cut-off are about the DAL's SQL
 * cheapest-price accessor; a search error propagates there). Its searches therefore run with
 * core's OpenSearch search switched off (CoreOpenSearchSwitch), also in a shop that searches
 * products in OpenSearch. The OpenSearch side of the narrowing is covered by RuleBasedParityTest
 * (more than 100 rules) and the unit CandidateSearchTest; there a listener error empties the
 * placement instead of propagating (FEAT-0009 R6).
 */
class PriceRuleScopeTest extends IntegrationTestCase
{
    use CoreOpenSearchSwitch;

    private const CANDIDATES = 'mn-recommendations::rule-based::candidates';

    /** @var list<array{string, string}> entity and id, deleted after the test (in reverse order) */
    private array $created = [];

    /** @var array<string, string> name => id */
    private array $ids = [];

    /** @var list<list<string>> the context's rule ids during each candidate search */
    private array $ruleIdsDuringSearches = [];

    private bool $searchFails = false;

    private ?\Closure $listener = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createCatalogue();
        // a new request: the price rule ids (memoized per request) include this test's rule
        $resetter = static::container()->get('services_resetter');
        \assert($resetter instanceof ResetInterface);
        $resetter->reset();

        $this->listener = function (SalesChannelProcessCriteriaEvent $event): void {
            if ($event->getCriteria()->getTitle() !== self::CANDIDATES) {
                return;
            }
            $this->ruleIdsDuringSearches[] = array_values($event->getSalesChannelContext()->getContext()->getRuleIds());
            if ($this->searchFails) {
                throw new \RuntimeException('MN-REC IT: candidate search failed');
            }
        };
        self::dispatcher()->addListener('sales_channel.product.process.criteria', $this->listener);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->listener !== null) {
                self::dispatcher()->removeListener('sales_channel.product.process.criteria', $this->listener);
                $this->listener = null;
            }
            foreach (array_reverse($this->created) as [$entity, $id]) {
                static::repository($entity)->delete([['id' => $id]], static::adminContext());
            }
            $this->created = [];
        } finally {
            parent::tearDown();
        }
    }

    public function testWithoutThePriceRuleTheListPricesCount(): void
    {
        $this->assertSameBothWays([], ['OUT_ADV', 'PLAIN'], []);
    }

    public function testManyOtherRulesAndThePriceRuleNotFirst(): void
    {
        $ruleIds = [...self::otherRules(20), $this->ids['RULE'], ...self::otherRules(10)];

        $this->assertSameBothWays($ruleIds, ['IN_ADV', 'PLAIN'], [$this->ids['RULE']]);
    }

    public function testAPriceRuleBehindCoresCutOffStaysIgnored(): void
    {
        // core's cheapest price uses only the first dal.max_rule_prices (100) rule ids
        $max = static::container()->getParameter('shopware.dal.max_rule_prices');
        static::assertIsInt($max);
        $ruleIds = [...self::otherRules($max), $this->ids['RULE']];

        $this->assertSameBothWays($ruleIds, ['OUT_ADV', 'PLAIN'], []);
    }

    public function testTheRuleIdsAreRestoredWhenTheSearchThrows(): void
    {
        $ruleIds = [...self::otherRules(5), $this->ids['RULE']];
        $context = $this->contextWithRules($ruleIds);
        $this->searchFails = true;

        try {
            $this->candidates($context);
            static::fail('the search error is passed on');
        } catch (\RuntimeException $exception) {
            static::assertSame('MN-REC IT: candidate search failed', $exception->getMessage());
        }

        static::assertSame([[$this->ids['RULE']]], $this->ruleIdsDuringSearches, 'the search ran narrowed');
        static::assertSame($ruleIds, array_values($context->getContext()->getRuleIds()));
    }

    /**
     * The same context's rule ids narrowed (rules unlocked) and un-narrowed
     * (rules locked) find the same, expected candidates; the context's rule
     * ids are unchanged afterwards.
     *
     * @param list<string> $ruleIds
     * @param list<string> $expected names
     * @param list<string> $narrowed the rule ids the narrowed search sees
     */
    private function assertSameBothWays(array $ruleIds, array $expected, array $narrowed): void
    {
        $unlocked = $this->contextWithRules($ruleIds);
        $withNarrowing = $this->candidates($unlocked);
        static::assertSame($ruleIds, array_values($unlocked->getContext()->getRuleIds()), 'rule ids restored');

        $locked = $this->contextWithRules($ruleIds);
        $locked->getContext()->lockRules();
        $withoutNarrowing = $this->candidates($locked);
        static::assertSame($ruleIds, array_values($locked->getContext()->getRuleIds()));

        static::assertSame($expected, $withNarrowing, 'narrowed');
        static::assertSame($expected, $withoutNarrowing, 'un-narrowed');
        static::assertSame([$narrowed, $ruleIds], $this->ruleIdsDuringSearches, 'the first search narrowed, the locked one not');
    }

    /**
     * @param list<string> $ruleIds
     */
    private function contextWithRules(array $ruleIds): SalesChannelContext
    {
        $context = $this->salesChannelContext();
        $context->getContext()->setRuleIds($ruleIds);

        return $context;
    }

    /**
     * @return list<string> candidate names
     */
    private function candidates(SalesChannelContext $context): array
    {
        $type = static::service(TypeRegistry::class)->get(RuleBasedType::NAME);
        static::assertInstanceOf(RuleBasedType::class, $type);

        $setup = new SetupEntity();
        $setup->setId(Uuid::randomHex());
        $setup->setType(RuleBasedType::NAME);
        $setup->setConfig(['v' => 1, 'rules' => [
            ['type' => 'sameManufacturer'],
            ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 20],
        ]]);

        // the database path, whatever the shop's search engine is
        $ids = static::withCoreOpenSearchOff(
            fn (): array => $type->getCandidates(RecommendationRequest::forProduct($setup->getId(), 'integration', $this->ids['SOURCE']), $setup, 50, $context)->getIds(),
        );
        $names = array_flip(array_intersect_key($this->ids, array_flip(['SOURCE', 'IN_ADV', 'OUT_ADV', 'PLAIN', 'FAR'])));

        return array_map(static fn (string $id): string => $names[$id] ?? $id, $ids);
    }

    /**
     * Random rule ids without product prices (they don't have to exist: the
     * DAL only uses them as keys of the cheapest-price accessor).
     *
     * @return list<string>
     */
    private static function otherRules(int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = Uuid::randomHex();
        }

        return $ids;
    }

    private function createCatalogue(): void
    {
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($taxId);

        $this->ids['MANUFACTURER'] = $this->create('product_manufacturer', ['name' => 'MN-REC IT price rule scope']);
        $this->ids['GROUP'] = $this->create('customer_group', ['name' => 'MN-REC IT price rule scope', 'displayGross' => true]);
        $this->ids['RULE'] = $this->create('rule', [
            'name' => 'MN-REC IT price rule scope',
            'priority' => 1,
            'conditions' => [['type' => CustomerGroupRule::RULE_NAME, 'value' => ['operator' => '=', 'customerGroupIds' => [$this->ids['GROUP']]]]],
        ]);

        $price = static fn (float $gross): array => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false]];
        $run = Uuid::randomHex();
        $products = [
            // name => list price, advanced price for the group rule
            'SOURCE' => [100.0, null],
            'IN_ADV' => [150.0, 110.0],
            'OUT_ADV' => [100.0, 50.0],
            'PLAIN' => [105.0, null],
            'FAR' => [200.0, null],
        ];
        $position = 0;
        foreach ($products as $name => [$listPrice, $advanced]) {
            $this->ids[$name] = $this->create('product', [
                'productNumber' => 'MN-REC-IT-PRS-' . $run . '-' . ++$position . '-' . $name,
                'name' => 'MN-REC IT price rule scope ' . $name,
                'stock' => 10,
                'active' => true,
                'taxId' => $taxId,
                'manufacturerId' => $this->ids['MANUFACTURER'],
                'price' => $price($listPrice),
                'prices' => $advanced === null ? [] : [['ruleId' => $this->ids['RULE'], 'quantityStart' => 1, 'price' => $price($advanced)]],
                'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $entity, array $data): string
    {
        $id = Uuid::randomHex();
        static::repository($entity)->create([['id' => $id, ...$data]], static::adminContext());
        $this->created[] = [$entity, $id];

        return $id;
    }

    private static function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        return $dispatcher;
    }
}
