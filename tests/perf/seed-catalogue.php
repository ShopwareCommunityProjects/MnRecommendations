<?php declare(strict_types=1);

/*
 * Performance test data for R28/R29 (see tests/perf/README.md). Never run it in a live shop.
 *
 *   php tests/perf/seed-catalogue.php <shop root> seed [--products=10000] [--orders=50000]
 *   php tests/perf/seed-catalogue.php <shop root> status
 *   php tests/perf/seed-catalogue.php <shop root> remove
 *
 * seed (idempotent: creates only what is missing; run it again after an interruption):
 *   - categories "MNPERF Catalogue" > 5 groups > 25 leaves under the first storefront's navigation;
 *   - 20 manufacturers, the property group "MNPERF Size";
 *   - --products base products "MNPERF-P-nnnnn"; every 10th is a parent with 3 variants
 *     ("MNPERF-P-nnnnn.v"), so 10,000 base products are 13,000 product rows. Clusters of 20
 *     consecutive products share a leaf category and are bought together;
 *   - --orders orders "MNPERF-O-nnnnnn" (2 to 5 products of one cluster, sometimes one product of
 *     another; cluster popularity is Zipf-like; 85 % in the last 90 days, 3 % cancelled), written
 *     with plain DBAL multi-row inserts: only `order` and `order_line_item` rows, no addresses,
 *     deliveries or transactions (the co-purchase indexer reads only these two tables). Don't open
 *     these orders in the administration;
 *   - product.sales of the perf products from those orders (Shopware's top-seller sort);
 *   - setups "MNPERF ruleBased / alsoBought / recentlyViewed", the category assignment
 *     "MNPERF Catalogue" -> ruleBased (the alsoBought fallback and the "assigned" element);
 *   - product layouts: "MNPERF PDP base" (a copy of the shop's default product layout) and one copy
 *     each with the element appended (fixed ruleBased, fixed alsoBought, assigned, fixed recentlyViewed);
 *   - a customer for the checkout pages (random password, kept only in the state file);
 *   - the state file <shop root>/var/mn-recommendations-perf.json (ids for measure.php, mode 0600).
 * Products are written through the DAL with indexing disabled, then the product indexer runs for
 * them without the search keyword updater (no storefront search is measured; it would leave
 * dictionary rows behind). The co-purchase indexer runs at the end; its duration is printed.
 *
 * Every row is tagged: deterministic ids (Uuid::fromStringToHex('mn-perf:...')), numbers and names
 * starting with MNPERF. remove deletes all of it (also carts holding perf products, their SEO URLs,
 * search keywords and the log entries naming the perf customer), restores placement settings that measure.php set aside (if a run was
 * interrupted), rebuilds the co-purchase pairs and clears the cache.
 */

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Type\AlsoBought\Command\IndexCoPurchaseCommand;
use Shopware\Core\Checkout\Customer\CustomerDefinition;
use Shopware\Core\Checkout\Order\OrderStates;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\CloneBehavior;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Dotenv\Dotenv;

const MN_PERF_STATE_FILE = '/var/mn-recommendations-perf.json';
const MN_PERF_CLUSTER_SIZE = 20;
const MN_PERF_LEAVES = 25;
const MN_PERF_VARIANT_EVERY = 10;
const MN_PERF_VARIANTS = 3;
const MN_PERF_CUSTOMER_EMAIL = 'mn-perf@example.com';

$root = $argv[1] ?? '';
$mode = $argv[2] ?? 'status';
if ($root === '' || !is_file($root . '/vendor/autoload.php') || !in_array($mode, ['seed', 'status', 'remove'], true)) {
    fwrite(STDERR, "Usage: php tests/perf/seed-catalogue.php <shop root> seed|status|remove [--products=10000] [--orders=50000]\n");
    exit(2);
}
$options = [];
foreach (array_slice($argv, 3) as $argument) {
    if (preg_match('/^--(products|orders)=(\d+)$/', $argument, $match) === 1) {
        $options[$match[1]] = (int) $match[2];
    }
}
$productCount = $options['products'] ?? 10_000;
$orderCount = $options['orders'] ?? 50_000;

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
$classLoader = require $root . '/vendor/autoload.php';
(new Dotenv())->usePutenv()->bootEnv($root . '/.env');
$kernel = KernelFactory::create(environment: getenv('APP_ENV') ?: 'prod', debug: false, classLoader: $classLoader);
assert($kernel instanceof Symfony\Component\HttpKernel\KernelInterface);
$kernel->boot();
$container = $kernel->getContainer();
$connection = $container->get(Connection::class);
assert($connection instanceof Connection);
$context = Context::createCLIContext();

$perfId = static fn (string $key): string => Uuid::fromStringToHex('mn-perf:' . $key);
$log = static function (string $message): void {
    fwrite(STDOUT, '[' . date('H:i:s') . '] ' . $message . PHP_EOL);
};
$hexOrFail = static function (mixed $value, string $what): string {
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Missing in the installation: ' . $what);
    }

    return strtolower($value);
};
/** @return EntityRepository<Shopware\Core\Framework\DataAbstractionLayer\EntityCollection<Shopware\Core\Framework\DataAbstractionLayer\Entity>> */
$repository = static function (string $entity) use ($container): EntityRepository {
    $repository = $container->get($entity . '.repository');
    assert($repository instanceof EntityRepository);

    return $repository;
};
/** @param list<string> $ids @return list<string> */
$existingIds = static function (string $table, array $ids) use ($connection): array {
    if ($ids === []) {
        return [];
    }

    return array_map('strval', $connection->fetchFirstColumn(
        'SELECT LOWER(HEX(id)) FROM `' . $table . '` WHERE id IN (:ids)',
        ['ids' => Uuid::fromHexToBytesList($ids)],
        ['ids' => ArrayParameterType::BINARY],
    ));
};

