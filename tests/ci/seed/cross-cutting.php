<?php declare(strict_types=1);

/*
 * Data for the cross-cutting tests (tests/Integration/CrossCutting), included by
 * tests/ci/seed.php. Fixed ids, so the seed can run again.
 *
 *   third storefront sales channel "MN-REC CI other language and currency" (S3) for R27:
 *   default language German (de-DE) and a currency other than the base channel's
 *   (GBP, else USD, else any other); country, payment, shipping, customer group,
 *   navigation and theme as the base channel; the domain <first base domain>/mn-rec-s3.
 *   The second channel of tests/ci/seed/auto-recently-viewed.php (S2) has the base
 *   channel's language and currency, so it can't show R27.
 *
 * Without a German language or a second currency in the shop, nothing is created
 * and the R27 tests are skipped.
 *
 * S3 is meant for in-process kernel requests in the integration tests only. Its
 * theme assets are not compiled: before opening S3 in a browser, run
 * `bin/console theme:compile`.
 *
 * This file runs in the scope of seed.php: its own variables are prefixed so they overwrite nothing there.
 */

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\DependencyInjection\ContainerInterface;

if (!isset($container, $connection, $context, $salesChannelId, $hex)) {
    throw new LogicException('Included by tests/ci/seed.php.');
}
assert($container instanceof ContainerInterface && $connection instanceof Connection && $context instanceof Context && is_string($salesChannelId) && $hex instanceof Closure);

$crossCuttingId = Uuid::fromStringToHex('mn-recommendations-ci-cross-cutting-s3');

$crossCuttingBase = $connection->fetchAssociative(
    'SELECT LOWER(HEX(language_id)) AS languageId, LOWER(HEX(currency_id)) AS currencyId,
            LOWER(HEX(payment_method_id)) AS paymentMethodId, LOWER(HEX(shipping_method_id)) AS shippingMethodId,
            LOWER(HEX(country_id)) AS countryId, LOWER(HEX(customer_group_id)) AS customerGroupId,
            LOWER(HEX(navigation_category_id)) AS navigationCategoryId
     FROM sales_channel WHERE id = UNHEX(:id)',
    ['id' => $salesChannelId],
) ?: throw new RuntimeException('Missing base sales channel.');

$crossCuttingGerman = $connection->fetchOne(
    'SELECT LOWER(HEX(language.id)) FROM language INNER JOIN locale ON locale.id = language.locale_id WHERE locale.code = \'de-DE\' ORDER BY language.created_at LIMIT 1',
);
$crossCuttingCurrency = $connection->fetchOne(
    'SELECT LOWER(HEX(id)) FROM currency WHERE id <> UNHEX(:base)
     ORDER BY FIELD(iso_code, \'USD\', \'GBP\') DESC, iso_code LIMIT 1',
    ['base' => $crossCuttingBase['currencyId']],
);
if (!is_string($crossCuttingGerman) || !is_string($crossCuttingCurrency) || $crossCuttingGerman === $crossCuttingBase['languageId']) {
    fwrite(STDERR, 'cross-cutting.php: no German language or second currency, R27 channel not created.' . PHP_EOL);

    return [];
}

$crossCuttingBaseUrl = $connection->fetchOne(
    'SELECT url FROM sales_channel_domain WHERE sales_channel_id = UNHEX(:id) AND url LIKE \'http%\' ORDER BY created_at, url LIMIT 1',
    ['id' => $salesChannelId],
);
if (!is_string($crossCuttingBaseUrl)) {
    throw new RuntimeException('The base sales channel has no http domain.');
}
$crossCuttingUrl = rtrim($crossCuttingBaseUrl, '/') . '/mn-rec-s3';
$crossCuttingSnippetSet = $connection->fetchOne('SELECT LOWER(HEX(id)) FROM snippet_set WHERE iso = \'de-DE\' ORDER BY created_at LIMIT 1')
    ?: $connection->fetchOne('SELECT LOWER(HEX(snippet_set_id)) FROM sales_channel_domain WHERE sales_channel_id = UNHEX(:id) LIMIT 1', ['id' => $salesChannelId]);

if ($connection->fetchOne('SELECT 1 FROM sales_channel WHERE id = UNHEX(:id)', ['id' => $crossCuttingId]) === false) {
    $crossCuttingSalesChannels = $container->get('sales_channel.repository');
    assert($crossCuttingSalesChannels instanceof EntityRepository);

    $crossCuttingSalesChannels->create([[
        'id' => $crossCuttingId,
        'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
        'name' => 'MN-REC CI other language and currency',
        'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
        'active' => true,
        'languageId' => $crossCuttingGerman,
        'currencyId' => $crossCuttingCurrency,
        'paymentMethodId' => $crossCuttingBase['paymentMethodId'],
        'shippingMethodId' => $crossCuttingBase['shippingMethodId'],
        'countryId' => $crossCuttingBase['countryId'],
        'customerGroupId' => $crossCuttingBase['customerGroupId'],
        'navigationCategoryId' => $crossCuttingBase['navigationCategoryId'],
        'languages' => [['id' => $crossCuttingGerman]],
        'currencies' => [['id' => $crossCuttingCurrency]],
        'paymentMethods' => [['id' => $crossCuttingBase['paymentMethodId']]],
        'shippingMethods' => [['id' => $crossCuttingBase['shippingMethodId']]],
        'countries' => [['id' => $crossCuttingBase['countryId']]],
        'domains' => [[
            'id' => Uuid::fromStringToHex('mn-recommendations-ci-cross-cutting-s3-domain'),
            'url' => $crossCuttingUrl,
            'languageId' => $crossCuttingGerman,
            'currencyId' => $crossCuttingCurrency,
            'snippetSetId' => $hex($crossCuttingSnippetSet),
        ]],
    ]], $context);
}

// the storefront theme of the base channel (no-op without the theme tables)
if ($connection->fetchOne('SHOW TABLES LIKE \'theme_sales_channel\'') !== false) {
    $connection->executeStatement(
        'INSERT IGNORE INTO theme_sales_channel (theme_id, sales_channel_id)
         SELECT theme_id, UNHEX(:s3) FROM theme_sales_channel WHERE sales_channel_id = UNHEX(:base)',
        ['s3' => $crossCuttingId, 'base' => $salesChannelId],
    );
}

return [
    'MN_RECOMMENDATIONS_CROSS_CUTTING_SALES_CHANNEL_ID' => $crossCuttingId,
    'MN_RECOMMENDATIONS_CROSS_CUTTING_SALES_CHANNEL_URL' => $crossCuttingUrl,
];
