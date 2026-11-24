<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Placement;

use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Tests\Integration\CrossCutting\CrossCuttingTestCase;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * R9 (FEAT-0002): a placement of another extension offers the same box
 * settings, and they apply. With the example plugin (examples/MnRecommendationsExample)
 * installed, the merchandiser's box settings for `exampleCheckoutFinish`,
 * written through the Admin API as the placements tab does, decide the boxes
 * on the checkout finish page: compact image, name and price, and full boxes
 * again when switched back to "not customised". The example's template is the
 * first-release one; it needs no change.
 *
 * Skipped when the example plugin isn't installed (as in CI). To run it,
 * install the example as described in CLAUDE.md ("Example plugin").
 *
 * The test places a real order through the storefront (its own customer and
 * products) and deletes it afterwards.
 */
class ExamplePlacementBoxSettingsTest extends CrossCuttingTestCase
{
    private const PLACEMENT = 'exampleCheckoutFinish';

    private const COMPACT = ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']];

    /** @var list<string> orders placed by the test */
    private array $orders = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!static::service(PlacementRegistry::class)->has(self::PLACEMENT)) {
            static::markTestSkipped('The example plugin MnRecommendationsExample is not installed (placement ' . self::PLACEMENT . ' not registered); see CLAUDE.md, "Example plugin".');
        }
        $this->keepPlacementSettings([self::PLACEMENT], [static::salesChannelId()]);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->orders as $orderId) {
                static::repository('order')->delete([['id' => $orderId]], static::adminContext());
            }
            $this->orders = [];
        } finally {
            parent::tearDown();
        }
    }

    public function testBoxSettingsOfTheExamplePlacementApplyOnTheFinishPage(): void
    {
        $recommended = [];
        foreach (['A', 'B', 'C'] as $label) {
            $recommended[] = $this->createProduct(['name' => 'MN-REC T13 R9 ' . $label]);
        }
        $ordered = $this->createProduct(['name' => 'MN-REC T13 R9 ordered']);
        $setupId = $this->createSetup($recommended, 'MN-REC T13 R9 heading');

        // the merchandiser's setting, through the Admin API (validated as in the placements tab)
        $rowId = Uuid::randomHex();
        static::json(static::adminApi('POST', '/api/mn-recommendation-placement-setting', [
            'id' => $rowId,
            'placement' => self::PLACEMENT,
            'salesChannelId' => static::salesChannelId(),
            'setupId' => $setupId,
            'active' => true,
            'boxSettings' => self::COMPACT,
        ]), 204);

        $this->login($this->createCustomer()['email']);
        $this->addToCart($ordered);
        $finishUrl = $this->placeOrder();

        $html = $this->page($finishUrl);
        static::assertStringContainsString('class="mn-recommendations-example-finish', $html, 'the example renders its placement');
        $this->assertBoxes($html, $recommended, compact: true);

        // back to "not customised": the first-release full boxes
        static::json(static::adminApi('PATCH', '/api/mn-recommendation-placement-setting/' . $rowId, ['boxSettings' => null]), 204);
        $this->assertBoxes($this->page($finishUrl), $recommended, compact: false);
    }

    /**
     * Places the order of the current cart and returns the finish page URL.
     */
    private function placeOrder(): string
    {
        $response = $this->request('POST', static::storefrontUrl() . '/checkout/order', ['tos' => 'on']);
        static::assertTrue($response->isRedirection(), 'order placed: ' . substr(strip_tags((string) $response->getContent()), 0, 500));
        $location = (string) $response->headers->get('Location');
        if (preg_match('/orderId=([0-9a-f]{32})/', $location, $match) !== 1) {
            static::fail('redirect to the finish page: ' . $location);
        }
        $this->orders[] = $match[1];

        return str_starts_with($location, 'http') ? $location : self::origin(static::storefrontUrl()) . $location;
    }

    /**
     * @param list<string> $recommended
     */
    private function assertBoxes(string $html, array $recommended, bool $compact): void
    {
        $shown = self::shownProducts($html, self::PLACEMENT);
        sort($shown);
        sort($recommended);
        static::assertSame($recommended, $shown, 'every recommended product shown in the example placement');

        if (preg_match(
            '/<div class="(mn-recommendations [^"]*)"\s+data-mn-recommendation-setup="[0-9a-f]{32}"\s+data-mn-recommendation-placement="' . self::PLACEMENT . '"/',
            $html,
            $root,
        ) !== 1) {
            static::fail('no component root of the placement');
        }
        // the parts themselves are covered per part in BoxRenderingTest; here: the placement's settings apply
        static::assertSame($compact, \in_array('mn-recommendations-compact', explode(' ', $root[1]), true), 'compact size');
        static::assertSame($compact ? 0 : \count($recommended), substr_count($html, 'class="product-action"'), $compact ? 'no add-to-cart (not selected)' : 'full boxes with add-to-cart');
    }
}