$salesChannelId = $hexOrFail($connection->fetchOne(
    'SELECT LOWER(HEX(id)) FROM sales_channel WHERE type_id = UNHEX(:type) ORDER BY created_at LIMIT 1',
    ['type' => Defaults::SALES_CHANNEL_TYPE_STOREFRONT],
), 'storefront sales channel');
$stateFile = $root . MN_PERF_STATE_FILE;
$console = static function (string $command) use ($root): int {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/console') . ' ' . $command, $exitCode);

    return $exitCode;
};

// ---------------------------------------------------------------------------------------------
if ($mode === 'status') {
    $status = [
        'products' => $connection->fetchOne("SELECT COUNT(*) FROM product WHERE product_number LIKE 'MNPERF-P-%'"),
        'orders' => $connection->fetchOne("SELECT COUNT(*) FROM `order` WHERE order_number LIKE 'MNPERF-O-%'"),
        'orderLineItems' => $connection->fetchOne("SELECT COUNT(*) FROM order_line_item li INNER JOIN `order` o ON o.id = li.order_id AND o.version_id = li.order_version_id WHERE o.order_number LIKE 'MNPERF-O-%'"),
        'categories' => $connection->fetchOne("SELECT COUNT(*) FROM category_translation WHERE name LIKE 'MNPERF %'"),
        'setups' => $connection->fetchOne("SELECT COUNT(*) FROM mn_recommendation_setup WHERE name LIKE 'MNPERF %'"),
        'layouts' => $connection->fetchOne("SELECT COUNT(*) FROM cms_page_translation WHERE name LIKE 'MNPERF %'"),
        'coPurchasePairs' => $connection->fetchOne('SELECT COUNT(*) FROM mn_recommendation_co_purchase'),
        'stateFile' => is_file($stateFile),
    ];
    echo json_encode($status, JSON_PRETTY_PRINT) . PHP_EOL;
    exit(0);
}

