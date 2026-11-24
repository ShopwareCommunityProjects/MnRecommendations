<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Entity\Setup\SetupDefaultTranslationSubscriber;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * Every setup gets a translation row in the system default language, so
 * headings saved only in another language are read back (FEAT-0001 R26).
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(SetupDefaultTranslationSubscriber::class)
        ->args([service(Connection::class)])
        ->tag('kernel.event_subscriber')
        ->public();
};
