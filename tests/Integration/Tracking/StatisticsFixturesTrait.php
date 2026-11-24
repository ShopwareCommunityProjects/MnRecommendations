<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Tracking;

use Doctrine\DBAL\ArrayParameterType;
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
 * Data of the statistics tests (FEAT-0004 T6), owned by the test and removed
 * in cleanStatistics(): setups, daily totals of the test's setup ids, and
 * orders created through the DAL with origin rows written as the order
 * attribution writes them (the origin rows go with the orders, FK cascade).
 *
 * Needs IntegrationTestCase.
 */
trait StatisticsFixturesTrait
{
    /** @var list<string> setup ids whose daily totals are deleted */
    private array $statSetupIds = [];

    /** @var list<string> */
    private array $statCreatedSetups = [];

    /** @var list<string> */
    private array $statOrders = [];

    private function cleanStatistics(): void
    {
        try {
            if ($this->statSetupIds !== []) {
                static::connection()->executeStatement(
                    'DELETE FROM mn_recommendation_daily_stat WHERE setup_id IN (:ids)',
                    ['ids' => Uuid::fromHexToBytesList($this->statSetupIds)],
                    ['ids' => ArrayParameterType::BINARY],
                );
            }
            foreach ($this->statOrders as $orderId) {
                static::repository('order')->delete([['id' => $orderId]], static::adminContext());
            }
        } finally {
            $setups = array_map(static fn (string $id): array => ['id' => $id], $this->statCreatedSetups);
            $this->statSetupIds = $this->statCreatedSetups = $this->statOrders = [];
            if ($setups !== []) {
                static::repository('mn_recommendation_setup')->delete($setups, static::adminContext());
            }
        }
    }

