<?php declare(strict_types=1);

use Mn\Recommendations\Core\PlacementSettings;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedPlacement;
use Mn\Recommendations\Placement\AutoRecentlyViewed\AutoRecentlyViewedSubscriber;
use Mn\Recommendations\Tags;
use Shopware\Core\Framework\Adapter\Cache\CacheTagCollector;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * The automatic recently-viewed block above the footer (R29): the placement
 * autoRecentlyViewed and the subscriber that decides per rendered page.
 * The placeholder lives in views/storefront/base.html.twig.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(AutoRecentlyViewedPlacement::class)
        ->tag(Tags::PLACEMENT);

    $services->set(AutoRecentlyViewedSubscriber::class)
        ->args([
            service(PlacementSettings::class),
            service(CacheTagCollector::class),
            service('request_stack'),
        ])
        ->tag('kernel.event_subscriber');
};