// ---------------------------------------------------------------------------------------------
if ($mode === 'remove') {
    $state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
    $state = is_array($state) ? $state : [];

    // placement settings set aside by an interrupted measure.php run
    $snapshot = $state['placementSnapshot'] ?? null;
    if (is_array($snapshot)) {
        $log('Restoring placement settings set aside by measure.php');
        $placements = $repository('mn_recommendation_placement_setting');
        $connection->executeStatement('DELETE FROM mn_recommendation_placement_setting WHERE sales_channel_id = :sc', ['sc' => Uuid::fromHexToBytes($salesChannelId)]);
        $rows = array_values(array_filter($snapshot, 'is_array'));
        if ($rows !== []) {
            $placements->upsert($rows, $context);
        }
    }

    $productIds = array_map('strval', $connection->fetchFirstColumn("SELECT LOWER(HEX(id)) FROM product WHERE product_number LIKE 'MNPERF-P-%'"));
    $setupIds = array_map('strval', $connection->fetchFirstColumn("SELECT LOWER(HEX(id)) FROM mn_recommendation_setup WHERE name LIKE 'MNPERF %'"));
    $categoryIds = array_map('strval', $connection->fetchFirstColumn("SELECT DISTINCT LOWER(HEX(category_id)) FROM category_translation WHERE name LIKE 'MNPERF %'"));
    $layoutIds = array_map('strval', $connection->fetchFirstColumn("SELECT DISTINCT LOWER(HEX(cms_page_id)) FROM cms_page_translation WHERE name LIKE 'MNPERF %'"));

    $log('Deleting orders');
    do {
        $deleted = $connection->executeStatement("DELETE FROM `order` WHERE order_number LIKE 'MNPERF-O-%' LIMIT 2000");
    } while ($deleted > 0);

    if ($setupIds !== []) {
        $log('Deleting setups, assignments and placement settings of the perf setups');
        $bytes = Uuid::fromHexToBytesList($setupIds);
        foreach (['mn_recommendation_placement_setting', 'mn_recommendation_category_assignment', 'mn_recommendation_product_assignment'] as $table) {
            $connection->executeStatement('DELETE FROM ' . $table . ' WHERE setup_id IN (:ids)', ['ids' => $bytes], ['ids' => ArrayParameterType::BINARY]);
        }
        $repository('mn_recommendation_setup')->delete(array_map(static fn (string $id): array => ['id' => $id], $setupIds), $context);
    }

    if ($productIds !== []) {
        $log(sprintf('Deleting %d products', count($productIds)));
        foreach (array_chunk($productIds, 1000) as $chunk) {
            $bytes = Uuid::fromHexToBytesList($chunk);
            $connection->executeStatement('DELETE FROM seo_url WHERE foreign_key IN (:ids)', ['ids' => $bytes], ['ids' => ArrayParameterType::BINARY]);
            $connection->executeStatement('DELETE FROM mn_recommendation_recently_viewed WHERE product_id IN (:ids)', ['ids' => $bytes], ['ids' => ArrayParameterType::BINARY]);
            // variants first (parent_id FK), then the rest; FKs cascade to translations, visibilities, categories, prices
            $connection->executeStatement('DELETE FROM product WHERE parent_id IN (:ids)', ['ids' => $bytes], ['ids' => ArrayParameterType::BINARY]);
            $connection->executeStatement('DELETE FROM product WHERE id IN (:ids)', ['ids' => $bytes], ['ids' => ArrayParameterType::BINARY]);
        }
    }

    // carts (and their contexts) holding perf products: the measurement's guest and customer sessions
    $perfCartTokens = static function () use ($connection): array {
        $tokens = [];
        foreach ($connection->iterateAssociative('SELECT token, compressed, payload FROM cart') as $cart) {
            $payload = (string) $cart['payload'];
            if ((int) $cart['compressed'] === 1) {
                $payload = (string) (@gzuncompress($payload) ?: (function_exists('zstd_uncompress') ? @zstd_uncompress($payload) : '') ?: '');
            }
            if (str_contains($payload, 'MNPERF-P-')) {
                $tokens[] = (string) $cart['token'];
            }
        }

        return $tokens;
    };
    $cartTokens = $perfCartTokens();
    if ($cartTokens !== []) {
        $log(sprintf('Deleting %d cart(s) with perf products', count($cartTokens)));
        $connection->executeStatement('DELETE FROM cart WHERE token IN (:tokens)', ['tokens' => $cartTokens], ['tokens' => ArrayParameterType::STRING]);
        $connection->executeStatement('DELETE FROM sales_channel_api_context WHERE token IN (:tokens)', ['tokens' => $cartTokens], ['tokens' => ArrayParameterType::STRING]);
    }
    // business event log rows naming the perf customer (registration mail, logins). Rows without
    // customer data (customer.register, before.login, deleted) can't be attributed and stay.
    $connection->executeStatement(
        'DELETE FROM log_entry WHERE context LIKE :id OR context LIKE :email OR context LIKE :number',
        ['id' => '%' . $perfId('customer') . '%', 'email' => '%' . MN_PERF_CUSTOMER_EMAIL . '%', 'number' => '%MNPERF-C-1%'],
    );
    // search keywords written when measure.php switched a product's layout through the DAL
    $connection->executeStatement("DELETE FROM product_keyword_dictionary WHERE keyword LIKE 'mnperf%'");

    $customerId = $connection->fetchOne('SELECT LOWER(HEX(id)) FROM customer WHERE email = :email', ['email' => MN_PERF_CUSTOMER_EMAIL]);
    if (is_string($customerId)) {
        $log('Deleting the perf customer and its carts');
        $connection->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = UNHEX(:id))', ['id' => $customerId]);
        $connection->executeStatement('DELETE FROM sales_channel_api_context WHERE customer_id = UNHEX(:id)', ['id' => $customerId]);
        $repository('customer')->delete([['id' => $customerId]], $context);
    }

    if ($layoutIds !== []) {
        $log('Deleting layouts');
        $repository('cms_page')->delete(array_map(static fn (string $id): array => ['id' => $id], $layoutIds), $context);
    }

    if ($categoryIds !== []) {
        $log('Deleting categories');
        $bytes = Uuid::fromHexToBytesList($categoryIds);
        $connection->executeStatement('DELETE FROM seo_url WHERE foreign_key IN (:ids)', ['ids' => $bytes], ['ids' => ArrayParameterType::BINARY]);
        $repository('category')->delete(array_map(static fn (string $id): array => ['id' => $id], $categoryIds), $context);
    }

    $manufacturerIds = array_map('strval', $connection->fetchFirstColumn("SELECT DISTINCT LOWER(HEX(product_manufacturer_id)) FROM product_manufacturer_translation WHERE name LIKE 'MNPERF %'"));
    if ($manufacturerIds !== []) {
        $repository('product_manufacturer')->delete(array_map(static fn (string $id): array => ['id' => $id], $manufacturerIds), $context);
    }
    $groupIds = array_map('strval', $connection->fetchFirstColumn("SELECT DISTINCT LOWER(HEX(property_group_id)) FROM property_group_translation WHERE name LIKE 'MNPERF %'"));
    if ($groupIds !== []) {
        $repository('property_group')->delete(array_map(static fn (string $id): array => ['id' => $id], $groupIds), $context);
    }

    $log('Rebuilding the co-purchase pairs without the perf orders');
    $console(IndexCoPurchaseCommand::NAME . ' --sales-channel-id=' . $salesChannelId);

    if (is_file($stateFile)) {
        unlink($stateFile);
    }

    $log('Clearing the cache');
    $exitCode = $console('cache:clear --no-interaction');

    // self-check: every kind of row the seed or a measurement writes
    $checks = [
        'products' => "SELECT COUNT(*) FROM product WHERE product_number LIKE 'MNPERF-%'",
        'orders' => "SELECT COUNT(*) FROM `order` WHERE order_number LIKE 'MNPERF-%'",
        'orphaned order line items' => 'SELECT COUNT(*) FROM order_line_item li LEFT JOIN `order` o ON o.id = li.order_id AND o.version_id = li.order_version_id WHERE o.id IS NULL',
        'setups' => "SELECT COUNT(*) FROM mn_recommendation_setup WHERE name LIKE 'MNPERF %'",
        'categories' => "SELECT COUNT(*) FROM category_translation WHERE name LIKE 'MNPERF %'",
        'layouts' => "SELECT COUNT(*) FROM cms_page_translation WHERE name LIKE 'MNPERF %'",
        'customer' => "SELECT COUNT(*) FROM customer WHERE email = '" . MN_PERF_CUSTOMER_EMAIL . "'",
        'manufacturers' => "SELECT COUNT(*) FROM product_manufacturer_translation WHERE name LIKE 'MNPERF %'",
        'property groups' => "SELECT COUNT(*) FROM property_group_translation WHERE name LIKE 'MNPERF %'",
        'search keywords' => "SELECT COUNT(*) FROM product_keyword_dictionary WHERE keyword LIKE 'mnperf%'",
        'log entries naming the perf customer' => "SELECT COUNT(*) FROM log_entry WHERE context LIKE '%" . $perfId('customer') . "%' OR context LIKE '%" . MN_PERF_CUSTOMER_EMAIL . "%' OR context LIKE '%MNPERF-C-1%'",
        'SEO URLs' => "SELECT COUNT(*) FROM seo_url WHERE seo_path_info LIKE 'MNPERF%'",
        'co-purchase rows of missing products' => 'SELECT COUNT(*) FROM mn_recommendation_co_purchase co LEFT JOIN product p ON p.id = co.product_id LEFT JOIN product r ON r.id = co.related_product_id WHERE p.id IS NULL OR r.id IS NULL',
        'recently viewed rows of missing products' => 'SELECT COUNT(*) FROM mn_recommendation_recently_viewed rv LEFT JOIN product p ON p.id = rv.product_id WHERE p.id IS NULL',
    ];
    $left = 0;
    foreach ($checks as $what => $sql) {
        $count = (int) $connection->fetchOne($sql);
        if ($count > 0) {
            $log(sprintf('Left: %d %s', $count, $what));
        }
        $left += $count;
    }
    $carts = count($perfCartTokens());
    if ($carts > 0) {
        $log(sprintf('Left: %d carts with perf products', $carts));
    }
    $left += $carts;
    $log($left === 0 ? 'All perf data removed.' : sprintf('%d perf rows left, check manually.', $left));
    exit($left === 0 && $exitCode === 0 ? 0 : 1);
}

