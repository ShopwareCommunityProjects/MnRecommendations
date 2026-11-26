<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\StoreApi;

use Mn\Recommendations\StoreApi\RecentlyViewed\ApiRecentlyViewedHistory;
use Mn\Recommendations\StoreApi\RecentlyViewed\RecentlyViewedProductLoader;
use Mn\Recommendations\StoreApi\RecommendationsStoreApiException;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\StoreApi\Struct\RecentlyViewedStruct;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\NoContentResponse;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\StoreApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Recently viewed through the Store API (R8–R10):
 *
 * GET|POST /store-api/mn-recommendations/recently-viewed  productId? (query or body)
 *          200 mn_recommendations_recently_viewed: the products newest
 *          first, at most 20, without offline products and the current
 *          product's variant family; empty without recently-viewed consent.
 *          400 MN_RECOMMENDATIONS__INVALID_ID for a malformed productId.
 * POST     /store-api/mn-recommendations/recently-viewed/record  {"productId"}
 *          204 always; the view is recorded only with consent.
 * DELETE   /store-api/mn-recommendations/recently-viewed
 *          204 always; deletes the guest list and a customer's stored list.
 *
 * @internal
 */
#[Route(defaults: [
    PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID],
    PlatformRequest::ATTRIBUTE_NO_STORE => true,
])]
class RecentlyViewedRoute
{
    public function __construct(
        private readonly ApiRecentlyViewedHistory $history,
        private readonly RecentlyViewedProductLoader $loader,
    ) {
    }

    /**
     * @return StoreApiResponse<RecentlyViewedStruct>
     */
    #[Route(
        path: StoreApiConventions::PATH_RECENTLY_VIEWED,
        name: StoreApiConventions::ROUTE_RECENTLY_VIEWED,
        methods: ['GET', 'POST'],
    )]
    public function read(Request $request, SalesChannelContext $context): StoreApiResponse
    {
        $value = self::parameter($request);
        $productId = null;
        if ($value !== null) {
            $productId = self::productId($value);
            if ($productId === null) {
                throw RecommendationsStoreApiException::invalidId(StoreApiConventions::PARAM_PRODUCT_ID, \is_scalar($value) ? (string) $value : get_debug_type($value));
            }
        }

        $ids = $this->history->consentedProductIds($context);
        $products = $ids === null ? new ProductCollection() : $this->loader->load($ids, $productId, $context);

        return new StoreApiResponse(new RecentlyViewedStruct($ids !== null, $products));
    }

    #[Route(
        path: StoreApiConventions::PATH_RECENTLY_VIEWED_RECORD,
        name: StoreApiConventions::ROUTE_RECENTLY_VIEWED_RECORD,
        methods: ['POST'],
    )]
    public function record(Request $request, SalesChannelContext $context): NoContentResponse
    {
        $productId = self::productId(self::parameter($request));
        if ($productId !== null) {
            $this->history->record($productId, $context);
        }

        return new NoContentResponse();
    }

    #[Route(
        path: StoreApiConventions::PATH_RECENTLY_VIEWED_CLEAR,
        name: StoreApiConventions::ROUTE_RECENTLY_VIEWED_CLEAR,
        methods: ['DELETE'],
    )]
    public function clear(SalesChannelContext $context): NoContentResponse
    {
        $this->history->clear($context);

        return new NoContentResponse();
    }

    /**
     * The raw productId of the body, else of the query; null when absent.
     */
    private static function parameter(Request $request): mixed
    {
        // all(): InputBag::get() throws on non-scalar values
        return $request->request->all()[StoreApiConventions::PARAM_PRODUCT_ID]
            ?? $request->query->all()[StoreApiConventions::PARAM_PRODUCT_ID]
            ?? null;
    }

    /**
     * A lowercase hex id, or null when the value isn't one (LRN-0001).
     */
    private static function productId(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $id = strtolower($value);

        return Uuid::isValid($id) ? $id : null;
    }
}
