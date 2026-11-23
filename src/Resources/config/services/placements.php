<?php declare(strict_types=1);

use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Placement\Cart\CartPlacement;
use Mn\Recommendations\Placement\Cart\CheckoutPlacement;
use Mn\Recommendations\Placement\Cart\OffcanvasCartPlacement;
use Mn\Recommendations\Placement\Cart\PlacementPageSubscriber;
use Mn\Recommendations\Tags;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Built-in placements `cart`, `offcanvasCart` and `checkout` (R17–R19) and
 * the subscriber adding their recommendations to the page.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(CartPlacement::class)->tag(Tags::PLACEMENT);
    $services->set(OffcanvasCartPlacement::class)->tag(Tags::PLACEMENT);
    $services->set(CheckoutPlacement::class)->tag(Tags::PLACEMENT);

    $services->set(PlacementPageSubscriber::class)
        ->args([service(RecommendationService::class)])
        ->tag('kernel.event_subscriber');
};
