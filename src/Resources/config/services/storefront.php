<?php declare(strict_types=1);

use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Controller\Storefront\WidgetController;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Storefront rendering: the Shopping Experiences element `mn-recommendations`
 * and the uncached widget route that fills placeholders. The element's
 * Store API branch (FEAT-0008) presents results with ResultPresenter
 * (services/store-api.php).
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(RecommendationsCmsElementResolver::class)
        ->args([
            service(RecommendationService::class),
            service(SetupLoader::class),
            service(TypeRegistry::class),
            service(AssignmentResolver::class),
            service(CacheTagCollector::class),
            service(ResultPresenter::class),
        ])
        ->tag('shopware.cms.data_resolver');

    $services->set(WidgetController::class)
        ->public()
        ->args([service(RecommendationService::class)])
        ->call('setContainer', [service('service_container')]);
};
