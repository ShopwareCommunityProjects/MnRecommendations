<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\RecentlyViewed;

use Mn\Recommendations\Core\ProductFilter;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Loads the products of a recently viewed list for the Store API (R8) with
 * the pipeline's hard rules (ProductFilter), as a `recentlyViewed` setup with
 * default settings would show them: only active products visible in the
 * sales channel, never the current product or its variant family, the
 * shop's closeout setting, parents only with an available variant; in the
 * list's order (newest first), at most 20.
 *
 * Not a pseudo-setup in RecommendationService: no setup exists, so no
 * pipeline events are dispatched (architecture, alternatives).
 *
 * @internal
 */
class RecentlyViewedProductLoader
{
    /**
     * @param SalesChannelRepository<ProductCollection> $productRepository
     */
    public function __construct(
        private readonly ProductFilter $productFilter,
        private readonly SalesChannelRepository $productRepository,
    ) {
    }

    /**
     * @param list<string> $productIds newest first
     * @param string|null $currentProductId lowercase hex; left out with its variant family
     */
    public function load(array $productIds, ?string $currentProductId, SalesChannelContext $context): ProductCollection
    {
        $excluded = $currentProductId !== null ? [$currentProductId] : [];
        $ids = array_values(array_diff($productIds, $excluded));
        if ($ids === []) {
            return new ProductCollection();
        }

        // a setup with default settings: no "out of stock" or "already in cart" exclusion
        $setup = new SetupEntity();

        $criteria = $this->productFilter->createCriteria($ids, $excluded, $setup, $context);
        $criteria->setTitle('mn-recommendations::store-api-recently-viewed');

        $products = $this->productRepository->search($criteria, $context)->getEntities();
        $this->productFilter->removeParentsWithoutAvailableVariant($products, $setup, $context);
        $products->sortByIdArray($ids);

        return $products->slice(0, RecentlyViewedList::MAX_ENTRIES);
    }
}
