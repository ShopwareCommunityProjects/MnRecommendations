<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Type "recentlyViewed" (R1, R2, R6): the shopper's recently viewed products,
 * newest first, without the current product. Without the consent cookie it
 * returns nothing. Unavailable products are dropped by the pipeline.
 *
 * Reads the cookies of the RecommendationRequest's request, else of the
 * current request. Needs no source product, so it works on every page.
 *
 * @internal
 */
class RecentlyViewedType implements RecommendationTypeInterface
{
    public const NAME = 'recentlyViewed';

    public const CONFIG_VERSION = 1;

    /** Administration snippet key returned by validateConfig() for an unknown config version. */
    public const ERROR_UNSUPPORTED_VERSION = 'mn-recommendations.types.recentlyViewed.errors.unsupportedVersion';

    public function __construct(
        private readonly RecentlyViewedHistory $history,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function isShopperSpecific(): bool
    {
        return true;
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
        $ids = $this->history->productIds($request->getRequest() ?? $this->requestStack->getCurrentRequest(), $context);

        $current = $request->getCurrentProductId();
        if ($current !== null) {
            $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== $current));
        }

        return new Candidates(\array_slice($ids, 0, max(0, $limit)));
    }

    /**
     * The type has no settings: an empty config or {"v": 1}.
     */
    public function validateConfig(array $config): array
    {
        if (\array_key_exists('v', $config) && $config['v'] !== self::CONFIG_VERSION) {
            return [self::ERROR_UNSUPPORTED_VERSION];
        }

        return [];
    }
}
