<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\CrossCutting;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Type\AlsoBought\AlsoBoughtType;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Mn\Recommendations\Type\RecentlyViewed\DbalRecentlyViewedStore;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedType;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R21 (and the customer-group part of R27): a customer group with special
 * prices gets those prices on recommended products, for every type. The
 * customer logs in through the storefront, so Shopware's rule loader decides
 * which prices apply, as in production.
 */
class CustomerGroupPricesTest extends CrossCuttingTestCase
{
    private const LIST_PRICE = 100.0;

    private const GROUP_PRICE = 55.0;

    /** @var list<string> products whose co-purchase rows are removed after the test */
    private array $coPurchaseSources = [];

    protected function tearDown(): void
    {
        try {
            foreach ($this->coPurchaseSources as $productId) {
                static::connection()->executeStatement('DELETE FROM mn_recommendation_co_purchase WHERE product_id = :id', ['id' => Uuid::fromHexToBytes($productId)]);
            }
            $this->coPurchaseSources = [];
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function types(): iterable
    {
        yield RecentlyViewedType::NAME => [RecentlyViewedType::NAME];
        yield AlsoBoughtType::NAME => [AlsoBoughtType::NAME];
        yield RuleBasedType::NAME => [RuleBasedType::NAME];
    }

    #[DataProvider('types')]
    public function testACustomerGroupWithSpecialPricesGetsThemOnRecommendedProducts(string $type): void
    {
        $customerGroupId = $this->create('customer_group', ['name' => 'MN-REC T14 special prices', 'displayGross' => true]);
        $ruleId = $this->create('rule', [
            'name' => 'MN-REC T14 customer group',
            'priority' => 1,
            'conditions' => [[
                'type' => CustomerGroupRule::RULE_NAME,
                'value' => ['operator' => '=', 'customerGroupIds' => [$customerGroupId]],
            ]],
        ]);
        $manufacturerId = $this->create('product_manufacturer', ['name' => 'MN-REC T14 R21']);
        $price = static fn (float $gross): array => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false]];
        $current = $this->createProduct(['name' => 'MN-REC T14 R21 current', 'manufacturerId' => $manufacturerId, 'price' => $price(self::LIST_PRICE)]);
        $recommended = $this->createProduct([
            'name' => 'MN-REC T14 R21 recommended',
            'manufacturerId' => $manufacturerId,
            'price' => $price(self::LIST_PRICE),
            'prices' => [['ruleId' => $ruleId, 'quantityStart' => 1, 'price' => $price(self::GROUP_PRICE)]],
        ]);
        $setupId = $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC T14 R21 ' . $type,
            'type' => $type,
            'config' => $type === RuleBasedType::NAME ? ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]] : ['v' => 1],
            'maxProducts' => 8,
            'active' => true,
        ]);
        $this->coPurchaseSources[] = $current;
        static::connection()->insert('mn_recommendation_co_purchase', [
            'sales_channel_id' => Uuid::fromHexToBytes(static::salesChannelId()),
            'product_id' => Uuid::fromHexToBytes($current),
            'related_product_id' => Uuid::fromHexToBytes($recommended),
            'order_count' => 5,
            'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
        ]);

        $special = $this->createCustomer($customerGroupId);
        $default = $this->createCustomer();
        foreach ([$special, $default] as $customer) {
            static::connection()->insert(DbalRecentlyViewedStore::TABLE, [
                'customer_id' => Uuid::fromHexToBytes($customer['id']),
                'product_id' => Uuid::fromHexToBytes($recommended),
                'viewed_at' => DbalRecentlyViewedStore::toDateTime(self::nowMs() - 1000),
            ]);
        }

        foreach ([[$special, self::GROUP_PRICE, 'special group'], [$default, self::LIST_PRICE, 'default group']] as [$customer, $expected, $label]) {
            $this->newBrowser();
            $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
            $this->login($customer['email']);

            // as the shopper sees it: the rendered widget
            $response = $this->request('GET', static::storefrontUrl() . '/widgets/mn-recommendations?' . http_build_query([
                'placement' => 'mn-recommendations',
                'setupId' => $setupId,
                'productId' => $current,
            ]), xhr: true);
            static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $label);
            $html = (string) $response->getContent();
            static::assertSame([$recommended], self::shownProducts($html, 'mn-recommendations'), $label);
            static::assertMatchesRegularExpression('/' . (int) $expected . '[.,]00/', $html, $label . ': rendered price');
            $other = (int) ($expected === self::GROUP_PRICE ? self::LIST_PRICE : self::GROUP_PRICE);
            static::assertDoesNotMatchRegularExpression('/\b' . $other . '[.,]00/', $html, $label . ': not the other price');

            // the pipeline result with the context Shopware resolved for that request (rules loaded by Shopware)
            $context = $this->lastSalesChannelContext();
            static::assertSame($label === 'special group', \in_array($ruleId, $context->getRuleIds(), true), $label . ': rule matches');
            $result = static::service(RecommendationService::class)->recommend(
                RecommendationRequest::forProduct($setupId, 'mn-recommendations', $current)->withRequest(new Request(cookies: $this->cookies)),
                $context,
            );
            static::assertSame([$recommended], array_values($result->getProducts()->getIds()), $label);
            $product = $result->getProducts()->first();
            static::assertInstanceOf(SalesChannelProductEntity::class, $product);
            // the price the product box shows: the advanced (rule) price if there is one, else the list price
            $shown = $product->getCalculatedPrices()->first() ?? $product->getCalculatedPrice();
            static::assertEqualsWithDelta($expected, $shown->getUnitPrice(), 0.001, $label);
        }
    }
}
