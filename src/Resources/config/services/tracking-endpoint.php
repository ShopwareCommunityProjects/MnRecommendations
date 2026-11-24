<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Controller\Storefront\TrackingController;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Tracking\BeaconParser;
use Mn\Recommendations\Tracking\BotFilter;
use Mn\Recommendations\Tracking\PurgeStatisticsTask;
use Mn\Recommendations\Tracking\PurgeStatisticsTaskHandler;
use Mn\Recommendations\Tracking\StatisticsWriter;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Recommendation tracking (FEAT-0004): the counting endpoint with its bot
 * filter, parser and daily writer, and the purge of old daily totals.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(BeaconParser::class);
    $services->set(BotFilter::class);

    $services->set(StatisticsWriter::class)
        ->args([service(Connection::class), service(PlacementRegistry::class), service('logger')]);

    $services->set(TrackingController::class)
        ->public()
        ->args([service(TrackingSwitch::class), service(BotFilter::class), service(BeaconParser::class), service(StatisticsWriter::class)])
        ->tag('controller.service_arguments');

    $services->set(PurgeStatisticsTask::class)
        ->tag('shopware.scheduled.task');

    // public: the integration test runs it directly
    $services->set(PurgeStatisticsTaskHandler::class)
        ->public()
        ->args([service('scheduled_task.repository'), service('logger'), service(Connection::class)])
        ->tag('messenger.message_handler');
};
