<?php declare(strict_types=1);

/*
 * Data for the automatic recently-viewed block tests (tests/Integration/Placement/AutoRecentlyViewed),
 * included by tests/ci/seed.php. Fixed ids, so the seed can run again.
 *
 *   second storefront sales channel "MN-REC CI second storefront" (S2): a copy of the base
 *   channel's defaults (language, currency, country, payment, shipping, customer group,
 *   navigation and theme) with the domain <first base domain>/mn-rec-s2.
 *   The base channel is S1. The tests write and delete their own placement settings.
 *
 * Other tests that need a second storefront channel may reuse it.
 *
 * S2 is meant for in-process kernel requests in the integration tests only. Its
 * theme assets are not compiled: before opening S2 in a browser, run
 * `bin/console theme:compile` (or the storefront has no CSS/JS there).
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

$autoRvSecondId = Uuid::fromStringToHex('mn-recommendations-ci-auto-recently-viewed-s2');

$autoRvBase = $connection->fetchAssociative(
    'SELECT LOWER(HEX(language_id)) AS languageId, LOWER(HEX(currency_id)) AS currencyId,
            LOWER(HEX(payment_method_id)) AS paymentMethodId, LOWER(HEX(shipping_method_id)) AS shippingMethodId,
            LOWER(HEX(country_id)) AS countryId, LOWER(HEX(customer_group_id)) AS customerGroupId,
            LOWER(HEX(navigation_category_id)) AS navigationCategoryId
     FROM sales_channel WHERE id = UNHEX(:id)',
    ['id' => $salesChannelId],
) ?: throw new RuntimeException('Missing base sales channel.');

$autoRvBaseDomain = $connection->fetchAssociative(
    'SELECT url, LOWER(HEX(language_id)) AS languageId, LOWER(HEX(currency_id)) AS currencyId, LOWER(HEX(snippet_set_id)) AS snippetSetId
     FROM sales_channel_domain
     WHERE sales_channel_id = UNHEX(:id) AND language_id = UNHEX(:languageId) AND url LIKE \'http%\'
     ORDER BY created_at, url LIMIT 1',
    ['id' => $salesChannelId, 'languageId' => $autoRvBase['languageId']],
) ?: throw new RuntimeException('The base sales channel has no domain in its default language.');

$autoRvSecondUrl = rtrim((string) $autoRvBaseDomain['url'], '/') . '/mn-rec-s2';

if ($connection->fetchOne('SELECT 1 FROM sales_channel WHERE id = UNHEX(:id)', ['id' => $autoRvSecondId]) === false) {
    $autoRvSalesChannels = $container->get('sales_channel.repository');
    assert($autoRvSalesChannels instanceof EntityRepository);

    $autoRvSalesChannels->create([[
        'id' => $autoRvSecondId,
        'typeId' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
        'name' => 'MN-REC CI second storefront',
        'accessKey' => AccessKeyHelper::generateAccessKey('sales-channel'),
        'active' => true,
        'languageId' => $autoRvBase['languageId'],
        'currencyId' => $autoRvBase['currencyId'],
        'paymentMethodId' => $autoRvBase['paymentMethodId'],
        'shippingMethodId' => $autoRvBase['shippingMethodId'],
        'countryId' => $autoRvBase['countryId'],
        'customerGroupId' => $autoRvBase['customerGroupId'],
        'navigationCategoryId' => $autoRvBase['navigationCategoryId'],
        'languages' => [['id' => $autoRvBase['languageId']]],
        'currencies' => [['id' => $autoRvBase['currencyId']]],
        'paymentMethods' => [['id' => $autoRvBase['paymentMethodId']]],
        'shippingMethods' => [['id' => $autoRvBase['shippingMethodId']]],
        'countries' => [['id' => $autoRvBase['countryId']]],
        'domains' => [[
            'id' => Uuid::fromStringToHex('mn-recommendations-ci-auto-recently-viewed-s2-domain'),
            'url' => $autoRvSecondUrl,
            'languageId' => $autoRvBaseDomain['languageId'],
            'currencyId' => $autoRvBaseDomain['currencyId'],
            'snippetSetId' => $autoRvBaseDomain['snippetSetId'],
        ]],
    ]], $context);
}

// the storefront theme of the base channel (no-op without the theme tables)
if ($connection->fetchOne('SHOW TABLES LIKE \'theme_sales_channel\'') !== false) {
    $connection->executeStatement(
        'INSERT IGNORE INTO theme_sales_channel (theme_id, sales_channel_id)
         SELECT theme_id, UNHEX(:second) FROM theme_sales_channel WHERE sales_channel_id = UNHEX(:base)',
        ['second' => $autoRvSecondId, 'base' => $salesChannelId],
    );
}

return [
    'MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_ID' => $autoRvSecondId,
    'MN_RECOMMENDATIONS_SECOND_SALES_CHANNEL_URL' => $autoRvSecondUrl,
];
