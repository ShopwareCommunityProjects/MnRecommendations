<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\StoreApi;

use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\StoreApi\RecommendationsStoreApiException;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\StoreApi\Struct\RecommendationStruct;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\StoreApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Store API: the recommendations of one setup (FEAT-0008 R1, R5–R7, R18).
 *
 * `GET|POST /store-api/mn-recommendations/setup/{setupId}`, optional
 * `productId` (query for GET, JSON body for POST). The request is built as
 * the Shopping Experiences element builds it: the product is the current
 * product and its parent (or itself) the source. Responds with a
 * `mn_recommendations_recommendation`; never cached (`no-store, private`).
 *
 * - malformed setupId or productId: 400 MN_RECOMMENDATIONS__INVALID_ID;
 *   productId not a string: 400 MN_RECOMMENDATIONS__INVALID_PARAMETER;
 * - unknown or inactive setup, unavailable type, a type that needs a product
 *   without one, a productId that is inactive or not visible in the sales
 *   channel: 200 with empty products. An inactive setup is presented like an
 *   unknown one (setupId, type and heading null).
 *
 * The parameter helpers are shared with PlacementRecommendationRoute.
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID]])]
class SetupRecommendationRoute
{
    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly RecommendationService $recommendations,
        private readonly ResultPresenter $presenter,
        private readonly SalesChannelRepository $productRepository,
    ) {
    }

    /**
     * @return StoreApiResponse<RecommendationStruct>
     */
    #[Route(
        path: StoreApiConventions::PATH_SETUP,
        name: StoreApiConventions::ROUTE_SETUP,
        defaults: [PlatformRequest::ATTRIBUTE_NO_STORE => true],
        methods: ['GET', 'POST'],
    )]
    public function load(string $setupId, Request $request, SalesChannelContext $context): StoreApiResponse
    {
        $setupId = self::validId(StoreApiConventions::PARAM_SETUP_ID, $setupId);
        $productId = self::optionalId($request, StoreApiConventions::PARAM_PRODUCT_ID);

        $recommendationRequest = (new RecommendationRequest($setupId, StoreApiConventions::ELEMENT_PLACEMENT))->withRequest($request);
        if ($productId !== null) {
            $product = self::loadProduct($this->productRepository, $productId, $context);
            if ($product === null) {
                return new StoreApiResponse($this->presenter->present(RecommendationResult::empty(StoreApiConventions::ELEMENT_PLACEMENT), $context));
            }
            // variants: the parent is the source, the variant the current product (as the element)
            $recommendationRequest = $recommendationRequest
                ->withCurrentProductId($product['id'])
                ->withSourceProductIds([$product['parentId'] ?? $product['id']]);
        }

        $result = self::withoutInactiveSetup($this->recommendations->recommend($recommendationRequest, $context));

        return new StoreApiResponse($this->presenter->present($result, $context));
    }

    /**
     * An inactive setup is presented like an unknown one (setupId, type and
     * heading null, no products), so a deactivated draft isn't exposed. The
     * result's box settings (a placement's) are kept.
     */
    public static function withoutInactiveSetup(RecommendationResult $result): RecommendationResult
    {
        $setup = $result->getSetup();
        if ($setup === null || $setup->getActive()) {
            return $result;
        }

        return RecommendationResult::empty($result->getPlacement(), null, $result->getBoxSettings());
    }

    /**
     * A request parameter: the JSON body (POST) first, then the query.
     */
    public static function parameter(Request $request, string $name): mixed
    {
        $body = $request->request->all();
        if (\array_key_exists($name, $body)) {
            return $body[$name];
        }

        return $request->query->all()[$name] ?? null;
    }

    /**
     * An optional id parameter, lowercased; null when absent.
     */
    public static function optionalId(Request $request, string $name): ?string
    {
        $value = self::parameter($request, $name);
        if ($value === null) {
            return null;
        }
        if (!\is_string($value)) {
            throw RecommendationsStoreApiException::invalidParameter($name, 'expected a string id');
        }

        return self::validId($name, $value);
    }

    /**
     * The id lowercased (Uuid::isValid() rejects uppercase hex), or INVALID_ID.
     */
    public static function validId(string $name, string $value): string
    {
        $id = strtolower($value);
        if (!Uuid::isValid($id)) {
            throw RecommendationsStoreApiException::invalidId($name, $value);
        }

        return $id;
    }

    /**
     * The product if it is active and visible in the sales channel, with its parent id.
     *
     * @param SalesChannelRepository<ProductCollection> $repository
     *
     * @return array{id: string, parentId: string|null}|null
     */
    public static function loadProduct(SalesChannelRepository $repository, string $productId, SalesChannelContext $context): ?array
    {
        $criteria = (new Criteria([$productId]))->addFields(['id', 'parentId']);
        $criteria->setTitle('mn-recommendations::store-api::current-product');
        // partial loading: the result holds a PartialEntity; Entity::get() reads either kind
        $product = $repository->search($criteria, $context)->getEntities()->first();
        if ($product === null) {
            return null;
        }
        $parentId = $product->get('parentId');

        return ['id' => $productId, 'parentId' => \is_string($parentId) && $parentId !== '' ? $parentId : null];
    }
}
