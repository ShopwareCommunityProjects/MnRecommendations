<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Controller\Admin\StatisticsController;
use Mn\Recommendations\Tracking\StatisticsReader;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Recommendation tracking (FEAT-0004): the statistics reader and its Admin API.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // public: the integration tests and the perf harness use it directly
    $services->set(StatisticsReader::class)
        ->public()
        ->args([service(Connection::class)]);

    $services->set(StatisticsController::class)
        ->public()
        ->args([service(StatisticsReader::class)]);
};