// --------------------------------------------------------------------------------------------- seed
$started = microtime(true);
$liveVersion = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);

$channel = $connection->fetchAssociative(
    'SELECT LOWER(HEX(navigation_category_id)) AS nav, LOWER(HEX(currency_id)) AS currency, LOWER(HEX(language_id)) AS language,
            LOWER(HEX(country_id)) AS country, LOWER(HEX(customer_group_id)) AS customer_group
     FROM sales_channel WHERE id = UNHEX(:id)',
    ['id' => $salesChannelId],
);
if ($channel === false) {
    throw new RuntimeException('Sales channel not found.');
}
$navigationId = $hexOrFail($channel['nav'], 'navigation category');
$currencyId = $hexOrFail($channel['currency'], 'currency');
$languageId = $hexOrFail($channel['language'], 'language');
$taxId = $hexOrFail($connection->fetchOne('SELECT LOWER(HEX(id)) FROM tax ORDER BY tax_rate DESC LIMIT 1'), 'tax');
$taxRate = (float) $connection->fetchOne('SELECT tax_rate FROM tax WHERE id = UNHEX(:id)', ['id' => $taxId]);
$defaultProductLayout = $hexOrFail($connection->fetchOne(
    "SELECT LOWER(HEX(id)) FROM cms_page WHERE type = 'product_detail' AND locked = 1 ORDER BY created_at LIMIT 1",
), 'default product layout');

// categories
$rootCategoryId = $perfId('category:root');
$leafIds = [];
$categoryTree = [];
for ($group = 0; $group < 5; ++$group) {
    $children = [];
    for ($leaf = 0; $leaf < MN_PERF_LEAVES / 5; ++$leaf) {
        $index = $group * 5 + $leaf;
        $leafIds[$index] = $perfId('category:leaf:' . $index);
        $children[] = ['id' => $leafIds[$index], 'name' => sprintf('MNPERF Leaf %02d', $index), 'active' => true, 'visible' => true];
    }
    $categoryTree[] = ['id' => $perfId('category:group:' . $group), 'name' => sprintf('MNPERF Group %d', $group), 'active' => true, 'visible' => true, 'children' => $children];
}
ksort($leafIds);
if ($existingIds('category', [$rootCategoryId]) === []) {
    $log('Creating categories');
    $repository('category')->create([[
        'id' => $rootCategoryId,
        'parentId' => $navigationId,
        'name' => 'MNPERF Catalogue',
        'active' => true,
        'visible' => true,
        'children' => $categoryTree,
    ]], $context);
}

// manufacturers and property group
$manufacturerIds = [];
for ($i = 0; $i < 20; ++$i) {
    $manufacturerIds[] = $perfId('manufacturer:' . $i);
}
$missing = array_diff($manufacturerIds, $existingIds('product_manufacturer', $manufacturerIds));
if ($missing !== []) {
    $repository('product_manufacturer')->create(array_values(array_map(
        static fn (string $id): array => ['id' => $id, 'name' => 'MNPERF Manufacturer ' . substr($id, 0, 6)],
        $missing,
    )), $context);
}
$sizeGroupId = $perfId('property-group:size');
$sizeOptionIds = [];
foreach (['S', 'M', 'L', 'XL'] as $position => $size) {
    $sizeOptionIds[] = $perfId('property-option:size:' . $size);
}
if ($existingIds('property_group', [$sizeGroupId]) === []) {
    $repository('property_group')->create([[
        'id' => $sizeGroupId,
        'name' => 'MNPERF Size',
        'options' => array_map(
            static fn (string $id, int $position): array => ['id' => $id, 'name' => ['S', 'M', 'L', 'XL'][$position], 'position' => $position],
            $sizeOptionIds,
            array_keys($sizeOptionIds),
        ),
    ]], $context);
}

