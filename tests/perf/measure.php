<?php declare(strict_types=1);

/*
 * Measures R28/R29 on the data of tests/perf/seed-catalogue.php (see tests/perf/README.md).
 * Run it inside the shop's container, as the web server user, after the seed:
 *
 *   php tests/perf/measure.php <shop root> pages [--n=10] [--rounds=3] [--base-url=http://localhost]
 *                                         [--only=<case>,<case>] [--profile] [--json=<file>]
 *   php tests/perf/measure.php <shop root> indexer [--runs=3]
 *
 * pages: for every case, the same request without and with one recommendation placement.
 *   Per round and case: switch the state (placement settings, the product's layout) through the
 *   DAL, send 2 warm-up requests, then --n measured requests; then the other state. The order of
 *   the two states alternates per round, so drift hits both. Server time is the time to the first
 *   byte, measured with curl from inside the container (no network); Shopware renders the whole
 *   response before sending it. The HTTP cache must be off or unable to hit (a dev shop's array
 *   cache never hits; for APP_ENV=prod set SHOPWARE_HTTP_CACHE_ENABLED=0); checkout pages and
 *   widgets are never cached anyway. Each request is checked: status 200 (204 for widget
 *   baselines), and the placement's marker present "with" and absent "without", so a case that
 *   renders nothing can't pass unnoticed.
 *   --profile (APP_ENV=dev only): one more request per state, read back from the Symfony
 *   profiler: number of SQL queries, their time, and those of the plugin.
 *   The placement settings of the sales channel are set aside first (also into the state file,
 *   so `seed-catalogue.php remove` can restore them after a crash) and restored at the end.
 *
 * indexer: runs mn:recommendations:index-co-purchase --runs times and, while it runs, a probe in
 *   a second connection updates an order, a line item and a product row of the perf data with
 *   innodb_lock_wait_timeout=5 and reads performance_schema.data_locks for row locks on those
 *   tables held by other connections. No waits and no foreign locks: the build takes no row locks.
 *   --control: instead of the command, runs the same indexer inside an already open transaction
 *   (REPEATABLE READ; the isolation switch then doesn't apply, see docs/extending.md) and rolls it
 *   back. It must show the waits and locks, proving that the probe detects them.
 */

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpKernel\Profiler\FileProfilerStorage;

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$root = $argv[1] ?? '';
$mode = $argv[2] ?? '';
if ($root === '' || !is_file($root . '/vendor/autoload.php') || !in_array($mode, ['pages', 'indexer', 'control-build'], true)) {
    fwrite(STDERR, "Usage: php tests/perf/measure.php <shop root> pages|indexer [options]\n");
    exit(2);
}
$options = [];
foreach (array_slice($argv, 3) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $match) === 1) {
        $options[$match[1]] = $match[2] ?? '1';
    }
}

$classLoader = require $root . '/vendor/autoload.php';
(new Dotenv())->usePutenv()->bootEnv($root . '/.env');
$environment = getenv('APP_ENV') ?: 'prod';
$kernel = KernelFactory::create(environment: $environment, debug: false, classLoader: $classLoader);
assert($kernel instanceof Symfony\Component\HttpKernel\KernelInterface);
$kernel->boot();
$container = $kernel->getContainer();
$connection = $container->get(Connection::class);
assert($connection instanceof Connection);
$context = Context::createCLIContext();

$stateFile = $root . '/var/mn-recommendations-perf.json';
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
if (!is_array($state) || !isset($state['setupIds'], $state['layoutIds'], $state['productId'])) {
    fwrite(STDERR, "No perf data: run tests/perf/seed-catalogue.php <shop root> seed first.\n");
    exit(1);
}
$saveState = static function (array $state) use ($stateFile): void {
    file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    chmod($stateFile, 0600);
};
$str = static fn (mixed $value): string => is_string($value) ? $value : throw new RuntimeException('Invalid state file.');
/** @return list<string> */
$strList = static fn (mixed $value): array => is_array($value) ? array_values(array_map('strval', $value)) : throw new RuntimeException('Invalid state file.');
$log = static function (string $message): void {
    fwrite(STDOUT, '[' . date('H:i:s') . '] ' . $message . PHP_EOL);
};
$repository = static function (string $entity) use ($container): EntityRepository {
    $repository = $container->get($entity . '.repository');
    assert($repository instanceof EntityRepository);

    return $repository;
};
$median = static function (array $values): float {
    sort($values);
    $count = count($values);
    if ($count === 0) {
        return 0.0;
    }

    return $count % 2 === 1 ? (float) $values[intdiv($count, 2)] : ((float) $values[$count / 2 - 1] + (float) $values[$count / 2]) / 2;
};

