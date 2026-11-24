<?php declare(strict_types=1);

use Mn\Recommendations\Tracking\StatisticsCookieSubscriber;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Recommendation tracking (FEAT-0004): the "Statistics" consent entry (R11),
 * only in sales channels where counting is on (R24).
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(StatisticsCookieSubscriber::class)
        ->args([service(TrackingSwitch::class)])
        ->tag('kernel.event_subscriber');
};
