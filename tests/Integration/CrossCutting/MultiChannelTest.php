<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\CrossCutting;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * R27: the same setup in two sales channels with different languages and
 * currencies shows each channel's product names, heading and prices, and only
 * products visible in that channel.
 *
 *   S1  the base channel (its default language and currency)
 *   S3  tests/ci/seed/cross-cutting.php: German and another currency
 *
 *   CURRENT  the source product, visible in both
 *   BOTH     visible in both
 *   ONLY_S1  visible in S1 only
 *   ONLY_S3  visible in S3 only
 *
 * All have their own name per language and an explicit price per currency.
 * The setup is a ruleBased "same manufacturer" setup with a heading per language.
 */
class MultiChannelTest extends CrossCuttingTestCase
{
    private const S1_PRICE = 20.0;

    private const S3_PRICE = 33.0;

    public function testTheSetupShowsEachChannelsLanguageCurrencyAndVisibility(): void
    {
        $s3 = self::thirdChannel();
        $s1 = $this->channel(static::salesChannelId());
        static::assertNotSame($s1['languageId'], $s3['languageId'], 'different languages');
        static::assertNotSame($s1['currencyId'], $s3['currencyId'], 'different currencies');

        $manufacturerId = $this->create('product_manufacturer', ['name' => 'MN-REC T14 R27']);
        $taxId = static::connection()->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1');
        static::assertIsString($taxId);
        $products = [];
        foreach (['CURRENT' => [static::salesChannelId(), $s3['id']], 'BOTH' => [static::salesChannelId(), $s3['id']], 'ONLY_S1' => [static::salesChannelId()], 'ONLY_S3' => [$s3['id']]] as $name => $channels) {
            $products[$name] = $this->create('product', [
                'productNumber' => 'MN-REC-T14-R27-' . Uuid::randomHex() . '-' . $name,
                'stock' => 10,
                'active' => true,
                'taxId' => $taxId,
                'translations' => self::translations([$s1['languageId'] => 'MN-REC T14 ' . $name . ' (S1 language)', $s3['languageId'] => 'MN-REC T14 ' . $name . ' (S3 language)']),
                'manufacturerId' => $manufacturerId,
                'price' => [
                    ['currencyId' => Defaults::CURRENCY, 'gross' => self::S1_PRICE, 'net' => round(self::S1_PRICE / 1.19, 2), 'linked' => false],
                    ...($s1['currencyId'] !== Defaults::CURRENCY ? [['currencyId' => $s1['currencyId'], 'gross' => self::S1_PRICE, 'net' => round(self::S1_PRICE / 1.19, 2), 'linked' => false]] : []),
                    ['currencyId' => $s3['currencyId'], 'gross' => self::S3_PRICE, 'net' => round(self::S3_PRICE / 1.19, 2), 'linked' => false],
                ],
                'visibilities' => array_map(static fn (string $id): array => ['salesChannelId' => $id, 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL], $channels),
            ]);
        }
        $setupId = $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC T14 R27',
            'type' => RuleBasedType::NAME,
            'config' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
            'maxProducts' => 8,
            'active' => true,
            'translations' => self::translations([$s1['languageId'] => 'Heading in the S1 language', $s3['languageId'] => 'Heading in the S3 language'], 'heading'),
        ]);

        foreach ([['S1', static::salesChannelId(), $s1, self::S1_PRICE, 'ONLY_S1'], ['S3', $s3['id'], $s3, self::S3_PRICE, 'ONLY_S3']] as [$label, $salesChannelId, $channel, $price, $onlyHere]) {
            $context = $this->salesChannelContext(null, $salesChannelId);
            static::assertSame($channel['languageId'], $context->getLanguageId());
            static::assertSame($channel['currencyId'], $context->getCurrencyId());

            $result = static::service(RecommendationService::class)->recommend(
                RecommendationRequest::forProduct($setupId, 'mn-recommendations', $products['CURRENT']),
                $context,
            );

            // only the products visible in this channel, in the ruleBased order (product number)
            static::assertSame([$products['BOTH'], $products[$onlyHere]], array_values($result->getProducts()->getIds()), $label);
            static::assertSame('Heading in the ' . $label . ' language', $result->getHeading(), $label);
            foreach ($result->getProducts() as $product) {
                static::assertInstanceOf(SalesChannelProductEntity::class, $product);
                $name = array_search($product->getId(), $products, true);
                static::assertSame('MN-REC T14 ' . $name . ' (' . $label . ' language)', $product->getTranslation('name'), $label);
                static::assertEqualsWithDelta($price, $product->getCalculatedPrice()->getUnitPrice(), 0.001, $label . ' price in the channel currency');
            }

            // and as the shopper sees it, through the widget route on the channel's domain
            $html = $this->widgetHtml($channel['url'], $setupId, $products['CURRENT']);
            static::assertSame([$products['BOTH'], $products[$onlyHere]], self::shownProducts($html, 'mn-recommendations'), $label);
            static::assertStringContainsString('Heading in the ' . $label . ' language', $html);
            static::assertStringContainsString('MN-REC T14 BOTH (' . $label . ' language)', $html);
            static::assertStringNotContainsString($label === 'S1' ? '(S3 language)' : '(S1 language)', $html);
            static::assertStringContainsString($channel['currencySymbol'], $html, $label . ' currency symbol');
            $other = $label === 'S1' ? $s3 : $s1;
            static::assertStringNotContainsString($other['currencySymbol'], $html, $label . ' no other currency');
        }
    }

    private function widgetHtml(string $baseUrl, string $setupId, string $productId): string
    {
        $this->newBrowser();
        $response = $this->request('GET', rtrim($baseUrl, '/') . '/widgets/mn-recommendations?' . http_build_query([
            'placement' => 'mn-recommendations',
            'setupId' => $setupId,
            'productId' => $productId,
        ]), xhr: true);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), substr((string) $response->getContent(), 0, 500));

        return (string) $response->getContent();
    }

    /**
     * @return array{id: string, languageId: string, currencyId: string, currencySymbol: string, url: string}
     */
    private static function thirdChannel(): array
    {
        $id = self::env('MN_RECOMMENDATIONS_CROSS_CUTTING_SALES_CHANNEL_ID', 'tests/ci/seed/cross-cutting.php');
        $url = self::env('MN_RECOMMENDATIONS_CROSS_CUTTING_SALES_CHANNEL_URL', 'tests/ci/seed/cross-cutting.php');

        return [...self::channelRow($id), 'url' => $url];
    }

    /**
     * @return array{id: string, languageId: string, currencyId: string, currencySymbol: string, url: string}
     */
    private function channel(string $id): array
    {
        return [...self::channelRow($id), 'url' => static::storefrontUrl()];
    }

    /**
     * @return array{id: string, languageId: string, currencyId: string, currencySymbol: string}
     */
    private static function channelRow(string $id): array
    {
        $row = static::connection()->fetchAssociative(
            'SELECT LOWER(HEX(sales_channel.language_id)) AS languageId, LOWER(HEX(sales_channel.currency_id)) AS currencyId, currency.symbol AS currencySymbol
             FROM sales_channel INNER JOIN currency ON currency.id = sales_channel.currency_id WHERE sales_channel.id = :id',
            ['id' => Uuid::fromHexToBytes($id)],
        );
        static::assertIsArray($row);

        return ['id' => $id, 'languageId' => (string) $row['languageId'], 'currencyId' => (string) $row['currencyId'], 'currencySymbol' => (string) $row['currencySymbol']];
    }

    /**
     * A translations payload; the system language gets the first text if it has none.
     *
     * @param array<string, string> $byLanguage
     *
     * @return array<string, array<string, string>>
     */
    private static function translations(array $byLanguage, string $field = 'name'): array
    {
        $translations = [];
        foreach ($byLanguage as $languageId => $text) {
            $translations[$languageId] = [$field => $text];
        }
        $translations[Defaults::LANGUAGE_SYSTEM] ??= [$field => (string) reset($byLanguage)];

        return $translations;
    }
}