$salesChannelId = $str($state['salesChannelId']);

// ============================================================================================ control build
if ($mode === 'control-build') {
    $indexer = $container->get(Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexer::class);
    assert($indexer instanceof Mn\Recommendations\Type\AlsoBought\CoPurchaseIndexer);
    $connection->beginTransaction();
    // the open transaction keeps REPEATABLE READ for the build statement
    $connection->fetchOne('SELECT COUNT(*) FROM `order`');
    try {
        $indexer->rebuild([$salesChannelId]);
    } finally {
        $connection->rollBack();
    }
    echo 'Storefront 0' . PHP_EOL;
    exit(0);
}

// ============================================================================================ indexer
if ($mode === 'indexer') {
    $control = isset($options['control']);
    $runs = max(1, (int) ($options['runs'] ?? 3));
    $probeOrder = $connection->fetchAssociative(
        "SELECT o.id AS order_id, li.id AS line_item_id, li.product_id
         FROM `order` o INNER JOIN order_line_item li ON li.order_id = o.id AND li.order_version_id = o.version_id
         WHERE o.order_number LIKE 'MNPERF-O-%' AND o.order_date_time > NOW() - INTERVAL 30 DAY AND li.product_id IS NOT NULL
         ORDER BY o.order_number DESC LIMIT 1",
    );
    if ($probeOrder === false) {
        throw new RuntimeException('No perf order to probe.');
    }
    // the probe uses its own connection: the kernel's
    $probe = Kernel::getConnection();
    $probe->executeStatement('SET SESSION innodb_lock_wait_timeout = 5');
    $probeConnectionId = (int) $probe->fetchOne('SELECT CONNECTION_ID()');

    $results = [];
    for ($run = 1; $run <= $runs; ++$run) {
        $command = $control
            ? escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($root) . ' control-build'
            : escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/console') . ' mn:recommendations:index-co-purchase --sales-channel-id=' . $salesChannelId;
        $started = microtime(true);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start the indexer.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $probes = 0;
        $maxWaitMs = 0.0;
        $foreignLocks = [];
        $errors = [];
        $exitCode = -1;
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                break;
            }
            $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            $probeStarted = microtime(true);
            try {
                $probe->beginTransaction();
                $probe->executeStatement('UPDATE `order` SET updated_at = updated_at WHERE id = :id', ['id' => $probeOrder['order_id']]);
                $probe->executeStatement('UPDATE order_line_item SET updated_at = updated_at WHERE id = :id', ['id' => $probeOrder['line_item_id']]);
                $probe->executeStatement('UPDATE product SET updated_at = updated_at WHERE id = :id', ['id' => $probeOrder['product_id']]);
                $probe->rollBack();
            } catch (Throwable $e) {
                if ($probe->isTransactionActive()) {
                    $probe->rollBack();
                }
                $errors[] = $e->getMessage();
            }
            $maxWaitMs = max($maxWaitMs, (microtime(true) - $probeStarted) * 1000);
            ++$probes;
            foreach ($probe->fetchAllAssociative(
                "SELECT t.PROCESSLIST_ID AS connection_id, l.OBJECT_NAME AS table_name, l.LOCK_TYPE AS lock_type, l.LOCK_MODE AS lock_mode, COUNT(*) AS locks
                 FROM performance_schema.data_locks l
                 INNER JOIN performance_schema.threads t ON t.THREAD_ID = l.THREAD_ID
                 WHERE l.OBJECT_NAME IN ('order', 'order_line_item', 'product', 'state_machine_state') AND l.LOCK_TYPE = 'RECORD'
                 GROUP BY t.PROCESSLIST_ID, l.OBJECT_NAME, l.LOCK_TYPE, l.LOCK_MODE",
            ) as $lock) {
                if ((int) $lock['connection_id'] !== $probeConnectionId) {
                    $foreignLocks[] = $lock;
                }
            }
            usleep(20_000);
        }
        $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $seconds = microtime(true) - $started;
        preg_match('/Storefront\s+(\d+)/', $output, $pairs);
        $results[] = [
            'run' => $run,
            'seconds' => round($seconds, 2),
            'exitCode' => $exitCode,
            'pairs' => isset($pairs[1]) ? (int) $pairs[1] : null,
            'probes' => $probes,
            'maxProbeMs' => round($maxWaitMs, 1),
            'foreignRowLocks' => $foreignLocks,
            'probeErrors' => array_values(array_unique($errors)),
        ];
        $log(sprintf('run %d: %.2f s (console boot included), exit %d, %d probes, slowest probe %.1f ms, %d foreign row-lock samples, %d probe errors',
            $run, $seconds, $exitCode, $probes, $maxWaitMs, count($foreignLocks), count($errors)));
    }
    $orders = (int) $connection->fetchOne("SELECT COUNT(*) FROM `order` WHERE order_number LIKE 'MNPERF-O-%'");
    $lineItems = (int) $connection->fetchOne("SELECT COUNT(*) FROM order_line_item li INNER JOIN `order` o ON o.id = li.order_id AND o.version_id = li.order_version_id WHERE o.order_number LIKE 'MNPERF-O-%'");
    $summary = ['environment' => $environment, 'control' => $control, 'orders' => $orders, 'lineItems' => $lineItems, 'medianSeconds' => $median(array_column($results, 'seconds')), 'runs' => $results];
    echo json_encode($summary, JSON_PRETTY_PRINT) . PHP_EOL;
    if (isset($options['json'])) {
        file_put_contents($options['json'], json_encode($summary, JSON_PRETTY_PRINT));
    }
    exit(0);
}

