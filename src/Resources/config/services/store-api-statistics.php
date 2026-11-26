<?php declare(strict_types=1);

use Mn\Recommendations\Controller\StoreApi\EventsReportRoute;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\StoreApi\Statistics\ReportParser;
use Mn\Recommendations\Tracking\BotFilter;
use Mn\Recommendations\Tracking\StatisticsWriter;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Store API (FEAT-0008): statistics reports of headless frontends (R11,
 * R14). The Store API branch of the order attribution is wired in
 * tracking-attribution.php.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(ReportParser::class);

    $services->set(EventsReportRoute::class)
        ->public()
        ->args([
            service(TrackingSwitch::class),
            service(BotFilter::class),
            service(ReportParser::class),
            service(StatisticsWriter::class),
            service(ApiSessionStore::class),
            service('clock'),
            service(PlacementRegistry::class),
        ])
        ->tag('controller.service_arguments');
};
