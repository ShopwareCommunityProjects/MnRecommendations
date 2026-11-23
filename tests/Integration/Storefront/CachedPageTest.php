<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Storefront;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * A product page with the Shopping Experiences element, through Shopware's
 * HTTP cache layer: the directly rendered result is cached with the page,
 * and changing the setup invalidates the cached page (R12, R16).
 */
class CachedPageTest extends StorefrontTestCase
{
    public function testChangingTheSetupInvalidatesTheCachedProductPage(): void
    {
        $first = $this->createProduct();
        $second = $this->createProduct();
        $setupId = $this->createSetup([$first], 'MN-REC cached page heading', WidgetFakeType::DIRECT_NAME);
        $host = $this->createProduct(['cmsPageId' => $this->createProductLayout($setupId)]);

        $page = $this->page($host);
        static::assertStringContainsString('data-mn-recommendation-product="' . $first . '"', (string) $page->getContent());
        static::assertStringContainsString('MN-REC cached page heading', (string) $page->getContent());

        // a change without DAL events (no invalidation) is not visible: the page comes from the HTTP cache
        static::connection()->executeStatement(
            'UPDATE mn_recommendation_setup SET config = :config WHERE id = :id',
            ['config' => json_encode(['v' => 1, 'ids' => [$second]], \JSON_THROW_ON_ERROR), 'id' => Uuid::fromHexToBytes($setupId)],
        );
        $cached = (string) $this->page($host)->getContent();
        static::assertStringContainsString('data-mn-recommendation-product="' . $first . '"', $cached, 'the page is served from the HTTP cache');

        // the same change through the DAL (as the administration does) invalidates the page
        static::repository('mn_recommendation_setup')->update([['id' => $setupId, 'config' => ['v' => 1, 'ids' => [$second]]]], static::adminContext());

        $html = (string) $this->page($host)->getContent();
        static::assertStringContainsString('data-mn-recommendation-product="' . $second . '"', $html);
        static::assertStringNotContainsString('data-mn-recommendation-product="' . $first . '"', $html);
    }

    public function testShopperSpecificSetupIsAPlaceholderAndEmptyResultLeavesNoMarkup(): void
    {
        $product = $this->createProduct();
        $asyncSetup = $this->createSetup([$product], 'MN-REC async heading');
        $emptySetup = $this->createSetup([], 'MN-REC empty heading', WidgetFakeType::DIRECT_NAME);
        $host = $this->createProduct(['cmsPageId' => $this->createProductLayout($asyncSetup, $emptySetup)]);

        $html = (string) $this->page($host)->getContent();

        static::assertStringContainsString('data-mn-recommendation-widget="true"', $html);
        static::assertStringContainsString('data-mn-recommendation-setup="' . $asyncSetup . '"', $html);
        static::assertStringNotContainsString('MN-REC async heading', $html, 'shopper-specific content is not in the cached page');
        static::assertStringNotContainsString('MN-REC empty heading', $html);
        static::assertStringNotContainsString($emptySetup, $html);
    }

    private function page(string $productId): Response
    {
        $response = $this->storefront('/detail/' . $productId);
        if ($response->isRedirection()) {
            $location = (string) $response->headers->get('Location');
            $response = $this->storefront((string) parse_url($location, \PHP_URL_PATH) === '' ? '/' : substr($location, \strlen(static::storefrontUrl())));
        }
        static::assertSame(200, $response->getStatusCode());

        return $response;
    }

    private function createProductLayout(string ...$setupIds): string
    {
        $blocks = [];
        foreach (array_values($setupIds) as $position => $setupId) {
            $blocks[] = [
                'type' => 'mn-recommendations',
                'position' => $position,
                'sectionPosition' => 'main',
                'slots' => [[
                    'type' => RecommendationsCmsElementResolver::TYPE,
                    'slot' => 'recommendations',
                    'config' => [
                        'source' => ['source' => 'static', 'value' => 'fixed'],
                        'setupId' => ['source' => 'static', 'value' => $setupId],
                        'boxLayout' => ['source' => 'static', 'value' => 'standard'],
                        'displayMode' => ['source' => 'static', 'value' => 'standard'],
                        'elMinWidth' => ['source' => 'static', 'value' => '300px'],
                    ],
                ]],
            ];
        }

        return $this->create('cms_page', [
            'type' => 'product_detail',
            'name' => 'MN-REC storefront test layout',
            'sections' => [['type' => 'default', 'position' => 0, 'sizingMode' => 'boxed', 'blocks' => $blocks]],
        ]);
    }
}
