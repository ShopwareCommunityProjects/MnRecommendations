<?php declare(strict_types=1);

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/*
 * Attribute routes of every controller in src/Controller (storefront and
 * admin API), one file per area, so areas add routes without editing this file.
 */
return static function (RoutingConfigurator $routes): void {
    // The directory only exists once a controller does.
    if (is_dir(__DIR__ . '/../../Controller')) {
        $routes->import('../../Controller', 'attribute');
    }
};