// products
$productNumber = static fn (int $index): string => sprintf('MNPERF-P-%05d', $index);
$productId = static fn (int $index) => $perfId('product:' . $index);
$variantId = static fn (int $index, int $variant) => $perfId('product:' . $index . ':' . $variant);
$isParent = static fn (int $index): bool => $index % MN_PERF_VARIANT_EVERY === 5;
$leafOf = static fn (int $index): int => intdiv($index, MN_PERF_CLUSTER_SIZE) % MN_PERF_LEAVES;
$priceOf = static fn (int $index): float => (float) (10 + ($index * 37) % 190);

$existingNumbers = array_flip(array_map('strval', $connection->fetchFirstColumn(
    "SELECT product_number FROM product WHERE product_number LIKE 'MNPERF-P-%' AND parent_id IS NULL",
)));
$missingIndexes = [];
for ($index = 0; $index < $productCount; ++$index) {
    if (!isset($existingNumbers[$productNumber($index)])) {
        $missingIndexes[] = $index;
    }
}

$indexerRegistry = $container->get(EntityIndexerRegistry::class);
assert($indexerRegistry instanceof EntityIndexerRegistry);
$productIndexer = $indexerRegistry->getIndexer('product.indexer');
assert($productIndexer instanceof ProductIndexer);
/** @param list<string> $ids products and their variants */
$indexProducts = static function (array $ids) use ($productIndexer, $context): void {
    $message = new ProductIndexingMessage($ids, null, $context);
    $message->addSkip(ProductIndexer::SEARCH_KEYWORD_UPDATER);
    $productIndexer->handle($message);
};

if ($missingIndexes !== []) {
    $log(sprintf('Creating %d base products (every %dth with %d variants)', count($missingIndexes), MN_PERF_VARIANT_EVERY, MN_PERF_VARIANTS));
    $productRepository = $repository('product');
    $writeContext = Context::createCLIContext();
    $writeContext->addState(EntityIndexerRegistry::DISABLE_INDEXING);

    foreach (array_chunk($missingIndexes, 250) as $chunkNumber => $chunk) {
        $payload = [];
        $ids = [];
        foreach ($chunk as $index) {
            $price = $priceOf($index);
            $product = [
                'id' => $productId($index),
                'productNumber' => $productNumber($index),
                'name' => 'MNPERF Product ' . $index,
                'stock' => $index % 33 === 0 ? 0 : 100,
                'taxId' => $taxId,
                'manufacturerId' => $manufacturerIds[$index % 20],
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $price, 'net' => round($price / (1 + $taxRate / 100), 2), 'linked' => true]],
                'active' => true,
                'categories' => [['id' => $leafIds[$leafOf($index)]]],
                'visibilities' => [['salesChannelId' => $salesChannelId, 'visibility' => 30]],
            ];
            $ids[] = $productId($index);
            if ($isParent($index)) {
                $product['configuratorSettings'] = array_map(static fn (string $optionId): array => ['optionId' => $optionId], array_slice($sizeOptionIds, 0, MN_PERF_VARIANTS));
                $product['children'] = [];
                for ($variant = 0; $variant < MN_PERF_VARIANTS; ++$variant) {
                    $product['children'][] = [
                        'id' => $variantId($index, $variant),
                        'productNumber' => $productNumber($index) . '.' . $variant,
                        'stock' => 50,
                        'options' => [['id' => $sizeOptionIds[$variant]]],
                    ];
                    $ids[] = $variantId($index, $variant);
                }
            }
            $payload[] = $product;
        }
        $productRepository->create($payload, $writeContext);
        $indexProducts($ids);

        if ($chunkNumber % 8 === 0) {
            $log(sprintf('  products: %d of %d', min(($chunkNumber + 1) * 250, count($missingIndexes)), count($missingIndexes)));
        }
    }
}

// resume after an interruption between writing and indexing a chunk: an indexed base product has a cheapest price
$unindexed = array_map('strval', $connection->fetchFirstColumn(
    "SELECT LOWER(HEX(id)) FROM product
     WHERE product_number LIKE 'MNPERF-P-%' AND parent_id IS NULL AND cheapest_price IS NULL AND version_id = :live",
    ['live' => $liveVersion],
));
if ($unindexed !== []) {
    $log(sprintf('Indexing %d perf base products (and their variants) that were written but not indexed', count($unindexed)));
    foreach (array_chunk($unindexed, 250) as $chunk) {
        $variants = array_map('strval', $connection->fetchFirstColumn(
            'SELECT LOWER(HEX(id)) FROM product WHERE parent_id IN (:ids) AND version_id = :live',
            ['ids' => Uuid::fromHexToBytesList($chunk), 'live' => $liveVersion],
            ['ids' => ArrayParameterType::BINARY],
        ));
        $indexProducts([...$chunk, ...$variants]);
    }
}

