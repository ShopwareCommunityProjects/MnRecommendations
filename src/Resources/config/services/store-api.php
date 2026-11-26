<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\StoreApi\ResultPresenter;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Mn\Recommendations\Type\RecentlyViewed\PurgeRecentlyViewedTaskHandler;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Store API (FEAT-0008): the shared foundation (T1). The routes, the login
 * subscriber and the Store API branches of the element, the type and the
 * attribution are added by their tasks.
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // public: the integration tests use it directly. The global clock lets
    // tests set the time with Clock::set(new MockClock(...)).
    $services->set(ApiSessionStore::class)
        ->public()
        ->args([service(Connection::class), service('logger'), service('clock')]);

    $services->set(ResultPresenter::class)
        ->args([service(TrackingSwitch::class)]);

    // The daily recently viewed purge also purges the Store API sessions.
    // The handler is defined in recently-viewed.php, imported before this file
    // (services.php imports services/*.php in name order); get() fails loudly
    // if that ever changes.
    $services->get(PurgeRecentlyViewedTaskHandler::class)
        ->arg('$sessionStore', service(ApiSessionStore::class));
};
