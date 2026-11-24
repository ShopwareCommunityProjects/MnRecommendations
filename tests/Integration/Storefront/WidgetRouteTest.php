<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Storefront;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\SetupLoader;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The uncached widget route through the kernel: 204 for an empty result,
 * the component HTML for a result, no-cache headers, and placements read
 * their setup from the placement settings, never from the query (R20, R29).
 * Box settings (FEAT-0002): the element path reads boxSize/boxParts from the
 * query, repaired when invalid; placement paths use their saved settings only.
 */
class WidgetRouteTest extends StorefrontTestCase
{
    /** An unregistered placement name: allows every type, like autoRecentlyViewed with a recentlyViewed setup. */
    private const PLACEMENT = 'mnRecommendationsWidgetTest';

    public function testEmptyResultAnswers204WithoutCaching(): void
    {
        $setupId = $this->createSetup([]);

        $response = $this->widget(['setupId' => $setupId]);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame('', (string) $response->getContent());
        $this->assertNotCacheable($response);
    }

    public function testResultAnswersTheComponentWithoutCaching(): void
    {
        $productId = $this->createProduct();
        $setupId = $this->createSetup([$productId], 'MN-REC widget heading');

        $response = $this->widget(['setupId' => $setupId, 'boxLayout' => 'minimal']);

        $html = (string) $response->getContent();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $html);
        static::assertStringContainsString('data-mn-recommendation-setup="' . $setupId . '"', $html);
        static::assertStringContainsString('data-mn-recommendation-placement="mn-recommendations"', $html);
        static::assertStringContainsString('data-mn-recommendation-type="' . WidgetFakeType::NAME . '"', $html);
        static::assertStringContainsString('data-mn-recommendation-product="' . $productId . '"', $html);
        static::assertStringContainsString('MN-REC widget heading', $html);
        static::assertStringContainsString('data-product-slider="true"', $html);
        static::assertStringNotContainsString('<html', $html, 'only the component, not a page');
        $this->assertNotCacheable($response);
    }

    public function testCurrentProductIsNotRecommended(): void
    {
        $current = $this->createProduct();
        $other = $this->createProduct();
        $setupId = $this->createSetup([$current, $other]);

        $html = (string) $this->widget(['setupId' => $setupId, 'productId' => $current])->getContent();

        static::assertStringContainsString('data-mn-recommendation-product="' . $other . '"', $html);
        static::assertStringNotContainsString('data-mn-recommendation-product="' . $current . '"', $html);
    }

    public function testPlacementUsesTheConfiguredSetupNotTheQuery(): void
    {
        $configured = $this->createSetup([$this->createProduct()]);
        $requested = $this->createSetup([$this->createProduct()]);
        $settingId = $this->create('mn_recommendation_placement_setting', [
            'placement' => self::PLACEMENT,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $configured,
            'active' => true,
        ]);

        $html = (string) $this->widget(['placement' => self::PLACEMENT, 'setupId' => $requested])->getContent();
        static::assertStringContainsString('data-mn-recommendation-setup="' . $configured . '"', $html);
        static::assertStringContainsString('data-mn-recommendation-placement="' . self::PLACEMENT . '"', $html);
        static::assertStringNotContainsString($requested, $html);

        static::repository('mn_recommendation_placement_setting')->update([['id' => $settingId, 'active' => false]], static::adminContext());
        $response = $this->widget(['placement' => self::PLACEMENT, 'setupId' => $requested]);
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), 'an inactive placement shows nothing, whatever setup is sent');
    }

    public function testPlacementWithoutSettingAndInvalidInputAnswer204(): void
    {
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget(['placement' => self::PLACEMENT . 'None'])->getStatusCode());
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget([])->getStatusCode());
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget(['setupId' => 'nope'])->getStatusCode());
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget(['setupId' => Uuid::randomHex()])->getStatusCode());
        static::assertSame(Response::HTTP_NO_CONTENT, $this->widget(['setupId' => strtoupper(Uuid::randomHex())])->getStatusCode());

        // uppercase ids are valid (Uuid::isValid() alone rejects them)
        $current = $this->createProduct();
        $other = $this->createProduct();
        $setupId = $this->createSetup([$current, $other]);
        $html = (string) $this->widget(['setupId' => strtoupper($setupId), 'productId' => strtoupper($current)])->getContent();
        static::assertStringContainsString('data-mn-recommendation-setup="' . $setupId . '"', $html);
        static::assertStringContainsString('data-mn-recommendation-product="' . $other . '"', $html);
        static::assertStringNotContainsString('data-mn-recommendation-product="' . $current . '"', $html);
    }

    public function testElementBoxSettingsFromTheQuery(): void
    {
        $productId = $this->createProduct();
        $setupId = $this->createSetup([$productId]);

        $compact = (string) $this->widget(['setupId' => $setupId, 'boxSize' => 'compact', 'boxParts' => 'image,name,price'])->getContent();
        static::assertStringContainsString('class="mn-recommendations cms-element-product-slider mn-recommendations-compact"', $compact);
        static::assertStringContainsString('class="product-slider-item mn-recommendations-box mn-recommendations-box-link"', $compact);
        static::assertStringNotContainsString('class="product-action"', $compact, 'no add-to-cart part');

        $normal = (string) $this->widget(['setupId' => $setupId, 'boxSize' => 'normal', 'boxParts' => 'image,name,price,addToCart'])->getContent();
        static::assertStringNotContainsString('mn-recommendations-compact', $normal);
        static::assertStringContainsString('class="product-slider-item mn-recommendations-box"', $normal);
        static::assertStringContainsString('class="product-action"', $normal);

        $legacy = (string) $this->widget(['setupId' => $setupId])->getContent();
        static::assertStringNotContainsString('mn-recommendations-box', $legacy, 'without boxSize/boxParts: the first-release boxes');
    }

    public function testInvalidBoxQueryValuesFallBackSafely(): void
    {
        $productId = $this->createProduct();
        $setupId = $this->createSetup([$productId]);

        // unknown size and parts are repaired: normal size, the name only (name or image is always shown)
        $repaired = $this->widget(['setupId' => $setupId, 'boxSize' => '"><script>', 'boxParts' => 'price<script>,bogus']);
        $html = (string) $repaired->getContent();
        static::assertSame(Response::HTTP_OK, $repaired->getStatusCode(), $html);
        static::assertStringNotContainsString('<script>', $html);
        static::assertStringNotContainsString('mn-recommendations-compact', $html);
        static::assertStringContainsString('class="product-slider-item mn-recommendations-box mn-recommendations-box-link"', $html);
        static::assertStringContainsString('class="product-name stretched-link"', $html);
        static::assertStringNotContainsString('class="product-image-wrapper"', $html);

        // a non-string value means no box settings: the first-release boxes
        $request = Request::create(static::storefrontUrl() . '/widgets/mn-recommendations', 'GET', ['setupId' => $setupId, 'boxSize' => ['compact'], 'boxParts' => 'image']);
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        // same memo resets as storefront() does before each request (LRN-0003)
        static::service(PlacementSettings::class)->reset();
        static::service(SetupLoader::class)->reset();
        static::service(AssignmentResolver::class)->reset();
        $response = static::kernel()->handle($request);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertStringNotContainsString('mn-recommendations-box', (string) $response->getContent());
    }

    public function testPlacementIgnoresBoxSettingsFromTheQuery(): void
    {
        $settingId = $this->create('mn_recommendation_placement_setting', [
            'placement' => self::PLACEMENT,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $this->createSetup([$this->createProduct()]),
            'active' => true,
        ]);
        $query = ['placement' => self::PLACEMENT, 'boxSize' => 'compact', 'boxParts' => 'name'];

        $html = (string) $this->widget($query)->getContent();
        static::assertStringContainsString('data-mn-recommendation-placement="' . self::PLACEMENT . '"', $html);
        static::assertStringNotContainsString('mn-recommendations-box', $html, 'no saved settings: the first-release boxes, whatever the URL says');

        static::repository('mn_recommendation_placement_setting')->update([[
            'id' => $settingId,
            'boxSettings' => ['v' => 1, 'size' => 'normal', 'parts' => ['image', 'name', 'price', 'addToCart']],
        ]], static::adminContext());
        $html = (string) $this->widget($query)->getContent();
        static::assertStringNotContainsString('mn-recommendations-compact', $html, 'the saved settings win over the URL');
        static::assertStringContainsString('class="product-slider-item mn-recommendations-box"', $html);
        static::assertStringContainsString('class="product-action"', $html);
    }

    public function testVariantPageExcludesTheParentAndSiblingVariants(): void
    {
        $parent = $this->createProduct();
        $variant = $this->createVariant($parent);
        $sibling = $this->createVariant($parent);
        $other = $this->createProduct();
        $setupId = $this->createSetup([$parent, $sibling, $variant, $other]);

        $response = $this->widget(['setupId' => $setupId, 'productId' => $variant, 'parentProductId' => $parent]);

        $html = (string) $response->getContent();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), $html);
        static::assertStringContainsString('data-mn-recommendation-product="' . $other . '"', $html);
        foreach ([$parent, $variant, $sibling] as $family) {
            static::assertStringNotContainsString('data-mn-recommendation-product="' . $family . '"', $html);
        }
    }

    private function createVariant(string $parentId): string
    {
        return $this->create('product', [
            'parentId' => $parentId,
            'productNumber' => 'MN-REC-SF-V-' . Uuid::randomHex(),
            'stock' => 10,
        ]);
    }

    private function assertNotCacheable(Response $response): void
    {
        $cacheControl = (string) $response->headers->get('Cache-Control');
        static::assertStringContainsString('no-store', $cacheControl, $cacheControl);
        static::assertFalse($response->isCacheable(), $cacheControl);
    }

    /**
     * @param array<string, string> $query
     */
    private function widget(array $query): Response
    {
        return $this->storefront('/widgets/mn-recommendations', $query, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }
}
