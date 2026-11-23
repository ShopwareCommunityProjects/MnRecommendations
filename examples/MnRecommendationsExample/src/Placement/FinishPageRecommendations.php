<?php declare(strict_types=1);

namespace Mn\RecommendationsExample\Placement;

use Mn\Recommendations\Core\RecommendationResult;
use Shopware\Core\Framework\Struct\Struct;

/**
 * The finish page extension `mnRecommendationsExample`. In Twig:
 * `page.extensions.mnRecommendationsExample.result`.
 */
final class FinishPageRecommendations extends Struct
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
        return 'mn_recommendations_example_finish_page_recommendations';
    }
}
