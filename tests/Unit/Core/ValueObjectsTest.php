<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core;

use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;

class ValueObjectsTest extends TestCase
{
    public function testTheRequestIsImmutableAndNormalizesIds(): void
    {
        $request = new RecommendationRequest('ABC', 'cart');
        $changed = $request
            ->withSourceProductIds(['AA', 'bb', 'aa', ''])
            ->withCurrentProductId('CC')
            ->withExcludeProductIds(['DD', 'bb']);

        static::assertSame('abc', $request->getSetupId());
        static::assertSame([], $request->getSourceProductIds());
        static::assertNull($request->getCurrentProductId());
        static::assertSame(['aa', 'bb'], $changed->getSourceProductIds());
        static::assertSame('cc', $changed->getCurrentProductId());
        static::assertSame(['aa', 'bb', 'dd', 'cc'], $changed->getAllExcludedProductIds());
        static::assertSame('other', $changed->withPlacement('other')->getPlacement());
        static::assertSame('cart', $changed->getPlacement());

        $forProduct = RecommendationRequest::forProduct('s', 'mn-recommendations', 'P1');
        static::assertSame('p1', $forProduct->getCurrentProductId());
        static::assertSame(['p1'], $forProduct->getSourceProductIds());
    }

    public function testCandidatesKeepTheFirstOccurrenceAndTheirOrder(): void
    {
        $candidates = new Candidates(['B', 'a', 'b', ''], ['B' => 2.0]);

        static::assertSame(['b', 'a'], $candidates->getIds());
        static::assertSame(2.0, $candidates->getScore('b'));
        static::assertNull($candidates->getScore('a'));
        static::assertSame(2, $candidates->count());
        static::assertTrue(Candidates::empty()->isEmpty());

        $tagged = $candidates->withCacheTags('x', 'y')->withCacheTags('x');
        static::assertSame(['x', 'y'], $tagged->getCacheTags());
        static::assertSame([], $candidates->getCacheTags());
    }

    public function testTheResultIsEmptyWithoutSetupOrProducts(): void
    {
        $setup = new SetupEntity();
        $setup->setId('s');
        $setup->setType('fake');
        $setup->setHeading('Fallback');
        $setup->addTranslated('heading', 'Translated');
        $product = new ProductEntity();
        $product->setId('p');

        static::assertTrue(RecommendationResult::empty('cart')->isEmpty());
        static::assertTrue(RecommendationResult::empty('cart', $setup)->isEmpty());
        $result = RecommendationResult::empty('cart', $setup)->withProducts(new ProductCollection([$product]));
        static::assertFalse($result->isEmpty());
        static::assertSame('Translated', $result->getHeading());
        static::assertSame('fake', $result->getType());
        static::assertSame('s', $result->getSetupId());
    }

    public function testTheResultCarriesBoxSettingsThroughItsCopies(): void
    {
        $setup = new SetupEntity();
        $setup->setId('s');
        $product = new ProductEntity();
        $product->setId('p');
        $settings = BoxSettings::fromArray(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']]);
        static::assertNotNull($settings);

        $plain = new RecommendationResult('cart', $setup, new ProductCollection());
        static::assertNull($plain->getBoxSettings(), 'optional: null without settings');
        static::assertNull(RecommendationResult::empty('cart')->getBoxSettings());

        $withSettings = $plain->withBoxSettings($settings);
        static::assertSame($settings, $withSettings->getBoxSettings());
        static::assertNull($plain->getBoxSettings(), 'immutable');
        static::assertSame($setup, $withSettings->getSetup());

        $withProducts = $withSettings->withProducts(new ProductCollection([$product]));
        static::assertSame($settings, $withProducts->getBoxSettings(), 'withProducts() keeps the settings');
        static::assertSame(['p'], array_values($withProducts->getProducts()->getIds()));
        static::assertSame('cart', $withProducts->getPlacement());

        static::assertSame($settings, (new RecommendationResult('cart', $setup, new ProductCollection(), $settings))->getBoxSettings());
        $empty = RecommendationResult::empty('cart', $setup, $settings);
        static::assertSame($settings, $empty->getBoxSettings());
        static::assertTrue($empty->isEmpty());
        static::assertNull($withProducts->withBoxSettings(null)->getBoxSettings());
    }
}
