<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Keeps a response whose rule-based placement an OpenSearch failure emptied
 * out of the HTTP cache (FEAT-0009 R6, architecture section 7).
 *
 * preventStore() sets core's request attribute `_noStore`
 * (PlatformRequest::ATTRIBUTE_NO_STORE) on the main request and, when it is a
 * different one, on the current request. Core's CacheResponseSubscriber then
 * answers with `no-store` (with and without CACHE_REWORK, storefront and
 * Store API), so neither core's reverse proxy nor an external one stores the
 * empty placement, and the next request after OpenSearch recovers shows
 * products. It is the attribute core itself sets at runtime (affiliate
 * tracking, order restoration). Without a request (CLI, scheduled task) it
 * does nothing.
 *
 * @internal
 */
class ResponseCacheGuard
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function preventStore(): void
    {
        $main = $this->requestStack->getMainRequest();
        $main?->attributes->set(PlatformRequest::ATTRIBUTE_NO_STORE, true);

        $current = $this->requestStack->getCurrentRequest();
        if ($current !== null && $current !== $main) {
            $current->attributes->set(PlatformRequest::ATTRIBUTE_NO_STORE, true);
        }
    }
}
