<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Type\RuleBased;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Checkout\CheckoutRuleScope;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The rule-based type against the catalogue of tests/ci/seed/rule-based.php,
 * through the container's pipeline (R9, resolved Q8). The seeded products sort
 * by product number (none has sales), so the expected lists are in that order.
 */
class RuleBasedTypeTest extends IntegrationTestCase
{
    private const SEEDED = ['SOURCE', 'M90', 'M110', 'M120', 'M121', 'M79', 'N100', 'N50', 'SNEAKER', 'TEE', 'TEE_RED', 'TEE_BLUE'];

    /** @var list<string> setup ids, deleted after the test */
    private array $setups = [];

    /** @var list<array{string, string}> entity and id, deleted after the test (in reverse order) */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as [$entity, $id]) {
            static::repository($entity)->delete([['id' => $id]], static::adminContext());
        }
        $this->created = [];
        if ($this->setups !== []) {
            static::repository('mn_recommendation_setup')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->setups), static::adminContext());
        }
        $this->setups = [];
        static::service(SetupLoader::class)->reset();
    }

    public function testTheTypeIsRegistered(): void
    {
        static::assertInstanceOf(RuleBasedType::class, static::service(TypeRegistry::class)->get('ruleBased'));
    }

    /**
     * Rules whose result lies entirely within the seeded catalogue.
     *
     * @return iterable<string, array{list<array<string, mixed>>, string, list<string>}>
     */
    public static function rules(): iterable
    {
        $priceRange = ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 20];

        // rules, source, expected
        yield 'same category, including subcategories' => [[['type' => 'sameCategory']], 'SOURCE', ['M110', 'M121', 'M90', 'N100', 'SNEAKER']];
        yield 'same manufacturer' => [[['type' => 'sameManufacturer']], 'SOURCE', ['M110', 'M120', 'M121', 'M79', 'M90', 'SNEAKER']];
        yield 'a variant source excludes its parent and sibling variants' => [[['type' => 'sameManufacturer']], 'TEE_RED', ['N100', 'N50']];
        yield 'shared property: colour on a red product' => [[['type' => 'sharedProperty', 'propertyGroupId' => 'COLOUR']], 'SOURCE', ['M110', 'M120', 'M121', 'N100', 'TEE_RED']];
        yield 'shared property: material' => [[['type' => 'sharedProperty', 'propertyGroupId' => 'MATERIAL']], 'SOURCE', ['M110', 'M121', 'M90', 'N50']];
        yield 'shared property of a parent uses its variants\' options' => [[['type' => 'sharedProperty', 'propertyGroupId' => 'COLOUR']], 'TEE', ['M110', 'M120', 'M121', 'M79', 'M90', 'N100', 'N50', 'SOURCE']];
        yield 'same tag' => [[['type' => 'sameTag']], 'SOURCE', ['M110', 'M120', 'M121', 'N100']];
        yield 'same manufacturer + price ±20 %' => [[['type' => 'sameManufacturer'], $priceRange], 'SOURCE', ['M110', 'M120', 'M90']];
        yield 'same manufacturer + cheaper only' => [[['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'cheaperOnly']], 'SOURCE', ['M79', 'M90']];
        yield 'same manufacturer + more expensive only' => [[['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'moreExpensiveOnly']], 'SOURCE', ['M110', 'M120', 'M121', 'SNEAKER']];
        yield 'all five rules' => [[
            ['type' => 'sameCategory'],
            ['type' => 'sameManufacturer'],
            ['type' => 'sharedProperty', 'propertyGroupId' => 'COLOUR'],
            $priceRange,
            ['type' => 'sameTag'],
        ], 'SOURCE', ['M110']];
        yield 'a source without tags matches nothing for same tag' => [[['type' => 'sameManufacturer'], ['type' => 'sameTag']], 'M79', []];
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param list<string> $expected
     */
    #[DataProvider('rules')]
    public function testRules(array $rules, string $source, array $expected): void
    {
        $setupId = $this->createSetup($rules);

        $result = static::service(RecommendationService::class)->recommend(
            RecommendationRequest::forProduct($setupId, 'integration', self::seeded($source)),
            $this->salesChannelContext(),
        );

        static::assertSame($expected, self::namesOf(array_values($result->getProducts()->getIds())));
    }

    /**
     * The price rule alone searches the whole shop: the seeded products in
     * €80–120 are found, the others aren't, and nothing outside the range is returned.
     */
    public function testPriceRangeAlone(): void
    {
        $setup = $this->setupEntity([['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 20]]);
        $context = $this->salesChannelContext();

        $ids = $this->ruleBasedType()->getCandidates(RecommendationRequest::forProduct($setup->getId(), 'integration', self::seeded('SOURCE')), $setup, 5000, $context)->getIds();

        $seeded = array_values(array_filter(self::namesOf($ids), static fn (string $name): bool => \in_array($name, self::SEEDED, true)));
        sort($seeded);
        static::assertSame(['M110', 'M120', 'M90', 'N100'], $seeded);

        $repository = static::container()->get('sales_channel.product.repository');
        \assert($repository instanceof SalesChannelRepository);
        /** @var ProductCollection $products */
        $products = $repository->search(new Criteria($ids), $context)->getEntities();
        $factor = $context->getCurrency()->getFactor();
        foreach ($products as $product) {
            \assert($product instanceof SalesChannelProductEntity);
            $price = $product->getCalculatedCheapestPrice()->getUnitPrice();
            static::assertGreaterThanOrEqual(80.0 * $factor - 0.01, $price, (string) $product->getProductNumber());
            static::assertLessThanOrEqual(120.0 * $factor + 0.01, $price, (string) $product->getProductNumber());
        }
    }

    /**
     * The price range is relative to the price the shopper sees: a customer
     * group price of the source (advanced price) moves the range.
     */
    public function testACustomerGroupPriceOfTheSourceMovesThePriceRange(): void
    {
        $customerGroupId = $this->create('customer_group', ['name' => 'MN-REC IT rule-based group', 'displayGross' => true]);
        $ruleId = $this->create('rule', [
            'name' => 'MN-REC IT rule-based group',
            'priority' => 1,
            'conditions' => [['type' => CustomerGroupRule::RULE_NAME, 'value' => ['operator' => '=', 'customerGroupIds' => [$customerGroupId]]]],
        ]);
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($taxId);
        $price = static fn (float $gross): array => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false]];
        // list price 100, customer group price 80
        $sourceId = $this->create('product', [
            'productNumber' => 'MN-REC-IT-RB-' . Uuid::randomHex(),
            'name' => 'MN-REC IT rule-based priced source',
            'stock' => 10,
            'taxId' => $taxId,
            'price' => $price(100.0),
            'manufacturerId' => self::env('MN_RECOMMENDATIONS_RULE_BASED_MANUFACTURER_M_ID'),
            'prices' => [['ruleId' => $ruleId, 'quantityStart' => 1, 'price' => $price(80.0)]],
            'visibilities' => [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]],
        ]);
        $setupId = $this->createSetup([['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 20]]);
        $request = RecommendationRequest::forProduct($setupId, 'integration', $sourceId);
        $service = static::service(RecommendationService::class);

        $list = $service->recommend($request, $this->salesChannelContext());
        static::assertSame(['M110', 'M120', 'M90', 'SOURCE'], self::namesOf(array_values($list->getProducts()->getIds())), 'list price 100: 80–120');

        $group = $service->recommend($request, $this->contextForCustomerGroup($customerGroupId, $ruleId));
        static::assertSame(['M79', 'M90'], self::namesOf(array_values($group->getProducts()->getIds())), 'group price 80: 64–96');
    }

    public function testSeveralSourcesInterleaveRoundRobin(): void
    {
        $setupId = $this->createSetup([['type' => 'sameManufacturer']]);
        $request = (new RecommendationRequest($setupId, 'cart'))->withSourceProductIds([self::seeded('SOURCE'), self::seeded('N50')]);

        $result = static::service(RecommendationService::class)->recommend($request, $this->salesChannelContext());

        // SOURCE (M): M110 M120 M121 M79 M90 SNEAKER; N50 (N): N100 TEE_BLUE (the TEE variants
        // share one display group, so only one of them is a candidate, like in the listing)
        static::assertSame(
            ['M110', 'N100', 'M120', 'TEE_BLUE', 'M121', 'M79', 'M90', 'SNEAKER'],
            self::namesOf(array_values($result->getProducts()->getIds())),
        );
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

    /**
     * A logged-in customer of the group with the group's rule matched (the
     * context factory ignores a customer group without a customer).
     */
    private function contextForCustomerGroup(string $customerGroupId, string $ruleId): SalesChannelContext
    {
        $salutationId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        $countryId = static::connection()->fetchOne('SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        static::assertIsString($salutationId);
        static::assertIsString($countryId);
        $addressId = Uuid::randomHex();
        $address = ['id' => $addressId, 'salutationId' => $salutationId, 'firstName' => 'Rule', 'lastName' => 'Based', 'street' => 'Teststraße 1', 'zipcode' => '10115', 'city' => 'Berlin', 'countryId' => $countryId];
        $customer = [
            'salesChannelId' => static::salesChannelId(),
            'groupId' => $customerGroupId,
            'customerNumber' => 'MN-REC-IT-RB-' . Uuid::randomHex(),
            'salutationId' => $salutationId,
            'firstName' => 'Rule',
            'lastName' => 'Based',
            'email' => 'mn-recommendations-rb-' . Uuid::randomHex() . '@example.com',
            'password' => 'shopware-ci',
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [$address],
        ];
        // Older 6.7 releases still require a default payment method on the customer.
        if (static::service(CustomerDefinition::class)->getField('defaultPaymentMethodId') !== null) {
            $customer['defaultPaymentMethodId'] = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1');
        }
        $customerId = $this->create('customer', $customer);

        $context = static::service(SalesChannelContextFactory::class)->create(Uuid::randomHex(), static::salesChannelId(), [
            SalesChannelContextService::CUSTOMER_ID => $customerId,
        ]);
        static::assertSame($customerGroupId, $context->getCurrentCustomerGroup()->getId());

        $rule = static::repository('rule')->search(new Criteria([$ruleId]), static::adminContext())->getEntities()->first();
        static::assertInstanceOf(RuleEntity::class, $rule);
        $payload = $rule->getPayload();
        static::assertInstanceOf(Rule::class, $payload);
        static::assertTrue($payload->match(new CheckoutRuleScope($context)));
        $context->setRuleIds([...$context->getRuleIds(), $ruleId]);

        return $context;
    }

    /**
     * @param list<array<string, mixed>> $rules property group ids as COLOUR / MATERIAL
     */
    private function createSetup(array $rules): string
    {
        $id = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $id,
            'name' => 'MN-REC IT rule-based',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => self::resolveGroups($rules)],
            'maxProducts' => 20,
        ]], static::adminContext());
        $this->setups[] = $id;

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $rules
     */
    private function setupEntity(array $rules): SetupEntity
    {
        $setup = new SetupEntity();
        $setup->setId(Uuid::randomHex());
        $setup->setType('ruleBased');
        $setup->setConfig(['v' => 1, 'rules' => self::resolveGroups($rules)]);

        return $setup;
    }

    /**
     * @param list<array<string, mixed>> $rules
     *
     * @return list<array<string, mixed>>
     */
    private static function resolveGroups(array $rules): array
    {
        return array_map(static function (array $rule): array {
            if (\is_string($rule['propertyGroupId'] ?? null)) {
                $rule['propertyGroupId'] = self::env('MN_RECOMMENDATIONS_RULE_BASED_' . $rule['propertyGroupId'] . '_GROUP_ID');
            }

            return $rule;
        }, $rules);
    }

    private function ruleBasedType(): RuleBasedType
    {
        $type = static::service(TypeRegistry::class)->get('ruleBased');
        static::assertInstanceOf(RuleBasedType::class, $type);

        return $type;
    }

    /**
     * Seeded names for ids; unknown ids stay as they are.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function namesOf(array $ids): array
    {
        $names = [];
        foreach (self::SEEDED as $name) {
            $names[self::seeded($name)] = $name;
        }

        return array_map(static fn (string $id): string => $names[$id] ?? $id, $ids);
    }

    private static function seeded(string $name): string
    {
        return self::env('MN_RECOMMENDATIONS_RULE_BASED_PRODUCT_' . $name . '_ID');
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if (!\is_string($value) || $value === '') {
            static::markTestSkipped('Run tests/ci/seed.php first (' . $name . ' is missing).');
        }

        return $value;
    }
}
