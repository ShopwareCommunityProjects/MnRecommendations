<?php declare(strict_types=1);

/*
 * Catalogue for the assignment tests (tests/Integration/Assignment), included by
 * tests/ci/seed.php. Fixed ids, written with upsert, so the seed can run again.
 *
 *   <navigation root> ── MN-REC Shirts [S] ─┬─ MN-REC Polo [T]
 *                                           └─ MN-REC Henley
 *
 *   SHIRT      in Shirts                                     → category Shirts, S
 *   POLO       in Polo                                       → category Polo, T
 *   HENLEY     in Henley                                     → category Shirts, S (inherited)
 *   OWN        in Shirts, own U                              → own, U
 *   PARENT     in Shirts, own U; VARIANT without own setting → parent, U
 *   MAIN       in Shirts and Polo, main category Shirts      → category Shirts, S
 *              (Shopware's SEO choice without it would be the deeper Polo)
 *   LOOSE      in no category                                → none
 *
 * All products are visible in the base sales channel. This file runs in the
 * scope of seed.php: its own variables are prefixed so they overwrite nothing there.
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

$assignmentId = static fn (string $name): string => Uuid::fromStringToHex('mn-recommendations-ci-assignment-' . $name);
$assignmentRepository = static function (string $entity) use ($container): EntityRepository {
    $repository = $container->get($entity . '.repository');
    assert($repository instanceof EntityRepository);

    return $repository;
};

$assignmentNavigationId = $hex($connection->fetchOne(
    'SELECT LOWER(HEX(navigation_category_id)) FROM sales_channel WHERE id = UNHEX(:id)',
    ['id' => $salesChannelId],
));
$assignmentTaxId = $hex($connection->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1'));

$assignmentCategories = ['shirts' => 'MN-REC Shirts', 'polo' => 'MN-REC Polo', 'henley' => 'MN-REC Henley'];
$assignmentRepository('category')->upsert([
    ['id' => $assignmentId('shirts'), 'parentId' => $assignmentNavigationId, 'name' => $assignmentCategories['shirts'], 'active' => true],
    ['id' => $assignmentId('polo'), 'parentId' => $assignmentId('shirts'), 'name' => $assignmentCategories['polo'], 'active' => true],
    ['id' => $assignmentId('henley'), 'parentId' => $assignmentId('shirts'), 'afterCategoryId' => $assignmentId('polo'), 'name' => $assignmentCategories['henley'], 'active' => true],
], $context);

$assignmentRepository('mn_recommendation_setup')->upsert(array_map(static fn (string $name): array => [
    'id' => $assignmentId('setup-' . $name),
    'name' => 'MN-REC CI assignment ' . strtoupper($name),
    'type' => 'ruleBased',
    'maxProducts' => 8,
    'active' => true,
], ['s', 't', 'u']), $context);

$assignmentRepository('mn_recommendation_category_assignment')->upsert([
    ['id' => $assignmentId('category-shirts-s'), 'categoryId' => $assignmentId('shirts'), 'setupId' => $assignmentId('setup-s'), 'position' => 0],
    ['id' => $assignmentId('category-polo-t'), 'categoryId' => $assignmentId('polo'), 'setupId' => $assignmentId('setup-t'), 'position' => 0],
], $context);

/**
 * @param list<string> $categoryNames
 * @param array<string, mixed> $extra
 *
 * @return array<string, mixed>
 */
$assignmentProduct = static fn (string $name, array $categoryNames, array $extra = []): array => [
    'id' => $assignmentId('product-' . $name),
    'productNumber' => 'MN-REC-CI-ASSIGN-' . strtoupper($name),
    'name' => 'MN-REC CI assignment ' . $name,
    'stock' => 10,
    'active' => true,
    'taxId' => $assignmentTaxId,
    'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 8.4, 'linked' => true]],
    'categories' => array_map(static fn (string $category): array => ['id' => $assignmentId($category)], $categoryNames),
    'visibilities' => [[
        'id' => $assignmentId('visibility-' . $name),
        'salesChannelId' => $salesChannelId,
        'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
    ]],
    ...$extra,
];

$assignmentRepository('product')->upsert([
    $assignmentProduct('shirt', ['shirts']),
    $assignmentProduct('polo', ['polo']),
    $assignmentProduct('henley', ['henley']),
    $assignmentProduct('own', ['shirts']),
    $assignmentProduct('parent', ['shirts']),
    $assignmentProduct('main', ['shirts', 'polo'], ['mainCategories' => [[
        'id' => $assignmentId('main-category-main'),
        'categoryId' => $assignmentId('shirts'),
        'salesChannelId' => $salesChannelId,
    ]]]),
    $assignmentProduct('loose', []),
], $context);

// A variant inherits categories and visibilities from its parent.
$assignmentRepository('product')->upsert([[
    'id' => $assignmentId('product-variant'),
    'parentId' => $assignmentId('product-parent'),
    'productNumber' => 'MN-REC-CI-ASSIGN-VARIANT',
    'stock' => 10,
]], $context);

$assignmentRepository('mn_recommendation_product_assignment')->upsert([
    ['id' => $assignmentId('product-own-u'), 'productId' => $assignmentId('product-own'), 'setupId' => $assignmentId('setup-u'), 'position' => 0],
    ['id' => $assignmentId('product-parent-u'), 'productId' => $assignmentId('product-parent'), 'setupId' => $assignmentId('setup-u'), 'position' => 0],
], $context);

$assignmentVariables = [];
foreach (['shirts', 'polo', 'henley'] as $name) {
    $assignmentVariables['MN_RECOMMENDATIONS_ASSIGNMENT_CATEGORY_' . strtoupper($name) . '_ID'] = $assignmentId($name);
}
foreach (['s', 't', 'u'] as $name) {
    $assignmentVariables['MN_RECOMMENDATIONS_ASSIGNMENT_SETUP_' . strtoupper($name) . '_ID'] = $assignmentId('setup-' . $name);
}
foreach (['shirt', 'polo', 'henley', 'own', 'parent', 'variant', 'main', 'loose'] as $name) {
    $assignmentVariables['MN_RECOMMENDATIONS_ASSIGNMENT_PRODUCT_' . strtoupper($name) . '_ID'] = $assignmentId('product-' . $name);
}

return $assignmentVariables;
