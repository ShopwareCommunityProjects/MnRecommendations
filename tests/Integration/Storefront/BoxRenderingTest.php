<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Storefront;

use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Tests\Integration\CrossCutting\CrossCuttingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Box settings in the storefront (FEAT-0002 T4): the parts a box shows (R1),
 * the compact size (R2) and the whole-box link without add-to-cart (R6).
 *
 * Renders the `cart` placement of the base sales channel through the widget
 * route (the same component the cart page includes), with the placement's
 * row kept aside and restored. Products: A (description), B (list price:
 * sale badge), C (a variant with one option: variant characteristics).
 * `core.listing.showReview` is switched on for the channel during the test,
 * so the rating part renders.
 */
class BoxRenderingTest extends CrossCuttingTestCase
{
    private const ALL_PARTS = BoxSettings::PARTS;

    /** Marker of each part in the box markup. */
    private const MARKERS = [
        BoxSettings::PART_IMAGE => 'class="product-image-wrapper"',
        BoxSettings::PART_NAME => 'class="product-name stretched-link"',
        BoxSettings::PART_PRICE => 'class="product-price-info"',
        BoxSettings::PART_RATING => 'class="product-rating"',
        BoxSettings::PART_VARIANT_CHARACTERISTICS => 'class="product-variant-characteristics"',
        BoxSettings::PART_ADD_TO_CART => 'class="product-action"',
    ];

    private const DESCRIPTION = 'class="product-description';

    private const BADGES = 'class="product-badges"';

    private const VARIANT_OPTION = 'MN-REC T4 red';

    /** @var array<string, string> label => product id */
    private array $products = [];

    private string $setupId;

    /** The channel's own showReview value before the test (null: inherited). */
    private mixed $showReview = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepPlacementSettings([CartPlacement::NAME], [static::salesChannelId()]);