// orders (DBAL)
$existingOrders = (int) $connection->fetchOne("SELECT COUNT(*) FROM `order` WHERE order_number LIKE 'MNPERF-O-%'");
if ($existingOrders < $orderCount) {
    $log(sprintf('Creating orders %d to %d', $existingOrders + 1, $orderCount));
    $completedState = $hexOrFail($connection->fetchOne(
        "SELECT LOWER(HEX(s.id)) FROM state_machine_state s INNER JOIN state_machine m ON m.id = s.state_machine_id
         WHERE m.technical_name = 'order.state' AND s.technical_name = 'completed'",
    ), 'order state completed');
    $cancelledState = $hexOrFail($connection->fetchOne(
        "SELECT LOWER(HEX(s.id)) FROM state_machine_state s INNER JOIN state_machine m ON m.id = s.state_machine_id
         WHERE m.technical_name = 'order.state' AND s.technical_name = :cancelled",
        ['cancelled' => OrderStates::STATE_CANCELLED],
    ), 'order state cancelled');

    $clusters = intdiv($productCount, MN_PERF_CLUSTER_SIZE);
    // Zipf-like popularity: cumulative weights 1 / rank^0.8
    $cumulative = [];
    $sum = 0.0;
    for ($cluster = 0; $cluster < $clusters; ++$cluster) {
        $sum += 1 / (($cluster + 1) ** 0.8);
        $cumulative[$cluster] = $sum;
    }
    $pickCluster = static function (float $random) use ($cumulative, $sum, $clusters): int {
        $target = $random * $sum;
        $low = 0;
        $high = $clusters - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($cumulative[$middle] < $target) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    };
    $ordered = static function (int $index, int $random) use ($isParent, $productId, $variantId): string {
        return $isParent($index) ? $variantId($index, $random % MN_PERF_VARIANTS) : $productId($index);
    };

    $now = time();
    $batch = 1000;
    for ($start = $existingOrders; $start < $orderCount; $start += $batch) {
        $orderRows = [];
        $orderParams = [];
        $itemRows = [];
        $itemParams = [];
        for ($n = $start; $n < min($start + $batch, $orderCount); ++$n) {
            mt_srand($n + 1);
            $cluster = $pickCluster(mt_rand() / mt_getrandmax());
            $size = mt_rand(2, 5);
            $members = range($cluster * MN_PERF_CLUSTER_SIZE, $cluster * MN_PERF_CLUSTER_SIZE + MN_PERF_CLUSTER_SIZE - 1);
            $picked = [];
            while (count($picked) < $size) {
                $picked[$members[mt_rand(0, MN_PERF_CLUSTER_SIZE - 1)]] = true;
            }
            $picked = array_keys($picked);
            if (mt_rand(1, 5) === 1) {
                $picked[] = mt_rand(0, $productCount - 1);
            }
            $picked = array_values(array_unique($picked));

            $orderId = $perfId('order:' . $n);
            $daysAgo = mt_rand(1, 100) <= 85 ? mt_rand(0, 88) : mt_rand(92, 120);
            $date = gmdate('Y-m-d H:i:s.000', $now - $daysAgo * 86400 - mt_rand(0, 86399));
            $total = 0.0;
            foreach ($picked as $position => $index) {
                $productHex = $ordered($index, mt_rand());
                $quantity = mt_rand(1, 2);
                $unit = $priceOf($index);
                $total += $unit * $quantity;
                $itemRows[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push(
                    $itemParams,
                    Uuid::fromHexToBytes($perfId('order-line-item:' . $n . ':' . $position)),
                    $liveVersion,
                    Uuid::fromHexToBytes($orderId),
                    $liveVersion,
                    $productHex,
                    $productHex,
                    Uuid::fromHexToBytes($productHex),
                    $liveVersion,
                    'MNPERF Product ' . $index,
                    $quantity,
                    'product',
                    json_encode(['productNumber' => $productNumber($index)], JSON_THROW_ON_ERROR),
                    json_encode(['unitPrice' => $unit, 'quantity' => $quantity, 'totalPrice' => $unit * $quantity, 'calculatedTaxes' => [], 'taxRules' => []], JSON_THROW_ON_ERROR),
                    $position + 1,
                    $date,
                );
            }
            $orderRows[] = '(?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)';
            array_push(
                $orderParams,
                Uuid::fromHexToBytes($orderId),
                $liveVersion,
                Uuid::fromHexToBytes(mt_rand(1, 100) <= 3 ? $cancelledState : $completedState),
                sprintf('MNPERF-O-%06d', $n),
                Uuid::fromHexToBytes($currencyId),
                Uuid::fromHexToBytes($languageId),
                Uuid::fromHexToBytes($salesChannelId),
                Uuid::fromHexToBytes($perfId('order-address:' . $n)),
                $liveVersion,
                json_encode(['netPrice' => $total, 'totalPrice' => $total, 'positionPrice' => $total, 'rawTotal' => $total, 'taxStatus' => 'gross', 'calculatedTaxes' => [], 'taxRules' => []], JSON_THROW_ON_ERROR),
                $date,
                json_encode(['unitPrice' => 0, 'quantity' => 1, 'totalPrice' => 0, 'calculatedTaxes' => [], 'taxRules' => []], JSON_THROW_ON_ERROR),
                '{"mnPerf": true}',
                $date,
            );
        }

        $connection->transactional(static function (Connection $connection) use ($orderRows, $orderParams, $itemRows, $itemParams): void {
            $connection->executeStatement(
                'INSERT INTO `order` (id, version_id, state_id, order_number, currency_id, language_id, currency_factor, sales_channel_id,
                    billing_address_id, billing_address_version_id, price, order_date_time, shipping_costs, custom_fields, created_at)
                 VALUES ' . implode(', ', $orderRows),
                $orderParams,
            );
            $connection->executeStatement(
                'INSERT INTO order_line_item (id, version_id, order_id, order_version_id, identifier, referenced_id, product_id,
                    product_version_id, label, quantity, type, payload, price, position, created_at)
                 VALUES ' . implode(', ', $itemRows),
                $itemParams,
            );
        });
        if (intdiv($start, $batch) % 10 === 0) {
            $log(sprintf('  orders: %d of %d', min($start + $batch, $orderCount), $orderCount));
        }
    }
}

