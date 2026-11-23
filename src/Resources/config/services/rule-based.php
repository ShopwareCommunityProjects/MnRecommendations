<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Tags;
use Mn\Recommendations\Type\RuleBased\PriceRuleIds;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Mn\Recommendations\Type\RuleBased\SourceProductLoader;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * The rule-based recommendation type `ruleBased` (R9).
 */
return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(SourceProductLoader::class)
        ->args([
            service('sales_channel.product.repository'),
            service(CategoryBreadcrumbBuilder::class),
            service(Connection::class),
        ]);

    // memoized per request: reset between requests
    $services->set(PriceRuleIds::class)
        ->args([service(Connection::class), param('shopware.dal.max_rule_prices')])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(RuleBasedType::class)
        ->args([service(SourceProductLoader::class), service('sales_channel.product.repository'), service(PriceRuleIds::class)])
        ->tag(Tags::TYPE);
};