// ============================================================================================ pages
$n = max(1, (int) ($options['n'] ?? 10));
$rounds = max(1, (int) ($options['rounds'] ?? 3));
$baseUrl = rtrim($options['base-url'] ?? 'http://localhost', '/');
$profile = isset($options['profile']);
$only = isset($options['only']) ? array_flip(explode(',', $options['only'])) : null;

$setupIds = $state['setupIds'];
$layoutIds = $state['layoutIds'];
assert(is_array($setupIds) && is_array($layoutIds));
$ruleBased = $str($setupIds['ruleBased'] ?? null);
$alsoBought = $str($setupIds['alsoBought'] ?? null);
$recentlyViewed = $str($setupIds['recentlyViewed'] ?? null);
$productId = $str($state['productId']);
$parentProductId = $str($state['parentProductId']);
$variantProductId = $str($state['variantProductId']);
$leafCategoryId = $str($state['leafCategoryId']);
$cartProductIds = array_slice($strList($state['cartProductIds']), 0, 10);
$coldCartProductIds = $strList($state['coldCartProductIds'] ?? []);
$ruleBasedCategoryOnly = $str($setupIds['ruleBasedCategoryOnly'] ?? null);
$viewedProductIds = $strList($state['viewedProductIds']);

// --------------------------------------------------------------------------- HTTP sessions
$cookieDir = sys_get_temp_dir() . '/mn-perf-cookies-' . getmypid();
if (!is_dir($cookieDir) && !mkdir($cookieDir, 0700) && !is_dir($cookieDir)) {
    throw new RuntimeException('Cannot create ' . $cookieDir);
}
// also after an error before the measurement starts
register_shutdown_function(static function () use ($cookieDir): void {
    foreach (glob($cookieDir . '/*') ?: [] as $file) {
        unlink($file);
    }
    if (is_dir($cookieDir)) {
        rmdir($cookieDir);
    }
});
/**
 * @param array<string, string>|null $post
 *
 * @return array{status: int, ttfb: float, body: string, headers: string}
 */
$request = static function (string $session, string $path, ?string $cookies = null, ?array $post = null) use ($baseUrl, $cookieDir): array {
    $curl = curl_init($baseUrl . $path);
    if ($curl === false) {
        throw new RuntimeException('curl_init failed');
    }
    $jar = $cookieDir . '/' . $session . '.txt';
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => str_starts_with($path, '/widgets/') || str_contains($path, 'offcanvas') ? ['X-Requested-With: XMLHttpRequest'] : [],
    ]);
    if ($cookies !== null && $cookies !== '') {
        curl_setopt($curl, CURLOPT_COOKIE, $cookies);
    }
    if ($post !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $response = curl_exec($curl);
    if (!is_string($response)) {
        throw new RuntimeException('Request failed: ' . $path . ': ' . curl_error($curl));
    }
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $result = [
        'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'ttfb' => (int) curl_getinfo($curl, CURLINFO_STARTTRANSFER_TIME_T) / 1000,
        'headers' => substr($response, 0, $headerSize),
        'body' => substr($response, $headerSize),
    ];
    curl_close($curl);
    // the cookie jar is written on close

    return $result;
};

