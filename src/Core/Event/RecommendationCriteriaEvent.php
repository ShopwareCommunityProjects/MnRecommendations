<?php declare(strict_types=1);

namespace Mn\Recommendations\Core\Event;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Event\ShopwareSalesChannelEvent;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched before the recommended products are loaded through the sales
 * channel product repository. Change the criteria to add filters or
 * associations; the hard filters (visibility, exclusions) are already in it.
 * The products keep the type's order whatever the criteria's sorting.
 *
 * Public API: stable within a major version
 */
class RecommendationCriteriaEvent extends Event implements ShopwareSalesChannelEvent
{
    public function __construct(
        private readonly Criteria $criteria,
        private readonly SetupEntity $setup,
        private readonly Candidates $candidates,
        private readonly RecommendationRequest $request,
        private readonly SalesChannelContext $salesChannelContext,
    ) {
    }

    public function getCriteria(): Criteria
    {
        return $this->criteria;
    }

    public function getSetup(): SetupEntity
    {
        return $this->setup;
    }

    public function getCandidates(): Candidates
    {
        return $this->candidates;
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
