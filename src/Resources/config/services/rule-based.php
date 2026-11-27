<?php declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Tags;
use Mn\Recommendations\Type\RuleBased\CandidateSearch;
use Mn\Recommendations\Type\RuleBased\OpenSearchUsage;
use Mn\Recommendations\Type\RuleBased\PriceRuleIds;
use Mn\Recommendations\Type\RuleBased\ResponseCacheGuard;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Mn\Recommendations\Type\RuleBased\SourceProductLoader;
use Shopware\Core\Content\Category\Service\CategoryBreadcrumbBuilder;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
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

    // core's OpenSearch switch (shopware/elasticsearch is optional: null without it) and the per-request breaker
    $services->set(OpenSearchUsage::class)
        ->args([service(ElasticsearchHelper::class)->nullOnInvalid(), service(ProductDefinition::class)])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(CandidateSearch::class)
        ->args([service('sales_channel.product.repository'), service(PriceRuleIds::class), service(OpenSearchUsage::class), service('logger')]);

    // marks a response with an outage-emptied placement `_noStore` (FEAT-0009 R6)
    $services->set(ResponseCacheGuard::class)
        ->args([service('request_stack')]);

    $services->set(RuleBasedType::class)
        ->args([service(SourceProductLoader::class), service(CandidateSearch::class), service(ResponseCacheGuard::class)])
        ->tag(Tags::TYPE);
};
