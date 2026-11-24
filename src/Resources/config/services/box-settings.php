<?php declare(strict_types=1);

use Mn\Recommendations\Core\Validation\BoxSettingsValidator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * Product box settings (FEAT-0002): validation of the placement's box
 * settings on Admin API writes. Reading them is part of PlacementSettings
 * (core.php).
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // public: the integration tests check that it is registered
    $services->set(BoxSettingsValidator::class)
        ->tag('kernel.event_subscriber')
        ->public();
};
