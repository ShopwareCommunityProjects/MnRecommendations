<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Regression;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Stands in for an iteration-2 type (manual list, personalized, upsell): it
 * is registered through the tag by RegressionKernel and shows the product
 * ids listed in its setup's config ({"v": 1, "ids": [...]}).
 *
 * @internal
 */
class Iteration2DummyType implements RecommendationTypeInterface
{
    public const NAME = 'mnRecommendationsIteration2Dummy';

    public function getName(): string
    {
        return self::NAME;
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
        $ids = $setup->getConfig()['ids'] ?? [];

        return new Candidates(\is_array($ids) ? array_values(array_filter($ids, 'is_string')) : []);
    }

    public function validateConfig(array $config): array
    {
        return [];
    }
}
