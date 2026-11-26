<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\OpenSearch;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * R3 (FEAT-0009): with an up-to-date index, rule-based recommendations through OpenSearch are the
 * same products in the same order as through the database.
 *
 * Every case runs the pipeline twice with the same setup, sources and shopper: once as the shop
 * runs it (core searches products in OpenSearch), once inside withCoreSearchOff(), today's MySQL
 * path and the reference (LRN-0007). It does so for the element (RecommendationService::recommend())
 * and, where a cart placement can express the case, for recommendForPlacement('cart', …). Every run
 * has the recorder control: at least one rule-based candidate search served by OpenSearch "on",
 * none "off". Each case also asserts the precondition that makes it meaningful (a subcategory
 * product is found, the excluded family is found without the exclusion, …), so it can fail.
 *
 * R3 parity as accepted by the owner (architecture.md, question 1): exact wherever the sort keys
 * differ. The catalogue gives every display group distinct sales, except the tie cases. Three
 * differences are accepted and pinned as named cases (testTieException*), so a change in core
 * becomes visible:
 *   (a) equally selling variant products: OpenSearch orders them by the lower of the best seller's
 *       and the parent's number, MySQL by the group's lowest own number;
 *   (b) numbers differing only in punctuation or non-ASCII letters: OpenSearch compares lowercase
 *       bytes, MySQL utf8mb4_unicode_ci;
 *   (c) the variant representing a product with variants: the best seller on OpenSearch, an
 *       undefined row on MySQL. Because of (c), every exact case compares variants by their
 *       family (display group); which variant MySQL picks isn't part of parity.
 * Known non-parity, not tested: contexts with locked rules and more than 100 rule ids (core never
 * locks rules; the candidate search can't narrow them, T1).
 *
 * The shopper is a logged-in customer of an own customer group whose rule gives the source (and
 * one candidate) a group price, with up to 30 of the shop's rules in the context; the price rule
 * also runs in a full cart of three sources with more than 100 rule ids (LRN-0009).
 *
 * Variant rules: in the property and AND cases only V1 of family V is red, while its best seller
 * V2 is blue. These cases assert that every variant shown has the option, so a filter matched only
 * at family level and collapsed to the best seller can't hide behind exception (c).
 *
 * Catalogue (own categories, manufacturers, property group, tags, customer group, rule and
 * customer; created once per class, removed with its index documents in tearDownAfterClass):
 *
 *   name    manufacturer  category  price (group)  colour       tag  sales
 *   SOURCE  M             ROOT      100 (80)       red          T1     1
 *   A       M             ROOT      130 (90)       red          T1    50
 *   B       M             SUB       110            red          T1    40
 *   C       M             SUB        64            blue         T2    30
 *   D       M             OTHER      96            red          -     20
 *   E       M             ROOT      150            blue         T1    60
 *   G       M             ROOT       60            red          T1    10
 *   OOS     M             ROOT      100            red          T1    55  (stock 0)
 *   V1-V3   M             ROOT       95            red/blue/blue options, T1, sales 35/45/25 (family V;
 *                                                  its best seller V2 is not red)
 *   W1-W2   M             OTHER     200            red/blue options, sales 15/12 (family W)
 *   F       N             ROOT      100            red          T1    70
 *   N2, N3  N             OTHER     100            -            -     65, 5
 *   BULK01-BULK30  B (no category), 100, sales 101-130
 * SUB is a subcategory of ROOT. Tie data (own manufacturers, no category, price 100):
 *   TA: families X (X1 "TA-X-1" sales 5, X2 "TA-A-2" 0, parent "TA-X-P") and Y (Y1 "TA-M-1" 5,
 *       Y2 "TA-M-2" 0, parent "TA-M-P");
 *   TB: "TB-Q-1" and "TB-Q_1", sales 7 each;  TC: "TC-Q-é" and "TC-Q-f", sales 7 each;
 *   TD: family Z (Z1 sales 3, Z2 9, Z3 1).
 *
 * @internal
 */
class RuleBasedParityTest extends OpenSearchTestCase
{
    private const PLACEMENT = 'cart';

    private const ELEMENT = 'mn-recommendations';

    /** @var array<string, string> name => id (products and the other catalogue entities) */
    private static array $ids = [];

    /** @var array<string, string> product name => product number */
    private static array $numbers = [];

    /** @var array<string, int> product name => sales */
    private static array $sales = [];

    /** @var array<string, string> variant name => family (parent) name */
    private static array $families = [];

    /** @var list<array{string, string}> entity and id, deleted in reverse order after the class */
    private static array $catalogue = [];

    /** @var list<string> product ids of the catalogue (for the index check) */
    private static array $productIds = [];

    /** @var list<string> setup ids of the test */
    private array $setups = [];

    /** @var list<array<string, mixed>>|null the cart placement's rows, kept aside during the test */
    private ?array $keptPlacementRows = null;

    /** @var list<list<string>> the candidate lists OpenSearch returned in the last "on" run */
    private array $lastServed = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::createCatalogue();
        // a new request: the price rule ids (memoized per request) include the catalogue's rule
        static::resetRequestState();
        $this->keepPlacementRows();
    }

    protected function tearDown(): void
    {
        try {
            try {
                $this->restorePlacementRows();
            } finally {
                if ($this->setups !== []) {
                    static::repository('mn_recommendation_setup')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->setups), static::adminContext());
                }
                $this->setups = [];
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function tearDownAfterClass(): void
    {
        try {
            self::removeCatalogue();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    public function testSameCategoryIncludingASubcategory(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameCategory']]), ['SOURCE']);

        $reference = self::names($runs[self::ELEMENT][1]);
        static::assertContains('B', $reference, 'a product of the subcategory is found');
        static::assertContains('C', $reference, 'a product of the subcategory is found');
        static::assertNotContains('D', $reference, 'a product of another category is not');
        $this->assertParity($runs);
    }

    public function testSameManufacturer(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer']]), ['SOURCE']);

        $reference = self::names($runs[self::ELEMENT][1]);
        static::assertContains('D', $reference);
        static::assertNotContains('F', $reference, 'another manufacturer\'s product is not found');
        $this->assertParity($runs);
    }

    public function testSharedPropertyAsPropertyAndAsVariantOption(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sharedProperty', 'propertyGroupId' => self::$ids['COLOUR']]]), ['SOURCE']);

        $reference = self::names($runs[self::ELEMENT][1]);
        static::assertContains('A', $reference, 'a product with the property is found');
        static::assertContains('V1', $reference, 'a variant with the option is found');
        static::assertNotContains('C', $reference, 'a product with another colour is not');
        // V's best seller (V2) is blue: the family must be represented by its red variant
        foreach ($runs as $entry => [$on]) {
            static::assertContains('V1', self::names($on), $entry . ': OpenSearch shows the matching variant, not the family\'s best seller');
        }
        $this->assertParity($runs, variantOption: 'RED');
    }

    public function testPriceRangeWithACustomerGroupPriceOnTheSource(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer'], self::priceRange()]), ['SOURCE']);

        $reference = self::names($runs[self::ELEMENT][1]);
        // the source's group price is 80 (range 64–96); with its list price 100 (80–120) C wouldn't match
        static::assertContains('C', $reference, 'the range follows the source\'s group price');
        static::assertContains('A', $reference, 'a candidate matches through its own group price');
        static::assertNotContains('B', $reference);
        $this->assertParity($runs);
    }

    public function testCheaperOnly(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'cheaperOnly']]), ['SOURCE']);

        static::assertSame(['C', 'G'], self::names($runs[self::ELEMENT][1]));
        $this->assertParity($runs);
    }

    public function testMoreExpensiveOnly(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'moreExpensiveOnly']]), ['SOURCE']);

        $reference = self::names($runs[self::ELEMENT][1]);
        static::assertContains('A', $reference);
        static::assertContains('W', self::displayGroups($runs[self::ELEMENT][1]), 'the family at 200 is found');
        static::assertNotContains('C', $reference);
        static::assertNotContains('G', $reference);
        $this->assertParity($runs);
    }

    public function testACandidatePricedExactlyAtTheBounds(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer'], self::priceRange()]), ['SOURCE']);

        foreach ($runs as $entry => [, $reference]) {
            $names = self::names($reference);
            static::assertContains('C', $names, $entry . ': 64 = the lower bound of 80 −20 % is included');
            static::assertContains('D', $names, $entry . ': 96 = the upper bound of 80 +20 % is included');
            static::assertNotContains('G', $names, $entry . ': 60 is below');
        }
        $this->assertParity($runs);
    }

    /**
     * The context has more than 100 rule ids, the price rule behind position 100: core's database
     * search ignores it (dal.max_rule_prices), OpenSearch's price script would use it if the
     * candidate search didn't narrow the rule ids on both paths.
     */
    public function testMoreThan100RulesWithThePriceRuleBehindPosition100(): void
    {
        $max = static::container()->getParameter('shopware.dal.max_rule_prices');
        static::assertIsInt($max);
        $setupId = $this->createSetup([['type' => 'sameManufacturer'], self::priceRange()]);
        $others = self::otherRuleIds($max);

        // precondition: with the price rule first, A (130, group price 90) is in range
        $first = $this->customerContext([self::$ids['RULE'], ...$others]);
        $priceRuleFirst = self::names(static::withCoreSearchOff(fn (): array => $this->elementIds($setupId, ['SOURCE'], $first)));
        static::assertContains('A', $priceRuleFirst, 'the group price counts when the rule is within the first ' . $max);

        $context = $this->customerContext([...$others, self::$ids['RULE']]);
        static::assertGreaterThan(100, \count($context->getRuleIds()));
        $runs = $this->bothEngines($setupId, ['SOURCE'], $context);

        static::assertNotContains('A', self::names($runs[self::ELEMENT][1]), 'behind position ' . $max . ' the group price is ignored');
        static::assertNotSame([], $runs[self::ELEMENT][1]);
        $this->assertParity($runs);
    }

    public function testSameTag(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameTag']]), ['SOURCE']);

        $reference = self::names($runs[self::ELEMENT][1]);
        static::assertContains('F', $reference, 'the tag is shared across manufacturers');
        static::assertNotContains('C', $reference, 'another tag is not');
        $this->assertParity($runs);
    }

    public function testAllFiveRulesCombined(): void
    {
        $runs = $this->bothEngines($this->createSetup([
            ['type' => 'sameCategory'],
            ['type' => 'sameManufacturer'],
            ['type' => 'sharedProperty', 'propertyGroupId' => self::$ids['COLOUR']],
            self::priceRange(),
            ['type' => 'sameTag'],
        ]), ['SOURCE']);

        static::assertSame(['A', 'V'], self::displayGroups($runs[self::ELEMENT][1]), 'only A and the red variant of V match all five rules');
        foreach ($runs as $entry => [$on]) {
            static::assertSame(['A', 'V1'], self::names($on), $entry . ': OpenSearch shows the matching variant, not the family\'s best seller');
        }
        $this->assertParity($runs, variantOption: 'RED');
    }

    public function testACartWithThreeSourcesInterleaves(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer']]), ['SOURCE', 'F', 'BULK01']);

        $reference = self::names($runs[self::PLACEMENT][1]);
        // round-robin: the best of each source's list first
        static::assertSame(['E', 'N2', 'BULK30'], \array_slice($reference, 0, 3));
        $this->assertParity($runs);
    }

    /**
     * The price cases in a full cart (LRN-0009): three sources as line items (one a variant), the
     * logged-in group customer with more than 100 rule ids (the group rule first, so it counts),
     * each source's range from its own shopper price.
     */
    public function testPriceRangeInACartWithSeveralSourcesAndMoreThan100Rules(): void
    {
        $max = static::container()->getParameter('shopware.dal.max_rule_prices');
        static::assertIsInt($max);
        $context = $this->customerContext([self::$ids['RULE'], ...self::otherRuleIds($max)]);
        static::assertGreaterThan(100, \count($context->getRuleIds()));
        $cart = new Cart($context->getToken());
        foreach (['SOURCE', 'A', 'V2'] as $name) {
            $lineItem = new LineItem(self::$ids[$name], LineItem::PRODUCT_LINE_ITEM_TYPE, self::$ids[$name]);
            if (isset(self::$families[$name])) {
                $lineItem->setPayloadValue('parentId', self::$ids[self::$families[$name]]);
            }
            $cart->add($lineItem);
        }

        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer'], self::priceRange()]), ['SOURCE', 'A', 'V2'], $context, cart: $cart);

        foreach ($runs as $entry => [, $reference]) {
            $names = self::names($reference);
            // SOURCE 80 (group price): 64–96; A 90 (group price): 72–108; V2 95: 76–114
            static::assertContains('C', $names, $entry . ': SOURCE\'s range follows its group price');
            static::assertNotContains('E', $names, $entry . ': A\'s range follows its group price (its list price 130 would find E at 150)');
            static::assertSame(['C', 'OOS', 'D', 'B'], $names, $entry . ': the three ranges interleaved');
        }
        $this->assertParity($runs);
    }

    public function testExclusionOfTheSourceVariantFamily(): void
    {
        $setupId = $this->createSetup([['type' => 'sameManufacturer']]);
        static::assertContains('V', self::displayGroups(static::withCoreSearchOff(fn (): array => $this->elementIds($setupId, ['SOURCE'], $this->customerContext()))), 'precondition: V is a candidate of another source');

        $runs = $this->bothEngines($setupId, ['V2']);

        static::assertNotContains('V', self::displayGroups($runs[self::ELEMENT][1]), 'a variant source excludes its family');
        $this->assertParity($runs);
    }

    public function testExclusionOfTheCurrentProductVariantFamily(): void
    {
        $setupId = $this->createSetup([['type' => 'sameManufacturer']]);
        static::assertContains('W', self::displayGroups(static::withCoreSearchOff(fn (): array => $this->elementIds($setupId, ['V2'], $this->customerContext()))), 'precondition: W is a candidate of V2');

        // only the element has a current product
        $runs = $this->bothEngines($setupId, ['V2'], current: 'W1', placement: false);

        static::assertNotContains('W', self::displayGroups($runs[self::ELEMENT][1]), 'the current variant excludes its family');
        $this->assertParity($runs);
    }

    public function testExclusionOfProductsInTheCart(): void
    {
        $setupId = $this->createSetup([['type' => 'sameManufacturer']], excludeInCart: true);
        $context = $this->customerContext();
        static::assertContains('W', self::displayGroups(static::withCoreSearchOff(fn (): array => $this->elementIds($setupId, ['V2'], $context, cart: new Cart($context->getToken())))), 'precondition: W is a candidate with an empty cart');

        $cart = new Cart($context->getToken());
        $lineItem = new LineItem(self::$ids['W1'], LineItem::PRODUCT_LINE_ITEM_TYPE, self::$ids['W1']);
        $lineItem->setPayloadValue('parentId', self::$ids['W']);
        $cart->add($lineItem);
        $runs = $this->bothEngines($setupId, ['V2'], $context, cart: $cart);

        static::assertNotContains('W', self::displayGroups($runs[self::ELEMENT][1]), 'a variant in the cart excludes its family');
        $this->assertParity($runs);
    }

    public function testExclusionOfOutOfStockProducts(): void
    {
        $without = $this->createSetup([['type' => 'sameManufacturer']]);
        static::assertContains('OOS', self::names(static::withCoreSearchOff(fn (): array => $this->elementIds($without, ['V2'], $this->customerContext()))), 'precondition: OOS is shown without the exclusion');

        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer']], excludeOutOfStock: true), ['V2']);

        static::assertNotContains('OOS', self::names($runs[self::ELEMENT][1]));
        $this->assertParity($runs);
    }

    public function testMaxProducts(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer']], maxProducts: 3), ['BULK01']);

        static::assertSame(['BULK30', 'BULK29', 'BULK28'], self::names($runs[self::ELEMENT][1]));
        // 29 products match; the candidate search is cut at the pipeline's limit (24) on OpenSearch too
        static::assertSame([RecommendationService::MIN_CANDIDATES], array_map('count', $this->lastServed), 'OpenSearch returned exactly the limit');
        $this->assertParity($runs);
    }

    /**
     * Exception (a): equally selling variant products. OpenSearch orders the groups by the lower of
     * the best seller's and the parent's number (TA-M-1 before TA-X-1), MySQL by the group's lowest
     * own number (TA-A-2 before TA-M-1).
     */
    public function testTieExceptionAEquallySellingVariantProducts(): void
    {
        static::assertSame(self::$sales['X1'], self::$sales['Y1'], 'the groups tie');
        $documented = self::sortByLowercaseBytes([
            'X' => min(mb_strtolower(self::$numbers['X1']), mb_strtolower(self::$numbers['X'])),
            'Y' => min(mb_strtolower(self::$numbers['Y1']), mb_strtolower(self::$numbers['Y'])),
        ]);

        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer']]), ['TA-SRC']);

        foreach ($runs as $entry => [$on, $off]) {
            static::assertSame($documented, self::displayGroups($on), $entry . ': OpenSearch follows the documented order');
            static::assertEqualsCanonicalizing(self::displayGroups($off), self::displayGroups($on), $entry . ': the same groups');
            static::assertNotSame(self::displayGroups($off), self::displayGroups($on), $entry . ': the data triggers the documented difference');
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function differentlyCollatedNumbers(): iterable
    {
        yield 'punctuation' => ['TB-SRC', ['TB1', 'TB2']];
        yield 'non-ASCII letter' => ['TC-SRC', ['TC1', 'TC2']];
    }

    /**
     * Exception (b): numbers differing only in punctuation ("-" vs "_") or a non-ASCII letter
     * ("é" vs "f"): OpenSearch orders by lowercase bytes, MySQL by utf8mb4_unicode_ci.
     *
     * @param list<string> $products
     */
    #[DataProvider('differentlyCollatedNumbers')]
    public function testTieExceptionBNumbersWithPunctuationOrNonAsciiLetters(string $source, array $products): void
    {
        static::assertSame(self::$sales[$products[0]], self::$sales[$products[1]], 'the products tie');
        $documented = self::sortByLowercaseBytes(array_combine($products, array_map(static fn (string $name): string => mb_strtolower(self::$numbers[$name]), $products)));

        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer']]), [$source]);

        foreach ($runs as $entry => [$on, $off]) {
            static::assertSame($documented, self::names($on), $entry . ': OpenSearch follows the documented order');
            static::assertSame(array_reverse($documented), self::names($off), $entry . ': the data triggers the documented difference');
        }
    }

    /**
     * Exception (c): the variant representing a product with variants is its best seller on
     * OpenSearch (Z2); MySQL's choice is undefined (any member of the family).
     */
    public function testTieExceptionCTheRepresentativeOfAVariantFamily(): void
    {
        $runs = $this->bothEngines($this->createSetup([['type' => 'sameManufacturer']]), ['TD-SRC']);

        foreach ($runs as $entry => [$on, $off]) {
            static::assertSame(['Z2'], self::names($on), $entry . ': OpenSearch shows the best-selling variant');
            static::assertSame(['Z'], self::displayGroups($off), $entry . ': MySQL shows a variant of the same family');
        }
    }

    /**
     * Runs the case once as the shop does (OpenSearch) and once inside withCoreSearchOff() (MySQL),
     * for the element and, with $placement, the cart placement. Asserts the recorder control.
     *
     * @param list<string> $sources product names
     *
     * @return array<string, array{list<string>, list<string>}> entry point => [ids on, ids off]
     */
    private function bothEngines(string $setupId, array $sources, ?SalesChannelContext $context = null, ?string $current = null, ?Cart $cart = null, bool $placement = true): array
    {
        $context ??= $this->customerContext();
        $runs = [
            self::ELEMENT => fn (): array => $this->elementIds($setupId, $sources, $context, $current, $cart),
        ];
        if ($placement) {
            $this->setPlacementRow($setupId);
            $runs[self::PLACEMENT] = fn (): array => $this->placementIds($sources, $context, $cart ?? new Cart($context->getToken()));
        }

        $result = [];
        $served = [];
        foreach ($runs as $entry => $run) {
            $recorder = $this->recorder();

            self::newRequest();
            $recorder->reset();
            $on = $run();
            static::assertGreaterThanOrEqual(1, $recorder->count(), $entry . ': OpenSearch served the candidate search "on"');
            $served = $recorder->searches();

            self::newRequest();
            $recorder->reset();
            $off = static::withCoreSearchOff($run);
            static::assertSame(0, $recorder->count(), $entry . ': OpenSearch served no candidate search "off"');

            $result[$entry] = [$on, $off];
            if ($entry === self::ELEMENT) {
                $this->lastServed = $served;
            }
        }

        return $result;
    }

    /**
     * Same products in the same order, variants compared by family (exception (c)). With
     * $variantOption (a case filtering on a variant option), every variant shown on either side
     * must have that option: a filter matched only at family level and collapsed to another
     * variant would otherwise pass as exception (c).
     *
     * @param array<string, array{list<string>, list<string>}> $runs
     */
    private function assertParity(array $runs, ?string $variantOption = null): void
    {
        foreach ($runs as $entry => [$on, $off]) {
            static::assertNotSame([], $off, $entry . ': the reference finds products');
            static::assertSame(self::displayGroups($off), self::displayGroups($on), $entry . ': the same products in the same order on OpenSearch and MySQL');
            if ($variantOption === null) {
                continue;
            }
            foreach (['on' => $on, 'off' => $off] as $side => $ids) {
                foreach (self::names($ids) as $name) {
                    if (isset(self::$families[$name])) {
                        static::assertSame($variantOption, self::variantOption($name), $entry . ' ' . $side . ': variant ' . $name . ' matches the case\'s option');
                    }
                }
            }
        }
    }

    /**
     * @param list<string> $sources product names
     *
     * @return list<string>
     */
    private function elementIds(string $setupId, array $sources, SalesChannelContext $context, ?string $current = null, ?Cart $cart = null): array
    {
        $sourceIds = array_map(static fn (string $name): string => self::$ids[$name], $sources);
        $currentId = $current !== null ? self::$ids[$current] : (\count($sourceIds) === 1 ? $sourceIds[0] : null);
        $request = (new RecommendationRequest($setupId, self::ELEMENT))
            ->withSourceProductIds($sourceIds)
            ->withCurrentProductId($currentId)
            ->withCart($cart);

        return self::productIds(static::service(RecommendationService::class)->recommend($request, $context));
    }

    /**
     * @param list<string> $sources product names
     *
     * @return list<string>
     */
    private function placementIds(array $sources, SalesChannelContext $context, Cart $cart): array
    {
        $sourceIds = array_map(static fn (string $name): string => self::$ids[$name], $sources);

        return self::productIds(static::service(RecommendationService::class)->recommendForPlacement(self::PLACEMENT, $sourceIds, $context, $cart));
    }

    /**
     * @return list<string>
     */
    private static function productIds(RecommendationResult $result): array
    {
        return array_values(array_map('strval', $result->getProducts()->getIds()));
    }

    /**
     * A new request: the services tagged kernel.reset (the plugin's breaker and memos) are reset.
     */
    private static function newRequest(): void
    {
        static::resetRequestState();
        static::service(SetupLoader::class)->reset();
    }

    /**
     * Names for ids (unknown ids stay as they are).
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function names(array $ids): array
    {
        $names = array_flip(self::$ids);

        return array_map(static fn (string $id): string => $names[$id] ?? $id, $ids);
    }

    /**
     * Names with every variant replaced by its family (the display group): exception (c).
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function displayGroups(array $ids): array
    {
        return array_map(static fn (string $name): string => self::$families[$name] ?? $name, self::names($ids));
    }

    /**
     * @param array<string, string> $keys name => sort key
     *
     * @return list<string> the names, by their key's bytes (OpenSearch's keyword order)
     */
    private static function sortByLowercaseBytes(array $keys): array
    {
        uasort($keys, static fn (string $a, string $b): int => strcmp($a, $b));

        return array_map('strval', array_keys($keys));
    }

    /**
     * @return array<string, mixed>
     */
    private static function priceRange(): array
    {
        return ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 20];
    }

    /**
     * The logged-in customer of the catalogue's group, with up to 30 of the shop's rules and the
     * group rule (or the given rule ids, in this order).
     *
     * @param list<string>|null $ruleIds
     */
    private function customerContext(?array $ruleIds = null): SalesChannelContext
    {
        $context = static::service(SalesChannelContextFactory::class)->create(Uuid::randomHex(), static::salesChannelId(), [
            SalesChannelContextService::CUSTOMER_ID => self::$ids['CUSTOMER'],
        ]);
        static::assertSame(self::$ids['GROUP'], $context->getCurrentCustomerGroup()->getId());
        $context->setRuleIds($ruleIds ?? [...self::shopRuleIds(30), self::$ids['RULE']]);

        return $context;
    }

    /**
     * @return list<string> up to $count rule ids of the shop (not the catalogue's)
     */
    private static function shopRuleIds(int $count): array
    {
        $ids = static::connection()->fetchFirstColumn('SELECT LOWER(HEX(id)) FROM rule WHERE id <> :own ORDER BY id LIMIT ' . $count, ['own' => Uuid::fromHexToBytes(self::$ids['RULE'])]);

        return array_values(array_map('strval', $ids));
    }

    /**
     * $count rule ids without the catalogue's rule: the shop's own rules, padded with random ids
     * (the DAL only uses them as keys of the cheapest-price accessor).
     *
     * @return list<string>
     */
    private static function otherRuleIds(int $count): array
    {
        $ids = self::shopRuleIds($count);
        while (\count($ids) < $count) {
            $ids[] = Uuid::randomHex();
        }

        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function createSetup(array $rules, int $maxProducts = 20, bool $excludeInCart = false, bool $excludeOutOfStock = false): string
    {
        $id = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $id,
            'name' => 'MN-REC IT OpenSearch parity',
            'type' => RuleBasedType::NAME,
            'config' => ['v' => 1, 'rules' => $rules],
            'maxProducts' => $maxProducts,
            'excludeInCart' => $excludeInCart,
            'excludeOutOfStock' => $excludeOutOfStock,
            'active' => true,
        ]], static::adminContext());
        $this->setups[] = $id;

        return $id;
    }

    /**
     * Keeps the cart placement's rows of the sales channel aside (restored in tearDown()).
     */
    private function keepPlacementRows(): void
    {
        $this->keptPlacementRows = static::connection()->fetchAllAssociative(
            'SELECT * FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
            ['placement' => self::PLACEMENT, 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        $this->deletePlacementRows();
    }

    private function setPlacementRow(string $setupId): void
    {
        $this->deletePlacementRows();
        static::repository('mn_recommendation_placement_setting')->create([[
            'id' => Uuid::randomHex(),
            'placement' => self::PLACEMENT,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $setupId,
            'active' => true,
        ]], static::adminContext());
    }

    private function deletePlacementRows(): void
    {
        $ids = static::connection()->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
            ['placement' => self::PLACEMENT, 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        if ($ids !== []) {
            static::repository('mn_recommendation_placement_setting')->delete(array_map(static fn (mixed $id): array => ['id' => (string) $id], $ids), static::adminContext());
        }
    }

    private function restorePlacementRows(): void
    {
        $rows = $this->keptPlacementRows;
        if ($rows === null) {
            return;
        }
        $this->deletePlacementRows();
        foreach ($rows as $row) {
            $setupId = $row['setup_id'] ?? null;
            $setupExists = \is_string($setupId) && static::connection()->fetchOne('SELECT 1 FROM mn_recommendation_setup WHERE id = :id', ['id' => $setupId]) !== false;
            $boxSettings = \is_string($row['box_settings'] ?? null) && $row['box_settings'] !== '' ? json_decode($row['box_settings'], true, 512, \JSON_THROW_ON_ERROR) : null;
            static::repository('mn_recommendation_placement_setting')->upsert([[
                'id' => Uuid::fromBytesToHex((string) $row['id']),
                'placement' => (string) $row['placement'],
                'salesChannelId' => Uuid::fromBytesToHex((string) $row['sales_channel_id']),
                'setupId' => $setupExists ? Uuid::fromBytesToHex((string) $setupId) : null,
                'active' => (bool) $row['active'],
                'boxSettings' => \is_array($boxSettings) ? $boxSettings : null,
            ]], static::adminContext());
        }
        $this->keptPlacementRows = null;
    }

    private static function createCatalogue(): void
    {
        if (self::$ids !== []) {
            return;
        }
        try {
            self::writeCatalogue();
        } catch (\Throwable $exception) {
            self::removeCatalogue();

            throw $exception;
        }
        static::refreshIndex();
        static::assertSame(
            \count(self::$productIds) - \count(array_unique(self::$families)),
            self::indexedDocuments(self::$productIds),
            'every catalogue product except the parents of variants is in the index',
        );
    }

    private static function writeCatalogue(): void
    {
        $context = static::adminContext();
        $run = strtoupper(substr(Uuid::randomHex(), 0, 8));
        $navigationId = static::connection()->fetchOne('SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        $tax = static::connection()->fetchAssociative('SELECT LOWER(HEX(id)) AS id, tax_rate FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($navigationId);
        static::assertIsArray($tax);
        $taxRate = (float) $tax['tax_rate'];

        $create = static function (string $entity, string $name, array $data) use ($context): void {
            $id = Uuid::randomHex();
            static::repository($entity)->create([['id' => $id, ...$data]], $context);
            self::$catalogue[] = [$entity, $id];
            self::$ids[$name] = $id;
        };
        $label = 'MN-REC IT OS parity ' . $run;

        $create('category', 'ROOT', ['parentId' => $navigationId, 'name' => $label . ' root', 'active' => true]);
        $create('category', 'OTHER', ['parentId' => $navigationId, 'name' => $label . ' other', 'active' => true]);
        $create('category', 'SUB', ['parentId' => self::$ids['ROOT'], 'name' => $label . ' sub', 'active' => true]);
        foreach (['M', 'N', 'B', 'TA', 'TB', 'TC', 'TD'] as $manufacturer) {
            $create('product_manufacturer', 'MANUFACTURER_' . $manufacturer, ['name' => $label . ' ' . $manufacturer]);
        }
        $create('property_group', 'COLOUR', ['name' => $label . ' colour']);
        foreach (['RED', 'BLUE'] as $colour) {
            self::$ids[$colour] = Uuid::randomHex();
        }
        static::repository('property_group_option')->create([
            ['id' => self::$ids['RED'], 'groupId' => self::$ids['COLOUR'], 'name' => $label . ' red'],
            ['id' => self::$ids['BLUE'], 'groupId' => self::$ids['COLOUR'], 'name' => $label . ' blue'],
        ], $context);
        $create('tag', 'T1', ['name' => $label . ' T1']);
        $create('tag', 'T2', ['name' => $label . ' T2']);
        $create('customer_group', 'GROUP', ['name' => $label, 'displayGross' => true]);
        $create('rule', 'RULE', [
            'name' => $label,
            'priority' => 1,
            'conditions' => [['type' => CustomerGroupRule::RULE_NAME, 'value' => ['operator' => '=', 'customerGroupIds' => [self::$ids['GROUP']]]]],
        ]);

        $price = static fn (float $gross): array => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / (1 + $taxRate / 100), 4), 'linked' => true]];
        $products = [];
        /**
         * @param array<string, mixed> $extra
         */
        $product = static function (string $name, string $suffix, ?string $manufacturer, ?string $category, float $gross, ?float $groupPrice, ?string $colour, ?string $tag, int $sales, int $stock = 10, array $extra = []) use (&$products, $run, $tax, $price): void {
            self::$ids[$name] = Uuid::randomHex();
            self::$numbers[$name] = 'MN-OSP-' . $run . '-' . $suffix;
            self::$sales[$name] = $sales;
            self::$productIds[] = self::$ids[$name];
            $products[] = [
                'id' => self::$ids[$name],
                'productNumber' => self::$numbers[$name],
                'name' => 'MN-REC IT OS parity ' . $name,
                'stock' => $stock,
                'active' => true,
                'taxId' => $tax['id'],
                'price' => $price($gross),
                'prices' => $groupPrice === null ? [] : [['ruleId' => self::$ids['RULE'], 'quantityStart' => 1, 'price' => $price($groupPrice)]],
                'manufacturerId' => $manufacturer === null ? null : self::$ids['MANUFACTURER_' . $manufacturer],
                'categories' => $category === null ? [] : [['id' => self::$ids[$category]]],
                'properties' => $colour === null ? [] : [['id' => self::$ids[$colour]]],
                'tags' => $tag === null ? [] : [['id' => self::$ids[$tag]]],
                'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
                ...$extra,
            ];
        };
        /**
         * @param list<array{string, string, int}> $variants name, number suffix, sales
         */
        $family = static function (string $name, string $suffix, string $manufacturer, ?string $category, float $gross, ?string $tag, array $variants) use (&$product, $run): void {
            $product($name, $suffix, $manufacturer, $category, $gross, null, null, $tag, 0);
            foreach ($variants as [$variant, $variantSuffix, $sales]) {
                self::$families[$variant] = $name;
                self::$ids[$variant] = Uuid::randomHex();
                self::$numbers[$variant] = 'MN-OSP-' . $run . '-' . $variantSuffix;
                self::$sales[$variant] = $sales;
                self::$productIds[] = self::$ids[$variant];
            }
        };

        $product('SOURCE', 'SOURCE', 'M', 'ROOT', 100.0, 80.0, 'RED', 'T1', 1);
        $product('A', 'A', 'M', 'ROOT', 130.0, 90.0, 'RED', 'T1', 50);
        $product('B', 'B', 'M', 'SUB', 110.0, null, 'RED', 'T1', 40);
        $product('C', 'C', 'M', 'SUB', 64.0, null, 'BLUE', 'T2', 30);
        $product('D', 'D', 'M', 'OTHER', 96.0, null, 'RED', null, 20);
        $product('E', 'E', 'M', 'ROOT', 150.0, null, 'BLUE', 'T1', 60);
        $product('G', 'G', 'M', 'ROOT', 60.0, null, 'RED', 'T1', 10);
        $product('OOS', 'OOS', 'M', 'ROOT', 100.0, null, 'RED', 'T1', 55, 0);
        $product('F', 'F', 'N', 'ROOT', 100.0, null, 'RED', 'T1', 70);
        $product('N2', 'N2', 'N', 'OTHER', 100.0, null, null, null, 65);
        $product('N3', 'N3', 'N', 'OTHER', 100.0, null, null, null, 5);
        for ($i = 1; $i <= 30; ++$i) {
            $product(\sprintf('BULK%02d', $i), \sprintf('BULK%02d', $i), 'B', null, 100.0, null, null, null, 100 + $i);
        }
        $family('V', 'V', 'M', 'ROOT', 95.0, 'T1', [['V1', 'V1', 35], ['V2', 'V2', 45], ['V3', 'V3', 25]]);
        $family('W', 'W', 'M', 'OTHER', 200.0, null, [['W1', 'W1', 15], ['W2', 'W2', 12]]);
        // tie data: numbers chosen so the documented differences show (see the class docblock)
        $product('TA-SRC', 'TA-SRC', 'TA', null, 100.0, null, null, null, 0);
        $family('X', 'TA-X-P', 'TA', null, 100.0, null, [['X1', 'TA-X-1', 5], ['X2', 'TA-A-2', 0]]);
        $family('Y', 'TA-M-P', 'TA', null, 100.0, null, [['Y1', 'TA-M-1', 5], ['Y2', 'TA-M-2', 0]]);
        $product('TB-SRC', 'TB-SRC', 'TB', null, 100.0, null, null, null, 0);
        $product('TB1', 'TB-Q-1', 'TB', null, 100.0, null, null, null, 7);
        $product('TB2', 'TB-Q_1', 'TB', null, 100.0, null, null, null, 7);
        $product('TC-SRC', 'TC-SRC', 'TC', null, 100.0, null, null, null, 0);
        $product('TC1', 'TC-Q-é', 'TC', null, 100.0, null, null, null, 7);
        $product('TC2', 'TC-Q-f', 'TC', null, 100.0, null, null, null, 7);
        $product('TD-SRC', 'TD-SRC', 'TD', null, 100.0, null, null, null, 0);
        $family('Z', 'Z', 'TD', null, 100.0, null, [['Z1', 'Z1', 3], ['Z2', 'Z2', 9], ['Z3', 'Z3', 1]]);

        // the variants, as children of their parents
        $byId = [];
        foreach ($products as $index => $data) {
            $byId[$data['id']] = $index;
        }
        foreach (self::$families as $variant => $parent) {
            $option = self::variantOption($variant);
            $products[$byId[self::$ids[$parent]]]['children'][] = [
                'id' => self::$ids[$variant],
                'productNumber' => self::$numbers[$variant],
                'stock' => 10,
                'options' => $option === null ? [] : [['id' => self::$ids[$option]]],
            ];
        }

        // products and their variants first, so they are deleted before the rule and manufacturers
        $productIds = array_map(static fn (array $data): string => (string) $data['id'], $products);
        static::repository('product')->create($products, $context);
        foreach ($productIds as $id) {
            self::$catalogue[] = ['product', $id];
        }
        // product.sales is write-protected without any allowed scope: core itself writes it with SQL
        // (as the perf seed does). Only the catalogue's own rows; the index follows in reindex().
        foreach (self::$sales as $name => $sales) {
            static::connection()->executeStatement(
                'UPDATE product SET sales = :sales WHERE id = :id AND version_id = :version',
                ['sales' => $sales, 'id' => Uuid::fromHexToBytes(self::$ids[$name]), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            );
        }
        static::reindex(self::$productIds);

        $salutationId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        $countryId = static::connection()->fetchOne('SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        static::assertIsString($salutationId);
        static::assertIsString($countryId);
        $addressId = Uuid::randomHex();
        $customer = [
            'salesChannelId' => static::salesChannelId(),
            'groupId' => self::$ids['GROUP'],
            'customerNumber' => 'MN-OSP-' . $run,
            'salutationId' => $salutationId,
            'firstName' => 'OpenSearch',
            'lastName' => 'Parity',
            'email' => 'mn-recommendations-osp-' . strtolower($run) . '@example.com',
            'password' => 'shopware-ci',
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [['id' => $addressId, 'salutationId' => $salutationId, 'firstName' => 'OpenSearch', 'lastName' => 'Parity', 'street' => 'Teststraße 1', 'zipcode' => '10115', 'city' => 'Berlin', 'countryId' => $countryId]],
        ];
        // older 6.7 releases still require a default payment method on the customer
        if (static::service(CustomerDefinition::class)->getField('defaultPaymentMethodId') !== null) {
            $customer['defaultPaymentMethodId'] = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1');
        }
        $create('customer', 'CUSTOMER', $customer);
    }

    private static function variantOption(string $variant): ?string
    {
        return match ($variant) {
            'V1', 'W1' => 'RED',
            'V2', 'V3', 'W2' => 'BLUE',
            default => null,
        };
    }

    /**
     * Deletes the catalogue (customer first, products before the rule and manufacturers), updates
     * the index for the deleted products and checks that none of their documents is left.
     */
    private static function removeCatalogue(): void
    {
        $productIds = self::$productIds;
        try {
            $errors = [];
            foreach (array_reverse(self::$catalogue) as [$entity, $id]) {
                try {
                    static::repository($entity)->delete([['id' => $id]], static::adminContext());
                } catch (\Throwable $exception) {
                    // the next entity is still deleted; the error is reported below
                    $errors[] = $entity . ' ' . $id . ': ' . $exception->getMessage();
                }
            }
            if ($errors !== []) {
                throw new \RuntimeException('Cleanup of the parity catalogue failed: ' . implode('; ', $errors));
            }
        } finally {
            self::$catalogue = [];
            self::$ids = [];
            self::$numbers = [];
            self::$sales = [];
            self::$families = [];
            self::$productIds = [];
            if ($productIds !== []) {
                static::reindex($productIds);
                $left = self::indexedDocuments($productIds);
                $rows = (int) static::connection()->fetchOne('SELECT COUNT(*) FROM product WHERE id IN (:ids)', ['ids' => Uuid::fromHexToBytesList($productIds)], ['ids' => \Doctrine\DBAL\ArrayParameterType::BINARY]);
                if ($left !== 0 || $rows !== 0) {
                    throw new \RuntimeException(\sprintf('Cleanup left %d index documents and %d product rows of the parity catalogue.', $left, $rows));
                }
            }
        }
    }

    /**
     * @param list<string> $productIds
     */
    private static function indexedDocuments(array $productIds): int
    {
        $response = static::openSearchClient()->count([
            'index' => static::productIndexName(),
            'body' => ['query' => ['ids' => ['values' => array_map('strtolower', $productIds)]]],
        ]);

        return (int) ($response['count'] ?? -1);
    }
}
