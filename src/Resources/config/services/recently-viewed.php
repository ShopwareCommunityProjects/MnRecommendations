<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Controller\Storefront\RecentlyViewedController;
use Mn\Recommendations\StoreApi\RecentlyViewed\ApiRecentlyViewedHistory;
use Mn\Recommendations\Tags;
use Mn\Recommendations\Type\RecentlyViewed\CookieGroupSubscriber;
use Mn\Recommendations\Type\RecentlyViewed\DbalRecentlyViewedStore;
use Mn\Recommendations\Type\RecentlyViewed\LoginMergeSubscriber;
use Mn\Recommendations\Type\RecentlyViewed\PurgeRecentlyViewedTask;
use Mn\Recommendations\Type\RecentlyViewed\PurgeRecentlyViewedTaskHandler;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedStore;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedType;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Recently viewed (R1–R6): consent entry, guest cookie and customer table,
 * record/clear routes, login merge, purge task and the type "recentlyViewed".
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(DbalRecentlyViewedStore::class)
        ->args([service(Connection::class)]);
    $services->alias(RecentlyViewedStore::class, DbalRecentlyViewedStore::class);

    // the global clock, as ApiSessionStore and ApiRecentlyViewedHistory: tests set it with Clock::set()
    $services->set(RecentlyViewedHistory::class)
        ->public()
        ->args([service(RecentlyViewedStore::class), service('clock')]);

    $services->set(RecentlyViewedType::class)
        ->args([service(RecentlyViewedHistory::class), service('request_stack'), service(ApiRecentlyViewedHistory::class)])
        ->tag(Tags::TYPE);

    $services->set(CookieGroupSubscriber::class)
        ->tag('kernel.event_subscriber');

    $services->set(LoginMergeSubscriber::class)
        ->args([service(RecentlyViewedHistory::class), service('request_stack')])
        ->tag('kernel.event_subscriber');

    $services->set(PurgeRecentlyViewedTask::class)
        ->tag('shopware.scheduled.task');

    // public: the integration test runs it directly
    $services->set(PurgeRecentlyViewedTaskHandler::class)
        ->public()
        ->args([service('scheduled_task.repository'), service('logger'), service(RecentlyViewedHistory::class)])
        ->tag('messenger.message_handler');

    $services->set(RecentlyViewedController::class)
        ->public()
        ->args([service(RecentlyViewedHistory::class)])
        ->tag('controller.service_arguments');
};
