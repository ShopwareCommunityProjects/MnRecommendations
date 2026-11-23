<?php declare(strict_types=1);

/*
 * Catalogue for the rule-based tests (tests/Integration/Type/RuleBased), included by
 * tests/ci/seed.php. Fixed ids, written with upsert, so the seed can run again.
 *
 *   product   category  manufacturer  price  colour  material  tags
 *   SOURCE    Shoes     M             100    red     cotton    T1
 *   M90       Shoes     M              90    blue    cotton    T2
 *   M110      Shoes     M             110    red     cotton    T1
 *   M120      Hats      M             120    red     wool      T1
 *   M121      Shoes     M             121    red     cotton    T1
 *   M79       Hats      M              79    blue    wool      -
 *   N100      Shoes     N             100    red     wool      T1
 *   N50       Hats      N              50    blue    cotton    T2
 *   SNEAKER   Sneakers  M             200    -       -         -
 *   TEE       Hats      N              30    variants TEE-RED (red) and TEE-BLUE (blue), as options
 *
 * Shoes and Hats are categories below the sales channel's navigation root,
 * Sneakers is a subcategory of Shoes;
 * the products are in no other category and visible in the base sales channel.
 * Prices are gross in the default currency. This file runs in the scope of
 * seed.php: its own variables are prefixed so they overwrite nothing there.
 */

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\ContainerInterface;

if (!isset($container, $connection, $context, $salesChannelId, $hex)) {
    throw new LogicException('Included by tests/ci/seed.php.');
}
assert($container instanceof ContainerInterface && $connection instanceof Connection && $context instanceof Context && is_string($salesChannelId) && $hex instanceof Closure);

$ruleBasedId = static fn (string $name): string => Uuid::fromStringToHex('mn-recommendations-ci-rule-based-' . $name);
$ruleBasedRepository = static function (string $entity) use ($container): EntityRepository {
    $repository = $container->get($entity . '.repository');
    assert($repository instanceof EntityRepository);

    return $repository;
};

$ruleBasedNavigationId = $hex($connection->fetchOne(
    'SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = UNHEX(:id)',
    ['id' => $salesChannelId],
));
$ruleBasedTax = $connection->fetchAssociative('SELECT LOWER(HEX(id)) AS id, tax_rate FROM tax ORDER BY position LIMIT 1');
if ($ruleBasedTax === false) {
    throw new RuntimeException('Missing test data in the installation.');
}
$ruleBasedTaxRate = (float) $ruleBasedTax['tax_rate'];

$ruleBasedRepository('category')->upsert([
    ['id' => $ruleBasedId('shoes'), 'parentId' => $ruleBasedNavigationId, 'name' => 'MN-REC RB Shoes', 'active' => true],
    ['id' => $ruleBasedId('hats'), 'parentId' => $ruleBasedNavigationId, 'afterCategoryId' => $ruleBasedId('shoes'), 'name' => 'MN-REC RB Hats', 'active' => true],
    ['id' => $ruleBasedId('sneakers'), 'parentId' => $ruleBasedId('shoes'), 'name' => 'MN-REC RB Sneakers', 'active' => true],
], $context);

$ruleBasedRepository('product_manufacturer')->upsert([
    ['id' => $ruleBasedId('manufacturer-m'), 'name' => 'MN-REC RB Manufacturer M'],
    ['id' => $ruleBasedId('manufacturer-n'), 'name' => 'MN-REC RB Manufacturer N'],
], $context);

$ruleBasedRepository('property_group')->upsert([
    ['id' => $ruleBasedId('colour'), 'name' => 'MN-REC RB Colour', 'options' => [
        ['id' => $ruleBasedId('red'), 'name' => 'MN-REC RB red'],
        ['id' => $ruleBasedId('blue'), 'name' => 'MN-REC RB blue'],
    ]],
    ['id' => $ruleBasedId('material'), 'name' => 'MN-REC RB Material', 'options' => [
        ['id' => $ruleBasedId('cotton'), 'name' => 'MN-REC RB cotton'],
        ['id' => $ruleBasedId('wool'), 'name' => 'MN-REC RB wool'],
    ]],
], $context);

