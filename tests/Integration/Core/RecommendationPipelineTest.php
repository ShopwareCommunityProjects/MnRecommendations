<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\ProductFilter;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\CheckoutRuleScope;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Content\Rule\RuleEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The pipeline against the shop's database with a fake type: inactive and
 * invisible products are dropped, and prices follow the customer group (R11, R21, R27).
 */
class RecommendationPipelineTest extends IntegrationTestCase
{
    private const TYPE = 'mnRecommendationsIntegrationFake';

    /** @var list<array{string, string}> entity and id, deleted after the test */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as [$entity, $id]) {
            static::repository($entity)->delete([['id' => $id]], static::adminContext());
        }
        $this->created = [];
    }

    public function testReturnsOnlyActiveVisibleProductsWithCustomerGroupPrices(): void
    {
        $customerGroupId = $this->create('customer_group', ['name' => 'MnRecommendations special prices', 'displayGross' => true]);
        $ruleId = $this->create('rule', [
            'name' => 'MnRecommendations customer group',
            'priority' => 1,
            'conditions' => [[
                'type' => CustomerGroupRule::RULE_NAME,
                'value' => ['operator' => '=', 'customerGroupIds' => [$customerGroupId]],
            ]],
        ]);

        $inactive = $this->createProduct(active: false, visible: true);
        $invisible = $this->createProduct(active: true, visible: false);
        $valid = $this->createProduct(active: true, visible: true, specialPrice: [$ruleId, 55.0]);

        $setupId = $this->create('mn_recommendation_setup', ['name' => 'Integration fake', 'type' => self::TYPE, 'maxProducts' => 8]);

        $context = $this->contextForCustomerGroup($customerGroupId, $ruleId);
        static::assertContains($ruleId, $context->getRuleIds(), 'the customer group rule matches');

        $service = $this->pipeline(new FakeIntegrationType([$inactive, $invisible, $valid]));
        $result = $service->recommend(new RecommendationRequest($setupId, 'integration'), $context);

        static::assertSame([$valid], array_values($result->getProducts()->getIds()));
        $product = $result->getProducts()->first();
        static::assertInstanceOf(SalesChannelProductEntity::class, $product);
        // the advanced (rule) prices are what the product box shows when present
        static::assertCount(1, $product->getCalculatedPrices());
        static::assertEqualsWithDelta(55.0, $product->getCalculatedPrices()->first()?->getUnitPrice(), 0.001, 'customer group price');

        // the same product for the default customer group shows the normal price
        $default = $service->recommend(new RecommendationRequest($setupId, 'integration'), $this->salesChannelContext());
        $defaultProduct = $default->getProducts()->first();
        static::assertInstanceOf(SalesChannelProductEntity::class, $defaultProduct);
        static::assertCount(0, $defaultProduct->getCalculatedPrices());
        static::assertEqualsWithDelta(100.0, $defaultProduct->getCalculatedPrice()->getUnitPrice(), 0.001, 'list price');
    }

    public function testTheContainerWiresThePipeline(): void
    {
        static::assertInstanceOf(RecommendationService::class, static::container()->get(RecommendationService::class));
        static::assertFalse(static::service(PlacementSettings::class)->isActive('mnRecommendationsNoSuchPlacement', static::salesChannelId()));
    }

    private function pipeline(RecommendationTypeInterface $type): RecommendationService
    {
        $productRepository = static::container()->get('sales_channel.product.repository');
        \assert($productRepository instanceof SalesChannelRepository);
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);
        $requestStack = static::container()->get('request_stack');
        \assert($requestStack instanceof RequestStack);

        return new RecommendationService(
            static::service(SetupLoader::class),
            new TypeRegistry([$type]),
            static::service(PlacementRegistry::class),
            static::service(PlacementSettings::class),
            static::service(ProductFilter::class),
            $productRepository,
            $dispatcher,
            new CacheTagCollector($requestStack, $dispatcher),
            // not used: the setup doesn't exclude cart products
            $this->createStub(CartService::class),
            $requestStack,
        );
    }

    /**
     * A logged-in customer of the group, with the rules matching the context
     * (what Shopware's rule loader does per request; the loader itself isn't public in the container).
     */
    private function contextForCustomerGroup(string $customerGroupId, string $ruleId): SalesChannelContext
    {
        $salutationId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        $countryId = static::connection()->fetchOne('SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        $paymentMethodId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1');
        static::assertIsString($salutationId);
        static::assertIsString($countryId);
        static::assertIsString($paymentMethodId);
        $addressId = Uuid::randomHex();
        $customer = [
            'salesChannelId' => static::salesChannelId(),
            'groupId' => $customerGroupId,
            'customerNumber' => 'MN-REC-IT-' . Uuid::randomHex(),
            'salutationId' => $salutationId,
            'firstName' => 'Group',
            'lastName' => 'Prices',
            'email' => 'mn-recommendations-group-' . Uuid::randomHex() . '@example.com',
            'password' => 'shopware-ci',
            'defaultBillingAddressId' => $addressId,
            'defaultShippingAddressId' => $addressId,
            'addresses' => [[
                'id' => $addressId,
                'salutationId' => $salutationId,
                'firstName' => 'Group',
                'lastName' => 'Prices',
                'street' => 'Teststraße 1',
                'zipcode' => '10115',
                'city' => 'Berlin',
                'countryId' => $countryId,
            ]],
        ];
        // Older 6.7 releases still require a default payment method on the customer.
        $definition = static::service(CustomerDefinition::class);
        if ($definition->getField('defaultPaymentMethodId') !== null) {
            $customer['defaultPaymentMethodId'] = $paymentMethodId;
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
        if ($payload->match(new CheckoutRuleScope($context))) {
            $context->setRuleIds([...$context->getRuleIds(), $ruleId]);
        }

        return $context;
    }

    /**
     * @param array{string, float}|null $specialPrice rule id and gross price
     */
    private function createProduct(bool $active, bool $visible, ?array $specialPrice = null): string
    {
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position, tax_rate DESC LIMIT 1');
        static::assertIsString($taxId);
        $price = static fn (float $gross): array => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false]];

        $data = [
            'productNumber' => 'MN-REC-IT-' . Uuid::randomHex(),
            'name' => 'MnRecommendations pipeline test',
            'stock' => 10,
            'active' => $active,
            'taxId' => $taxId,
            'price' => $price(100.0),
        ];
        if ($visible) {
            $data['visibilities'] = [['salesChannelId' => static::salesChannelId(), 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL]];
        }
        if ($specialPrice !== null) {
            $data['prices'] = [['ruleId' => $specialPrice[0], 'quantityStart' => 1, 'price' => $price($specialPrice[1])]];
        }

        return $this->create('product', $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function create(string $entity, array $data): string
    {
        $id = Uuid::randomHex();
        static::repository($entity)->create([['id' => $id] + $data], static::adminContext());
        $this->created[] = [$entity, $id];

        return $id;
    }
}
