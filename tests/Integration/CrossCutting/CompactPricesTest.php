<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\CrossCutting;

use Mn\Recommendations\Placement\Cart\CartPlacement;
use Shopware\Core\Checkout\Customer\Rule\CustomerGroupRule;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * R8 (FEAT-0002 T4): compact boxes show the same prices as full boxes. A
 * logged-in customer of a group with special prices, in a currency other than
 * the default, gets the cart placement's recommendations once as compact boxes
 * (image, name and price) and once as the first-release full boxes; the price
 * markup of every product is identical. Products: a customer-group price, a
 * regulation price (core shows it instead of the list price), and a reference
 * price with a list price.
 *
 * The base channel's cart placement row is kept aside and restored.
 */
class CompactPricesTest extends CrossCuttingTestCase
{
    private const COMPACT = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']];

    private const BASE_PRICE = 100.0;

    private const GROUP_PRICE = 55.0;

    public function testCompactBoxesShowTheSamePriceMarkupAsFullBoxes(): void
    {
        $this->keepPlacementSettings([CartPlacement::NAME], [static::salesChannelId()]);
        $currency = $this->otherCurrency();

        $customerGroupId = $this->create('customer_group', ['name' => 'MN-REC T4 R8 special prices', 'displayGross' => true]);
        $ruleId = $this->create('rule', [
            'name' => 'MN-REC T4 R8 customer group',
            'priority' => 1,
            'conditions' => [[
                'type' => CustomerGroupRule::RULE_NAME,
                'value' => ['operator' => '=', 'customerGroupIds' => [$customerGroupId]],
            ]],
        ]);
        $price = static fn (float $gross, array $extra = []): array => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false, ...$extra]];
        $net = static fn (float $gross): array => ['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / 1.19, 2), 'linked' => false];
        $unitId = $this->create('unit', ['shortCode' => 'l', 'name' => 'MN-REC T4 litre']);

        $products = [
            'group price' => $this->createProduct([
                'name' => 'MN-REC T4 R8 group price',
                'price' => $price(self::BASE_PRICE),
                'prices' => [['ruleId' => $ruleId, 'quantityStart' => 1, 'price' => $price(self::GROUP_PRICE)]],
            ]),
            'regulation price' => $this->createProduct([
                'name' => 'MN-REC T4 R8 regulation price',
                'price' => $price(self::BASE_PRICE, ['listPrice' => $net(150.0), 'regulationPrice' => $net(120.0)]),
            ]),
            'reference and list price' => $this->createProduct([
                'name' => 'MN-REC T4 R8 reference price',
                'price' => $price(31.95, ['listPrice' => $net(39.95)]),
                'purchaseUnit' => 0.75,
                'referenceUnit' => 1.0,
                'unitId' => $unitId,
            ]),
        ];
        $setupId = $this->createSetup(array_values($products), 'MN-REC T4 R8 heading');

        $customer = $this->createCustomer($customerGroupId);
        $this->login($customer['email']);
        $configure = $this->request('POST', static::storefrontUrl() . '/checkout/configure', ['currencyId' => $currency['id']]);
        static::assertLessThan(400, $configure->getStatusCode(), 'currency switched');

        $compact = $this->render($setupId, self::COMPACT);
        $full = $this->render($setupId, null);

        static::assertStringContainsString('mn-recommendations-compact', $compact);
        static::assertStringNotContainsString('mn-recommendations-compact', $full);
        static::assertContains($ruleId, $this->lastSalesChannelContext()->getRuleIds(), 'the customer-group rule applies');
        static::assertSame($currency['id'], $this->lastSalesChannelContext()->getCurrencyId(), 'the other currency is active');

        foreach ($products as $label => $productId) {
            $compactPrice = self::priceInfo($compact, $productId);
            static::assertSame(self::priceInfo($full, $productId), $compactPrice, $label . ': the compact price markup equals the full box\'s');
            // the formatter shows the symbol or the ISO code, depending on the locale
            static::assertMatchesRegularExpression('/' . preg_quote($currency['symbol'], '/') . '|' . preg_quote($currency['isoCode'], '/') . '/', $compactPrice, $label . ': in the other currency');
        }

        $groupPrice = self::priceInfo($compact, $products['group price']);
        $factor = $currency['factor'];
        static::assertStringContainsString(number_format(self::GROUP_PRICE * $factor, 2), str_replace(',', '', $groupPrice), 'the customer-group price, converted');
        static::assertStringContainsString('list-price-price', self::priceInfo($compact, $products['reference and list price']), 'list price shown');
        static::assertStringContainsString('regulation-price', self::priceInfo($compact, $products['regulation price']), 'regulation price shown');
        static::assertStringContainsString('price-unit-reference', self::priceInfo($compact, $products['reference and list price']), 'reference price shown');
        static::assertStringContainsString('product-unit-label', self::priceInfo($compact, $products['reference and list price']), 'the reference-price label is never hidden');
    }

    /**
     * The cart placement's recommendations for the logged-in customer.
     *
     * @param array<string, mixed>|null $boxSettings
     */
    private function render(string $setupId, ?array $boxSettings): string
    {
        $existing = static::connection()->fetchOne(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
            ['placement' => CartPlacement::NAME, 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::repository('mn_recommendation_placement_setting')->upsert([[
            'id' => \is_string($existing) ? $existing : Uuid::randomHex(),
            'placement' => CartPlacement::NAME,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $setupId,
            'active' => true,
            'boxSettings' => $boxSettings,
        ]], static::adminContext());

        $response = $this->request('GET', static::storefrontUrl() . '/widgets/mn-recommendations?' . http_build_query(['placement' => CartPlacement::NAME]), xhr: true);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), substr(strip_tags((string) $response->getContent()), 0, 1000));

        return (string) $response->getContent();
    }

    /**
     * A currency of the base channel other than its default, with symbol and factor.
     *
     * @return array{id: string, symbol: string, isoCode: string, factor: float}
     */
    private function otherCurrency(): array
    {
        $row = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(c.id)) AS id, c.symbol, c.iso_code, c.factor
             FROM sales_channel_currency scc
             JOIN currency c ON c.id = scc.currency_id
             JOIN sales_channel sc ON sc.id = scc.sales_channel_id
             WHERE scc.sales_channel_id = :channel AND scc.currency_id <> sc.currency_id AND c.factor <> 1
             ORDER BY c.iso_code LIMIT 1',
            ['channel' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        if (!\is_array($row)) {
            // the seed environment is present (salesChannelId() didn't skip): a missing currency is a setup error, not a reason to skip R8
            static::fail('The base sales channel (MN_RECOMMENDATIONS_SALES_CHANNEL_ID) needs a second currency with a factor other than 1 for R8.');
        }

        return ['id' => (string) $row['id'], 'symbol' => (string) $row['symbol'], 'isoCode' => (string) $row['iso_code'], 'factor' => (float) $row['factor']];
    }

    /**
     * The product's <div class="product-price-info"> element.
     */
    private static function priceInfo(string $html, string $productId): string
    {
        $item = strpos($html, 'data-mn-recommendation-product="' . $productId . '"');
        static::assertNotFalse($item, 'box of ' . $productId);
        $start = strpos($html, '<div class="product-price-info">', $item);
        static::assertNotFalse($start, 'price of ' . $productId);

        $depth = 0;
        preg_match_all('/<div\b|<\/div\s*>/', $html, $tags, \PREG_OFFSET_CAPTURE, $start);
        foreach ($tags[0] as [$tag, $position]) {
            $depth += str_starts_with($tag, '</') ? -1 : 1;
            if ($depth === 0) {
                return substr($html, $start, $position + \strlen($tag) - $start);
            }
        }
        static::fail('unclosed price info of ' . $productId);
    }
}
