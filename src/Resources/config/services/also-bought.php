<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Assignment\AssignmentResolver;
use Mn\Recommendations\Core\SetupLoader;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Tags;
use Mn\Recommendations\Type\AlsoBought\AlsoBoughtType;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexer;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexTask;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexTaskHandler;
use Mn\Recommendations\Type\AlsoBought\CoPurchaseSource;
use Mn\Recommendations\Type\AlsoBought\Command\IndexCoPurchaseCommand;
use Mn\Recommendations\Type\AlsoBought\DbalCoPurchaseSource;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;

/*
 * Customers also bought (R7, R8): the type "alsoBought", the co-purchase
 * indexer with its daily scheduled task and the command
 * mn:recommendations:index-co-purchase.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(DbalCoPurchaseSource::class)
        ->args([service(Connection::class)]);
    $services->alias(CoPurchaseSource::class, DbalCoPurchaseSource::class);

    // the registry is passed lazily: it contains this type itself
    $services->set(AlsoBoughtType::class)
        ->args([
            service(CoPurchaseSource::class),
            service(AssignmentResolver::class),
            service(SetupLoader::class),
            service_closure(TypeRegistry::class),
        ])
        ->tag(Tags::TYPE);

    // public: the integration tests run it directly
    $services->set(CoPurchaseIndexer::class)
        ->public()
        ->args([service(Connection::class), service(CacheInvalidator::class)]);

    $services->set(CoPurchaseIndexTask::class)
        ->tag('shopware.scheduled.task');

    $services->set(CoPurchaseIndexTaskHandler::class)
        ->public()
        ->args([service('scheduled_task.repository'), service('logger'), service(CoPurchaseIndexer::class)])
        ->tag('messenger.message_handler');

    $services->set(IndexCoPurchaseCommand::class)
        ->args([service(CoPurchaseIndexer::class), service(Connection::class)])
        ->tag('console.command', ['command' => IndexCoPurchaseCommand::NAME]);
};
