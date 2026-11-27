<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Core\Event\RecommendationCriteriaEvent;
use Mn\Recommendations\Core\Event\RecommendationsLoadedEvent;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\DataAbstractionLayer\Cache\EntityCacheKeyGenerator;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The recommendation pipeline. Every placement and element goes through it,
 * so the hard rules hold for every type (R6, R10, R11, R21, R27):
 *
 * 1. load the setup; missing or inactive: empty result;
 * 2. ask the setup's type for candidates (unknown or unavailable type, or
 *    no source products for a type that needs them: empty result);
 * 3. drop the current, source and excluded products, inactive and invisible
 *    products, and apply the setup's exclusions (ProductFilter);
 * 4. load the products through the sales channel product repository
 *    (prices, language and currency of the sales channel context), keep the
 *    type's order and cut the list to the setup's maximum;
 * 5. dispatch RecommendationCriteriaEvent and RecommendationsLoadedEvent;
 * 6. tag the current page for HTTP cache invalidation.
 *
 * Public API: stable within a major version (recommend(), recommendForPlacement())
 */
class RecommendationService
{
    /**
     * The type is asked for limit × this factor candidates, at least MIN_CANDIDATES.
     *
     * @internal not part of the public API; types use the $limit they are given
     */
    public const CANDIDATE_FACTOR = 3;

    /**
     * @internal not part of the public API
     */
    public const MIN_CANDIDATES = 24;

    /**
     * @internal
     *
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly SetupLoader $setupLoader,
        private readonly TypeRegistry $types,
        private readonly PlacementRegistry $placements,
        private readonly PlacementSettings $placementSettings,
        private readonly ProductFilter $productFilter,
        private readonly SalesChannelRepository $productRepository,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly CartService $cartService,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function recommend(RecommendationRequest $request, SalesChannelContext $context): RecommendationResult
    {
        $placement = $request->getPlacement();
        $this->cacheTagCollector->addTag(RecommendationCacheInvalidator::setupTag($request->getSetupId()));

        $setup = $this->setupLoader->load($request->getSetupId(), $context);
        if ($setup === null || !$setup->getActive()) {
            return RecommendationResult::empty($placement, $setup);
        }

        $type = $this->types->get($setup->getType());
        if ($type === null || !$type->isAvailable($context)) {
            return RecommendationResult::empty($placement, $setup);
        }

        if ($type->requiresSourceProduct() && $request->getSourceProductIds() === []) {
            return RecommendationResult::empty($placement, $setup);
        }

        $limit = max(1, $setup->getMaxProducts());
        $candidates = $type->getCandidates($request, $setup, max($limit * self::CANDIDATE_FACTOR, self::MIN_CANDIDATES), $context);
        if ($candidates->getCacheTags() !== []) {
            $this->cacheTagCollector->addTag(...$candidates->getCacheTags());
        }

        $products = $this->load($candidates, $request, $setup, $limit, $context);

        $event = new RecommendationsLoadedEvent(new RecommendationResult($placement, $setup, $products), $request, $context);
        $this->dispatcher->dispatch($event);
        $result = $event->getResult();

        $this->addProductTags($result->getProducts());

        return $result;
    }

    /**
     * Recommendations for a placement: the setup the merchandiser configured
     * for it in the sales channel. Empty if the placement is inactive there or
     * the setup's type isn't allowed in the placement.
     *
     * Every result, empty or not, carries the placement's box settings in the
     * sales channel. They are attached after the RecommendationsLoadedEvent,
     * so they also apply to a result a listener replaced: saved settings
     * always win over box settings a listener set. Without saved settings
     * (not customised) the result keeps whatever box settings a listener set,
     * null by default.
     *
     * @param array<string> $sourceProductIds the products to base the result on (excluded from it)
     */
    public function recommendForPlacement(
        string $placement,
        array $sourceProductIds,
        SalesChannelContext $context,
        ?Cart $cart = null,
        ?Request $request = null,
    ): RecommendationResult {
        $this->cacheTagCollector->addTag(RecommendationCacheInvalidator::placementTag($placement));

        $result = $this->placementResult($placement, $sourceProductIds, $context, $cart, $request);
        $boxSettings = $this->placementSettings->boxSettings($placement, $context->getSalesChannelId());

        return $boxSettings === null ? $result : $result->withBoxSettings($boxSettings);
    }

    /**
     * @param array<string> $sourceProductIds
     */
    private function placementResult(
        string $placement,
        array $sourceProductIds,
        SalesChannelContext $context,
        ?Cart $cart,
        ?Request $request,
    ): RecommendationResult {
        $setupId = $this->placementSettings->activeSetupId($placement, $context->getSalesChannelId());
        if ($setupId === null) {
            return RecommendationResult::empty($placement);
        }

        $recommendationRequest = (new RecommendationRequest($setupId, $placement))
            ->withSourceProductIds($sourceProductIds)
            ->withCart($cart)
            ->withRequest($request ?? $this->requestStack->getCurrentRequest());

        $setup = $this->setupLoader->load($setupId, $context);
        if ($setup !== null && !$this->placements->allows($placement, $setup->getType())) {
            $this->cacheTagCollector->addTag(RecommendationCacheInvalidator::setupTag($setupId));

            return RecommendationResult::empty($placement, $setup);
        }

        return $this->recommend($recommendationRequest, $context);
    }

    private function load(Candidates $candidates, RecommendationRequest $request, SetupEntity $setup, int $limit, SalesChannelContext $context): ProductCollection
    {
        $cart = $request->getCart();
        if ($cart === null && $setup->getExcludeInCart()) {
            $cart = $this->cartService->getCart($context->getToken(), $context);
        }

        $excluded = $this->productFilter->excludedIds($request, $setup, $cart);
        $ids = array_values(array_diff($candidates->getIds(), $excluded));
        if ($ids === []) {
            return new ProductCollection();
        }

        $criteria = $this->productFilter->createCriteria($ids, $excluded, $setup, $context);
        $this->dispatcher->dispatch(new RecommendationCriteriaEvent($criteria, $setup, $candidates, $request, $context));

        $products = $this->productRepository->search($criteria, $context)->getEntities();
        $this->productFilter->removeParentsWithoutAvailableVariant($products, $setup, $context);
        $products->sortByIdArray($ids);

        return $products->slice(0, $limit);
    }

    private function addProductTags(ProductCollection $products): void
    {
        $tags = [];
        foreach ($products as $product) {
            $tags[] = EntityCacheKeyGenerator::buildProductTag($product->getId());
            if ($product->getParentId() !== null) {
                $tags[] = EntityCacheKeyGenerator::buildProductTag($product->getParentId());
            }
        }

        if ($tags !== []) {
            $this->cacheTagCollector->addTag(...array_values(array_unique($tags)));
        }
    }
}
