<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Controller\Admin\RegistryController;
use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Core\ProductFilter;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Core\Validation\SetupConfigValidator;
use Mn\Recommendations\Tags;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Content\Product\SalesChannel\ProductCloseoutFilterFactory;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/*
 * The recommendation pipeline and its registries.
 *
 * Extension points:
 *   Tags::TYPE       mn.recommendations.type       Core\RecommendationTypeInterface
 *   Tags::PLACEMENT  mn.recommendations.placement  Core\RecommendationPlacementInterface
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(TypeRegistry::class)
        ->args([tagged_iterator(Tags::TYPE)])
        ->public();

    $services->set(PlacementRegistry::class)
        ->args([tagged_iterator(Tags::PLACEMENT)])
        ->public();

    $services->set(PlacementSettings::class)
        ->args([service(Connection::class)])
        ->tag('kernel.reset', ['method' => 'reset'])
        ->public();

    $services->set(SetupLoader::class)
        ->args([service('mn_recommendation_setup.repository')])
        ->tag('kernel.reset', ['method' => 'reset'])
        ->public();

    $services->set(ProductFilter::class)
        ->args([
            service('sales_channel.product.repository'),
            service(ProductCloseoutFilterFactory::class),
            service(SystemConfigService::class),
        ])
        ->public();

    $services->set(RecommendationService::class)
        ->args([
            service(SetupLoader::class),
            service(TypeRegistry::class),
            service(PlacementRegistry::class),
            service(PlacementSettings::class),
            service(ProductFilter::class),
            service('sales_channel.product.repository'),
            service('event_dispatcher'),
            service(CacheTagCollector::class),
            service(CartService::class),
            service('request_stack'),
        ])
        ->public();

    $services->set(RecommendationCacheInvalidator::class)
        ->args([service(CacheInvalidator::class), service(Connection::class)])
        ->tag('kernel.event_subscriber')
        ->public();

    // rejects Admin API writes of setups with an unknown type or an invalid config
    $services->set(SetupConfigValidator::class)
        ->args([service(TypeRegistry::class), service(Connection::class)])
        ->tag('kernel.event_subscriber')
        ->public();

    $services->set(RegistryController::class)
        ->args([service(TypeRegistry::class), service(PlacementRegistry::class)])
        ->public();
};
