<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\StoreApi;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Placement\Cart\PlacementPageSubscriber;
use Mn\Recommendations\StoreApi\RecommendationsStoreApiException;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\StoreApi\Struct\RecommendationStruct;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\StoreApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Store API: what a placement shows for the shopper (FEAT-0008 R2, R5–R7, R18).
 *
 * `GET|POST /store-api/mn-recommendations/placement/{placement}`, optional
 * `productId` and `sourceProductIds` (at most 10; GET: `sourceProductIds[]`).
 * Follows the placement's settings for the request's sales channel through
 * RecommendationService::recommendForPlacement(), so the result carries the
 * placement's box settings. Never cached (`no-store, private`).
 *
 * Sources per placement:
 * - `cart`, `offcanvasCart`, `checkout`: the shopper's cart (variants as
 *   their parent, as on the storefront pages), passed on for "already in
 *   cart"; an empty cart gives an empty result with the placement's box
 *   settings, without a pipeline call. `productId` and `sourceProductIds`
 *   are ignored;
 * - `autoRecentlyViewed`: the parent of `productId` (or the product itself);
 * - placements of other extensions: `sourceProductIds` (variants as their
 *   parent), else as `autoRecentlyViewed`.
 *
 * An inactive setup is presented like an unknown one (setupId, type and heading null).
 *
 * Errors: unregistered placement 404 MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND;
 * malformed id 400 MN_RECOMMENDATIONS__INVALID_ID; a parameter of the wrong
 * type or more than 10 sourceProductIds 400 MN_RECOMMENDATIONS__INVALID_PARAMETER.
 * A productId that is inactive or not visible in the sales channel gives an
 * empty result with the placement's box settings.
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class PlacementRecommendationRoute
{
    /** Placements whose sources are the shopper's cart. */
    public const CART_PLACEMENTS = [CartPlacement::NAME, OffcanvasCartPlacement::NAME, CheckoutPlacement::NAME];

    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly RecommendationService $recommendations,
        private readonly ResultPresenter $presenter,
        private readonly PlacementRegistry $placements,
        private readonly PlacementSettings $placementSettings,
        private readonly CartService $cartService,
        private readonly SalesChannelRepository $productRepository,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return StoreApiResponse<RecommendationStruct>
     */
    #[Route(
        path: StoreApiConventions::PATH_PLACEMENT,
        name: StoreApiConventions::ROUTE_PLACEMENT,
        defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true],
        methods: ['GET', 'POST'],
    )]
    public function load(string $placement, Request $request, SalesChannelContext $context): StoreApiResponse
    {
        if (!$this->placements->has($placement)) {
            throw RecommendationsStoreApiException::placementNotFound($placement);
        }
        // validated for every placement, so a malformed request never passes silently
        $productId = SetupRecommendationRoute::optionalId($request, StoreApiConventions::PARAM_PRODUCT_ID);
        $sourceProductIds = self::sourceProductIds($request);

        $result = SetupRecommendationRoute::withoutInactiveSetup($this->result($placement, $productId, $sourceProductIds, $request, $context));

        return new StoreApiResponse($this->presenter->present($result, $context));
    }

    /**
     * @param list<string>|null $sourceProductIds
     */
    private function result(string $placement, ?string $productId, ?array $sourceProductIds, Request $request, SalesChannelContext $context): RecommendationResult
    {
        if (\in_array($placement, self::CART_PLACEMENTS, true)) {
            $cart = $this->cartService->getCart($context->getToken(), $context);
            $sourceIds = PlacementPageSubscriber::sourceProductIds($cart);
            if ($sourceIds === []) {
                // no further query than the placement row: the placement's box settings, as for a placement that is off
                return RecommendationResult::empty($placement, null, $this->placementSettings->boxSettings($placement, $context->getSalesChannelId()));
            }

            return $this->recommendations->recommendForPlacement($placement, $sourceIds, $context, $cart, $request);
        }

        if ($placement !== AutoRecentlyViewedPlacement::NAME && $sourceProductIds !== null && $sourceProductIds !== []) {
            return $this->recommendations->recommendForPlacement($placement, $this->asParents($sourceProductIds), $context, null, $request);
        }

        $sourceIds = [];
        if ($productId !== null) {
            $product = SetupRecommendationRoute::loadProduct($this->productRepository, $productId, $context);
            if ($product === null) {
                return RecommendationResult::empty($placement, null, $this->placementSettings->boxSettings($placement, $context->getSalesChannelId()));
            }
            $sourceIds = [$product['parentId'] ?? $product['id']];
        }

        return $this->recommendations->recommendForPlacement($placement, $sourceIds, $context, null, $request);
    }

    /**
     * Source ids with variants mapped to their parent, as the storefront
     * passes every source (one id-only query). Unknown ids stay as they are;
     * the order is kept, duplicates are dropped.
     *
     * @param list<string> $productIds lowercase
     *
     * @return list<string>
     */
    public function asParents(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        /** @var array<string, string|null> $parents */
        $parents = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), LOWER(HEX(parent_id)) FROM product WHERE id IN (:ids) AND version_id = :version',
            ['ids' => Uuid::fromHexToBytesList($productIds), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['ids' => ArrayParameterType::BINARY],
        );

        $ids = [];
        foreach ($productIds as $id) {
            $id = $parents[$id] ?? $id;
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * @return list<string>|null null when absent
     */
    private static function sourceProductIds(Request $request): ?array
    {
        $value = SetupRecommendationRoute::parameter($request, StoreApiConventions::PARAM_SOURCE_PRODUCT_IDS);
        if ($value === null) {
            return null;
        }
        if (!\is_array($value) || !array_is_list($value)) {
            throw RecommendationsStoreApiException::invalidParameter(StoreApiConventions::PARAM_SOURCE_PRODUCT_IDS, 'expected a list of ids');
        }
        if (\count($value) > StoreApiConventions::MAX_SOURCE_PRODUCT_IDS) {
            throw RecommendationsStoreApiException::invalidParameter(StoreApiConventions::PARAM_SOURCE_PRODUCT_IDS, 'at most ' . StoreApiConventions::MAX_SOURCE_PRODUCT_IDS . ' ids');
        }

        $ids = [];
        foreach ($value as $id) {
            if (!\is_string($id)) {
                throw RecommendationsStoreApiException::invalidParameter(StoreApiConventions::PARAM_SOURCE_PRODUCT_IDS, 'expected a list of string ids');
            }
            $id = SetupRecommendationRoute::validId(StoreApiConventions::PARAM_SOURCE_PRODUCT_IDS, $id);
            $ids[$id] = $id;
        }

        return array_values($ids);
    }
}
