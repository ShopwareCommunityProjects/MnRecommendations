<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentDefinition;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\Setup\SetupDeletionSubscriber;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use Mn\Recommendations\Extension\CategoryExtension;
use Mn\Recommendations\Extension\ProductExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    foreach ([
        SetupDefinition::class => SetupDefinition::ENTITY_NAME,
        SetupTranslationDefinition::class => SetupTranslationDefinition::ENTITY_NAME,
        ProductAssignmentDefinition::class => ProductAssignmentDefinition::ENTITY_NAME,
        CategoryAssignmentDefinition::class => CategoryAssignmentDefinition::ENTITY_NAME,
        PlacementSettingDefinition::class => PlacementSettingDefinition::ENTITY_NAME,
    ] as $definition => $entity) {
        $services->set($definition)->tag('shopware.entity.definition', ['entity' => $entity]);
    }

    $services->set(ProductExtension::class)->tag('shopware.entity.extension');
    $services->set(CategoryExtension::class)->tag('shopware.entity.extension');

    // a deleted setup switches its placements off (R4 of the 1.0.0 release)
    $services->set(SetupDeletionSubscriber::class)
        ->args([service(Connection::class), service(PlacementSettingDefinition::ENTITY_NAME . '.repository')])
        ->tag('kernel.event_subscriber');
};
