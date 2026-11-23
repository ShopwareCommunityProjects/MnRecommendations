<?php declare(strict_types=1);

use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Tags;
use Mn\RecommendationsExample\Placement\CheckoutFinishPlacement;
use Mn\RecommendationsExample\Subscriber\CheckoutFinishSubscriber;
use Mn\RecommendationsExample\Type\NewArrivalsType;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * A recommendation type and a placement for Recommendations, registered
 * through its service tags (Mn\Recommendations\Tags).
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // Offered in the setup's type select next to the built-in types.
    $services->set(NewArrivalsType::class)
        ->args([service('sales_channel.product.repository')])
        ->tag(Tags::TYPE);

    // Listed in the placements tab next to the built-in placements.
    $services->set(CheckoutFinishPlacement::class)
        ->tag(Tags::PLACEMENT);

    $services->set(CheckoutFinishSubscriber::class)
        ->args([service(RecommendationService::class)])
        ->tag('kernel.event_subscriber');
};
