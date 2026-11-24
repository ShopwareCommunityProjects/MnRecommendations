<?php declare(strict_types=1);

use Mn\Recommendations\Tracking\TrackingSwitch;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Recommendation tracking (FEAT-0004), shared part: the setting
 * "Count recommendation statistics" per sales channel (R24). The endpoint,
 * consent entry, attribution and statistics have their own files.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // public: integration tests and the perf harness read it from the container
    $services->set(TrackingSwitch::class)
        ->public()
        ->args([service(SystemConfigService::class)]);
};