// recently viewed: consent and a guest list of 20 products, newest first (GuestHistoryCookie format)
$nowMs = (int) (microtime(true) * 1000);
$historyEntries = [];
foreach ($viewedProductIds as $position => $id) {
    $historyEntries[] = $id . '.' . ($nowMs - ($position + 1) * 60_000);
}
$viewerCookies = 'mn-recently-viewed=1; mn-recently-viewed-list=' . implode('_', $historyEntries);

$log('Preparing sessions');
// guest: a session for the product, category and widget requests
$request('guest', '/');
// guest with one product in the cart (off-canvas after an add to cart)
$request('guest-1', '/');
$request('guest-1', '/checkout/line-item/add', null, [
    'redirectTo' => 'frontend.checkout.cart.page',
    "lineItems[{$cartProductIds[0]}][id]" => $cartProductIds[0],
    "lineItems[{$cartProductIds[0]}][type]" => 'product',
    "lineItems[{$cartProductIds[0]}][referencedId]" => $cartProductIds[0],
    "lineItems[{$cartProductIds[0]}][quantity]" => '1',
]);
// customer with 10 products in the cart (cart, off-canvas, confirm)
$customerId = $connection->fetchOne('SELECT id FROM customer WHERE email = :email', ['email' => $str($state['customerEmail'])]);
if (is_string($customerId)) {
    $connection->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', ['id' => $customerId]);
}
$request('customer', '/');
$login = $request('customer', '/account/login', null, ['username' => $str($state['customerEmail']), 'password' => $str($state['customerPassword'])]);
// not the sw-states cookie: without the HTTP cache Shopware doesn't set it
$account = $request('customer', '/account');
if ($account['status'] !== 200) {
    throw new RuntimeException('Login of the perf customer failed (login status ' . $login['status'] . ', /account status ' . $account['status'] . ').');
}
/**
 * Replaces the customer's cart (all its context tokens) with the given products.
 *
 * @param list<string> $productIds
 */
$fillCustomerCart = static function (array $productIds) use ($connection, $customerId, $request): void {
    $connection->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', ['id' => $customerId]);
    $add = ['redirectTo' => 'frontend.checkout.cart.page'];
    foreach ($productIds as $id) {
        $add["lineItems[$id][id]"] = $id;
        $add["lineItems[$id][type]"] = 'product';
        $add["lineItems[$id][referencedId]"] = $id;
        $add["lineItems[$id][quantity]"] = '1';
    }
    $request('customer', '/checkout/line-item/add', null, $add);
};

// --------------------------------------------------------------------------- state switching
$placementNames = ['cart', 'offcanvasCart', 'checkout', 'autoRecentlyViewed'];
$placementRepository = $repository('mn_recommendation_placement_setting');
$productRepository = $repository('product');

$snapshot = array_map(static fn (array $row): array => [
    'id' => strtolower((string) $row['id']),
    'placement' => (string) $row['placement'],
    'salesChannelId' => strtolower((string) $row['sales_channel_id']),
    'setupId' => is_string($row['setup_id']) ? strtolower($row['setup_id']) : null,
    'active' => (bool) $row['active'],
], $connection->fetchAllAssociative(
    'SELECT HEX(id) AS id, placement, HEX(sales_channel_id) AS sales_channel_id, HEX(setup_id) AS setup_id, active
     FROM mn_recommendation_placement_setting WHERE sales_channel_id = UNHEX(:sc)',
    ['sc' => $salesChannelId],
));
if (!isset($state['placementSnapshot'])) {
    $state['placementSnapshot'] = $snapshot;
    $saveState($state);
} else {
    // an interrupted run: the saved snapshot is the original one
    $snapshot = $state['placementSnapshot'];
    assert(is_array($snapshot));
}
$current = ['placements' => null, 'layout' => null];
/**
 * @param array<string, string> $placements placement => setup id (others off)
 */
