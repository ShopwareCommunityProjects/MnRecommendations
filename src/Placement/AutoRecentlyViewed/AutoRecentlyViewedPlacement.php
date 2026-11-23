<?php declare(strict_types=1);

namespace Mn\Recommendations\Placement\AutoRecentlyViewed;

use Mn\Recommendations\Core\RecommendationPlacementInterface;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedType;

/**
 * The automatic recently-viewed block above the footer (R29). The merchandiser
 * switches it on per sales channel and chooses a recentlyViewed setup; without
 * a placement setting it is off, so it is off after installation.
 *
 * The placement name "autoRecentlyViewed" is public API; this class is not.
 *
 * @internal
 */
final class AutoRecentlyViewedPlacement implements RecommendationPlacementInterface
{
    public const NAME = 'autoRecentlyViewed';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getLabelSnippet(): string
    {
        return 'mn-recommendations.placements.autoRecentlyViewed.label';
    }

    public function supportsSalesChannelSwitch(): bool
    {
        return true;
    }

    public function allowedTypes(): array
    {
        return [RecentlyViewedType::NAME];
    }
}
