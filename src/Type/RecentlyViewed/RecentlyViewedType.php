<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Mn\Recommendations\Core\Candidates;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationTypeInterface;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\StoreApi\RecentlyViewed\ApiRecentlyViewedHistory;
use Mn\Recommendations\StoreApi\StoreApiScope;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Type "recentlyViewed" (R1, R2, R6): the shopper's recently viewed products,
 * newest first, without the current product. Without the consent cookie it
 * returns nothing. Unavailable products are dropped by the pipeline.
 *
 * Reads the cookies of the RecommendationRequest's request, else of the
 * current request. For a Store API request (StoreApiScope) it reads the
 * context token's consent and history instead (ApiRecentlyViewedHistory,
 * FEAT-0008); the storefront path is unchanged. Needs no source product, so
 * it works on every page.
 *
 * @internal
 */
class RecentlyViewedType implements RecommendationTypeInterface
{
    public const NAME = 'recentlyViewed';

    public const CONFIG_VERSION = 1;

    /** Administration snippet key returned by validateConfig() for an unknown config version. */
    public const ERROR_UNSUPPORTED_VERSION = 'mn-recommendations.types.recentlyViewed.errors.unsupportedVersion';

    /** Administration snippet key returned by validateConfig() for keys other than "v". */
    public const ERROR_UNKNOWN_KEY = 'mn-recommendations.types.recentlyViewed.errors.unknownKey';

    public function __construct(
        private readonly RecentlyViewedHistory $history,
        private readonly RequestStack $requestStack,
        private readonly ApiRecentlyViewedHistory $apiHistory,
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
        $httpRequest = $request->getRequest() ?? $this->requestStack->getCurrentRequest();
        $ids = StoreApiScope::isStoreApiRequest($httpRequest)
            ? $this->apiHistory->consentedProductIds($context) ?? []
            : $this->history->productIds($httpRequest, $context);

        $current = $request->getCurrentProductId();
        if ($current !== null) {
            $ids = array_values(array_filter($ids, static fn (string $id): bool => $id !== $current));
        }

        return new Candidates(\array_slice($ids, 0, max(0, $limit)));
    }

    /**
     * The type has no settings: an empty config or {"v": 1}. Other keys are
     * rejected, so no setup stores settings that a later version could
     * start to interpret (R24).
     */
    public function validateConfig(array $config): array
    {
        $errors = [];
        if (\array_key_exists('v', $config) && $config['v'] !== self::CONFIG_VERSION) {
            $errors[] = self::ERROR_UNSUPPORTED_VERSION;
        }
        if (array_diff(array_map(strval(...), array_keys($config)), ['v']) !== []) {
            $errors[] = self::ERROR_UNKNOWN_KEY;
        }

        return $errors;
    }
}
