<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi;

use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\StoreApi\Struct\RecommendationStruct;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Turns a pipeline result into the Store API's RecommendationStruct, so every
 * result (setup and placement routes, assigned setups, element items) carries
 * the same fields (R5, R6, R12):
 *
 * - heading: RecommendationResult::getHeading(), in the context's language;
 * - boxSettings: the result's box settings as `{v, size, parts}`, or null;
 * - countingEnabled: TrackingSwitch for the context's sales channel;
 * - products: the result's ProductCollection itself (StructEncoder encodes
 *   it like any Store API product list).
 *
 * It neither sorts nor filters: the pipeline has done that.
 *
 * @internal
 */
class ResultPresenter
{
    public function __construct(private readonly TrackingSwitch $trackingSwitch)
    {
    }

    public function present(RecommendationResult $result, SalesChannelContext $context): RecommendationStruct
    {
        return new RecommendationStruct(
            $result->getSetupId(),
            $result->getType(),
            $result->getPlacement(),
            $result->getHeading(),
            $result->getBoxSettings()?->toArray(),
            $this->countingEnabled($context),
            $result->getProducts(),
        );
    }

    /**
     * Whether counting is on for the context's sales channel (the flag every Store API result carries).
     */
    public function countingEnabled(SalesChannelContext $context): bool
    {
        return $this->trackingSwitch->isEnabled($context->getSalesChannelId());
    }
}
