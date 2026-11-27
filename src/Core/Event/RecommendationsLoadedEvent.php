<?php declare(strict_types=1);

namespace Mn\Recommendations\Core\Event;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationResult;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\ShopwareSalesChannelEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after the recommended products of an active setup with an
 * available type were loaded (also when none remained). It isn't dispatched
 * when the pipeline stops early: missing or inactive setup, unknown or
 * unavailable type, or no source products for a type that needs them; for
 * RecommendationService::recommendForPlacement() also when the placement is
 * off or has no setup in the sales channel, or doesn't allow the setup's type. Read it for
 * impressions, or replace the result with setResult(), e.g. to reorder or
 * personalize. A replaced result is shown as it is: the hard filters are not
 * applied again.
 *
 * Public API: stable within a major version
 */
class RecommendationsLoadedEvent extends Event implements ShopwareSalesChannelEvent
{
    public function __construct(
        private RecommendationResult $result,
        private readonly RecommendationRequest $request,
        private readonly SalesChannelContext $salesChannelContext,
    ) {
    }

    public function getResult(): RecommendationResult
    {
        return $this->result;
    }

    public function setResult(RecommendationResult $result): void
    {
        $this->result = $result;
    }

    public function getSetupId(): string
    {
        return $this->request->getSetupId();
    }

    public function getPlacement(): string
    {
        return $this->request->getPlacement();
    }

    public function getRequest(): RecommendationRequest
    {
        return $this->request;
    }

    public function getSalesChannelContext(): SalesChannelContext
    {
        return $this->salesChannelContext;
    }

    public function getContext(): Context
    {
        return $this->salesChannelContext->getContext();
    }
}
