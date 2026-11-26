<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Controller\StoreApi\AssignedRecommendationsRoute;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\StoreApi\ProductLayoutElementLookup;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilterFactory;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Store API (FEAT-0008, T5): the assigned-setups route. The element's Store
 * API branch lives in the element resolver (services/storefront.php). The
 * closeout filter factory is core's, as ProductDetailRoute gets it.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(ProductLayoutElementLookup::class)
        ->args([service(Connection::class)]);

    $services->set(AssignedRecommendationsRoute::class)
        ->public()
        ->args([
            service('sales_channel.product.repository'),
            service(AssignmentResolver::class),
            service(SetupLoader::class),
            service(RecommendationsCmsElementResolver::class),
            service(RecommendationService::class),
            service(ProductLayoutElementLookup::class),
            service(ResultPresenter::class),
            service(ProductCloseoutFilterFactory::class),
            service(SystemConfigService::class),
        ]);
};
