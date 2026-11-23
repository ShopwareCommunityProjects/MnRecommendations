<?php declare(strict_types=1);

namespace Mn\Recommendations\Placement\Cart;

use Mn\Recommendations\Core\RecommendationPlacementInterface;

/**
 * Built-in placement `checkout`: the checkout confirm page shows the setup configured for it per
 * sales channel, based on the products in the cart (R17–R19). Every type is allowed.
 *
 * @internal
 */
final class CheckoutPlacement implements RecommendationPlacementInterface
{
    public const NAME = 'checkout';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getLabelSnippet(): string
    {
        return 'mn-recommendations.placements.checkout.label';
    }

    public function supportsSalesChannelSwitch(): bool
    {
        return true;
    }

    public function allowedTypes(): ?array
    {
        return null;
    }
}