    private function statSetup(string $name): string
    {
        $id = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $id,
            'name' => $name,
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => []],
        ]], static::adminContext());
        $this->statCreatedSetups[] = $id;
        $this->statSetupIds[] = $id;

        return $id;
    }

    /**
     * A setup id that never existed (a deleted setup), whose rows are removed afterwards.
     */
    private function deletedSetupId(): string
    {
        $id = Uuid::randomHex();
        $this->statSetupIds[] = $id;

        return $id;
    }

    private function statRow(\DateTimeImmutable $day, string $channel, string $setupId, string $placement, string $pageType, int $impressions, int $clicks = 0, int $addToCart = 0): void
    {
        static::connection()->insert(TrackingConventions::TABLE_DAILY_STAT, [
            'day' => $day->format('Y-m-d'),
            'sales_channel_id' => Uuid::fromHexToBytes($channel),
            'setup_id' => Uuid::fromHexToBytes($setupId),
            'placement' => $placement,
            'page_type' => $pageType,
            'impressions' => $impressions,
            'clicks' => $clicks,
            'add_to_cart' => $addToCart,
        ]);
    }

    /**
     * An order of the given date and currency factor with one custom line per
     * entry; entries with a setup get an origin row (gross line total in the
     * order currency, as the attribution stores it).
     *
     * @param list<array{gross: float, setupId?: string, placement?: string, pageType?: string, setupName?: string}> $lines
     *
     * @return array{string, list<string>} the order id and the line item ids (in the order of $lines)
     */
    private function statOrder(string $channel, \DateTimeImmutable $date, float $currencyFactor, array $lines): array
    {
        // midday, so the UTC day is unambiguous
        $date = $date->setTimezone(new \DateTimeZone('UTC'))->setTime(12, 0);
        $orderId = Uuid::randomHex();
        $addressId = Uuid::randomHex();
        $salutationId = (string) static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1');
        $countryId = (string) static::connection()->fetchOne('SELECT LOWER(HEX(country_id)) FROM sales_channel WHERE id = :id', ['id' => Uuid::fromHexToBytes($channel)]);
        $stateId = (string) static::connection()->fetchOne(
            'SELECT LOWER(HEX(state.id)) FROM state_machine_state state INNER JOIN state_machine machine ON machine.id = state.state_machine_id
             WHERE machine.technical_name = :machine AND state.technical_name = :state',
            ['machine' => OrderStates::STATE_MACHINE, 'state' => OrderStates::STATE_OPEN],
        );
        $price = static fn (float $gross): CalculatedPrice => new CalculatedPrice($gross, $gross, new CalculatedTaxCollection(), new TaxRuleCollection());
        $rounding = ['decimals' => 2, 'interval' => 0.01, 'roundForNet' => true];
        $withStates = static::service(OrderLineItemDefinition::class)->getField('states') !== null;
        $total = array_sum(array_column($lines, 'gross'));

        $lineItems = [];
        $lineIds = [];
        foreach ($lines as $position => $line) {
            $lineId = Uuid::randomHex();
            $lineIds[] = $lineId;
            $lineItems[] = [
                'id' => $lineId,
                'identifier' => $lineId,
                'quantity' => 1,
                'type' => LineItem::CUSTOM_LINE_ITEM_TYPE,
                'label' => 'MN-REC statistics line ' . $position,
                'price' => $price($line['gross']),
                'priceDefinition' => new QuantityPriceDefinition($line['gross'], new TaxRuleCollection()),
                'position' => $position + 1,
                'good' => true,
                ...($withStates ? ['states' => []] : []),
            ];
        }

        static::repository('order')->create([[
            'id' => $orderId,
            'orderNumber' => 'MN-REC-STAT-' . substr($orderId, 0, 12),
            'salesChannelId' => $channel,
            'orderDateTime' => $date->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'price' => new CartPrice($total, $total, $total, new CalculatedTaxCollection(), new TaxRuleCollection(), CartPrice::TAX_STATE_GROSS),
            'shippingCosts' => $price(0.0),
            'stateId' => $stateId,
            'currencyId' => Defaults::CURRENCY,
            'currencyFactor' => $currencyFactor,
            'languageId' => Defaults::LANGUAGE_SYSTEM,
            'itemRounding' => $rounding,
            'totalRounding' => $rounding,
            'billingAddressId' => $addressId,
            'addresses' => [['id' => $addressId, 'salutationId' => $salutationId, 'firstName' => 'Mn', 'lastName' => 'Statistics', 'street' => 'Teststraße 1', 'zipcode' => '10115', 'city' => 'Berlin', 'countryId' => $countryId]],
            'orderCustomer' => ['email' => 'mn-recommendations-statistics@example.com', 'firstName' => 'Mn', 'lastName' => 'Statistics', 'salutationId' => $salutationId],
            'lineItems' => $lineItems,
        ]], static::adminContext());
        $this->statOrders[] = $orderId;

        foreach ($lines as $i => $line) {
            if (!isset($line['setupId'])) {
                continue;
            }
            static::connection()->insert(TrackingConventions::TABLE_ORDER_LINE_ORIGIN, [
                'order_line_item_id' => Uuid::fromHexToBytes($lineIds[$i]),
                'order_line_item_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'order_id' => Uuid::fromHexToBytes($orderId),
                'order_version_id' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION),
                'sales_channel_id' => Uuid::fromHexToBytes($channel),
                'setup_id' => Uuid::fromHexToBytes($line['setupId']),
                'setup_name' => $line['setupName'] ?? 'MN-REC statistics snapshot',
                'placement' => $line['placement'] ?? 'cart',
                'page_type' => $line['pageType'] ?? '',
                'ordered_at' => $date->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'line_total_gross' => number_format($line['gross'], 4, '.', ''),
                'currency_factor' => $currencyFactor,
                'created_at' => $date->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            ]);
        }

        return [$orderId, $lineIds];
    }

    /** The seed's second storefront sales channel. */
    private function secondChannel(): string
    {
        $id = getenv('MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID');
        if (!\is_string($id) || $id === '') {
            static::markTestSkipped('Set MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID (see tests/ci/seed/auto-recently-viewed.php).');
        }

        return $id;
    }

    private static function utcToday(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
    }
}
