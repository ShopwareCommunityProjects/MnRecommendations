<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Content\Product\SalesChannel\AbstractProductCloseoutFilterFactory;
use Shopware\Core\Content\Product\SalesChannel\ProductAvailableFilter;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * The hard rules every recommendation obeys, whatever the type (R6, R10, R11):
 * only active products visible in the sales channel; never the current
 * product, the source products, the excluded products or their variant
 * family (for a variant: its parent and all its sibling variants);
 * the setup's "out of stock" and "already in cart" exclusions; and the
 * shop's "hide closeout products when out of stock" setting, like
 * Shopware's cross-selling.
 *
 * @internal
 */
class ProductFilter
{
    public const HIDE_CLOSEOUT_CONFIG = 'core.listing.hideCloseoutProductsWhenOutOfStock';

    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly SalesChannelRepository $productRepository,
        private readonly AbstractProductCloseoutFilterFactory $closeoutFilterFactory,
        private readonly SystemConfigService $systemConfig,
    ) {
    }

    /**
     * The product ids that must not be shown: current, source and excluded
     * products, and with "already in cart" the cart's products and their parents.
     *
     * @return list<string>
     */
    public function excludedIds(RecommendationRequest $request, SetupEntity $setup, ?Cart $cart): array
    {
        $ids = $request->getAllExcludedProductIds();
        if ($setup->getExcludeInCart() && $cart !== null) {
            $ids = [...$ids, ...self::cartProductIds($cart)];
        }

        return array_values(array_unique($ids));
    }

    /**
     * The criteria loading the remaining candidates, in their order. Excluded
     * variants are normalized to their parent, so the whole variant family of
     * an excluded product is dropped (one extra query when products are excluded).
     *
     * @param list<string> $candidateIds
     * @param list<string> $excludedIds
     */
    public function createCriteria(array $candidateIds, array $excludedIds, SetupEntity $setup, SalesChannelContext $context): Criteria
    {
        $excludedIds = $this->withParentIds($excludedIds, $context);

        $criteria = new Criteria($candidateIds);
        $criteria->setTitle('mn-recommendations::products');
        $criteria->addAssociation('options.group');
        $criteria->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_ALL));

        if ($excludedIds !== []) {
            $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_OR, [
                new EqualsAnyFilter('product.id', $excludedIds),
                new EqualsAnyFilter('product.parentId', $excludedIds),
            ]));
        }

        foreach ($this->stockFilters($setup, $context) as $filter) {
            $criteria->addFilter($filter);
        }

        if ($setup->getExcludeOutOfStock()) {
            // Parents are checked through their variants, see removeParentsWithoutAvailableVariant().
            $criteria->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new RangeFilter('product.childCount', [RangeFilter::GT => 0]),
                new RangeFilter('product.availableStock', [RangeFilter::GTE => 1]),
            ]));
        }

        return $criteria;
    }

    /**
     * Removes parent products none of whose variants can be shown: their
     * detail page would show nothing buyable (Shopware's cross-selling does the same).
     */
    public function removeParentsWithoutAvailableVariant(ProductCollection $products, SetupEntity $setup, SalesChannelContext $context): void
    {
        $parentIds = array_values($products
            ->filter(static fn (ProductEntity $product): bool => $product->getParentId() === null && $product->getChildCount() > 0)
            ->getIds());

        if ($parentIds === []) {
            return;
        }

        $criteria = new Criteria();
        $criteria->setTitle('mn-recommendations::parents-with-available-variant');
        $criteria->addFilter(new EqualsAnyFilter('product.parentId', $parentIds));
        $criteria->addFilter(new ProductAvailableFilter($context->getSalesChannelId(), ProductVisibilityDefinition::VISIBILITY_ALL));
        foreach ($this->stockFilters($setup, $context) as $filter) {
            $criteria->addFilter($filter);
        }
        if ($setup->getExcludeOutOfStock()) {
            $criteria->addFilter(new RangeFilter('product.availableStock', [RangeFilter::GTE => 1]));
        }
        $criteria->addAggregation(new TermsAggregation('parentIds', 'product.parentId'));

        $aggregation = $this->productRepository->aggregate($criteria, $context)->get('parentIds');
        $available = $aggregation instanceof TermsResult ? $aggregation->getKeys() : [];

        foreach (array_diff($parentIds, $available) as $parentId) {
            $products->remove($parentId);
        }
    }

    /**
     * The ids plus the parent ids of those that are variants. Only products
     * the sales channel can show (the repository's default visibility) are
     * looked up; the current, source and cart products always are.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    public function withParentIds(array $ids, SalesChannelContext $context): array
    {
        $lookup = array_values(array_filter($ids, static fn (string $id): bool => Uuid::isValid($id)));
        if ($lookup === []) {
            return $ids;
        }

        $criteria = new Criteria($lookup);
        $criteria->setTitle('mn-recommendations::excluded-parents');
        $criteria->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('product.parentId', null)]));
        $criteria->addAggregation(new TermsAggregation('excludedParentIds', 'product.parentId'));

        $aggregation = $this->productRepository->aggregate($criteria, $context)->get('excludedParentIds');
        $parentIds = $aggregation instanceof TermsResult ? $aggregation->getKeys() : [];

        return array_values(array_unique([...$ids, ...array_map(static fn (string $id): string => strtolower($id), $parentIds)]));
    }

    /**
     * The cart's product ids and their parents.
     *
     * @return list<string>
     */
    public static function cartProductIds(Cart $cart): array
    {
        $ids = [];
        foreach ($cart->getLineItems()->filterFlatByType(LineItem::PRODUCT_LINE_ITEM_TYPE) as $lineItem) {
            $id = $lineItem->getReferencedId();
            if (\is_string($id) && $id !== '') {
                $ids[strtolower($id)] = true;
            }
            $parentId = $lineItem->getPayloadValue('parentId');
            if (\is_string($parentId) && $parentId !== '') {
                $ids[strtolower($parentId)] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * @return list<Filter>
     */
    private function stockFilters(SetupEntity $setup, SalesChannelContext $context): array
    {
        $hideCloseout = $setup->getExcludeOutOfStock()
            || $this->systemConfig->getBool(self::HIDE_CLOSEOUT_CONFIG, $context->getSalesChannelId());

        return $hideCloseout ? [$this->closeoutFilterFactory->create($context)] : [];
    }
}
