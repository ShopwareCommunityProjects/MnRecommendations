<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RuleBased;

use Mn\Recommendations\Type\RuleBased\Rule\PriceRangeRule;
use Mn\Recommendations\Type\RuleBased\Rule\SameCategoryRule;
use Mn\Recommendations\Type\RuleBased\Rule\SameManufacturerRule;
use Mn\Recommendations\Type\RuleBased\Rule\SameTagRule;
use Mn\Recommendations\Type\RuleBased\Rule\SharedPropertyRule;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Type\RuleBased\PriceRuleIds;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Mn\Recommendations\Type\RuleBased\RuleConfig;
use Mn\Recommendations\Type\RuleBased\SourceProductLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;

/**
 * Config v1 of the rule-based type: parsing and validation errors (R9).
 */
class RuleConfigTest extends TestCase
{
    private const GROUP = '0190d1c5b4f17a0e8f3d2c1b0a998877';

    public function testAValidConfigWithAllFiveRulesParses(): void
    {
        $config = ['v' => 1, 'rules' => [
            ['type' => 'sameCategory'],
            ['type' => 'sameManufacturer'],
            ['type' => 'sharedProperty', 'propertyGroupId' => strtoupper(self::GROUP)],
            ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 12.5],
            ['type' => 'sameTag'],
        ]];

        static::assertSame([], RuleConfig::validate($config));
        static::assertSame([], $this->type()->validateConfig($config));

