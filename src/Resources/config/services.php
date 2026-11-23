<?php declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/*
 * One file per area in services/ (entities, core, assignment, rule-based,
 * also-bought, recently-viewed, storefront, placements, admin-api), so
 * areas are wired without editing a shared file.
 *
 * Extension points (see docs/extending.md):
 *   mn.recommendations.type       Core\RecommendationTypeInterface       (Tags::TYPE)
 *   mn.recommendations.placement  Core\RecommendationPlacementInterface  (Tags::PLACEMENT)
 */
return static function (ContainerConfigurator $container): void {
    $container->import(__DIR__ . '/services/*.php');
};