// every seed (also after an interruption between orders and this update): Shopware's top-seller sort
$log('Setting product.sales of the perf products from the perf orders');
$connection->executeStatement(
    "UPDATE product
     INNER JOIN (
         SELECT COALESCE(p.parent_id, p.id) AS id, SUM(li.quantity) AS sold
         FROM order_line_item li
         INNER JOIN `order` o ON o.id = li.order_id AND o.version_id = li.order_version_id
         INNER JOIN product p ON p.id = li.product_id AND p.version_id = li.product_version_id
         WHERE o.order_number LIKE 'MNPERF-O-%'
         GROUP BY COALESCE(p.parent_id, p.id)
     ) sold ON sold.id = product.id
     SET product.sales = sold.sold
     WHERE product.version_id = :live",
    ['live' => $liveVersion],
);

// setups, assignment, layouts
$setupIds = [
    'ruleBased' => $perfId('setup:ruleBased'),
    'alsoBought' => $perfId('setup:alsoBought'),
    'recentlyViewed' => $perfId('setup:recentlyViewed'),
    // diagnostic: ruleBased without priceRange (isolates the cheapest-price filter's cost)
    'ruleBasedCategoryOnly' => $perfId('setup:ruleBasedCategoryOnly'),
];
$repository('mn_recommendation_setup')->upsert([
    [
        'id' => $setupIds['ruleBased'],
        'name' => 'MNPERF ruleBased',
        'type' => 'ruleBased',
        'active' => true,
        'maxProducts' => 8,
        'config' => ['v' => 1, 'rules' => [['type' => 'sameCategory'], ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 50, 'percentAbove' => 50]]],
        'heading' => 'MNPERF similar products',
    ],
    ['id' => $setupIds['alsoBought'], 'name' => 'MNPERF alsoBought', 'type' => 'alsoBought', 'active' => true, 'maxProducts' => 8, 'config' => ['v' => 1], 'heading' => 'MNPERF also bought'],
    [
        'id' => $setupIds['ruleBasedCategoryOnly'],
        'name' => 'MNPERF ruleBased same category only',
        'type' => 'ruleBased',
        'active' => true,
        'maxProducts' => 8,
        'config' => ['v' => 1, 'rules' => [['type' => 'sameCategory']]],
        'heading' => 'MNPERF same category',
    ],
    ['id' => $setupIds['recentlyViewed'], 'name' => 'MNPERF recentlyViewed', 'type' => 'recentlyViewed', 'active' => true, 'maxProducts' => 8, 'config' => ['v' => 1], 'heading' => 'MNPERF recently viewed'],
], $context);
$repository('mn_recommendation_category_assignment')->upsert([[
    'id' => $perfId('category-assignment:root'),
    'categoryId' => $rootCategoryId,
    'setupId' => $setupIds['ruleBased'],
    'position' => 0,
]], $context);

$elementConfig = static fn (string $source, ?string $setupId): array => [
    'source' => ['source' => 'static', 'value' => $source],
    'setupId' => ['source' => 'static', 'value' => $setupId],
    'boxLayout' => ['source' => 'static', 'value' => 'standard'],
    'displayMode' => ['source' => 'static', 'value' => 'standard'],
    'elMinWidth' => ['source' => 'static', 'value' => '300px'],
];
$layouts = [
    'base' => null,
    'ruleBased' => $elementConfig('fixed', $setupIds['ruleBased']),
    'alsoBought' => $elementConfig('fixed', $setupIds['alsoBought']),
    'assigned' => $elementConfig('assigned', null),
    'recentlyViewed' => $elementConfig('fixed', $setupIds['recentlyViewed']),
];
$layoutIds = [];
$cmsPages = $repository('cms_page');
foreach ($layouts as $name => $config) {
    $layoutId = $perfId('layout:' . $name);
    $layoutIds[$name] = $layoutId;
    if ($existingIds('cms_page', [$layoutId]) !== []) {
        continue;
    }
    $log('Creating layout MNPERF PDP ' . $name);
    $cmsPages->clone($defaultProductLayout, $context, $layoutId, new CloneBehavior(['name' => 'MNPERF PDP ' . $name, 'locked' => false]));
    if ($config === null) {
        continue;
    }
    $section = $connection->fetchAssociative(
        'SELECT LOWER(HEX(section.id)) AS id, (SELECT COALESCE(MAX(block.position), 0) FROM cms_block block WHERE block.cms_section_id = section.id) AS position
         FROM cms_section section WHERE section.cms_page_id = UNHEX(:page) ORDER BY section.position DESC LIMIT 1',
        ['page' => $layoutId],
    );
    if ($section === false) {
        throw new RuntimeException('The cloned layout has no section.');
    }
    $repository('cms_block')->create([[
        'sectionId' => (string) $section['id'],
        'type' => 'mn-recommendations',
        'position' => (int) $section['position'] + 1,
        'sectionPosition' => 'main',
        'slots' => [['type' => RecommendationsCmsElementResolver::TYPE, 'slot' => 'recommendations', 'config' => $config]],
    ]], $context);
}