$apply = static function (array $placements, string $layout) use (&$current, $placementNames, $placementRepository, $productRepository, $connection, $salesChannelId, $layoutIds, $productId, $parentProductId, $context): void {
    if ($current['placements'] !== $placements) {
        if ($current['placements'] === null) {
            $connection->executeStatement('DELETE FROM mn_recommendation_placement_setting WHERE sales_channel_id = UNHEX(:sc)', ['sc' => $salesChannelId]);
        }
        $placementRepository->upsert(array_map(static fn (string $placement): array => [
            'id' => Uuid::fromStringToHex('mn-perf:placement:' . $placement),
            'placement' => $placement,
            'salesChannelId' => $salesChannelId,
            'setupId' => $placements[$placement] ?? null,
            'active' => isset($placements[$placement]),
        ], $placementNames), $context);
        $current['placements'] = $placements;
    }
    if ($current['layout'] !== $layout) {
        $layoutId = $layoutIds[$layout] ?? throw new RuntimeException('Unknown layout ' . $layout);
        $productRepository->update([
            ['id' => $productId, 'cmsPageId' => $layoutId],
            ['id' => $parentProductId, 'cmsPageId' => $layoutId],
        ], $context);
        $current['layout'] = $layout;
    }
};
$restore = static function () use ($connection, $salesChannelId, $placementRepository, $productRepository, $productId, $parentProductId, $layoutIds, &$state, $saveState, $context, $log): void {
    $snapshot = $state['placementSnapshot'] ?? [];
    assert(is_array($snapshot));
    $connection->executeStatement('DELETE FROM mn_recommendation_placement_setting WHERE sales_channel_id = UNHEX(:sc)', ['sc' => $salesChannelId]);
    if ($snapshot !== []) {
        $placementRepository->upsert(array_values($snapshot), $context);
    }
    $productRepository->update([
        ['id' => $productId, 'cmsPageId' => $layoutIds['base']],
        ['id' => $parentProductId, 'cmsPageId' => $layoutIds['base']],
    ], $context);
    unset($state['placementSnapshot']);
    $saveState($state);
    $log(sprintf('Restored %d placement setting(s) of the sales channel.', count($snapshot)));
};

// --------------------------------------------------------------------------- cases
$productMarker = 'data-mn-recommendation-product=';
$setupMarker = static fn (string $setupId): string => 'data-mn-recommendation-setup="' . $setupId . '"';
$widgetQuery = static fn (array $query): string => '/widgets/mn-recommendations?' . http_build_query($query);

/*
 * session, path, cookies, and for "without" and "with": placements, layout, expected status, marker
 * that must be present (null: none) and marker that must be absent.
 */
