<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Controller\StoreApi\PlacementRecommendationRoute;
use Mn\Recommendations\Controller\StoreApi\SetupRecommendationRoute;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Store API (FEAT-0008): the setup and placement routes (T2).
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(SetupRecommendationRoute::class)
        ->public()
        ->args([
            service(RecommendationService::class),
            service(ResultPresenter::class),
            service('sales_channel.product.repository'),
        ]);

    $services->set(PlacementRecommendationRoute::class)
        ->public()
        ->args([
            service(RecommendationService::class),
            service(ResultPresenter::class),
            service(PlacementRegistry::class),
            service(PlacementSettings::class),
            service(CartService::class),
            service('sales_channel.product.repository'),
            service(Connection::class),
        ]);
};
