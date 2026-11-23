<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Assignment\AdminSalesChannelLookup;
use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Assignment\AssignmentSource;
use Mn\Recommendations\Assignment\DbalAssignmentSource;
use Mn\Recommendations\Controller\Admin\EffectiveAssignmentController;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Assignment inheritance (R13–R15): AssignmentResolver and the
 * effective-assignment admin endpoint.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(DbalAssignmentSource::class)
        ->args([service(Connection::class), service('product.repository'), service(CategoryBreadcrumbBuilder::class)]);
    $services->alias(AssignmentSource::class, DbalAssignmentSource::class);

    // Public API: other extensions may use the resolver (resolve()).
    $services->set(AssignmentResolver::class)
        ->public()
        ->args([service(AssignmentSource::class)])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(AdminSalesChannelLookup::class)
        ->args([service(Connection::class)]);

    $services->set(EffectiveAssignmentController::class)
        ->public()
        ->args([service(AssignmentResolver::class), service(AdminSalesChannelLookup::class), service(SalesChannelContextFactory::class), service(AssignmentSource::class)])
        ->call('setContainer', [service('service_container')])
        ->tag('controller.service_arguments');
};
