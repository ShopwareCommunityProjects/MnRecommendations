<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RuleBased;

use Mn\Recommendations\Type\RuleBased\Rule\PriceRangeRule;
use Mn\Recommendations\Type\RuleBased\Rule\SameCategoryRule;
use Mn\Recommendations\Type\RuleBased\Rule\SameManufacturerRule;
use Mn\Recommendations\Type\RuleBased\Rule\SameTagRule;
use Mn\Recommendations\Type\RuleBased\Rule\SharedPropertyRule;
use Mn\Recommendations\Type\RuleBased\RuleConfig;
use Mn\Recommendations\Type\RuleBased\RuleSet;
use Mn\Recommendations\Type\RuleBased\SourceProduct;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;

/**
 * Each rule builds the expected DAL filter on its own, and rules combine with AND (R9).
 */
class RulesTest extends TestCase
{
    private const CATEGORY = '11111111111111111111111111111111';
    private const MANUFACTURER = '22222222222222222222222222222222';
    private const TAG_A = '33333333333333333333333333333333';
    private const TAG_B = '44444444444444444444444444444444';
    private const COLOUR = '55555555555555555555555555555555';
    private const RED = '66666666666666666666666666666666';
    private const MATERIAL = '77777777777777777777777777777777';
    private const COTTON = '88888888888888888888888888888888';

    public function testSameCategory(): void
    {
        static::assertEquals(new EqualsFilter('product.categoriesRo.id', self::CATEGORY), (new SameCategoryRule())->filter($this->source()));
        static::assertNull((new SameCategoryRule())->filter(new SourceProduct('p', 100.0)), 'no main category: nothing matches');
    }

    public function testSameManufacturer(): void
    {
        static::assertEquals(new EqualsFilter('product.manufacturerId', self::MANUFACTURER), (new SameManufacturerRule())->filter($this->source()));
        static::assertNull((new SameManufacturerRule())->filter(new SourceProduct('p', 100.0)));
    }

    public function testSharedPropertyUsesOnlyTheChosenGroup(): void
    {
        $expected = new MultiFilter(MultiFilter::CONNECTION_OR, [
            new EqualsAnyFilter('product.optionIds', [self::RED]),
            new EqualsAnyFilter('product.propertyIds', [self::RED]),
        ]);
        static::assertEquals($expected, (new SharedPropertyRule(strtoupper(self::COLOUR)))->filter($this->source()));
        static::assertNull((new SharedPropertyRule('99999999999999999999999999999999'))->filter($this->source()), 'source has no value in the group');
    }

    public function testSameTag(): void
    {
        static::assertEquals(new EqualsAnyFilter('product.tagIds', [self::TAG_A, self::TAG_B]), (new SameTagRule())->filter($this->source()));
        static::assertNull((new SameTagRule())->filter(new SourceProduct('p', 100.0)));
    }

    public function testPriceRangeIsRelativeToTheSourcesCalculatedPrice(): void
    {
        $source = $this->source();

        static::assertEquals(
            new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 80.0, RangeFilter::LTE => 120.0]),
            (new PriceRangeRule(RuleConfig::PRICE_RANGE, 20, 20))->filter($source),
            '±20 % of 100',
        );
        static::assertEquals(
            new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 89.99, RangeFilter::LTE => 99.99]),
            (new PriceRangeRule(RuleConfig::PRICE_RANGE, 10, 0))->filter(new SourceProduct('p', 99.99)),
            '-10 % / +0 % of 99.99, rounded to cents',
        );
        static::assertEquals(
            new RangeFilter('product.cheapestPrice', [RangeFilter::LT => 100.0]),
            (new PriceRangeRule(RuleConfig::PRICE_CHEAPER_ONLY))->filter($source),
        );
        static::assertEquals(
            new RangeFilter('product.cheapestPrice', [RangeFilter::GT => 100.0]),
            (new PriceRangeRule(RuleConfig::PRICE_MORE_EXPENSIVE_ONLY))->filter($source),
        );
    }

    public function testRulesCombineWithAnd(): void
    {
        $rules = new RuleSet([new SameManufacturerRule(), new PriceRangeRule(RuleConfig::PRICE_RANGE, 20, 20), new SameTagRule()]);

        static::assertEquals(new MultiFilter(MultiFilter::CONNECTION_AND, [
            new EqualsFilter('product.manufacturerId', self::MANUFACTURER),
            new RangeFilter('product.cheapestPrice', [RangeFilter::GTE => 80.0, RangeFilter::LTE => 120.0]),
            new EqualsAnyFilter('product.tagIds', [self::TAG_A, self::TAG_B]),
        ]), $rules->filter($this->source()));

        // one rule that can't match makes the whole set match nothing
        $withoutTags = new SourceProduct('p', 100.0, self::CATEGORY, self::MANUFACTURER);
        static::assertNull($rules->filter($withoutTags));
        static::assertNull((new RuleSet([]))->filter($this->source()));
    }

    public function testRuleSetNamesWhatTheSourcesNeed(): void
    {
        $rules = new RuleSet([new SharedPropertyRule(self::COLOUR), new SharedPropertyRule(self::MATERIAL), new SameTagRule()]);
        static::assertSame([self::COLOUR, self::MATERIAL], $rules->propertyGroupIds());
        static::assertFalse($rules->needsMainCategory());
        static::assertTrue((new RuleSet([new SameCategoryRule()]))->needsMainCategory());
    }

    private function source(): SourceProduct
    {
        return new SourceProduct(
            id: 'p',
            price: 100.0,
            mainCategoryId: self::CATEGORY,
            manufacturerId: self::MANUFACTURER,
            tagIds: [self::TAG_A, self::TAG_B],
            optionIdsByGroup: [self::COLOUR => [self::RED], self::MATERIAL => [self::COTTON]],
        );
    }
}