$pdp = '/detail/' . $productId;
$cases = [
    'pdp-ruleBased-fixed' => ['what' => 'product page, element with a fixed ruleBased setup (rendered directly)', 'session' => 'guest', 'path' => $pdp,
        'without' => [[], 'base'], 'with' => [[], 'ruleBased'], 'marker' => $setupMarker($ruleBased)],
    'pdp-alsoBought-fixed' => ['what' => 'product page, element with a fixed alsoBought setup (co-purchase + ruleBased fallback)', 'session' => 'guest', 'path' => $pdp,
        'without' => [[], 'base'], 'with' => [[], 'alsoBought'], 'marker' => $setupMarker($alsoBought)],
    'pdp-assigned' => ['what' => 'product page, element "assigned to this product" (category assignment -> ruleBased)', 'session' => 'guest', 'path' => $pdp,
        'without' => [[], 'base'], 'with' => [[], 'assigned'], 'marker' => $setupMarker($ruleBased)],
    'pdp-variant-alsoBought' => ['what' => 'variant product page, fixed alsoBought (parent as source, parent candidates)', 'session' => 'guest', 'path' => '/detail/' . $variantProductId,
        'without' => [[], 'base'], 'with' => [[], 'alsoBought'], 'marker' => $setupMarker($alsoBought)],
    'pdp-recentlyViewed-element' => ['what' => 'product page, element with a recentlyViewed setup (placeholder only)', 'session' => 'guest', 'path' => $pdp, 'cookies' => $viewerCookies,
        'without' => [[], 'base'], 'with' => [[], 'recentlyViewed'], 'marker' => 'data-mn-recommendation-setup="' . $recentlyViewed . '"'],
    'widget-pdp-recentlyViewed' => ['what' => 'widget request of that element, 20 viewed products (baseline: same request without consent, 204)', 'session' => 'guest',
        'path' => $widgetQuery(['placement' => 'mn-recommendations', 'setupId' => $recentlyViewed, 'productId' => $productId]),
        'cookies' => $viewerCookies, 'withoutCookies' => 'mn-recently-viewed-list=' . implode('_', $historyEntries),
        'without' => [[], 'base', 204], 'with' => [[], 'base'], 'marker' => $productMarker],
    'cart-alsoBought' => ['what' => 'cart page, 10 products, placement cart = alsoBought', 'session' => 'customer', 'path' => '/checkout/cart',
        'without' => [[], 'base'], 'with' => [['cart' => $alsoBought], 'base'], 'marker' => 'data-mn-recommendation-placement="cart"'],
    'cart-ruleBased' => ['what' => 'cart page, 10 products, placement cart = ruleBased (10 searches)', 'session' => 'customer', 'path' => '/checkout/cart',
        'without' => [[], 'base'], 'with' => [['cart' => $ruleBased], 'base'], 'marker' => 'data-mn-recommendation-placement="cart"'],
    'offcanvas-alsoBought' => ['what' => 'off-canvas cart, 10 products, alsoBought', 'session' => 'customer', 'path' => '/checkout/offcanvas',
        'without' => [[], 'base'], 'with' => [['offcanvasCart' => $alsoBought], 'base'], 'marker' => 'data-mn-recommendation-placement="offcanvasCart"'],
    'offcanvas-ruleBased' => ['what' => 'off-canvas cart, 10 products, ruleBased', 'session' => 'customer', 'path' => '/checkout/offcanvas',
        'without' => [[], 'base'], 'with' => [['offcanvasCart' => $ruleBased], 'base'], 'marker' => 'data-mn-recommendation-placement="offcanvasCart"'],
    'offcanvas-alsoBought-1' => ['what' => 'off-canvas cart, 1 product (after the first add to cart), alsoBought', 'session' => 'guest-1', 'path' => '/checkout/offcanvas',
        'without' => [[], 'base'], 'with' => [['offcanvasCart' => $alsoBought], 'base'], 'marker' => 'data-mn-recommendation-placement="offcanvasCart"'],
    'cart-alsoBought-fallback' => ['what' => 'cart page, 10 products without co-purchase pairs: alsoBought falls back to ruleBased for all (10 resolve() calls)', 'session' => 'customer', 'cart' => $coldCartProductIds, 'path' => '/checkout/cart',
        'without' => [[], 'base'], 'with' => [['cart' => $alsoBought], 'base'], 'marker' => 'data-mn-recommendation-placement="cart"'],
    'cart-ruleBased-categoryOnly' => ['what' => 'diagnostic: cart page, 10 products, ruleBased with sameCategory only (no priceRange)', 'session' => 'customer', 'path' => '/checkout/cart',
        'without' => [[], 'base'], 'with' => [['cart' => $ruleBasedCategoryOnly], 'base'], 'marker' => 'data-mn-recommendation-placement="cart"'],
    'confirm-alsoBought' => ['what' => 'confirm page, 10 products, placement checkout = alsoBought', 'session' => 'customer', 'path' => '/checkout/confirm',
        'without' => [[], 'base'], 'with' => [['checkout' => $alsoBought], 'base'], 'marker' => 'data-mn-recommendation-placement="checkout"'],
    'confirm-ruleBased' => ['what' => 'confirm page, 10 products, placement checkout = ruleBased', 'session' => 'customer', 'path' => '/checkout/confirm',
        'without' => [[], 'base'], 'with' => [['checkout' => $ruleBased], 'base'], 'marker' => 'data-mn-recommendation-placement="checkout"'],
    'category-auto' => ['what' => 'category page, automatic recently-viewed block off/on', 'session' => 'guest', 'path' => '/navigation/' . $leafCategoryId, 'cookies' => $viewerCookies,
        'without' => [[], 'base'], 'with' => [['autoRecentlyViewed' => $recentlyViewed], 'base'], 'marker' => 'data-mn-recommendations-auto="autoRecentlyViewed"'],
    'pdp-auto' => ['what' => 'product page (layout without element), automatic recently-viewed block off/on', 'session' => 'guest', 'path' => $pdp, 'cookies' => $viewerCookies,
        'without' => [[], 'base'], 'with' => [['autoRecentlyViewed' => $recentlyViewed], 'base'], 'marker' => 'data-mn-recommendations-auto="autoRecentlyViewed"'],
    'widget-auto' => ['what' => 'widget request of the automatic block, 20 viewed products (baseline: same request without consent, 204)', 'session' => 'guest',
        'path' => $widgetQuery(['placement' => 'autoRecentlyViewed', 'setupId' => $recentlyViewed, 'productId' => $productId]),
        'cookies' => $viewerCookies, 'withoutCookies' => 'mn-recently-viewed-list=' . implode('_', $historyEntries),
        'without' => [['autoRecentlyViewed' => $recentlyViewed], 'base', 204], 'with' => [['autoRecentlyViewed' => $recentlyViewed], 'base'], 'marker' => $productMarker],
];
if ($only !== null) {
    $cases = array_intersect_key($cases, $only);
}
// product and category pages redirect to their SEO URL: measure that URL, not the redirect
foreach ($cases as $name => $case) {
    if (!str_starts_with($case['path'], '/detail/') && !str_starts_with($case['path'], '/navigation/')) {
        continue;
    }
    $response = $request($case['session'], $case['path']);
    if (in_array($response['status'], [301, 302], true) && preg_match('/^Location:\s*(\S+)/mi', $response['headers'], $location) === 1) {
        $target = parse_url($location[1]);
        $cases[$name]['path'] = ($target['path'] ?? '/') . (isset($target['query']) ? '?' . $target['query'] : '');
    }
}

