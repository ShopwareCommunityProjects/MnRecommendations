<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Type\AlsoBought;

use Doctrine\DBAL\ArrayParameterType;
use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Type\AlsoBought\AlsoBoughtType;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexer;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexTask;
use Mn\Recommendations\Type\AlsoBought\Command\IndexCoPurchaseCommand;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemDefinition;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * "Customers also bought" against a shop (R7, R8, resolved Q4, Q5), with the
 * catalogue of tests/ci/seed/also-bought.php and orders created per test.
 *
 * In the base sales channel S, in the last 90 days, A was ordered:
 *   with B in 5 orders, only as the variants B1 and B2 (one order has both);
 *   with C in 4 orders (and in 2 cancelled ones);
 *   with D in 2 orders, plus one older than 90 days, one cancelled and one
 *   in another sales channel: each of them alone would lift D to 3.
 *
 * The co-purchase table is shared with the rest of the shop: assertions only
 * look at the seeded products.
 */
class AlsoBoughtTest extends IntegrationTestCase
{
    /** @var list<string> */
    private array $orders = [];

    /** @var list<string> */
    private array $setups = [];

    /** @var array<string, string> order state technical name => id */
    private static array $states = [];

    protected function tearDown(): void
    {
        if ($this->orders !== []) {
            static::repository('order')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->orders), static::adminContext());
        }
        $this->orders = [];
        if ($this->setups !== []) {
            static::repository('mn_recommendation_setup')->delete(array_map(static fn (string $id): array => ['id' => $id], $this->setups), static::adminContext());
        }
        $this->setups = [];
        static::connection()->executeStatement(
            'DELETE FROM mn_recommendation_co_purchase WHERE product_id IN (:ids) OR related_product_id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList(array_values(self::products()))],
            ['ids' => ArrayParameterType::BINARY],
        );
        static::service(SetupLoader::class)->reset();
        static::service(AssignmentResolver::class)->reset();
    }

    public function testTheTypeIsRegistered(): void
    {
        static::assertInstanceOf(AlsoBoughtType::class, static::service(TypeRegistry::class)->get('alsoBought'));
    }

    public function testCountsSharedOrdersOfTheChannelInTheLast90Days(): void
    {
        $this->seedOrders();

        static::service(CoPurchaseIndexer::class)->rebuild($this->channels());

        $p = self::products();
        static::assertSame([$p['B'] => 5, $p['C'] => 4], $this->pairs(static::salesChannelId(), $p['A']), 'variants count as their parent, once per order; D, cancelled, old and foreign orders not counted');
        static::assertSame([$p['A'] => 5], $this->pairs(static::salesChannelId(), $p['B']), 'pairs are stored in both directions');
        static::assertSame([$p['A'] => 4], $this->pairs(static::salesChannelId(), $p['C']));
        static::assertSame([], $this->pairs(static::salesChannelId(), $p['D']));
        if (self::otherSalesChannelId() !== null) {
            static::assertSame([], $this->pairs(self::otherSalesChannelId(), $p['A']), 'one order in the other channel stays below the threshold');
        }
    }

    public function testRecommendsBThenCForA(): void
    {
        $this->seedOrders();
        static::service(CoPurchaseIndexer::class)->rebuild($this->channels());

        $p = self::products();
        $result = static::service(RecommendationService::class)->recommend(
            RecommendationRequest::forProduct($this->alsoBoughtSetup(), 'mn-recommendations', $p['A']),
            $this->salesChannelContext(),
        );

        static::assertSame([$p['B'], $p['C']], array_values($result->getProducts()->getIds()), 'A has no rule-based setup: only the 2 qualifying products');
    }

    public function testAVariantSourceUsesItsParentsPairs(): void
    {
        $this->seedOrders();
        static::service(CoPurchaseIndexer::class)->rebuild($this->channels());

        $p = self::products();
        // the variant itself as the source: DbalCoPurchaseSource maps it to B's pairs
        $result = static::service(RecommendationService::class)->recommend(
            RecommendationRequest::forProduct($this->alsoBoughtSetup(), 'mn-recommendations', $p['B1']),
            $this->salesChannelContext(),
        );

        $ids = array_values($result->getProducts()->getIds());
        static::assertSame($p['A'], $ids[0] ?? null, 'A shares 5 orders with B');
        static::assertSame([], array_intersect($ids, [$p['B'], $p['B1'], $p['B2']]), 'the variant family is never shown');
    }

    private function alsoBoughtSetup(): string
    {
        $setupId = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $setupId,
            'name' => 'MN-REC CI also bought',
            'type' => 'alsoBought',
            'maxProducts' => 6,
            'active' => true,
        ]], static::adminContext());
        $this->setups[] = $setupId;

        return $setupId;
    }

    public function testTheRebuildReplacesOnlyTheRebuiltChannelsAndInvalidatesTheTag(): void
    {
        $other = self::otherSalesChannelId() ?? static::markTestSkipped('Needs a second sales channel (MN_RECOMMENDATIONS_ALSO_BOUGHT_OTHER_SALES_CHANNEL_ID).');
        $p = self::products();
        $this->insertPair(static::salesChannelId(), $p['C'], $p['D'], 99);
        $this->insertPair($other, $p['C'], $p['D'], 7);

        $invalidated = [];
        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->method('invalidate')->willReturnCallback(static function (array $tags) use (&$invalidated): void {
            $invalidated[] = array_values($tags);
        });

        $pairs = (new CoPurchaseIndexer(static::connection(), $cacheInvalidator))->rebuild([static::salesChannelId()]);

        static::assertSame([static::salesChannelId()], array_keys($pairs));
        static::assertSame([], $this->pairs(static::salesChannelId(), $p['C']), 'stale pair of the rebuilt channel removed');
        static::assertSame([$p['D'] => 7], $this->pairs($other, $p['C']), 'other channels untouched');
        static::assertSame([['mn-recommendation-co-purchase']], $invalidated);
        static::assertSame($pairs[static::salesChannelId()], (int) static::connection()->fetchOne(
            'SELECT COUNT(*) FROM mn_recommendation_co_purchase WHERE sales_channel_id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        ));
    }

    public function testTheCommandPrintsThePairsPerChannel(): void
    {
        $this->seedOrders();

        $tester = new CommandTester((new Application(static::kernel()))->find(IndexCoPurchaseCommand::NAME));
        $status = $tester->execute(['--sales-channel-id' => [strtoupper(static::salesChannelId())]]);

        $count = (int) static::connection()->fetchOne(
            'SELECT COUNT(*) FROM mn_recommendation_co_purchase WHERE sales_channel_id = :id',
            ['id' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::assertSame(0, $status, $tester->getDisplay());
        static::assertGreaterThanOrEqual(4, $count, 'at least A-B, B-A, A-C, C-A');
        static::assertMatchesRegularExpression('/' . static::salesChannelId() . '\s.*\s' . $count . '\s/', $tester->getDisplay());

        $tester->execute(['--sales-channel-id' => [Uuid::randomHex()]]);
        static::assertSame(2, $tester->getStatusCode(), 'unknown channel: invalid');
    }

    public function testTheScheduledTaskIsRegisteredDaily(): void
    {
        $tester = new CommandTester((new Application(static::kernel()))->find('scheduled-task:register'));
        $tester->execute([]);

        $interval = static::connection()->fetchOne('SELECT run_interval FROM scheduled_task WHERE name = :name', ['name' => CoPurchaseIndexTask::NAME]);
        static::assertSame(86400, (int) $interval);
    }

    private function seedOrders(): void
    {
        $p = self::products();
        $channel = static::salesChannelId();
        $recent = new \DateTimeImmutable('-1 day');

        $this->order($channel, $recent, OrderStates::STATE_OPEN, [$p['A'], $p['B1']]);
        $this->order($channel, $recent, OrderStates::STATE_OPEN, [$p['A'], $p['B1']]);
        $this->order($channel, $recent, OrderStates::STATE_IN_PROGRESS, [$p['A'], $p['B2']]);
        $this->order($channel, $recent, OrderStates::STATE_COMPLETED, [$p['A'], $p['B2']]);
        $this->order($channel, $recent, OrderStates::STATE_OPEN, [$p['A'], $p['B1'], $p['B2'], $p['A']]);

        for ($i = 0; $i < 4; ++$i) {
            $this->order($channel, $recent, OrderStates::STATE_OPEN, [$p['A'], $p['C']]);
        }
        $this->order($channel, $recent, OrderStates::STATE_CANCELLED, [$p['A'], $p['C']]);
        $this->order($channel, $recent, OrderStates::STATE_CANCELLED, [$p['A'], $p['C']]);

        $this->order($channel, $recent, OrderStates::STATE_OPEN, [$p['A'], $p['D']]);
        $this->order($channel, $recent, OrderStates::STATE_OPEN, [$p['A'], $p['D']]);
        $this->order($channel, new \DateTimeImmutable('-91 days'), OrderStates::STATE_COMPLETED, [$p['A'], $p['D']]);
        $this->order($channel, $recent, OrderStates::STATE_CANCELLED, [$p['A'], $p['D']]);
        if (self::otherSalesChannelId() !== null) {
            $this->order(self::otherSalesChannelId(), $recent, OrderStates::STATE_OPEN, [$p['A'], $p['D']]);
        }
    }

    /**
     * @param list<string> $productIds one line item each
     */
    private function order(string $salesChannelId, \DateTimeImmutable $date, string $state, array $productIds): void
    {
        $id = Uuid::randomHex();
        $addressId = Uuid::randomHex();
        $salutationId = (string) static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        $countryId = (string) static::connection()->fetchOne('SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($salesChannelId)]);
        $price = static fn (): CalculatedPrice => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection());
        $rounding = ['decimals' => 2, 'interval' => 0.01, 'roundForNet' => true];
        $withStates = static::service(OrderLineItemDefinition::class)->getField('states') !== null;

        $lineItems = [];
        foreach ($productIds as $position => $productId) {
            $lineItems[] = [
                'id' => Uuid::randomHex(),
                'identifier' => Uuid::randomHex(),
                'productId' => $productId,
                'referencedId' => $productId,
                'quantity' => 1,
                'type' => 'product',
                'label' => 'MN-REC CI also bought',
                'price' => $price(),
                'priceDefinition' => new QuantityPriceDefinition(10, new TaxRuleCollection()),
                'position' => $position + 1,
                'good' => true,
                'payload' => ['productNumber' => (string) static::connection()->fetchOne(
                    'SELECT product_number FROM product WHERE id = :id AND version_id = :version',
                    ['id' => Uuid::fromHexToBytes($productId), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
                )],
                ...($withStates ? ['states' => []] : []),
            ];
        }

        static::repository('order')->create([[
            'id' => $id,
            'orderNumber' => 'MN-REC-CI-AB-' . substr($id, 0, 12),
            'salesChannelId' => $salesChannelId,
            'orderDateTime' => $date->setTimezone(new \DateTimeZone('UTC'))->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'price' => new CartPrice(10, 10, 10, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS),
            'shippingCosts' => $price(),
            'stateId' => self::stateId($state),
            'currencyId' => Defaults::CURRENCY,
            'currencyFactor' => 1.0,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'itemRounding' => $rounding,
            'totalRounding' => $rounding,
            'billingAddressId' => $addressId,
            'addresses' => [[
                'id' => $addressId,
                'salutationId' => $salutationId,
                'firstName' => 'Ci',
                'lastName' => 'Also Bought',
                'street' => 'Teststraße 1',
                'zipcode' => '10115',
                'city' => 'Berlin',
                'countryId' => $countryId,
            ]],
            'orderCustomer' => [
                'email' => 'mn-recommendations-ci-also-bought@example.com',
                'firstName' => 'Ci',
                'lastName' => 'Also Bought',
                'salutationId' => $salutationId,
            ],
            'lineItems' => $lineItems,
        ]], static::adminContext());
        $this->orders[] = $id;
    }

    private static function stateId(string $technicalName): string
    {
        if (self::$states === []) {
            /** @var array<string, string> $states */
            $states = static::connection()->fetchAllKeyValue(
                'SELECT state.technical_name, LOWER(HEX(state.id)) FROM state_machine_state state
                 INNER JOIN state_machine machine ON machine.id = state.state_machine_id
                 WHERE machine.technical_name = :machine',
                ['machine' => OrderStates::STATE_MACHINE],
            );
            self::$states = $states;
        }

        return self::$states[$technicalName] ?? throw new \RuntimeException('Unknown order state ' . $technicalName);
    }

    /**
     * @return array<string, int> related product id => order count
     */
    private function pairs(string $salesChannelId, string $productId): array
    {
        /** @var array<string, int> $pairs */
        $pairs = array_map('intval', static::connection()->fetchAllKeyValue(
            'SELECT LOWER(HEX(related_product_id)), order_count FROM mn_recommendation_co_purchase
             WHERE sales_channel_id = :channel AND product_id = :product ORDER BY order_count DESC, related_product_id',
            ['channel' => Uuid::fromHexToBytes($salesChannelId), 'product' => Uuid::fromHexToBytes($productId)],
        ));

        return $pairs;
    }

    private function insertPair(string $salesChannelId, string $productId, string $relatedId, int $count): void
    {
        static::connection()->executeStatement(
            'INSERT INTO mn_recommendation_co_purchase (sales_channel_id, product_id, related_product_id, order_count, updated_at)
             VALUES (:channel, :product, :related, :count, NOW(3))',
            [
                'channel' => Uuid::fromHexToBytes($salesChannelId),
                'product' => Uuid::fromHexToBytes($productId),
                'related' => Uuid::fromHexToBytes($relatedId),
                'count' => $count,
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function channels(): array
    {
        return array_values(array_filter([static::salesChannelId(), self::otherSalesChannelId()]));
    }

    private static function otherSalesChannelId(): ?string
    {
        $id = getenv('MN_RECOMMENDATIONS_ALSO_BOUGHT_OTHER_SALES_CHANNEL_ID');

        return \is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * @return array{A: string, B: string, B1: string, B2: string, C: string, D: string}
     */
    private static function products(): array
    {
        $products = [];
        foreach (['A', 'B', 'B1', 'B2', 'C', 'D'] as $name) {
            $id = getenv('MN_RECOMMENDATIONS_ALSO_BOUGHT_PRODUCT_' . $name . '_ID');
            if (!\is_string($id) || $id === '') {
                static::markTestSkipped('Run tests/ci/seed.php to seed the also-bought catalogue.');
            }
            $products[$name] = $id;
        }

        return $products;
    }
}