        $own = static::connection()->fetchOne(
            'SELECT configuration_value FROM system_config WHERE configuration_key = :key AND sales_channel_id = :channel',
            ['key' => 'core.listing.showReview', 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        $this->showReview = \is_string($own) ? (json_decode($own, true, 512, \JSON_THROW_ON_ERROR)['_value'] ?? null) : null;
        static::service(SystemConfigService::class)->set('core.listing.showReview', true, static::salesChannelId());

        $this->products['A'] = $this->createProduct(['name' => 'MN-REC T4 A', 'description' => 'MN-REC T4 description of A.']);
        $this->products['B'] = $this->createProduct([
            'name' => 'MN-REC T4 B',
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 19.99, 'net' => 16.8, 'linked' => true, 'listPrice' => ['currencyId' => Defaults::CURRENCY, 'gross' => 29.99, 'net' => 25.2, 'linked' => true]]],
        ]);
        $optionId = Uuid::randomHex();
        $this->create('property_group', [
            'name' => 'MN-REC T4 colour',
            'displayType' => 'text',
            'sortingType' => 'alphanumeric',
            'options' => [['id' => $optionId, 'name' => self::VARIANT_OPTION]],
        ]);
        $parent = $this->createProduct(['name' => 'MN-REC T4 C']);
        $this->products['C'] = $this->create('product', [
            'parentId' => $parent,
            'productNumber' => 'MN-REC-T4-' . Uuid::randomHex(),
            'stock' => 10,
            'options' => [['id' => $optionId]],
        ]);
        $this->setupId = $this->createSetup(array_values($this->products), 'MN-REC T4 heading');
    }

    protected function tearDown(): void
    {
        try {
            static::service(SystemConfigService::class)->set('core.listing.showReview', $this->showReview, static::salesChannelId());
        } finally {
            parent::tearDown();
        }
    }

    // ---- R1: parts ---------------------------------------------------------------------

    public function testOnlyImageNameAndPriceShowsExactlyThoseParts(): void
    {
        $html = $this->render(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']]);

        foreach ([BoxSettings::PART_IMAGE, BoxSettings::PART_NAME, BoxSettings::PART_PRICE] as $part) {
            static::assertSame(3, substr_count($html, self::MARKERS[$part]), $part . ' in every box');
        }
        foreach ([BoxSettings::PART_RATING, BoxSettings::PART_VARIANT_CHARACTERISTICS, BoxSettings::PART_ADD_TO_CART] as $part) {
            static::assertStringNotContainsString(self::MARKERS[$part], $html, $part . ' not shown');
        }
        static::assertStringNotContainsString(self::DESCRIPTION, $html, 'the description is never shown with box settings');
        static::assertStringNotContainsString(self::BADGES, $html, 'compact: no badges');
        static::assertStringNotContainsString(self::VARIANT_OPTION, $html);
        static::assertStringNotContainsString('btn-buy', $html);
    }

    public function testBadgesGoWithTheImageInTheNormalSize(): void
    {
        $withImage = $this->render(['v' => 1, 'size' => 'normal', 'parts' => ['image', 'name', 'price']]);
        static::assertSame(3, substr_count($withImage, self::BADGES), 'normal size with the image: badges');
        static::assertStringContainsString('badge-discount', $withImage, 'B has a list price');
        static::assertStringNotContainsString(self::DESCRIPTION, $withImage, 'the description is never shown with box settings');

        $withoutImage = $this->render(['v' => 1, 'size' => 'normal', 'parts' => ['name', 'price']]);
        static::assertStringNotContainsString(self::BADGES, $withoutImage, 'no image: no badges');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function parts(): iterable
    {
        foreach (BoxSettings::PARTS as $part) {
            yield $part => [$part];
        }
    }

    #[DataProvider('parts')]
    public function testEachPartSwitchedOffAloneIsMissing(string $off): void
    {
        $parts = array_values(array_diff(self::ALL_PARTS, [$off]));
        $html = $this->render(['v' => 1, 'size' => 'normal', 'parts' => $parts]);

        static::assertStringNotContainsString(self::MARKERS[$off], $html, $off . ' is off');
        foreach ($parts as $part) {
            static::assertSame(3, substr_count($html, self::MARKERS[$part]), $part . ' is still in every box');
        }

        if ($off === BoxSettings::PART_VARIANT_CHARACTERISTICS) {
            static::assertStringNotContainsString(self::VARIANT_OPTION, $html, 'the variant product shows no characteristics');
        } else {
            static::assertStringContainsString(self::VARIANT_OPTION, $html, 'the variant product shows its characteristics');
        }
        if ($off === BoxSettings::PART_ADD_TO_CART) {
            static::assertStringNotContainsString('btn-buy', $html);
        }
        if ($off === BoxSettings::PART_NAME) {
            // the box stays a link to the product (R6) without showing the name
            static::assertSame(3, substr_count($html, 'mn-recommendations-box-name-link'));
        }
    }

    // ---- R2: size ----------------------------------------------------------------------

    public function testCompactHasTheClassAndTheCompactSliderOptions(): void
    {
        $html = $this->render(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']]);

        static::assertMatchesRegularExpression('/<div class="mn-recommendations cms-element-product-slider mn-recommendations-compact"/', $html);
        $options = self::sliderOptions($html);
        static::assertSame('110px', $options['productboxMinWidth']);
        static::assertSame(12, $options['slider']['gutter']);
    }

    public function testNormalHasNeitherTheClassNorTheCompactSliderOptions(): void
    {
        $html = $this->render(['v' => 1, 'size' => 'normal', 'parts' => self::ALL_PARTS]);

        static::assertStringNotContainsString('mn-recommendations-compact', $html);
        $options = self::sliderOptions($html);
        static::assertSame('300px', $options['productboxMinWidth'], 'the min width the template got (widget default)');
        static::assertSame(30, $options['slider']['gutter']);
    }

    /**
     * Normal size with all six parts is the box of the first release, without the
     * description (never shown with box settings) and with the item classes.
     */
    public function testNormalWithAllPartsEqualsTheFirstReleaseBoxWithoutTheDescription(): void
    {
        $normal = $this->render(['v' => 1, 'size' => 'normal', 'parts' => self::ALL_PARTS]);
        $legacy = $this->render(null);

        static::assertStringContainsString(self::DESCRIPTION, $legacy, 'the first-release box shows the description');
        $legacy = (string) preg_replace('/<p class="product-description[^"]*">.*?<\/p>/s', '', $legacy);
        $normal = str_replace(' class="product-slider-item mn-recommendations-box"', ' class="product-slider-item"', $normal);

        static::assertSame(self::squash($legacy), self::squash($normal));
    }

    // ---- R6: whole-box link ------------------------------------------------------------

    public function testWithoutAddToCartTheBoxLinksToTheProductWithTheName(): void
    {
        $html = $this->render(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']]);

        static::assertSame(3, substr_count($html, 'class="product-slider-item mn-recommendations-box mn-recommendations-box-link"'), 'whole-box modifier on every box');
        foreach ($this->products as $label => $productId) {
            $item = self::item($html, $productId);
            if (preg_match('/<a href="([^"]+)"\s+title="[^"]*"\s+class="product-name stretched-link"/', $item, $link) !== 1) {
                static::fail($label . ': the name is the link');
            }
            $this->assertProductUrl($productId, html_entity_decode($link[1]), $label);
        }
    }

    public function testWithoutAddToCartTheBoxLinksToTheProductWithoutTheName(): void
    {
        $html = $this->render(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'price']]);

        static::assertSame(3, substr_count($html, 'class="product-slider-item mn-recommendations-box mn-recommendations-box-link"'), 'whole-box modifier on every box');
        static::assertStringNotContainsString(self::MARKERS[BoxSettings::PART_NAME], $html);
        foreach ($this->products as $label => $productId) {
            $item = self::item($html, $productId);
            if (preg_match('/<a href="([^"]+)"\s+class="stretched-link mn-recommendations-box-name-link"\s+aria-label="([^"]+)"><\/a>/', $item, $link) !== 1) {
                static::fail($label . ': an empty link with a label');
            }
            $this->assertProductUrl($productId, html_entity_decode($link[1]), $label);
            static::assertStringStartsWith('MN-REC T4', $link[2], $label . ': labelled with the product name');
        }
    }

    public function testWithAddToCartTheBoxKeepsTheCoreLinkArea(): void
    {
        $html = $this->render(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price', 'addToCart']]);

        static::assertSame(3, substr_count($html, 'class="product-slider-item mn-recommendations-box"'), 'no whole-box modifier');
        static::assertStringNotContainsString('mn-recommendations-box-link', $html);
        static::assertSame(3, substr_count($html, 'btn-buy'));
    }

    // ---- helpers -----------------------------------------------------------------------

    /**
     * The cart placement's recommendations with the given box settings (null: none saved).
     *
     * @param array<string, mixed>|null $boxSettings
     */
    private function render(?array $boxSettings): string
    {
        $existing = static::connection()->fetchOne(
            'SELECT LOWER(HEX(id)) FROM mn_recommendation_placement_setting WHERE placement = :placement AND sales_channel_id = :channel',
            ['placement' => CartPlacement::NAME, 'channel' => Uuid::fromHexToBytes(static::salesChannelId())],
        );
        static::repository('mn_recommendation_placement_setting')->upsert([[
            'id' => \is_string($existing) ? $existing : Uuid::randomHex(),
            'placement' => CartPlacement::NAME,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $this->setupId,
            'active' => true,
            'boxSettings' => $boxSettings,
        ]], static::adminContext());

        $this->newBrowser();
        $response = $this->request('GET', static::storefrontUrl() . '/widgets/mn-recommendations?' . http_build_query(['placement' => CartPlacement::NAME]), xhr: true);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), substr(strip_tags((string) $response->getContent()), 0, 1000));
        $html = (string) $response->getContent();
        static::assertSame(array_values($this->products), self::shownProducts($html, CartPlacement::NAME), 'every product shown');

        return $html;
    }

    /**
     * @return array{productboxMinWidth: string, slider: array{gutter: int}}
     */
    private static function sliderOptions(string $html): array
    {
        if (preg_match('/data-product-slider-options="([^"]+)"/', $html, $match) !== 1) {
            static::fail('no match');
        }
        $options = json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($options);
        static::assertIsString($options['productboxMinWidth'] ?? null);
        static::assertIsArray($options['slider'] ?? null);
        static::assertIsInt($options['slider']['gutter'] ?? null);

        /** @var array{productboxMinWidth: string, slider: array{gutter: int}} $options */
        return $options;
    }

    /**
     * The markup of the slider item of a product (up to the next item or the controls).
     */
    private static function item(string $html, string $productId): string
    {
        $start = strpos($html, 'data-mn-recommendation-product="' . $productId . '"');
        static::assertNotFalse($start, 'item of ' . $productId);
        $end = strpos($html, 'class="product-slider-item', $start);
        $end = $end === false ? strpos($html, 'product-slider-controls-container', $start) : $end;
        static::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    private function assertProductUrl(string $productId, string $href, string $label): void
    {
        $seoPaths = static::connection()->fetchFirstColumn(
            'SELECT seo_path_info FROM seo_url WHERE foreign_key = :id AND sales_channel_id = :channel AND route_name = :route AND is_canonical = 1',
            ['id' => Uuid::fromHexToBytes($productId), 'channel' => Uuid::fromHexToBytes(static::salesChannelId()), 'route' => 'frontend.detail.page'],
        );
        $expected = array_map(static fn (mixed $path): string => static::storefrontUrl() . '/' . ltrim((string) $path, '/'), $seoPaths);
        $expected[] = static::storefrontUrl() . '/detail/' . $productId;
        static::assertContains($href, $expected, $label . ': links to the product page');
    }

    /**
     * Whitespace-insensitive markup: one space per whitespace run, none between tags.
     */
    private static function squash(string $html): string
    {
        $html = (string) preg_replace('/\s+/', ' ', $html);

        return trim((string) preg_replace('/>\s+</', '><', $html));
    }
}