/**
 * The profile of a request (APP_ENV=dev): SQL queries and their time, overall and of the plugin.
 *
 * @return array{queries: int, sqlMs: float, pluginQueries: int, pluginSqlMs: float, slowest: list<array{ms: float, sql: string}>, byTitle: array<string, int>}|null
 */
$readProfile = static function (string $headers) use ($root): ?array {
    if (preg_match('/^X-Debug-Token:\s*(\S+)/mi', $headers, $match) !== 1) {
        return null;
    }
    $token = $match[1];
    foreach (glob($root . '/var/cache/*/profiler', GLOB_ONLYDIR) ?: [] as $directory) {
        if (!is_file($directory . '/' . substr($token, -2, 2) . '/' . substr($token, -4, 2) . '/' . $token)) {
            continue;
        }
        $profile = (new FileProfilerStorage('file:' . $directory))->read($token);
        if ($profile === null || !$profile->hasCollector('app.connection_collector')) {
            return null;
        }
        $collector = $profile->getCollector('app.connection_collector');
        if (!method_exists($collector, 'getQueries')) {
            return null;
        }
        $queries = 0;
        $time = 0.0;
        $pluginQueries = 0;
        $pluginTime = 0.0;
        $slowest = [];
        $byTitle = [];
        foreach ($collector->getQueries() as $connectionQueries) {
            foreach ($connectionQueries as $query) {
                ++$queries;
                $ms = (float) ($query['executionMS'] ?? 0) * 1000;
                $time += $ms;
                $sql = (string) ($query['sql'] ?? '');
                // plugin queries: its tables, or DAL criteria titled mn-recommendations::… (SQL comment)
                if (str_contains($sql, 'mn-recommendations') || str_contains($sql, 'mn_recommendation')) {
                    ++$pluginQueries;
                    $pluginTime += $ms;
                }
                $slowest[] = ['ms' => round($ms, 2), 'sql' => substr((string) preg_replace('/\s+/', ' ', $sql), 0, 160)];
                // DAL queries start with "-- <criteria title>", plain SQL is grouped by its first table
                $title = preg_match('/^-- (\S+)/', $sql, $match) === 1
                    ? $match[1]
                    : (preg_match('/\b(?:FROM|INTO|UPDATE)\s+`?(\w+)/i', $sql, $match) === 1 ? 'sql:' . $match[1] : 'other');
                $byTitle[$title] = ($byTitle[$title] ?? 0) + 1;
            }
        }
        usort($slowest, static fn (array $a, array $b): int => $b['ms'] <=> $a['ms']);

        return [
            'queries' => $queries,
            'sqlMs' => round($time, 1),
            'pluginQueries' => $pluginQueries,
            'pluginSqlMs' => round($pluginTime, 1),
            'slowest' => array_slice($slowest, 0, 12),
            'byTitle' => $byTitle,
        ];
    }

    return null;
};

