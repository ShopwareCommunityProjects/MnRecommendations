<?php declare(strict_types=1);

namespace Mn\Recommendations\Placement\Cart;

use Mn\Recommendations\Core\RecommendationResult;
use Shopware\Core\Framework\Struct\Struct;

/**
 * The page extension `mnRecommendations` of the cart, off-canvas cart and
 * confirm pages. Only added when there is something to show (R20).
 *
 * In Twig: `page.extensions.mnRecommendations.result`.
 *
 * @internal
 */
final class PlacementRecommendations extends Struct
{
    public function __construct(private readonly RecommendationResult $result)
    {
    }

    public function getResult(): RecommendationResult
    {
        return $this->result;
    }

    public function getApiAlias(): string
    {
        return 'mn_recommendations_placement_recommendations';
    }
}
