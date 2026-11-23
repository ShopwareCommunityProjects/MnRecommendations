<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Storefront;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * A test type returning the ids configured per setup (setup config `ids`),
 * registered into the shop's TypeRegistry by the storefront tests: NAME is
 * shopper-specific (placeholder), DIRECT_NAME is rendered into the page.
 *
 * @internal
 */
class WidgetFakeType implements RecommendationTypeInterface
{
    public const NAME = 'mnRecommendationsWidgetFake';

    public const DIRECT_NAME = 'mnRecommendationsDirectFake';

    public function __construct(
        private readonly string $name = self::NAME,
        private readonly bool $shopperSpecific = true,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isShopperSpecific(): bool
    {
        return $this->shopperSpecific;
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

        return new Candidates(array_values(array_filter(\is_array($ids) ? $ids : [], 'is_string')));
    }

    public function validateConfig(array $config): array
    {
        return [];
    }
}
