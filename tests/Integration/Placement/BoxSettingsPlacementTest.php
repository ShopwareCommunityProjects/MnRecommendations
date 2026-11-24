<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Placement;

use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Tests\Integration\CrossCutting\CrossCuttingTestCase;
use Mn\Recommendations\Tests\Integration\Regression\BoxBaselineTest;
use Mn\Recommendations\Type\RecentlyViewed\ConsentCookie;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * R4 (FEAT-0002 T4): box settings per placement and sales channel. For each of
 * autoRecentlyViewed (widget response), cart, offcanvasCart and checkout:
 * S1 (the base sales channel) set to compact with image, name and price renders
 * compact boxes, while S2 (a channel without box settings) still renders the
 * first-release boxes.
 *
 * S2 is the sales channel BoxBaselineTest creates for itself: while S1's row
 * with box settings exists, the matching BoxBaselineTest case runs and compares
 * S2's markup with T2's committed fixture (R5). That case is skipped, or fails
 * with MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1, in a shop whose environment
 * differs from the fixtures', exactly as BoxBaselineTest itself.
 *
 * S1's placement rows are kept aside and restored (CrossCuttingTestCase).
 */
class BoxSettingsPlacementTest extends CrossCuttingTestCase
{
    private const COMPACT = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']];

    /** @var list<string> recommended products */
    private array $recommended = [];

    private string $inCart;

    public static function tearDownAfterClass(): void
    {
        try {
            // removes S2, the channel the BoxBaselineTest cases created
            BoxBaselineTest::tearDownAfterClass();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->keepPlacementSettings(
            [AutoRecentlyViewedPlacement::NAME, CartPlacement::NAME, OffcanvasCartPlacement::NAME, CheckoutPlacement::NAME],
            [static::salesChannelId()],
        );
        foreach (['A', 'B', 'C'] as $label) {
            $this->recommended[] = $this->createProduct(['name' => 'MN-REC T4 R4 ' . $label]);
        }
        $this->inCart = $this->createProduct(['name' => 'MN-REC T4 R4 in cart']);
    }

    public function testAutomaticBlockWidget(): void
    {
        $this->setCompact(AutoRecentlyViewedPlacement::NAME, $this->create('mn_recommendation_setup', [
            'name' => 'MN-REC T4 R4 recently viewed',
            'type' => 'recentlyViewed',
            'maxProducts' => 8,
            'active' => true,
        ]));
        $this->cookies[ConsentCookie::NAME] = ConsentCookie::VALUE;
        foreach ($this->recommended as $productId) {
            $record = $this->request('POST', static::storefrontUrl() . '/mn-recommendations/recently-viewed', ['productId' => $productId], xhr: true);
            static::assertSame(Response::HTTP_NO_CONTENT, $record->getStatusCode(), 'recorded');
            usleep(2000);
        }

        $response = $this->request('GET', static::storefrontUrl() . '/widgets/mn-recommendations?' . http_build_query([
            'placement' => AutoRecentlyViewedPlacement::NAME,
            'productId' => $this->inCart,
        ]), xhr: true);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $this->assertCompact((string) $response->getContent(), AutoRecentlyViewedPlacement::NAME);
        $this->assertS2MatchesTheBaseline('testAutomaticBlockWidgetResponse');
        $this->assertS2MatchesTheBaseline('testAutomaticBlockPlaceholderOnAPage');
    }

    public function testCart(): void
    {
        $this->setCompact(CartPlacement::NAME, $this->createSetup($this->recommended, 'MN-REC T4 R4 heading'));
        $this->addToCart($this->inCart);

        $this->assertCompact($this->page(static::storefrontUrl() . '/checkout/cart'), CartPlacement::NAME);
        $this->assertS2MatchesTheBaseline('testCart');
    }

    public function testOffcanvasCart(): void
    {
        $this->setCompact(OffcanvasCartPlacement::NAME, $this->createSetup($this->recommended, 'MN-REC T4 R4 heading'));
        $this->addToCart($this->inCart);

        $response = $this->request('GET', static::storefrontUrl() . '/checkout/offcanvas', xhr: true);
        static::assertSame(Response::HTTP_OK, $response->getStatusCode());

        $this->assertCompact((string) $response->getContent(), OffcanvasCartPlacement::NAME);
        $this->assertS2MatchesTheBaseline('testOffcanvasCart');
    }

    public function testConfirm(): void
    {
        $this->setCompact(CheckoutPlacement::NAME, $this->createSetup($this->recommended, 'MN-REC T4 R4 heading'));
        $this->login($this->createCustomer()['email']);
        $this->addToCart($this->inCart);

        $this->assertCompact($this->page(static::storefrontUrl() . '/checkout/confirm'), CheckoutPlacement::NAME);
        $this->assertS2MatchesTheBaseline('testConfirm');
    }

    private function setCompact(string $placement, string $setupId): void
    {
        static::repository('mn_recommendation_placement_setting')->upsert([[
            'id' => Uuid::randomHex(),
            'placement' => $placement,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $setupId,
            'active' => true,
            'boxSettings' => self::COMPACT,
        ]], static::adminContext());
    }

    /**
     * S1: the placement's recommendations are compact boxes with image, name and price only.
     */
    private function assertCompact(string $html, string $placement): void
    {
        // (recently viewed shows the newest first)
        $shown = array_values(array_unique(self::shownProducts($html, $placement)));
        sort($shown);
        $expected = $this->recommended;
        sort($expected);
        static::assertSame($expected, $shown, $placement . ': every product shown');
        static::assertSame(1, preg_match(
            '/<div class="mn-recommendations cms-element-product-slider mn-recommendations-compact"\s+data-mn-recommendation-setup="[0-9a-f]{32}"\s+data-mn-recommendation-placement="' . $placement . '"/',
            $html,
        ), $placement . ': compact root');
        if (preg_match('/data-product-slider-options="([^"]+)"/', $html, $match) !== 1) {
            static::fail('no match');
        }
        $options = json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($options);
        static::assertSame('110px', $options['productboxMinWidth'] ?? null, $placement . ': compact min width (the placement template\'s elMinWidth is ignored)');
        static::assertIsArray($options['slider'] ?? null);
        static::assertSame(12, $options['slider']['gutter'] ?? null, $placement . ': compact gutter');

        static::assertSame(3, substr_count($html, 'class="product-slider-item mn-recommendations-box mn-recommendations-box-link"'), $placement . ': whole-box links');
        static::assertSame(3, substr_count($html, 'class="product-image-wrapper"'), $placement . ': image');
        static::assertSame(3, substr_count($html, 'class="product-name stretched-link"'), $placement . ': name');
        static::assertSame(3, substr_count($html, 'class="product-price-info"'), $placement . ': price');
        foreach (['product-rating', 'product-variant-characteristics', 'product-description', 'product-action', 'product-badges'] as $part) {
            static::assertStringNotContainsString('class="' . $part, $html, $placement . ': no ' . $part);
        }
    }

    /**
     * S2: runs the BoxBaselineTest case in its own sales channel, which has no box settings.
     */
    /**
     * @param non-empty-string $case
     */
    private function assertS2MatchesTheBaseline(string $case): void
    {
        $baseline = new BoxBaselineTest($case);
        // setUp/tearDown are protected: called in the baseline's own scope, as PHPUnit would
        $call = \Closure::bind(static function (BoxBaselineTest $test, string $method): void {
            $test->{$method}();
        }, null, BoxBaselineTest::class);

        $call($baseline, 'setUp');
        try {
            $call($baseline, $case);
        } finally {
            $call($baseline, 'tearDown');
        }
    }
}
