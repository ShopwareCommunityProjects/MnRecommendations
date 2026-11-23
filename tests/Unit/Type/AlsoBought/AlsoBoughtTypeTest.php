<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\AlsoBought;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupCollection;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Type\AlsoBought\AlsoBoughtType;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;

/**
 * "Customers also bought" (R7, R8) with a static co-purchase source:
 * ranking, summing over sources, the threshold of 3 and the rule-based fallback.
 */
class AlsoBoughtTypeTest extends TestCase
{
    private const A = '0190a0000000000000000000000000a1';
    private const E = '0190a0000000000000000000000000e1';
    private const B = '0190b0000000000000000000000000b1';
    private const C = '0190b0000000000000000000000000c1';
    private const D = '0190b0000000000000000000000000d1';
    private const F = '0190b0000000000000000000000000f1';

    private const R1 = '0190c000000000000000000000000001';
    private const R2 = '0190c000000000000000000000000002';
    private const R3 = '0190c000000000000000000000000003';
    private const R4 = '0190c000000000000000000000000004';
    private const R5 = '0190c000000000000000000000000005';

    /** setups: X alsoBought, Y ruleBased inactive, Z and W ruleBased */
    private const X = '0190d00000000000000000000000000a';
    private const Y = '0190d00000000000000000000000000b';
    private const Z = '0190d00000000000000000000000000c';
    private const W = '0190d00000000000000000000000000d';

    private SalesChannelContext $context;

    private StaticAssignments $assignments;

    private RecordingRuleBasedType $ruleBased;

    /** @var list<list<string>> the setup ids of each SetupLoader::loadMany() call */
    private array $setupLoads = [];

    protected function setUp(): void
    {
        $this->context = Generator::generateSalesChannelContext();
        $this->assignments = new StaticAssignments();
        $this->ruleBased = new RecordingRuleBasedType();
    }

    public function testDescribesItself(): void
    {
        $type = $this->type(new StaticCoPurchaseSource([]));

        static::assertSame('alsoBought', $type->getName());
        static::assertFalse($type->isShopperSpecific());
        static::assertTrue($type->requiresSourceProduct());
        static::assertTrue($type->isAvailable($this->context));
        static::assertSame([], $type->validateConfig(['v' => 1]));
    }

    public function testRanksByTheNumberOfSharedOrders(): void
    {
        $source = new StaticCoPurchaseSource([self::A => [self::C => 4, self::B => 5]]);

        $candidates = $this->candidates($source, [self::A], 2);

        static::assertSame([self::B, self::C], $candidates->getIds());
        static::assertSame(5.0, $candidates->getScore(self::B));
        static::assertSame(4.0, $candidates->getScore(self::C));
        static::assertSame([[
            'salesChannelId' => $this->context->getSalesChannelId(),
            'productIds' => [self::A],
            'minOrderCount' => 3,
            'limit' => 2,
        ]], $source->calls, 'one lookup for all sources, in the current sales channel');
    }

    public function testTiesAreOrderedById(): void
    {
        $candidates = $this->candidates(new StaticCoPurchaseSource([self::A => [self::C => 4, self::B => 4]]), [self::A], 2);

        static::assertSame([self::B, self::C], $candidates->getIds());
    }

    public function testSumsTheCountsOfSeveralSources(): void
    {
        $source = new StaticCoPurchaseSource([
            self::A => [self::B => 3, self::C => 4],
            self::E => [self::B => 3, self::F => 5],
        ]);

        $candidates = $this->candidates($source, [self::A, self::E], 3);

        static::assertSame([self::B, self::F, self::C], $candidates->getIds(), 'B: 3 + 3 = 6, F: 5, C: 4');
        static::assertSame(6.0, $candidates->getScore(self::B));
    }

    public function testTwoSharedOrdersAreNotEnough(): void
    {
        $source = new StaticCoPurchaseSource([self::A => [self::B => 5, self::C => 3, self::D => 2]]);

        $candidates = $this->candidates($source, [self::A], 3);

        static::assertSame([self::B, self::C], $candidates->getIds(), 'D shares only 2 orders with A');
    }

    public function testTheThresholdAppliesPerPairBeforeSumming(): void
    {
        // D shares 2 orders with A and 2 with E: 4 in total, but no pair reaches 3
        $source = new StaticCoPurchaseSource([self::A => [self::D => 2], self::E => [self::D => 2]]);

        static::assertSame([], $this->candidates($source, [self::A, self::E], 3)->getIds());
    }

