<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Storefront;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Symfony\Component\HttpFoundation\Response;

/**
 * FEAT-0007: the element with source "assigned" and presentation "tabs" shows a
 * product's setups as tabs in the order of the product's assignments, titled by
 * the setups' headings, in core cross-selling markup; shopper-specific setups get
 * a tab with a placeholder. One setup: a plain slider. Source "fixed" never tabs.
 * Removing empty tabs in the browser is MnRecommendationTabs' job (checked in the
 * browser, not here).
 */
class ElementTabsTest extends StorefrontTestCase
{
    public function testAssignedSetupsAsTabsInAssignmentOrder(): void
    {
        $second = $this->createSetup([$this->createProduct()], 'MN-REC tab second', WidgetFakeType::DIRECT_NAME);
        $first = $this->createSetup([$this->createProduct()], 'MN-REC tab first', WidgetFakeType::DIRECT_NAME);
        $placeholder = $this->createSetup([$this->createProduct()], 'MN-REC tab later', WidgetFakeType::NAME);
        $host = $this->createProduct(['cmsPageId' => $this->createLayout('assigned', 'tabs')]);
        $this->assign($host, [$first, $second, $placeholder]);

        $html = $this->page($host);

        static::assertStringContainsString('data-mn-recommendation-tabs="true"', $html);
        static::assertStringContainsString('data-cross-selling="true"', $html, 'core CrossSelling rebuilds sliders of shown tabs');
        static::assertSame(3, preg_match_all('/<a class="nav-link product-detail-tab-navigation-link[^"]*"/', $html));
        $titles = preg_match_all('/role="tab"\s+title="([^"]*)"/', $html, $matches) ? $matches[1] : [];
        static::assertSame(['MN-REC tab first', 'MN-REC tab second', 'MN-REC tab later'], $titles);
        static::assertMatchesRegularExpression('/class="tab-pane fade show active"[^>]*>\s*<div class="mn-recommendations[^"]*"\s+data-mn-recommendation-setup="' . $first . '"/', $html, 'first tab open, rendered directly');
        static::assertMatchesRegularExpression('/data-mn-recommendation-placement="mn-recommendations"\s+data-mn-recommendation-setup="' . $placeholder . '"/', $html, 'shopper-specific setup: placeholder in its tab');
    }

    public function testOneSetupOrFixedSourceHasNoTabs(): void
    {
        $setup = $this->createSetup([$this->createProduct()], 'MN-REC single', WidgetFakeType::DIRECT_NAME);
        $other = $this->createSetup([$this->createProduct()], 'MN-REC other', WidgetFakeType::DIRECT_NAME);

        $single = $this->createProduct(['cmsPageId' => $this->createLayout('assigned', 'tabs')]);
        $this->assign($single, [$setup]);
        $html = $this->page($single);
        static::assertStringNotContainsString('data-mn-recommendation-tabs', $html);
        static::assertStringContainsString('data-mn-recommendation-setup="' . $setup . '"', $html);

        $fixed = $this->createProduct(['cmsPageId' => $this->createLayout('fixed', 'tabs', $setup)]);
        $this->assign($fixed, [$setup, $other]);
        static::assertStringNotContainsString('data-mn-recommendation-tabs', $this->page($fixed));
    }

    /**
     * @param list<string> $setupIds
     */
    private function assign(string $productId, array $setupIds): void
    {
        foreach ($setupIds as $position => $setupId) {
            $this->create('mn_recommendation_product_assignment', ['productId' => $productId, 'setupId' => $setupId, 'position' => $position]);
        }
    }

    private function createLayout(string $source, string $presentation, ?string $setupId = null): string
    {
        $config = [
            'source' => ['source' => 'static', 'value' => $source],
            'presentation' => ['source' => 'static', 'value' => $presentation],
            'setupId' => ['source' => 'static', 'value' => $setupId],
        ];

        return $this->create('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC element tabs test layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => [[
                'type' => 'mn-recommendations',
                'position' => 0,
                'sectionPosition' => 'main',
                'slots' => [['type' => RecommendationsCmsElementResolver::TYPE, 'slot' => 'recommendations', 'config' => $config]],
            ]]]],
        ]);
    }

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
}
