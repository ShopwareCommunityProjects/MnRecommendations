<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Placement\Cart;

use Mn\Recommendations\Core\RecommendationPlacementInterface;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The built-in placements' contract: names (stored in the settings, never
 * renamed), label snippets (T10's admin snippets), per-channel switch, all types.
 */
class PlacementsTest extends TestCase
{
    /**
     * @return iterable<string, array{RecommendationPlacementInterface, string}>
     */
    public static function placements(): iterable
    {
        yield 'cart' => [new CartPlacement(), 'cart'];
        yield 'offcanvasCart' => [new OffcanvasCartPlacement(), 'offcanvasCart'];
        yield 'checkout' => [new CheckoutPlacement(), 'checkout'];
    }

    #[DataProvider('placements')]
    public function testContract(RecommendationPlacementInterface $placement, string $name): void
    {
        static::assertSame($name, $placement->getName());
        static::assertSame('mn-recommendations.placements.' . $name . '.label', $placement->getLabelSnippet());
        static::assertTrue($placement->supportsSalesChannelSwitch());
        static::assertNull($placement->allowedTypes());
    }
}
