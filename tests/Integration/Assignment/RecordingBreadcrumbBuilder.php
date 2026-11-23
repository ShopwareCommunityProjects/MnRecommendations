<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Assignment;

use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Shopware's breadcrumb builder, recording for which products
 * getProductSeoCategory() is called (the batched lookup's fallback).
 */
class RecordingBreadcrumbBuilder extends CategoryBreadcrumbBuilder
{
    /** @var list<string> product ids */
    public array $asked = [];

    public function getProductSeoCategory(ProductEntity $product, SalesChannelContext $context): ?CategoryEntity
    {
        $this->asked[] = $product->getId();

        return parent::getProductSeoCategory($product, $context);
    }
}