$results = [];
$customerCart = null;
try {
    foreach ($cases as $name => $case) {
        $log(sprintf('%s: %s', $name, $case['what']));
        if ($case['session'] === 'customer') {
            $cart = $case['cart'] ?? $cartProductIds;
            if ($cart !== $customerCart) {
                $fillCustomerCart($cart);
                $customerCart = $cart;
            }
        }
        $times = ['without' => [], 'with' => []];
        $profiles = [];
        $rendered = null;
        for ($round = 0; $round < $rounds; ++$round) {
            $variants = $round % 2 === 0 ? ['without', 'with'] : ['with', 'without'];
            foreach ($variants as $variant) {
                [$placements, $layout] = $case[$variant];
                $expectedStatus = $case[$variant][2] ?? 200;
                $apply($placements, $layout);
                $cookies = $variant === 'without' && isset($case['withoutCookies']) ? $case['withoutCookies'] : ($case['cookies'] ?? null);
                for ($i = -2; $i < $n + ($profile && $round === 0 ? 1 : 0); ++$i) {
                    $response = $request($case['session'], $case['path'], $cookies);
                    if ($response['status'] !== $expectedStatus) {
                        throw new RuntimeException(sprintf('%s/%s: status %d, expected %d', $name, $variant, $response['status'], $expectedStatus));
                    }
                    $hasMarker = str_contains($response['body'], $case['marker']);
                    if ($hasMarker !== ($variant === 'with')) {
                        $dump = sys_get_temp_dir() . '/mn-perf-failed-' . $name . '-' . $variant . '.html';
                        file_put_contents($dump, $response['headers'] . $response['body']);
                        throw new RuntimeException(sprintf('%s/%s: marker %s %s (response in %s)', $name, $variant, $case['marker'], $hasMarker ? 'present' : 'missing', $dump));
                    }
                    if ($variant === 'with') {
                        $rendered = substr_count($response['body'], $productMarker);
                    }
                    if ($i >= $n) {
                        $profiles[$variant] = $readProfile($response['headers']);
                    } elseif ($i >= 0) {
                        $times[$variant][] = $response['ttfb'];
                    }
                }
            }
        }
        $without = $median($times['without']);
        $with = $median($times['with']);
        $results[$name] = [
            'what' => $case['what'],
            'n' => count($times['with']),
            'medianWithoutMs' => round($without, 1),
            'medianWithMs' => round($with, 1),
            'deltaMs' => round($with - $without, 1),
            'pass' => $with - $without <= 100,
            'productsRendered' => $rendered,
            'profile' => $profiles,
        ];
        $log(sprintf('  without %.1f ms, with %.1f ms, delta %.1f ms, %d products rendered%s', $without, $with, $with - $without, (int) $rendered,
            $profiles !== [] ? sprintf(' | queries %d -> %d (plugin %d, %.1f ms SQL)', $profiles['without']['queries'] ?? 0, $profiles['with']['queries'] ?? 0, $profiles['with']['pluginQueries'] ?? 0, $profiles['with']['pluginSqlMs'] ?? 0) : ''));
    }
} finally {
    $restore();
}

$summary = [
    'environment' => $environment,
    'date' => date('c'),
    'n' => $n * $rounds,
    'productRows' => (int) $connection->fetchOne("SELECT COUNT(*) FROM product WHERE product_number LIKE 'MNPERF-P-%'"),
    'orders' => (int) $connection->fetchOne("SELECT COUNT(*) FROM `order` WHERE order_number LIKE 'MNPERF-O-%'"),
    'results' => $results,
];
echo PHP_EOL . sprintf("%-28s %10s %10s %10s %6s\n", 'case', 'without', 'with', 'delta', 'R28');
foreach ($results as $name => $result) {
    echo sprintf("%-28s %8.1fms %8.1fms %8.1fms %6s\n", $name, $result['medianWithoutMs'], $result['medianWithMs'], $result['deltaMs'], $result['pass'] ? 'pass' : 'FAIL');
}
if (isset($options['json'])) {
    file_put_contents($options['json'], json_encode($summary, JSON_PRETTY_PRINT));
}
exit(in_array(false, array_column($results, 'pass'), true) ? 1 : 0);
