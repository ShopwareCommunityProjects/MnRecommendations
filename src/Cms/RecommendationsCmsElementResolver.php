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

        $items = [];
        foreach ($this->setupLoader->loadMany($setupIds, $context) as $setup) {
            $item = $this->item($setup, $product, $context);
            if ($item === null) {
                continue;
            }
            $items[] = $item;
            if ($setup->getType() === self::RECENTLY_VIEWED_TYPE) {
                $resolverContext->getRequest()->attributes->set(self::RECENTLY_VIEWED_ATTRIBUTE, true);
            }
        }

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

    private function item(SetupEntity $setup, ?ProductEntity $product, SalesChannelContext $context): ?RecommendationsElementItem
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

        $productId = $product?->getId();
        $parentId = $product?->getParentId();

        if ($type->isShopperSpecific() || $setup->getExcludeInCart()) {
            return RecommendationsElementItem::placeholder(
                $setup->getId(),
                $setup->getType(),
                $productId,
                $parentId,
                $setup->getType() === self::RECENTLY_VIEWED_TYPE ? self::RECENTLY_VIEWED_CONSENT_COOKIE : null,
                $this->heading($setup),
            );
        }

        $request = new RecommendationRequest($setup->getId(), self::PLACEMENT);
        if ($productId !== null) {
            // variants: the parent is the source (resolved Q4), the variant the current product
            $request = $request->withCurrentProductId($productId)->withSourceProductIds([$parentId ?? $productId]);
        }

        $result = $this->recommendations->recommend($request, $context);
        if ($result->isEmpty()) {
            return null;
        }

        return RecommendationsElementItem::direct($result, $setup->getId(), $setup->getType());
    }
}
