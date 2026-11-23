<?php declare(strict_types=1);

/*
 * Data for the recently-viewed tests (tests/Integration/Type/RecentlyViewed),
 * included by tests/ci/seed.php. Fixed ids, written with upsert, so the seed can run again.
 *
 *   products A, B, C, D   active, visible in the base sales channel
 *   setup                 type recentlyViewed, 8 products, active
 *   customer              own customer (MN-REC-CI-RV), password RECENTLY_VIEWED_CUSTOMER_PASSWORD
 *                         of RecentlyViewedStorefrontTest; its list is reset by the tests
 *   storefront URLs       a domain of the base sales channel (English if there is one)
 *                         and, if it exists, a German one
 *
 * This file runs in the scope of seed.php: its own variables are prefixed so they overwrite nothing there.
 */

use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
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

$recentlyViewedId = static fn (string $name): string => Uuid::fromStringToHex('mn-recommendations-ci-recently-viewed-' . $name);
$recentlyViewedRepository = static function (string $entity) use ($container): EntityRepository {
    $repository = $container->get($entity . '.repository');
    assert($repository instanceof EntityRepository);

    return $repository;
};

$recentlyViewedTaxId = $hex($connection->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY position LIMIT 1'));
$recentlyViewedNames = ['a', 'b', 'c', 'd'];

$recentlyViewedRepository('product')->upsert(array_map(static fn (string $name): array => [
    'id' => $recentlyViewedId('product-' . $name),
    'productNumber' => 'MN-REC-CI-RV-' . strtoupper($name),
    'name' => 'MN-REC CI recently viewed ' . strtoupper($name),
    'stock' => 10,
    'active' => true,
    'taxId' => $recentlyViewedTaxId,
    'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10.0, 'net' => 8.4, 'linked' => true]],
    'visibilities' => [[
        'id' => $recentlyViewedId('visibility-' . $name),
        'salesChannelId' => $salesChannelId,
        'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL,
    ]],
], $recentlyViewedNames), $context);

$recentlyViewedRepository('mn_recommendation_setup')->upsert([[
    'id' => $recentlyViewedId('setup'),
    'name' => 'MN-REC CI recently viewed',
    'type' => 'recentlyViewed',
    'maxProducts' => 8,
    'active' => true,
]], $context);

$recentlyViewedCustomerId = $recentlyViewedId('customer');
if ($connection->fetchOne('SELECT 1 FROM customer WHERE id = UNHEX(:id)', ['id' => $recentlyViewedCustomerId]) === false) {
    $recentlyViewedSalesChannel = $connection->fetchAssociative(
        'SELECT LOWER(HEX(country_id)) AS countryId, LOWER(HEX(customer_group_id)) AS groupId FROM sales_channel WHERE id = UNHEX(:id)',
        ['id' => $salesChannelId],
    ) ?: throw new RuntimeException('Missing sales channel.');
    $recentlyViewedSalutationId = $hex($connection->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1'));
    $recentlyViewedAddressId = $recentlyViewedId('customer-address');
    // Older 6.7 releases still require a default payment method on the customer.
    $recentlyViewedCustomerDefinition = $container->get(CustomerDefinition::class);
    assert($recentlyViewedCustomerDefinition instanceof CustomerDefinition);
    $recentlyViewedPayment = $recentlyViewedCustomerDefinition->getField('defaultPaymentMethodId') !== null
        ? ['defaultPaymentMethodId' => $hex($connection->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1'))]
        : [];

    $recentlyViewedRepository('customer')->create([[
        'id' => $recentlyViewedCustomerId,
        'salesChannelId' => $salesChannelId,
        'groupId' => $hex($recentlyViewedSalesChannel['groupId']),
        'customerNumber' => 'MN-REC-CI-RV',
        'salutationId' => $recentlyViewedSalutationId,
        'firstName' => 'Ci',
        'lastName' => 'Recently Viewed',
        'email' => 'mn-recommendations-rv-ci@example.com',
        // RecentlyViewedStorefrontTest::CUSTOMER_PASSWORD
        'password' => 'shopware-ci-rv',
        'defaultBillingAddressId' => $recentlyViewedAddressId,
        'defaultShippingAddressId' => $recentlyViewedAddressId,
        'addresses' => [[
            'id' => $recentlyViewedAddressId,
            'salutationId' => $recentlyViewedSalutationId,
            'firstName' => 'Ci',
            'lastName' => 'Recently Viewed',
            'street' => 'Teststraße 1',
            'zipcode' => '10115',
            'city' => 'Berlin',
            'countryId' => $hex($recentlyViewedSalesChannel['countryId']),
        ]],
        ...$recentlyViewedPayment,
    ]], $context);
}

/** @var list<array{url: string, locale: string}> $recentlyViewedDomains */
$recentlyViewedDomains = $connection->fetchAllAssociative(
    'SELECT d.url, l.code AS locale
     FROM sales_channel_domain d
     JOIN language la ON la.id = d.language_id
     JOIN locale l ON l.id = la.locale_id
     WHERE d.sales_channel_id = UNHEX(:id) AND d.url LIKE \'http%\'
     ORDER BY d.created_at, d.url',
    ['id' => $salesChannelId],
);
$recentlyViewedUrl = null;
$recentlyViewedUrlDe = null;
foreach ($recentlyViewedDomains as $recentlyViewedDomain) {
    if ($recentlyViewedDomain['locale'] === 'en-GB' && $recentlyViewedUrl === null) {
        $recentlyViewedUrl = $recentlyViewedDomain['url'];
    }
    if ($recentlyViewedDomain['locale'] === 'de-DE' && $recentlyViewedUrlDe === null) {
        $recentlyViewedUrlDe = $recentlyViewedDomain['url'];
    }
}
$recentlyViewedUrl ??= $recentlyViewedDomains[0]['url'] ?? null;

$recentlyViewedVariables = [
    'MN_RECOMMENDATIONS_RV_SETUP_ID' => $recentlyViewedId('setup'),
    'MN_RECOMMENDATIONS_RV_CUSTOMER_ID' => $recentlyViewedCustomerId,
    'MN_RECOMMENDATIONS_RV_CUSTOMER_EMAIL' => 'mn-recommendations-rv-ci@example.com',
];
foreach ($recentlyViewedNames as $recentlyViewedName) {
    $recentlyViewedVariables['MN_RECOMMENDATIONS_RV_PRODUCT_' . strtoupper($recentlyViewedName) . '_ID'] = $recentlyViewedId('product-' . $recentlyViewedName);
}
if ($recentlyViewedUrl !== null) {
    $recentlyViewedVariables['MN_RECOMMENDATIONS_RV_URL'] = $recentlyViewedUrl;
}
if ($recentlyViewedUrlDe !== null) {
    $recentlyViewedVariables['MN_RECOMMENDATIONS_RV_URL_DE'] = $recentlyViewedUrlDe;
}

return $recentlyViewedVariables;