        $rules = RuleConfig::parse($config)?->rules;
        static::assertNotNull($rules);
        static::assertCount(5, $rules);
        static::assertInstanceOf(SameCategoryRule::class, $rules[0]);
        static::assertInstanceOf(SameManufacturerRule::class, $rules[1]);
        static::assertInstanceOf(SharedPropertyRule::class, $rules[2]);
        static::assertSame(self::GROUP, $rules[2]->propertyGroupId);
        static::assertInstanceOf(PriceRangeRule::class, $rules[3]);
        static::assertSame([RuleConfig::PRICE_RANGE, 20.0, 12.5], [$rules[3]->mode, $rules[3]->percentBelow, $rules[3]->percentAbove]);
        static::assertInstanceOf(SameTagRule::class, $rules[4]);
    }

    public function testPriceModesWithoutPercentagesAndSeveralPropertyGroupsAreValid(): void
    {
        foreach (['cheaperOnly', 'moreExpensiveOnly'] as $mode) {
            $config = ['v' => 1, 'rules' => [
                ['type' => 'priceRange', 'mode' => $mode],
                ['type' => 'sharedProperty', 'propertyGroupId' => self::GROUP],
                ['type' => 'sharedProperty', 'propertyGroupId' => '0190d1c5b4f17a0e8f3d2c1b0a998878'],
            ]];
            static::assertSame([], RuleConfig::validate($config), $mode);
            $rule = RuleConfig::parse($config)?->rules[0];
            static::assertInstanceOf(PriceRangeRule::class, $rule);
            static::assertSame($mode, $rule->mode);
        }
    }

    /**
     * @return iterable<string, array{array<mixed>, list<string>}>
     */
    public static function invalidConfigs(): iterable
    {
        $rules = static fn (array ...$rules): array => ['v' => 1, 'rules' => $rules];

        yield 'unknown rule' => [$rules(['type' => 'sameColourish']), [RuleConfig::ERROR_UNKNOWN_RULE]];
        yield 'missing property group' => [$rules(['type' => 'sharedProperty']), [RuleConfig::ERROR_PROPERTY_GROUP_MISSING]];
        yield 'property group not an id' => [$rules(['type' => 'sharedProperty', 'propertyGroupId' => 'colour']), [RuleConfig::ERROR_PROPERTY_GROUP_MISSING]];
        yield 'negative percentage' => [$rules(['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => -5, 'percentAbove' => 20]), [RuleConfig::ERROR_NEGATIVE_PERCENTAGE]];
        yield 'negative percentage above' => [$rules(['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 5, 'percentAbove' => -0.5]), [RuleConfig::ERROR_NEGATIVE_PERCENTAGE]];
        yield 'missing percentage' => [$rules(['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 5]), [RuleConfig::ERROR_PERCENTAGE_MISSING]];
        yield 'percentage as string' => [$rules(['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => '5', 'percentAbove' => 5]), [RuleConfig::ERROR_PERCENTAGE_MISSING]];
        yield 'more than 100 % below' => [$rules(['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 101, 'percentAbove' => 200]), [RuleConfig::ERROR_PERCENTAGE_TOO_HIGH]];
        yield 'unknown price mode' => [$rules(['type' => 'priceRange', 'mode' => 'cheapest']), [RuleConfig::ERROR_INVALID_PRICE_MODE]];
        yield 'duplicate rule' => [$rules(['type' => 'sameTag'], ['type' => 'sameTag']), [RuleConfig::ERROR_DUPLICATE_RULE]];
        yield 'duplicate property group' => [$rules(['type' => 'sharedProperty', 'propertyGroupId' => self::GROUP], ['type' => 'sharedProperty', 'propertyGroupId' => strtoupper(self::GROUP)]), [RuleConfig::ERROR_DUPLICATE_RULE]];
        yield 'rule without type' => [$rules(['mode' => 'range']), [RuleConfig::ERROR_INVALID_RULE]];
        yield 'rule not an object' => [['v' => 1, 'rules' => ['sameTag']], [RuleConfig::ERROR_INVALID_RULE]];
        yield 'no rules' => [['v' => 1, 'rules' => []], [RuleConfig::ERROR_RULES_MISSING]];
        yield 'rules missing' => [['v' => 1], [RuleConfig::ERROR_RULES_MISSING]];
        yield 'rules as a map' => [['v' => 1, 'rules' => ['a' => ['type' => 'sameTag']]], [RuleConfig::ERROR_RULES_MISSING]];
        yield 'version missing' => [['rules' => [['type' => 'sameTag']]], [RuleConfig::ERROR_UNSUPPORTED_VERSION]];
        yield 'unknown version' => [['v' => 2, 'rules' => [['type' => 'sameTag']]], [RuleConfig::ERROR_UNSUPPORTED_VERSION]];
        yield 'empty config' => [[], [RuleConfig::ERROR_UNSUPPORTED_VERSION, RuleConfig::ERROR_RULES_MISSING]];
        yield 'several errors' => [
            $rules(['type' => 'nope'], ['type' => 'sharedProperty'], ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => -1, 'percentAbove' => -1]),
            [RuleConfig::ERROR_UNKNOWN_RULE, RuleConfig::ERROR_PROPERTY_GROUP_MISSING, RuleConfig::ERROR_NEGATIVE_PERCENTAGE],
        ];
    }

    /**
     * @param array<mixed> $config
     * @param list<string> $errors
     */
    #[DataProvider('invalidConfigs')]
    public function testInvalidConfigReturnsErrors(array $config, array $errors): void
    {
        static::assertSame($errors, RuleConfig::validate($config));
        /** @var array<string, mixed> $config */
        static::assertSame($errors, $this->type()->validateConfig($config));
        static::assertNull(RuleConfig::parse($config), 'an invalid config recommends nothing');
    }

    public function testErrorKeysAreAdministrationSnippetKeys(): void
    {
        static::assertStringStartsWith('mn-recommendations.types.ruleBased.errors.', RuleConfig::ERROR_UNKNOWN_RULE);
        static::assertNull(RuleConfig::parse(null));
    }

    private function type(): RuleBasedType
    {
        return new RuleBasedType($this->createStub(SourceProductLoader::class), $this->createStub(SalesChannelRepository::class), new PriceRuleIds($this->createStub(Connection::class), 100));
    }
}
