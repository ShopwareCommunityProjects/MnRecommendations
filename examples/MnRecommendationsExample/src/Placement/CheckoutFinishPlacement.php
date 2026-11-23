<?php declare(strict_types=1);

namespace Mn\RecommendationsExample\Placement;

use Mn\Recommendations\Core\RecommendationPlacementInterface;

/**
 * Placement `exampleCheckoutFinish`: the checkout finish page shows the setup
 * the merchandiser chose for it in the placements tab, based on the products
 * just ordered. CheckoutFinishSubscriber loads it; the finish page template
 * renders it.
 */
final class CheckoutFinishPlacement implements RecommendationPlacementInterface
{
    public const NAME = 'exampleCheckoutFinish';

    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * By convention mn-recommendations.placements.<name>.label (administration snippet).
     */
    public function getLabelSnippet(): string
    {
        return 'mn-recommendations.placements.' . self::NAME . '.label';
    }

    /**
     * The placements tab shows an active switch per sales channel; without a row it is off.
     */
    public function supportsSalesChannelSwitch(): bool
    {
        return true;
    }

    /**
     * Every type, recently viewed included.
     */
    public function allowedTypes(): ?array
    {
        return null;
    }
}
