<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\Tracking\OrderAttribution;
use Mn\Recommendations\Tracking\OrderAttributionSubscriber;
use Mn\Recommendations\Tracking\OriginCookie;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Recommendation tracking (FEAT-0004): attribution of order lines to
 * recommendations on order placement (R4, R5, R12, R23); storefront orders
 * from the origin cookie, Store API orders from the API session (FEAT-0008
 * R13). The global clock lets tests set the time.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(OriginCookie::class);

    $services->set(OrderAttribution::class)
        ->args([service(Connection::class), service(OriginCookie::class), service(PlacementRegistry::class)]);

    $services->set(OrderAttributionSubscriber::class)
        ->args([
            service(TrackingSwitch::class),
            service(OrderAttribution::class),
            service('request_stack'),
            service('logger'),
            service(ApiSessionStore::class),
            service('clock'),
        ])
        ->tag('kernel.event_subscriber');
};