    public function testFillsTheRemainingSlotsFromTheFirstActiveRuleBasedSetupOfTheSource(): void
    {
        $this->assignments = new StaticAssignments([self::A => [self::X, self::Y, self::Z, self::W]]);
        $this->ruleBased = new RecordingRuleBasedType([
            self::Z => [self::B, self::R1, self::R2, self::R3, self::R4, self::R5],
            self::W => ['0190e000000000000000000000000009'],
            self::Y => ['0190e000000000000000000000000008'],
        ]);
        $source = new StaticCoPurchaseSource([self::A => [self::B => 5, self::C => 4, self::D => 2]]);

        $candidates = $this->candidates($source, [self::A], 6);

        static::assertSame([self::B, self::C, self::R1, self::R2, self::R3, self::R4], $candidates->getIds(), '6 slots: 2 also bought, 4 from Z, without duplicates');
        static::assertSame([['setupId' => self::Z, 'sourceIds' => [self::A], 'limit' => 6]], $this->ruleBased->calls, 'X is no ruleBased setup, Y is inactive, W comes after Z');
        static::assertContains('mn-recommendation-co-purchase', $candidates->getCacheTags());
        static::assertContains('mn-recommendation-assignments', $candidates->getCacheTags());
        static::assertContains('mn-recommendation-setup-' . self::Z, $candidates->getCacheTags());
        static::assertContains('mn-recommendation-setup-' . self::Y, $candidates->getCacheTags(), 'activating Y changes the fallback');
        static::assertContains('rule-based-tag', $candidates->getCacheTags());
    }

    public function testWithoutARuleBasedSetupOnlyTheQualifyingProductsAreReturned(): void
    {
        $this->assignments = new StaticAssignments([self::A => [self::X, self::Y]]);
        $this->ruleBased = new RecordingRuleBasedType([self::Y => [self::R1]]);
        $source = new StaticCoPurchaseSource([self::A => [self::B => 5, self::C => 4, self::D => 2]]);

        $candidates = $this->candidates($source, [self::A], 6);

        static::assertSame([self::B, self::C], $candidates->getIds(), '6 slots, 2 qualifying products: 2 shown');
        static::assertSame([], $this->ruleBased->calls);
    }

    public function testWithoutAssignmentsOnlyTheQualifyingProductsAreReturned(): void
    {
        $this->ruleBased = new RecordingRuleBasedType([self::Z => [self::R1]]);
        $source = new StaticCoPurchaseSource([self::A => [self::B => 5, self::C => 4]]);

        $candidates = $this->candidates($source, [self::A], 6);

        static::assertSame([self::B, self::C], $candidates->getIds());
        static::assertSame([self::A], $this->assignments->asked);
        static::assertSame([], $this->ruleBased->calls);
    }

    public function testNoFallbackWhenEnoughProductsQualify(): void
    {
        $this->assignments = new StaticAssignments([self::A => [self::Z]]);
        $this->ruleBased = new RecordingRuleBasedType([self::Z => [self::R1]]);
        $source = new StaticCoPurchaseSource([self::A => [self::B => 5, self::C => 4, self::F => 3]]);

        $candidates = $this->candidates($source, [self::A], 2);

        static::assertSame([self::B, self::C], $candidates->getIds());
        static::assertSame([], $this->assignments->asked, 'no assignment lookup');
        static::assertSame([], $this->ruleBased->calls);
        static::assertSame(['mn-recommendation-co-purchase'], $candidates->getCacheTags());
    }

    public function testWithoutCoPurchasesTheFallbackFillsEverything(): void
    {
        $this->assignments = new StaticAssignments([self::A => [self::Z]]);
        $this->ruleBased = new RecordingRuleBasedType([self::Z => [self::R1, self::R2]]);

        $candidates = $this->candidates(new StaticCoPurchaseSource([]), [self::A], 6);

        static::assertSame([self::R1, self::R2], $candidates->getIds());
    }

    public function testSourcesSharingAFallbackSetupAreSearchedTogether(): void
    {
        $this->assignments = new StaticAssignments([self::A => [self::Z], self::E => [self::W, self::Z], self::F => [self::Z]]);
        $this->ruleBased = new RecordingRuleBasedType([self::Z => [self::R1, self::R2], self::W => [self::R2, self::R3]]);

        $candidates = $this->candidates(new StaticCoPurchaseSource([]), [self::A, self::E, self::F], 6);

        static::assertSame([self::R1, self::R2, self::R3], $candidates->getIds());
        static::assertSame([
            ['setupId' => self::Z, 'sourceIds' => [self::A, self::F], 'limit' => 6],
            ['setupId' => self::W, 'sourceIds' => [self::E], 'limit' => 6],
        ], $this->ruleBased->calls);
    }

