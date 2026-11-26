<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi;

use Shopware\Core\Framework\Api\Context\AdminSalesChannelApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * The one check every Store API branch uses (R21, LRN-0033): the request is
 * in the `store-api` route scope and is not an administration request
 * through the sales channel proxy (context source AdminSalesChannelApiSource).
 * Storefront requests, Admin API requests and requests without a route
 * scope give false.
 *
 * @internal
 */
final class StoreApiScope
{
    private function __construct()
    {
    }

    public static function isStoreApiRequest(?Request $request): bool
    {
        if ($request === null) {
            return false;
        }

        $scope = $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE);
        if (!\in_array(StoreApiRouteScope::ID, \is_array($scope) ? $scope : [$scope], true)) {
            return false;
        }

        $context = $request->attributes->get(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT);
        if ($context instanceof Context && $context->getSource() instanceof AdminSalesChannelApiSource) {
            return false;
        }

        $salesChannelContext = $request->attributes->get(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT);

        return !($salesChannelContext instanceof SalesChannelContext
            && $salesChannelContext->getContext()->getSource() instanceof AdminSalesChannelApiSource);
    }
}
