<?php declare(strict_types=1);

namespace Mn\Recommendations\Cms;

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Mn\Recommendations\StoreApi\StoreApiScope;
use Mn\Recommendations\StoreApi\Struct\ElementItemStruct;
use Mn\Recommendations\StoreApi\Struct\ElementStruct;
use Shopware\Core\Content\Cms\Aggregate\CmsSlot\CmsSlotEntity;
use Shopware\Core\Content\Cms\DataResolver\CriteriaCollection;
use Shopware\Core\Content\Cms\DataResolver\Element\AbstractCmsElementResolver;
use Shopware\Core\Content\Cms\DataResolver\Element\ElementDataCollection;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\EntityResolverContext;
use Shopware\Core\Content\Cms\DataResolver\ResolverContext\ResolverContext;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * The Shopping Experiences element `mn-recommendations` (R16).
 *
 * Slot config (public contract, set by the administration element):
 * - `setupId`: the setup for source `fixed`;
 * - `source`: `fixed` (default) or `assigned` (the current product's
 *   effective setups from AssignmentResolver, each shown as its own block);
 * - `presentation`: `stacked` (default) or `tabs`, for source `assigned`
 *   only: several setups as tabs like core cross-selling;
 * - `boxLayout`, `displayMode`, `elMinWidth`: as in the product slider;
 * - `boxSettings`: the box size and parts (BoxSettings JSON v1); null or
 *   missing (an element saved before box settings existed) renders as before.
 *
 * Per setup:
 * - inactive setups, unknown or unavailable types: nothing;
 * - without a current product (listing and landing pages), types that need a
 *   source product show nothing (resolved Q2);
 * - shopper-specific types and setups excluding products in the cart: a
 *   placeholder for the uncached widget route, so the HTTP-cached page stays
 *   the same for every shopper;
 * - otherwise the result is rendered directly; an empty result renders nothing (R20).
 *
 * A recently-viewed setup that is shown sets the request attribute
 * RECENTLY_VIEWED_ATTRIBUTE, so the automatic recently-viewed block doesn't
 * appear on the same page (R29).
 *
 * Store API CMS responses (StoreApiScope, FEAT-0008 R4): the slot data is an
 * ElementStruct instead of RecommendationsElementData. Placeholders become
 * `deferred` items without products (loaded per shopper through the setup
 * route, so the cached response stays the same for every shopper), direct
 * results become `direct` items with a RecommendationStruct (products as
 * Store API products, the element's box settings). Both branches take the
 * same decisions (decide()); the storefront output is unchanged.
 *
 * @internal
 */
class RecommendationsCmsElementResolver extends AbstractCmsElementResolver
{
    public const TYPE = 'mn-recommendations';

    /** The placement name the element's results carry. */
    public const PLACEMENT = 'mn-recommendations';

    public const SOURCE_FIXED = 'fixed';

    public const SOURCE_ASSIGNED = 'assigned';

    /** Request attribute read by the automatic recently-viewed block (R29). */
    public const RECENTLY_VIEWED_ATTRIBUTE = 'mn_recommendations.recently_viewed_element';

    public const RECENTLY_VIEWED_TYPE = 'recentlyViewed';

    /** The consent cookie of the recently-viewed feature (R2). */
    public const RECENTLY_VIEWED_CONSENT_COOKIE = 'mn-recently-viewed';

    public function __construct(
        private readonly RecommendationService $recommendations,
        private readonly SetupLoader $setupLoader,
        private readonly TypeRegistry $types,
        private readonly AssignmentResolver $assignments,
        private readonly CacheTagCollector $cacheTagCollector,
        private readonly ResultPresenter $presenter,
    ) {
    }

    public function getType(): string
    {
        return self::TYPE;
    }

    public function collect(CmsSlotEntity $slot, ResolverContext $resolverContext): ?CriteriaCollection
    {
        return null;
    }

    public function enrich(CmsSlotEntity $slot, ResolverContext $resolverContext, ElementDataCollection $result): void
    {
        $config = $slot->getFieldConfig();
        $layout = LayoutOptions::create(
            $config->get('boxLayout')?->getValue(),
            $config->get('displayMode')?->getValue(),
            $config->get('elMinWidth')?->getValue(),
            // repaired for rendering; null, another version or no array: not customised
            BoxSettings::fromArray($config->get('boxSettings')?->getValue()),
        );
        $context = $resolverContext->getSalesChannelContext();
        $product = $this->currentProduct($resolverContext);

        $source = $config->get('source')?->getValue();
        $presentation = RecommendationsElementData::PRESENTATION_STACKED;
        if ($source === self::SOURCE_ASSIGNED && $config->get('presentation')?->getValue() === RecommendationsElementData::PRESENTATION_TABS) {
            $presentation = RecommendationsElementData::PRESENTATION_TABS;
        }
        if ($source === self::SOURCE_ASSIGNED) {
            $setupIds = $this->assignedSetupIds($product, $context);
        } else {
            $setupId = $config->get('setupId')?->getValue();
            // Uuid::isValid() rejects uppercase hex
            $setupId = \is_string($setupId) ? strtolower($setupId) : null;
            $setupIds = $setupId !== null && Uuid::isValid($setupId) ? [$setupId] : [];
        }

        $storeApi = StoreApiScope::isStoreApiRequest($resolverContext->getRequest());
        $items = [];
        foreach ($this->setupLoader->loadMany($setupIds, $context) as $setup) {
            $item = $storeApi ? $this->storeApiItem($setup, $product, $layout, $context) : $this->item($setup, $product, $context);
            if ($item === null) {
                continue;
            }
            $items[] = $item;
            if ($setup->getType() === self::RECENTLY_VIEWED_TYPE) {
                $resolverContext->getRequest()->attributes->set(self::RECENTLY_VIEWED_ATTRIBUTE, true);
            }
        }

        if ($storeApi) {
            /** @var list<ElementItemStruct> $items */
            $slot->setData(new ElementStruct(
                $source === self::SOURCE_ASSIGNED ? self::SOURCE_ASSIGNED : self::SOURCE_FIXED,
                $presentation,
                $layout,
                $this->presenter->countingEnabled($context),
                $items,
            ));

            return;
        }

        /** @var list<RecommendationsElementItem> $items */
        $slot->setData(new RecommendationsElementData($items, $layout, $presentation));
    }

    /**
     * The product of a product page; null on listing, landing and other pages.
     */
    private function currentProduct(ResolverContext $resolverContext): ?ProductEntity
    {
        if (!$resolverContext instanceof EntityResolverContext
            || $resolverContext->getDefinition()->getEntityName() !== ProductDefinition::ENTITY_NAME
        ) {
            return null;
        }
        $entity = $resolverContext->getEntity();

        return $entity instanceof ProductEntity ? $entity : null;
    }

    /**
     * @return list<string>
     */
    private function assignedSetupIds(?ProductEntity $product, SalesChannelContext $context): array
    {
        if ($product === null) {
            return [];
        }
        // the page changes when any assignment changes (own, parent or category)
        $this->cacheTagCollector->addTag(RecommendationCacheInvalidator::ASSIGNMENTS_TAG);

        return $this->assignments->resolve($product->getId(), $context)->setupIds;
    }

    /**
     * The heading as RecommendationResult::getHeading() reads it.
     */
    private function heading(SetupEntity $setup): ?string
    {
        $heading = $setup->getTranslation('heading');
        if (!\is_string($heading) || $heading === '') {
            $heading = $setup->getHeading();
        }

        return $heading !== null && $heading !== '' ? $heading : null;
    }

    /**
     * The element's decision for one setup, shared by the storefront and Store
     * API branches and the assigned-setups Store API route:
     * - null: show nothing (inactive setup, unknown or unavailable type, or a
     *   type that needs a source product without one);
     * - `deferred` true: shopper-specific (type, or exclude in cart); the
     *   storefront renders a placeholder, the Store API a `deferred` item;
     * - otherwise the result of `request` is shown directly.
     *
     * The request has the current product and, for variants, the parent as
     * source (resolved Q4). Adds the setup's cache tag.
     *
     * @internal
     *
     * @return array{deferred: bool, request: RecommendationRequest}|null
     */
    public function decide(SetupEntity $setup, ?ProductEntity $product, SalesChannelContext $context): ?array
    {
        // the decision below depends on the setup (active, type, exclusions)
        $this->cacheTagCollector->addTag(RecommendationCacheInvalidator::setupTag($setup->getId()));

        if (!$setup->getActive()) {
            return null;
        }
        $type = $this->types->get($setup->getType());
        if ($type === null || !$type->isAvailable($context)) {
            return null;
        }
        if ($product === null && $type->requiresSourceProduct()) {
            return null;
        }

        $request = new RecommendationRequest($setup->getId(), self::PLACEMENT);
        if ($product !== null) {
            // variants: the parent is the source (resolved Q4), the variant the current product
            $request = $request->withCurrentProductId($product->getId())->withSourceProductIds([$product->getParentId() ?? $product->getId()]);
        }

        return ['deferred' => $type->isShopperSpecific() || $setup->getExcludeInCart(), 'request' => $request];
    }

    private function item(SetupEntity $setup, ?ProductEntity $product, SalesChannelContext $context): ?RecommendationsElementItem
    {
        $decision = $this->decide($setup, $product, $context);
        if ($decision === null) {
            return null;
        }

        if ($decision['deferred']) {
            return RecommendationsElementItem::placeholder(
                $setup->getId(),
                $setup->getType(),
                $product?->getId(),
                $product?->getParentId(),
                $setup->getType() === self::RECENTLY_VIEWED_TYPE ? self::RECENTLY_VIEWED_CONSENT_COOKIE : null,
                $this->heading($setup),
            );
        }

        $result = $this->recommendations->recommend($decision['request'], $context);
        if ($result->isEmpty()) {
            return null;
        }

        return RecommendationsElementItem::direct($result, $setup->getId(), $setup->getType());
    }

    /**
     * The Store API item: `deferred` without products, or `direct` with the
     * result and the box settings the storefront renders: the element's, else
     * those of the result (set by a RecommendationsLoadedEvent listener).
     */
    private function storeApiItem(SetupEntity $setup, ?ProductEntity $product, LayoutOptions $layout, SalesChannelContext $context): ?ElementItemStruct
    {
        $decision = $this->decide($setup, $product, $context);
        if ($decision === null) {
            return null;
        }

        if ($decision['deferred']) {
            return ElementItemStruct::deferred($setup->getId(), $setup->getType(), $this->heading($setup));
        }

        $result = $this->recommendations->recommend($decision['request'], $context);
        if ($result->isEmpty()) {
            return null;
        }

        return ElementItemStruct::direct(
            $setup->getId(),
            $setup->getType(),
            // the element's settings, else those a listener set (as the template's `boxSettings ?? result.boxSettings`, ADR-0012)
            $this->presenter->present($result->withBoxSettings($layout->boxSettings ?? $result->getBoxSettings()), $context),
        );
    }
}