$ruleBasedRepository('tag')->upsert([
    ['id' => $ruleBasedId('tag-t1'), 'name' => 'MN-REC RB T1'],
    ['id' => $ruleBasedId('tag-t2'), 'name' => 'MN-REC RB T2'],
], $context);

/**
 * @param list<string> $properties
 * @param list<string> $tags
 *
 * @return array<string, mixed>
 */
$ruleBasedProduct = static fn (string $name, string $category, string $manufacturer, float $gross, array $properties, array $tags): array => [
    'id' => $ruleBasedId('product-' . $name),
    'productNumber' => 'MN-REC-CI-RB-' . strtoupper($name),
    'name' => 'MN-REC CI rule-based ' . $name,
    'stock' => 10,
    'active' => true,
    'taxId' => $ruleBasedTax['id'],
    'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / (1 + $ruleBasedTaxRate / 100), 4), 'linked' => true]],
    'manufacturerId' => $ruleBasedId('manufacturer-' . $manufacturer),
    'categories' => [['id' => $ruleBasedId($category)]],
    'properties' => array_map(static fn (string $option): array => ['id' => $ruleBasedId($option)], $properties),
    'tags' => array_map(static fn (string $tag): array => ['id' => $ruleBasedId('tag-' . $tag)], $tags),
    'visibilities' => [[
        'id' => $ruleBasedId('visibility-' . $name),
        'salesChannelId' => $salesChannelId,
        'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
    ]],
];

$ruleBasedRepository('product')->upsert([
    $ruleBasedProduct('source', 'shoes', 'm', 100.0, ['red', 'cotton'], ['t1']),
    $ruleBasedProduct('m90', 'shoes', 'm', 90.0, ['blue', 'cotton'], ['t2']),
    $ruleBasedProduct('m110', 'shoes', 'm', 110.0, ['red', 'cotton'], ['t1']),
    $ruleBasedProduct('m120', 'hats', 'm', 120.0, ['red', 'wool'], ['t1']),
    $ruleBasedProduct('m121', 'shoes', 'm', 121.0, ['red', 'cotton'], ['t1']),
    $ruleBasedProduct('m79', 'hats', 'm', 79.0, ['blue', 'wool'], []),
    $ruleBasedProduct('n100', 'shoes', 'n', 100.0, ['red', 'wool'], ['t1']),
    $ruleBasedProduct('n50', 'hats', 'n', 50.0, ['blue', 'cotton'], ['t2']),
    $ruleBasedProduct('sneaker', 'sneakers', 'm', 200.0, [], []),
    $ruleBasedProduct('tee', 'hats', 'n', 30.0, [], []),
], $context);

// Variants inherit everything else from TEE; their colour is an option, not a property.
$ruleBasedRepository('product')->upsert(array_map(static fn (string $colour): array => [
    'id' => $ruleBasedId('product-tee-' . $colour),
    'parentId' => $ruleBasedId('product-tee'),
    'productNumber' => 'MN-REC-CI-RB-TEE-' . strtoupper($colour),
    'stock' => 10,
    'options' => [['id' => $ruleBasedId($colour)]],
], ['red', 'blue']), $context);

$ruleBasedVariables = [
    'MN_RECOMMENDATIONS_RULE_BASED_MANUFACTURER_M_ID' => $ruleBasedId('manufacturer-m'),
    'MN_RECOMMENDATIONS_RULE_BASED_COLOUR_GROUP_ID' => $ruleBasedId('colour'),
    'MN_RECOMMENDATIONS_RULE_BASED_MATERIAL_GROUP_ID' => $ruleBasedId('material'),
];
foreach (['source', 'm90', 'm110', 'm120', 'm121', 'm79', 'n100', 'n50', 'sneaker', 'tee', 'tee-red', 'tee-blue'] as $name) {
    $ruleBasedVariables['MN_RECOMMENDATIONS_RULE_BASED_PRODUCT_' . strtoupper(str_replace('-', '_', $name)) . '_ID'] = $ruleBasedId('product-' . $name);
}

return $ruleBasedVariables;
