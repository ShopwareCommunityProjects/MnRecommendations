<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Storefront;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\BoxSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * R3 (FEAT-0002): each Shopping Experiences element on a page shows its own
 * box settings, whether its setup is rendered into the page or loaded through
 * a placeholder from the widget route. Elements without saved settings (slot
 * key missing, or value null as the administration stores it for an untouched
 * element) keep the first-release boxes and widget URL (R5).
 *
 * One product page per test with three elements; each element's setup shows
 * its own product, so the boxes can be told apart.
 */
class ElementBoxSettingsTest extends StorefrontTestCase
{
    private const COMPACT = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']];

    private const NORMAL = ['v' => 1, 'size' => 'normal', 'parts' => ['name', 'price', 'addToCart']];

    public function testElementsRenderedIntoThePageShowTheirOwnSettings(): void
    {
        [$compact, $normal, $untouched] = $this->elements(WidgetFakeType::DIRECT_NAME);
        $host = $this->createProduct(['cmsPageId' => $this->createLayout([$compact, $normal, $untouched])]);

        $html = $this->page($host);

        static::assertStringNotContainsString('data-mn-recommendation-placement="mn-recommendations" data-mn-recommendation-setup', (string) preg_replace('/\s+/', ' ', $html), 'rendered directly, no element placeholder');
        $this->assertCompact($html, $compact);
        $this->assertNormal($html, $normal);
        $this->assertFirstRelease($html, $untouched);
    }

    public function testPlaceholderElementsCarryTheirOwnSettingsToTheWidget(): void
    {
        [$compact, $normal, $untouched, $missing] = $this->elements(WidgetFakeType::NAME, withMissingKey: true);
        $host = $this->createProduct(['cmsPageId' => $this->createLayout([$compact, $normal, $untouched, $missing])]);

        $html = $this->page($host);

        static::assertStringNotContainsString('data-mn-recommendation-product=', $html, 'shopper-specific: only placeholders in the page');

        $query = $this->widgetQuery($html, $compact['setupId']);
        static::assertSame(['compact', 'image,name,price'], [$query['boxSize'] ?? null, $query['boxParts'] ?? null]);
        $this->assertCompact($this->widget($query), $compact);

        $query = $this->widgetQuery($html, $normal['setupId']);
        static::assertSame(['normal', 'name,price,addToCart'], [$query['boxSize'] ?? null, $query['boxParts'] ?? null]);
        $this->assertNormal($this->widget($query), $normal);

        foreach ([$untouched, $missing] as $element) {
            $query = $this->widgetQuery($html, $element['setupId']);
            static::assertSame(
                ['placement', 'setupId', 'productId', 'boxLayout', 'displayMode', 'elMinWidth'],
                array_keys($query),
                'the first-release widget URL: no boxSize/boxParts',
            );
            $this->assertFirstRelease($this->widget($query), $element);
        }
    }

    // ---- assertions -----------------------------------------------------------------

    /**
     * @param array{setupId: string, productId: string} $element
     */
    private function assertCompact(string $html, array $element): void
    {
        static::assertSame(['mn-recommendations', 'cms-element-product-slider', 'mn-recommendations-compact'], self::rootClasses($html, $element['setupId']));
        static::assertSame(['product-slider-item', 'mn-recommendations-box', 'mn-recommendations-box-link'], self::itemClasses($html, $element));
        $item = self::item($html, $element);
        static::assertStringContainsString('class="product-image-wrapper"', $item);
        static::assertStringContainsString('class="product-name stretched-link"', $item);
        static::assertStringContainsString('class="product-price-info"', $item);
        static::assertStringNotContainsString('class="product-action"', $item);
    }

    /**
     * @param array{setupId: string, productId: string} $element
     */
    private function assertNormal(string $html, array $element): void
    {
        static::assertSame(['mn-recommendations', 'cms-element-product-slider'], self::rootClasses($html, $element['setupId']));
        static::assertSame(['product-slider-item', 'mn-recommendations-box'], self::itemClasses($html, $element));
        $item = self::item($html, $element);
        static::assertStringNotContainsString('class="product-image-wrapper"', $item, 'image switched off');
        static::assertStringContainsString('class="product-name stretched-link"', $item);
        static::assertStringContainsString('class="product-action"', $item);
    }

    /**
     * @param array{setupId: string, productId: string} $element
     */
    private function assertFirstRelease(string $html, array $element): void
    {
        static::assertSame(['mn-recommendations', 'cms-element-product-slider'], self::rootClasses($html, $element['setupId']));
        static::assertSame(['product-slider-item'], self::itemClasses($html, $element));
        $item = self::item($html, $element);
        static::assertStringContainsString('class="product-image-wrapper"', $item);
        static::assertStringContainsString('class="product-action"', $item);
    }

    // ---- data -----------------------------------------------------------------------

