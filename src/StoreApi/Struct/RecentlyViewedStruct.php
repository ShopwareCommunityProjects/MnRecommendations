<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Struct;

use Mn\Recommendations\StoreApi\StoreApiConventions;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Struct\Struct;

/**
 * The shopper's recently viewed products (`mn_recommendations_recently_viewed`,
 * R8, R10): whether recently-viewed consent is given and the products,
 * newest first. Without consent the list is empty.
 *
 * @internal
 */
final class RecentlyViewedStruct extends Struct
{
    public function __construct(
        protected bool $consent,
        protected ProductCollection $products,
    ) {
    }

    public function hasConsent(): bool
    {
        return $this->consent;
    }

    public function getProducts(): ProductCollection
    {
        return $this->products;
    }

    public function getApiAlias(): string
    {
        return StoreApiConventions::ALIAS_RECENTLY_VIEWED;
    }
}
