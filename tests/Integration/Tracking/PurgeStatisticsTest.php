<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Doctrine\DBAL\ArrayParameterType;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tracking\PurgeStatisticsTaskHandler;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemDefinition;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * R12/R13: the daily cleanup deletes daily totals older than 13 months and
 * keeps younger ones; the origin of an order line from 14 months ago stays.
 * The test writes its own rows (random setup ids) and its own order, and
 * deletes them afterwards.
 */
class PurgeStatisticsTest extends IntegrationTestCase
{
    /** @var list<string> */
    private array $setups = [];

    private ?string $orderId = null;

    protected function tearDown(): void
    {
        try {
            if ($this->setups !== []) {
                static::connection()->executeStatement(
                    'DELETE FROM mn_recommendation_daily_stat WHERE setup_id IN (:ids)',
                    ['ids' => Uuid::fromHexToBytesList($this->setups)],
                    ['ids' => ArrayParameterType::BINARY],
                );
                $this->setups = [];
            }
        } finally {
            try {
                if ($this->orderId !== null) {
                    // the origin row goes with the order line (foreign key cascade)
                    static::repository('order')->delete([['id' => $this->orderId]], static::adminContext());
                    $this->orderId = null;
                }
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testDeletesTotalsOlderThan13MonthsAndKeepsOrderLineOrigins(): void
    {
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $old = $this->insertDailyRow($today->modify('-14 months'));
        $kept = $this->insertDailyRow($today->modify('-12 months'));
        $lineItemId = $this->createOrderWithOrigin($today->modify('-14 months'));

        static::service(PurgeStatisticsTaskHandler::class)->run();

        /** @var list<string> $remaining */
        $remaining = static::connection()->fetchFirstColumn(
            'SELECT LOWER(HEX(setup_id)) FROM mn_recommendation_daily_stat WHERE setup_id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList([$old, $kept])],
            ['ids' => ArrayParameterType::BINARY],
        );
        static::assertSame([$kept], $remaining);

        static::assertSame(1, (int) static::connection()->fetchOne(
            'SELECT COUNT(*) FROM mn_recommendation_order_line_origin WHERE order_line_item_id = :id',
            ['id' => Uuid::fromHexToBytes($lineItemId)],
        ), 'the order line origin is kept (R12)');
    }

    private function insertDailyRow(\DateTimeImmutable $day): string
    {
        $setupId = Uuid::randomHex();
        $this->setups[] = $setupId;
        static::connection()->insert(TrackingConventions::TABLE_DAILY_STAT, [
            'day' => $day->format('Y-m-d'),
            'sales_channel_id' => Uuid::fromHexToBytes(static::salesChannelId()),
            'setup_id' => Uuid::fromHexToBytes($setupId),
            'placement' => 'cart',
            'page_type' => '',
            'impressions' => 3,
            'clicks' => 1,
            'add_to_cart' => 0,
        ]);

        return $setupId;
    }

    /**
     * An order of the given date with one custom line and its origin row.
     *
     * @return string the line item id
     */
    private function createOrderWithOrigin(\DateTimeImmutable $date): string
    {
        $orderId = Uuid::randomHex();
        $lineItemId = Uuid::randomHex();
        $addressId = Uuid::randomHex();
        $salutationId = (string) static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        $countryId = (string) static::connection()->fetchOne('SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes(static::salesChannelId())]);
        $stateId = (string) static::connection()->fetchOne(
            'SELECT LOWER(HEX(state.id)) FROM state_machine_state state INNER JOIN state_machine machine ON machine.id = state.state_machine_id
             WHERE machine.technical_name = :machine AND state.technical_name = :state',
            ['machine' => OrderStates::STATE_MACHINE, 'state' => OrderStates::STATE_OPEN],
        );
        $price = static fn (): CalculatedPrice => new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection());
        $rounding = ['decimals' => 2, 'interval' => 0.01, 'roundForNet' => true];
        $withStates = static::service(OrderLineItemDefinition::class)->getField('states') !== null;

        static::repository('order')->create([[
            'id' => $orderId,
            'orderNumber' => 'MN-REC-PURGE-' . substr($orderId, 0, 12),
            'salesChannelId' => static::salesChannelId(),
            'orderDateTime' => $date->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'price' => new CartPrice(10, 10, 10, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS),
            'shippingCosts' => $price(),
            'stateId' => $stateId,
            'currencyId' => Defaults::CURRENCY,
            'currencyFactor' => 1.0,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'itemRounding' => $rounding,
            'totalRounding' => $rounding,
            'billingAddressId' => $addressId,
            'addresses' => [['id' => $addressId, 'salutationId' => $salutationId, 'firstName' => 'Mn', 'lastName' => 'Purge', 'street' => 'Teststraße 1', 'zipcode' => '10115', 'city' => 'Berlin', 'countryId' => $countryId]],
            'orderCustomer' => ['email' => 'mn-recommendations-purge@example.com', 'firstName' => 'Mn', 'lastName' => 'Purge', 'salutationId' => $salutationId],
            'lineItems' => [[
                'id' => $lineItemId,
                'identifier' => $lineItemId,
                'quantity' => 1,
                'type' => LineItem::CUSTOM_LINE_ITEM_TYPE,
                'label' => 'MN-REC purge',
                'price' => $price(),
                'priceDefinition' => new QuantityPriceDefinition(10, new TaxRuleCollection()),
                'position' => 1,
                'good' => true,
                ...($withStates ? ['states' => []] : []),
            ]],
        ]], static::adminContext());
        $this->orderId = $orderId;

        static::connection()->insert(TrackingConventions::TABLE_ORDER_LINE_ORIGIN, [
            'order_line_item_id' => Uuid::fromHexToBytes($lineItemId),
            'order_line_item_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'order_id' => Uuid::fromHexToBytes($orderId),
            'order_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
            'sales_channel_id' => Uuid::fromHexToBytes(static::salesChannelId()),
            'setup_id' => Uuid::randomBytes(),
            'setup_name' => 'MN-REC purge',
            'placement' => 'cart',
            'page_type' => '',
            'ordered_at' => $date->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'line_total_gross' => '10.0000',
            'currency_factor' => 1.0,
            'created_at' => $date->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $lineItemId;
    }
}