// customer for the checkout pages
$customerId = $perfId('customer');
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
$state = is_array($state) ? $state : [];
$password = is_string($state['customerPassword'] ?? null) ? $state['customerPassword'] : bin2hex(random_bytes(12));
if ($existingIds('customer', [$customerId]) === []) {
    $log('Creating the perf customer');
    $salutationId = $hexOrFail($connection->fetchOne('SELECT LOWER(HEX(id)) FROM salutation LIMIT 1'), 'salutation');
    $addressId = $perfId('customer-address');
    $customerDefinition = $container->get(CustomerDefinition::class);
    assert($customerDefinition instanceof CustomerDefinition);
    $payment = $customerDefinition->getField('defaultPaymentMethodId') !== null
        ? ['defaultPaymentMethodId' => $hexOrFail($connection->fetchOne('SELECT LOWER(HEX(id)) FROM payment_method WHERE active = 1 ORDER BY position LIMIT 1'), 'payment method')]
        : [];
    $repository('customer')->create([[
        'id' => $customerId,
        'salesChannelId' => $salesChannelId,
        'groupId' => $hexOrFail($channel['customer_group'], 'customer group'),
        'customerNumber' => 'MNPERF-C-1',
        'salutationId' => $salutationId,
        'firstName' => 'MNPERF',
        'lastName' => 'Shopper',
        'email' => MN_PERF_CUSTOMER_EMAIL,
        'password' => $password,
        'defaultBillingAddressId' => $addressId,
        'defaultShippingAddressId' => $addressId,
        'addresses' => [[
            'id' => $addressId,
            'salutationId' => $salutationId,
            'firstName' => 'MNPERF',
            'lastName' => 'Shopper',
            'street' => 'Teststraße 1',
            'zipcode' => '10115',
            'city' => 'Berlin',
            'countryId' => $hexOrFail($channel['country'], 'country'),
        ]],
        ...$payment,
    ]], $context);
}

// co-purchase pairs
// the command as a merchant runs it; the time includes booting the console (about 0.1 s)
$log('Running ' . IndexCoPurchaseCommand::NAME . ' for the storefront channel');
$indexStarted = microtime(true);
if ($console(IndexCoPurchaseCommand::NAME . ' --sales-channel-id=' . $salesChannelId) !== 0) {
    throw new RuntimeException('The co-purchase indexer failed.');
}
$indexSeconds = microtime(true) - $indexStarted;
$pairs = [$salesChannelId => (int) $connection->fetchOne('SELECT COUNT(*) FROM mn_recommendation_co_purchase WHERE sales_channel_id = UNHEX(:id)', ['id' => $salesChannelId])];
$log(sprintf('Co-purchase indexer: %.2f s, %d pairs', $indexSeconds, $pairs[$salesChannelId]));

// products the measurements use: popular clusters, different leaves
$cartIndexes = [];
for ($cluster = 0; count($cartIndexes) < 12; ++$cluster) {
    $cartIndexes[] = $cluster * MN_PERF_CLUSTER_SIZE + 1;
}
// a cart without co-purchase pairs (unpopular clusters, different leaves): alsoBought falls back for every source
$coldIndexes = [];
for ($cluster = intdiv($productCount, MN_PERF_CLUSTER_SIZE) - 1; $cluster >= 0 && count($coldIndexes) < 10; --$cluster) {
    $index = $cluster * MN_PERF_CLUSTER_SIZE + 1;
    $hasPairs = $connection->fetchOne(
        'SELECT 1 FROM mn_recommendation_co_purchase WHERE sales_channel_id = UNHEX(:sc) AND product_id = UNHEX(:id) LIMIT 1',
        ['sc' => $salesChannelId, 'id' => $productId($index)],
    );
    if ($hasPairs === false) {
        $coldIndexes[] = $index;
    }
}
$state = [
    ...$state,
    'coldCartProductIds' => array_map($productId, $coldIndexes),
    'salesChannelId' => $salesChannelId,
    'productCount' => (int) $connection->fetchOne("SELECT COUNT(*) FROM product WHERE product_number LIKE 'MNPERF-P-%'"),
    'orderCount' => (int) $connection->fetchOne("SELECT COUNT(*) FROM `order` WHERE order_number LIKE 'MNPERF-O-%'"),
    'coPurchasePairs' => $pairs[$salesChannelId] ?? 0,
    'coPurchaseIndexerSeconds' => round($indexSeconds, 2),
    'setupIds' => $setupIds,
    'layoutIds' => $layoutIds,
    'rootCategoryId' => $rootCategoryId,
    'leafCategoryId' => $leafIds[0],
    'productId' => $productId(1),
    'parentProductId' => $productId(5),
    'variantProductId' => $variantId(5, 0),
    'cartProductIds' => array_map($productId, $cartIndexes),
    'viewedProductIds' => array_map($productId, range(100, 119)),
    'customerEmail' => MN_PERF_CUSTOMER_EMAIL,
    'customerPassword' => $password,
];
file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
chmod($stateFile, 0600);

$log(sprintf('Seed done in %.0f s: %d product rows, %d orders. State: %s', microtime(true) - $started, $state['productCount'], $state['orderCount'], $stateFile));
