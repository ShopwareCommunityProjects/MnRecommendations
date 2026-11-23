<?php declare(strict_types=1);

/*
 * Catalogue for the "customers also bought" tests (tests/Integration/Type/AlsoBought),
 * included by tests/ci/seed.php. Fixed ids, written with upsert, so the seed can run again.
 *
 *   A   simple product, no category, no assignments
 *   B   parent with the variants B1 and B2 (the orders contain only the variants)
 *   C   simple product
 *   D   simple product
 *
 * All are active, in stock and visible in the base sales channel. The tests
 * create and delete their own orders. A second sales channel (any other one)
 * is printed for the "orders of another sales channel don't count" case; the
 * tests skip that part if the shop has only one.
 * This file runs in the scope of seed.php: its own variables are prefixed so
 * they overwrite nothing there.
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

$alsoBoughtId = static fn (string $name): string => Uuid::fromStringToHex('mn-recommendations-ci-also-bought-' . $name);

$alsoBoughtTax = $connection->fetchAssociative('SELECT LOWER(HEX(id)) AS id, tax_rate FROM tax ORDER BY position LIMIT 1');
if ($alsoBoughtTax === false) {
    throw new RuntimeException('Missing test data in the installation.');
}
$alsoBoughtTaxRate = (float) $alsoBoughtTax['tax_rate'];

/**
 * @return array<string, mixed>
 */
$alsoBoughtProduct = static fn (string $name, float $gross): array => [
    'id' => $alsoBoughtId('product-' . $name),
    'productNumber' => 'MN-REC-CI-AB-' . strtoupper($name),
    'name' => 'MN-REC CI also bought ' . $name,
    'stock' => 10,
    'active' => true,
    'taxId' => $alsoBoughtTax['id'],
    'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $gross, 'net' => round($gross / (1 + $alsoBoughtTaxRate / 100), 4), 'linked' => true]],
    'visibilities' => [[
        'id' => $alsoBoughtId('visibility-' . $name),
        'salesChannelId' => $salesChannelId,
        'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
    ]],
];

$alsoBoughtProducts = $container->get('product.repository');
assert($alsoBoughtProducts instanceof EntityRepository);
$alsoBoughtProducts->upsert([
    $alsoBoughtProduct('a', 10.0),
    $alsoBoughtProduct('b', 20.0),
    $alsoBoughtProduct('c', 30.0),
    $alsoBoughtProduct('d', 40.0),
], $context);
$alsoBoughtProducts->upsert(array_map(static fn (string $name): array => [
    'id' => $alsoBoughtId('product-' . $name),
    'parentId' => $alsoBoughtId('product-b'),
    'productNumber' => 'MN-REC-CI-AB-' . strtoupper($name),
    'stock' => 10,
], ['b1', 'b2']), $context);

$alsoBoughtOtherSalesChannelId = $connection->fetchOne(
    'SELECT LOWER(HEX(id)) FROM sales_channel WHERE id <> UNHEX(:id) ORDER BY created_at LIMIT 1',
    ['id' => $salesChannelId],
);

$alsoBoughtVariables = [
    'MN_RECOMMENDATIONS_ALSO_BOUGHT_OTHER_SALES_CHANNEL_ID' => is_string($alsoBoughtOtherSalesChannelId) ? $alsoBoughtOtherSalesChannelId : '',
];
foreach (['a', 'b', 'b1', 'b2', 'c', 'd'] as $name) {
    $alsoBoughtVariables['MN_RECOMMENDATIONS_ALSO_BOUGHT_PRODUCT_' . strtoupper($name) . '_ID'] = $alsoBoughtId('product-' . $name);
}

return $alsoBoughtVariables;