    public function testTheFallbackLooksUpAllSourcesAtOnce(): void
    {
        // R28: one batched assignment lookup and one setup load for the whole cart
        $this->assignments = new StaticAssignments([self::A => [self::X, self::Z], self::E => [self::Y, self::W], self::F => [self::Z]]);
        $this->ruleBased = new RecordingRuleBasedType([self::Z => [self::R1, self::R2], self::W => [self::R3]]);

        $candidates = $this->candidates(new StaticCoPurchaseSource([]), [self::A, self::E, self::F], 6);

        static::assertSame([self::R1, self::R2, self::R3], $candidates->getIds());
        static::assertSame([[self::A, self::E, self::F]], $this->assignments->batches);
        static::assertSame([[self::X, self::Z, self::Y, self::W, self::Z]], $this->setupLoads);
        static::assertSame([
            ['setupId' => self::Z, 'sourceIds' => [self::A, self::F], 'limit' => 6],
            ['setupId' => self::W, 'sourceIds' => [self::E], 'limit' => 6],
        ], $this->ruleBased->calls, 'per source the first active ruleBased setup, as before');
    }

    public function testNoFallbackWhenTheRuleBasedTypeIsUnavailable(): void
    {
        $this->assignments = new StaticAssignments([self::A => [self::Z]]);
        $this->ruleBased = new RecordingRuleBasedType([self::Z => [self::R1]], available: false);

        static::assertSame([], $this->candidates(new StaticCoPurchaseSource([]), [self::A], 6)->getIds());
        static::assertSame([], $this->ruleBased->calls);
    }

    public function testUsesOnlyTheFirstSources(): void
    {
        $sources = [];
        for ($i = 0; $i < 12; ++$i) {
            $sources[] = \sprintf('0190f00000000000000000000000%04d', $i);
        }
        $source = new StaticCoPurchaseSource([]);

        $this->candidates($source, $sources, 6);

        static::assertSame(\array_slice($sources, 0, AlsoBoughtType::MAX_SOURCES), $source->calls[0]['productIds']);
        static::assertCount(AlsoBoughtType::MAX_SOURCES, $this->assignments->asked);
        static::assertCount(1, $this->assignments->batches, 'one batched lookup');
    }

    public function testWithoutSourcesNothingIsAsked(): void
    {
        $source = new StaticCoPurchaseSource([self::A => [self::B => 5]]);

        $candidates = $this->type($source)->getCandidates(new RecommendationRequest(self::X, 'cart'), $this->setupEntity(self::X, 'alsoBought'), 6, $this->context);

        static::assertTrue($candidates->isEmpty());
        static::assertSame([], $source->calls);
    }

    /**
     * @param list<string> $sourceIds
     */
    private function candidates(StaticCoPurchaseSource $source, array $sourceIds, int $limit): Candidates
    {
        $request = (new RecommendationRequest(self::X, 'mn-recommendations'))->withSourceProductIds($sourceIds);

        return $this->type($source)->getCandidates($request, $this->setupEntity(self::X, 'alsoBought'), $limit, $this->context);
    }

    private function type(StaticCoPurchaseSource $source): AlsoBoughtType
    {
        $setups = [
            self::X => $this->setupEntity(self::X, 'alsoBought'),
            self::Y => $this->setupEntity(self::Y, 'ruleBased', false),
            self::Z => $this->setupEntity(self::Z, 'ruleBased'),
            self::W => $this->setupEntity(self::W, 'ruleBased'),
        ];
        $setupLoader = $this->createMock(SetupLoader::class);
        $setupLoader->method('loadMany')->willReturnCallback(function (array $ids) use ($setups): SetupCollection {
            $this->setupLoads[] = array_values($ids);
            $collection = new SetupCollection();
            foreach ($ids as $id) {
                if (isset($setups[$id])) {
                    $collection->add($setups[$id]);
                }
            }

            return $collection;
        });
        $ruleBased = $this->ruleBased;

        return new AlsoBoughtType($source, new AssignmentResolver($this->assignments), $setupLoader, static fn (): TypeRegistry => new TypeRegistry([$ruleBased]));
    }

    private function setupEntity(string $id, string $type, bool $active = true): SetupEntity
    {
        $setup = new SetupEntity();
        $setup->setId($id);
        $setup->setName($id);
        $setup->setType($type);
        $setup->setActive($active);
        $setup->setMaxProducts(6);
        $setup->setExcludeOutOfStock(false);
        $setup->setExcludeInCart(false);

        return $setup;
    }
}
