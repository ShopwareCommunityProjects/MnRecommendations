<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Returns fixed ids, like a third-party type that doesn't filter anything itself.
 *
 * @internal
 */
class FakeIntegrationType implements RecommendationTypeInterface
{
    /**
     * @param list<string> $ids
     */
    public function __construct(private readonly array $ids)
    {
    }

    public function getName(): string
    {
        return 'mnRecommendationsIntegrationFake';
    }

    public function isShopperSpecific(): bool
    {
        return false;
    }

    public function requiresSourceProduct(): bool
    {
        return false;
    }

    public function isAvailable(SalesChannelContext $context): bool
    {
        return true;
    }

    public function getCandidates(RecommendationRequest $request, SetupEntity $setup, int $limit, SalesChannelContext $context): Candidates
    {
        return new Candidates($this->ids);
    }

    public function validateConfig(array $config): array
    {
        return [];
    }
}