    /**
     * Elements with compact settings, normal settings, value null and (optionally) no key.
     *
     * @return list<array{setupId: string, productId: string, boxSettings: array<string, mixed>|false|null}>
     */
    private function elements(string $type, bool $withMissingKey = false): array
    {
        $elements = [];
        foreach ([self::COMPACT, self::NORMAL, null, ...($withMissingKey ? [false] : [])] as $boxSettings) {
            $productId = $this->createProduct();
            $elements[] = ['setupId' => $this->createSetup([$productId], null, $type), 'productId' => $productId, 'boxSettings' => $boxSettings];
        }

        return $elements;
    }

    /**
     * A product page layout with one element per entry (boxSettings false: the key is missing).
     *
     * @param list<array{setupId: string, productId: string, boxSettings: array<string, mixed>|false|null}> $elements
     */
    private function createLayout(array $elements): string
    {
        $blocks = [];
        foreach ($elements as $position => $element) {
            $config = [
                'source' => ['source' => 'static', 'value' => 'fixed'],
                'setupId' => ['source' => 'static', 'value' => $element['setupId']],
                'boxLayout' => ['source' => 'static', 'value' => 'standard'],
                'displayMode' => ['source' => 'static', 'value' => 'standard'],
                'elMinWidth' => ['source' => 'static', 'value' => '300px'],
            ];
            if ($element['boxSettings'] !== false) {
                $config['boxSettings'] = ['source' => 'static', 'value' => $element['boxSettings']];
                static::assertSame([], BoxSettings::validate($element['boxSettings']), 'the test saves valid settings');
            }
            $blocks[] = [
                'type' => 'mn-recommendations',
                'position' => $position,
                'sectionPosition' => 'main',
                'slots' => [['type' => RecommendationsCmsElementResolver::TYPE, 'slot' => 'recommendations', 'config' => $config]],
            ];
        }

        return $this->create('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC element box settings test layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => $blocks]],
        ]);
    }

    // ---- requests -------------------------------------------------------------------

    private function page(string $productId): string
    {
        $response = $this->storefront('/detail/' . $productId);
        if ($response->isRedirection()) {
            $location = (string) $response->headers->get('Location');
            $response = $this->storefront(substr($location, \strlen(static::storefrontUrl())));
        }
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return (string) $response->getContent();
    }

    /**
     * The query of the widget URL of a setup's placeholder, as rendered into the page.
     *
     * @return array<string, string>
     */
    private function widgetQuery(string $html, string $setupId): array
    {
        $pattern = '/data-mn-recommendation-widget-options="([^"]*)"\s+data-mn-recommendation-placement="mn-recommendations"\s+data-mn-recommendation-setup="' . $setupId . '"/';
        static::assertSame(1, preg_match($pattern, $html, $match), 'placeholder of ' . $setupId);
        $options = json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($options);
        static::assertIsString($options['url'] ?? null);
        $url = $options['url'];
        static::assertStringContainsString('/widgets/mn-recommendations?', $url);
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);

        $strings = [];
        foreach ($query as $key => $value) {
            static::assertIsString($value);
            $strings[(string) $key] = $value;
        }

        return $strings;
    }

    /**
     * @param array<string, string> $query
     */
    private function widget(array $query): string
    {
        $response = $this->storefront('/widgets/mn-recommendations', $query, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return (string) $response->getContent();
    }

    // ---- markup ---------------------------------------------------------------------

    /**
     * @return list<string>
     */
    private static function rootClasses(string $html, string $setupId): array
    {
        $pattern = '/<div class="(mn-recommendations [^"]*)"\s+data-mn-recommendation-setup="' . $setupId . '"/';
        static::assertSame(1, preg_match_all($pattern, $html, $match), 'one component of ' . $setupId);

        return explode(' ', $match[1][0]);
    }

    /**
     * @param array{setupId: string, productId: string} $element
     *
     * @return list<string>
     */
    private static function itemClasses(string $html, array $element): array
    {
        $pattern = '/<div class="(product-slider-item[^"]*)"\s+data-mn-recommendation-setup="' . $element['setupId'] . '"\s+data-mn-recommendation-placement="mn-recommendations"\s+data-mn-recommendation-type="[^"]*"\s+data-mn-recommendation-product="' . $element['productId'] . '"/';
        static::assertSame(1, preg_match_all($pattern, $html, $match), 'one box of ' . $element['productId']);

        return explode(' ', $match[1][0]);
    }

    /**
     * The markup of a product's box, up to the slider controls of its component.
     *
     * @param array{setupId: string, productId: string} $element
     */
    private static function item(string $html, array $element): string
    {
        $start = strpos($html, 'data-mn-recommendation-product="' . $element['productId'] . '"');
        static::assertNotFalse($start);
        $end = strpos($html, 'product-slider-controls-container', $start);
        static::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }
}
