<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RuleBased;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Type\RuleBased\PriceRuleIds;
use PHPUnit\Framework\TestCase;

/**
 * Narrowing the context's rule ids for the cheapest-price filter (R28): core's
 * cut-off and order first, then only rules with product prices.
 */
class PriceRuleIdsTest extends TestCase
{
    private const PRICE_A = '0190aaaaaaaaaaaaaaaaaaaaaaaaaa01';
    private const PRICE_B = '0190aaaaaaaaaaaaaaaaaaaaaaaaaa02';
    private const OTHER_A = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb01';
    private const OTHER_B = '0190bbbbbbbbbbbbbbbbbbbbbbbbbb02';

    private int $queries = 0;

    public function testKeepsOnlyPriceRulesInTheContextsOrder(): void
    {
        $priceRules = $this->priceRuleIds([self::PRICE_A, self::PRICE_B], 100);

        static::assertSame([self::PRICE_B, self::PRICE_A], $priceRules->narrow([self::OTHER_A, self::PRICE_B, self::OTHER_B, self::PRICE_A]));
        static::assertSame([], $priceRules->narrow([self::OTHER_A, self::OTHER_B]));
    }

    public function testAPriceRuleBehindCoresCutOffStaysIgnored(): void
    {
        // core uses only the first dal.max_rule_prices ids; PRICE_B is the third
        $priceRules = $this->priceRuleIds([self::PRICE_A, self::PRICE_B], 2);

        static::assertSame([self::PRICE_A], $priceRules->narrow([self::OTHER_A, self::PRICE_A, self::PRICE_B]));
        static::assertSame([], $priceRules->narrow([self::OTHER_A, self::OTHER_B, self::PRICE_A]));
    }

    public function testComparesIdsCaseInsensitivelyAndKeepsTheContextsSpelling(): void
    {
        $priceRules = $this->priceRuleIds([strtoupper(self::PRICE_A)], 100);

        static::assertSame([strtoupper(self::PRICE_A)], $priceRules->narrow([self::OTHER_A, strtoupper(self::PRICE_A)]));
        static::assertSame([self::PRICE_A], $priceRules->narrow([self::PRICE_A]));
    }

    public function testLoadsThePriceRulesOncePerRequest(): void
    {
        $priceRules = $this->priceRuleIds([self::PRICE_A], 100);

        static::assertSame([], $priceRules->narrow([]), 'no rules: nothing to load');
        static::assertSame(0, $this->queries);

        $priceRules->narrow([self::PRICE_A]);
        $priceRules->narrow([self::OTHER_A, self::PRICE_A]);
        static::assertSame(1, $this->queries);

        $priceRules->reset();
        $priceRules->narrow([self::PRICE_A]);
        static::assertSame(2, $this->queries);
    }

    /**
     * @param list<string> $ruleIdsWithPrices
     */
    private function priceRuleIds(array $ruleIdsWithPrices, int $maxRulePrices): PriceRuleIds
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturnCallback(function (string $sql) use ($ruleIdsWithPrices): array {
            static::assertStringContainsString('product_price', $sql);
            ++$this->queries;

            return $ruleIdsWithPrices;
        });

        return new PriceRuleIds($connection, $maxRulePrices);
    }
}
