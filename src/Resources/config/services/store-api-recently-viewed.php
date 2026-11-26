<?php declare(strict_types=1);

use Mn\Recommendations\Controller\StoreApi\ConsentRoute;
use Mn\Recommendations\Controller\StoreApi\RecentlyViewedRoute;
use Mn\Recommendations\Core\ProductFilter;
use Mn\Recommendations\StoreApi\RecentlyViewed\ApiRecentlyViewedHistory;
use Mn\Recommendations\StoreApi\RecentlyViewed\RecentlyViewedProductLoader;
use Mn\Recommendations\StoreApi\Session\ApiLoginSubscriber;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Store API (FEAT-0008, T3): consent and recently viewed routes, the Store
 * API history (used by the type "recentlyViewed", recently-viewed.php) and
 * the login transfer.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // the global clock: tests set the time with Clock::set(new MockClock(...)), as for ApiSessionStore
    $services->set(ApiRecentlyViewedHistory::class)
        ->args([service(ApiSessionStore::class), service(RecentlyViewedStore::class), service('clock')]);

    $services->set(RecentlyViewedProductLoader::class)
        ->args([service(ProductFilter::class), service('sales_channel.product.repository')]);

    $services->set(ApiLoginSubscriber::class)
        ->args([service(ApiSessionStore::class), service(RecentlyViewedHistory::class), service('request_stack')])
        ->tag('kernel.event_subscriber');

    $services->set(ConsentRoute::class)
        ->public()
        ->args([service(ApiSessionStore::class), service(ApiRecentlyViewedHistory::class)])
        ->tag('controller.service_arguments');

    $services->set(RecentlyViewedRoute::class)
        ->public()
        ->args([service(ApiRecentlyViewedHistory::class), service(RecentlyViewedProductLoader::class)])
        ->tag('controller.service_arguments');
};
