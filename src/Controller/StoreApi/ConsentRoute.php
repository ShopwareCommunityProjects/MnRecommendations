<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\StoreApi;

use Mn\Recommendations\StoreApi\RecentlyViewed\ApiRecentlyViewedHistory;
use Mn\Recommendations\StoreApi\RecommendationsStoreApiException;
use Mn\Recommendations\StoreApi\Session\ApiSession;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\StoreApi\Struct\ConsentStruct;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\StoreApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The consent statement of the context token (R10), like a browser's
 * consent cookie:
 *
 * GET  /store-api/mn-recommendations/consent
 *      200 mn_recommendations_consent; both false without a statement.
 * POST /store-api/mn-recommendations/consent  {"recentlyViewed"?: bool, "statistics"?: bool}
 *      200 mn_recommendations_consent after the change; an omitted key stays
 *      as it is, a body without either key changes nothing. 400
 *      MN_RECOMMENDATIONS__INVALID_PARAMETER for a value that isn't a boolean.
 *
 * - Withdrawing recentlyViewed deletes, in the same request, the token's
 *   guest list and a logged-in registered customer's stored list (the
 *   storefront's revoke).
 * - Statistics consent of a logged-in registered customer links the
 *   customer to the token (attribution across sessions, R13); withdrawing it
 *   unlinks the customer and keeps only same-visit origins (ApiSessionStore).
 *
 * @internal
 */
#[Route(defaults: [
    PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID],
    PlatformRequest::ATTRIBUTE_NO_STORE => true,
])]
class ConsentRoute
{
    public function __construct(
        private readonly ApiSessionStore $sessions,
        private readonly ApiRecentlyViewedHistory $history,
    ) {
    }

    /**
     * @return StoreApiResponse<ConsentStruct>
     */
    #[Route(
        path: StoreApiConventions::PATH_CONSENT,
        name: StoreApiConventions::ROUTE_CONSENT,
        methods: ['GET'],
    )]
    public function read(SalesChannelContext $context): StoreApiResponse
    {
        return self::response($this->sessions->load($context->getToken(), $context->getSalesChannelId()));
    }

    /**
     * @return StoreApiResponse<ConsentStruct>
     */
    #[Route(
        path: StoreApiConventions::PATH_CONSENT_UPDATE,
        name: StoreApiConventions::ROUTE_CONSENT_UPDATE,
        methods: ['POST'],
    )]
    public function update(Request $request, SalesChannelContext $context): StoreApiResponse
    {
        $recentlyViewed = self::flag($request, StoreApiConventions::CONSENT_RECENTLY_VIEWED);
        $statistics = self::flag($request, StoreApiConventions::CONSENT_STATISTICS);

        if ($recentlyViewed === null && $statistics === null) {
            return $this->read($context);
        }

        $session = $this->sessions->setConsent(
            $context->getToken(),
            $context->getSalesChannelId(),
            RecentlyViewedHistory::customerId($context),
            $recentlyViewed,
            $statistics,
        );

        if ($recentlyViewed === false) {
            $this->history->clear($context);
        }

        return self::response($session);
    }

    /**
     * The boolean value of a body key; null when the key is omitted.
     */
    private static function flag(Request $request, string $key): ?bool
    {
        $body = $request->request->all();
        if (!\array_key_exists($key, $body)) {
            return null;
        }
        if (!\is_bool($body[$key])) {
            throw RecommendationsStoreApiException::invalidParameter($key, 'must be a boolean.');
        }

        return $body[$key];
    }

    /**
     * @return StoreApiResponse<ConsentStruct>
     */
    private static function response(ApiSession $session): StoreApiResponse
    {
        return new StoreApiResponse(new ConsentStruct($session->hasRecentlyViewedConsent(), $session->hasStatisticsConsent()));
    }
}
