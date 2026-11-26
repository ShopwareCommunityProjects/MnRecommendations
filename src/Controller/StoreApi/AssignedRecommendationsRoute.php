<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\StoreApi;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\StoreApi\ProductLayoutElementLookup;
use Mn\Recommendations\StoreApi\RecommendationsStoreApiException;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\StoreApi\Struct\AssignedRecommendationsStruct;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\StoreApiResponse;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The setups assigned to a product with their recommendations (FEAT-0008 R3):
 * `GET|POST /store-api/mn-recommendations/product/{productId}/assigned`.
 *
 * - The product is loaded through the sales channel product repository with
 *   core's detail page filter (active, visible in the sales channel, at least
 *   by link); otherwise 404 MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND. A
 *   malformed id gives 400 MN_RECOMMENDATIONS__INVALID_ID.
 * - The effective setups (AssignmentResolver) in assignment order, each
 *   decided as the Shopping Experiences element decides it
 *   (RecommendationsCmsElementResolver::decide()) and resolved with the
 *   product as current product and its parent as source. Shopper-specific
 *   setups are resolved too: this route is never cached (R18).
 * - Setups without products are left out.
 * - `presentation` and `boxSettings` come from the first `assigned` element
 *   in the product's layout (ProductLayoutElementLookup), else `stacked` and
 *   null; `tabs` is returned as configured, also when one setup remains. Each
 *   recommendation carries the element's box settings, else the ones a
 *   RecommendationsLoadedEvent listener set, as element items do.
 * - With "hide closeout products when out of stock" on, an out-of-stock
 *   closeout product gives 404, as on core's product detail route.
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['store-api']])]
class AssignedRecommendationsRoute
{
    /** Core's setting, read as ProductDetailRoute::addCloseoutFilter() reads it. */
    private const HIDE_CLOSEOUT_CONFIG = 'core.listing.hideCloseoutProductsWhenOutOfStock';

    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly AssignmentResolver $assignments,
        private readonly SetupLoader $setupLoader,
        private readonly RecommendationsCmsElementResolver $element,
        private readonly RecommendationService $recommendations,
        private readonly ProductLayoutElementLookup $layoutLookup,
        private readonly ResultPresenter $presenter,
        private readonly AbstractProductCloseoutFilterFactory $closeoutFilterFactory,
        private readonly SystemConfigService $systemConfig,
    ) {
    }

    /**
     * @return StoreApiResponse<AssignedRecommendationsStruct>
     */
    #[Route(
        path: StoreApiConventions::PATH_ASSIGNED,
        name: StoreApiConventions::ROUTE_ASSIGNED,
        defaults: [PlatformRequest::ATTRIBUTE_HTTP_CACHE => false, PlatformRequest::ATTRIBUTE_NO_STORE => true],
        methods: ['GET', 'POST'],
    )]
    public function load(string $productId, Request $request, SalesChannelContext $context): StoreApiResponse
    {
        $product = $this->product($productId, $context);

        $element = $this->layoutLookup->find($product, $context);
        $boxSettings = $element['boxSettings'] ?? null;

        $setupIds = $this->assignments->resolve($product->getId(), $context)->setupIds;
        $recommendations = [];
        foreach ($this->setupLoader->loadMany($setupIds, $context) as $setup) {
            $decision = $this->element->decide($setup, $product, $context);
            if ($decision === null) {
                continue;
            }
            $result = $this->recommendations->recommend($decision['request']->withRequest($request), $context);
            if ($result->isEmpty()) {
                continue;
            }
            // the element's settings, else those a listener set (ADR-0012), as element items
            $recommendations[] = $this->presenter->present($result->withBoxSettings($boxSettings ?? $result->getBoxSettings()), $context);
        }

        return new StoreApiResponse(new AssignedRecommendationsStruct(
            $product->getId(),
            $element['presentation'] ?? StoreApiConventions::PRESENTATION_STACKED,
            $boxSettings?->toArray(),
            $this->presenter->countingEnabled($context),
            $recommendations,
        ));
    }

    private function product(string $productId, SalesChannelContext $context): SalesChannelProductEntity
    {
        // Uuid::isValid() rejects uppercase hex (LRN-0001)
        $id = strtolower($productId);
        if (!Uuid::isValid($id)) {
            throw RecommendationsStoreApiException::invalidId(StoreApiConventions::PARAM_PRODUCT_ID, $productId);
        }

        $criteria = new Criteria([$id]);
        $criteria->setTitle('mn-recommendations::assigned-product');
        // as core's product detail route: active and visible in the sales channel, at least by link
        $criteria->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_LINK));
        if ($this->systemConfig->getBool(self::HIDE_CLOSEOUT_CONFIG, $context->getSalesChannelId())) {
            $criteria->addFilter($this->closeoutFilterFactory->create($context));
        }

        $product = $this->productRepository->search($criteria, $context)->getEntities()->get($id);
        if (!$product instanceof SalesChannelProductEntity) {
            throw RecommendationsStoreApiException::productNotFound($productId);
        }

        return $product;
    }
}
