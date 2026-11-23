<?php declare(strict_types=1);

namespace Mn\Recommendations;

/**
 * Service tags of the plugin's extension points.
 *
 * Public API: stable within a major version
 */
final class Tags
{
    /** Recommendation types: Mn\Recommendations\Core\RecommendationTypeInterface implementations. */
    public const TYPE = 'mn.recommendations.type';

    /** Placements: Mn\Recommendations\Core\RecommendationPlacementInterface implementations. */
    public const PLACEMENT = 'mn.recommendations.placement';
}
