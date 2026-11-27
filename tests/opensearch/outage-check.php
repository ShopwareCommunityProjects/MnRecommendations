<?php declare(strict_types=1);

/*
 * The shop side of tests/opensearch/outage-check.sh (FEAT-0009 R6). Runs inside the shop
 * container as the web server user; the host script calls its steps in order and keeps the
 * output on the Docker host. See tests/opensearch/README.md ("Outage check").
 *
 *   php tests/opensearch/outage-check.php <shop root> check
 *   php tests/opensearch/outage-check.php <shop root> prepare
 *   php tests/opensearch/outage-check.php <shop root> sessions
 *   php tests/opensearch/outage-check.php <shop root> request --phase=<before|during|after> --mode=<mode> [--max-time=30]
 *   php tests/opensearch/outage-check.php <shop root> summarize --mode=<mode> < <ndjson of the request steps>
 *   php tests/opensearch/outage-check.php <shop root> restore
 *
 * check      the 1,000-product perf seed exists (tests/perf/seed-catalogue.php seed), the shop
 *            lock directory exists (MN_SHOP_LOCK, default /tmp/mn-shop-lock) and no placement
 *            settings are set aside by an interrupted run. Exit 1 otherwise; changes nothing.
 * prepare    sets the placement settings of the perf sales channel aside (the key
 *            "placementSnapshot" of the perf state file, as tests/perf/measure.php does, so
 *            `seed-catalogue.php remove` restores them after a crash), points the placements
 *            cart, offcanvasCart and checkout to the setup "MNPERF ruleBased", sets the layouts of
 *            the perf product and its parent aside ("outageLayoutSnapshot") and gives both the
 *            layout with the fixed rule-based element. Through the
 *            DAL: run it while OpenSearch is healthy (the product write updates the index).
 * sessions   logs the perf customer in to the storefront and to the Store API and puts the 10
 *            cart products of the perf seed into both carts; resolves the product page's SEO URL.
 *            Cookie jar and context token stay in var/mn-outage-check (0700), never printed.
 * request    one request per surface, each capped at --max-time seconds (curl's --max-time,
 *            CURLOPT_TIMEOUT; a hang is recorded as timedOut: true instead of waiting for the web
 *            server). Surfaces: cart, offcanvasCart, confirm (logged-in customer, 10 products),
 *            product and productRepeat (guest, no cookies, the product page with the fixed
 *            rule-based element; productRepeat shows whether the first response was stored in the
 *            HTTP cache), storeApiCart (GET /store-api/mn-recommendations/placement/cart, the
 *            customer's context token). In mode "paused" during the outage productRepeat is left
 *            out: every timed-out request keeps one PHP-FPM worker until OpenSearch is unpaused.
 *            Prints one JSON line per request, then one line with the log entries written
 *            meanwhile (Shopware's elasticsearch CRITICAL entries, the plugin's warning).
 * summarize  turns the lines of all phases (stdin) into the JSON of one pass (stdout).
 * restore    restores the placement settings and the product's layouts (as they were, also none:
 *            key "outageLayoutSnapshot" of the perf state file), clears the HTTP cache's
 *            entries of this run (cache:clear:http is run by the host script) and deletes
 *            var/mn-outage-check. Through the DAL: run it after OpenSearch is back.
 *
 * Per phase (environment): APP_ENV, SHOPWARE_HTTP_CACHE_ENABLED, SHOPWARE_ES_ENABLED and
 * SHOPWARE_ES_THROW_EXCEPTION as PHP-FPM sees them (.env, .env.local) when the phase starts.
 * Per phase (logs): openSearchQueries (OpenSearch's query_total over all indices before and after
 * the phase; null when it doesn't answer within 3 s), elasticsearchCritical (entries in var/log/elasticsearch_*.log, Shopware's
 * OpenSearch channel: one per failed call), pluginWarnings (the plugin's warning, counted in the
 * file with most of them), byFile (both counts per file that has any; the same entry can be in
 * several files).
 *
 * Per request: surface, phase, path, status (0: no response), seconds (total), ttfbSeconds,
 * timedOut, curlError, markerPresent (the placement's or the element's marker), productIds (the
 * rule-based items of the setup "MNPERF ruleBased", in page order; Store API: products[].id),
 * cacheControl, age (null: no header), symfonyCache (X-Symfony-Cache), bytes.
 */

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Dotenv\Dotenv;

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

const MN_OUTAGE_STEPS = ['check', 'prepare', 'sessions', 'request', 'summarize', 'restore'];
const MN_OUTAGE_PHASES = ['before', 'during', 'after'];
const MN_OUTAGE_MODES = ['healthy', 'stopped', 'paused', 'database'];
const MN_OUTAGE_PLUGIN_WARNING = 'Rule-based recommendations: the candidate search through OpenSearch failed';

$root = $argv[1] ?? '';
$step = $argv[2] ?? '';
if ($root === '' || !is_file($root . '/vendor/autoload.php') || !in_array($step, MN_OUTAGE_STEPS, true)) {
    fwrite(STDERR, 'Usage: php tests/opensearch/outage-check.php <shop root> ' . implode('|', MN_OUTAGE_STEPS) . " [options]\n");
    exit(2);
}
$options = [];
foreach (array_slice($argv, 3) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $match) === 1) {
        $options[$match[1]] = $match[2] ?? '1';
    }
}

$classLoader = require $root . '/vendor/autoload.php';
// the variables PHP-FPM sees: .env, .env.local (the switch block, the database mode's line)
(new Dotenv())->usePutenv()->bootEnv($root . '/.env');

$log = static function (string $message): void {
    fwrite(STDERR, '[' . date('H:i:sO') . '] ' . $message . PHP_EOL);
};
$fail = static function (string $message) use ($log): never {
    $log('ERROR: ' . $message);
    exit(1);
};

$perfStateFile = $root . '/var/mn-recommendations-perf.json';
$workDir = $root . '/var/mn-outage-check';
$workStateFile = $workDir . '/state.json';

/** @return array<string, mixed> */
$readJson = static function (string $file) use ($fail): array {
    $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($decoded)) {
        $fail('Missing or invalid ' . $file);
    }

    return $decoded;
};
$writeJson = static function (string $file, array $data): void {
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    chmod($file, 0600);
};
$str = static fn (mixed $value): string => is_string($value) ? $value : throw new RuntimeException('Invalid state file.');

// the kernel only for the steps that write through the DAL or read the database
$kernelContainer = null;
$container = static function () use (&$kernelContainer, $classLoader): Symfony\Component\DependencyInjection\ContainerInterface {
    if ($kernelContainer === null) {
        $kernel = KernelFactory::create(environment: getenv('APP_ENV') ?: 'prod', debug: false, classLoader: $classLoader);
        assert($kernel instanceof Symfony\Component\HttpKernel\KernelInterface);
        $kernel->boot();
        $kernelContainer = $kernel->getContainer();
    }

    return $kernelContainer;
};
$connection = static function () use ($container): Connection {
    $connection = $container()->get(Connection::class);
    assert($connection instanceof Connection);

    return $connection;
};
$repository = static function (string $entity) use ($container): EntityRepository {
    $repository = $container()->get($entity . '.repository');
    assert($repository instanceof EntityRepository);

    return $repository;
};

// ------------------------------------------------------------------------------------- check
if ($step === 'check') {
    $lock = getenv('MN_SHOP_LOCK') ?: '/tmp/mn-shop-lock';
    if (!is_dir($lock)) {
        $fail('The shop lock ' . $lock . ' is not held.');
    }
    if (!is_file($perfStateFile)) {
        $fail('No perf seed: run php tests/perf/seed-catalogue.php <shop root> seed --products=1000 first (while OpenSearch is off).');
    }
    $perf = $readJson($perfStateFile);
    foreach (['salesChannelId', 'setupIds', 'layoutIds', 'productId', 'parentProductId', 'cartProductIds', 'customerEmail', 'customerPassword'] as $key) {
        if (!isset($perf[$key])) {
            $fail('The perf state file has no ' . $key . ': seed again.');
        }
    }
    $rows = (int) $connection()->fetchOne("SELECT COUNT(*) FROM product WHERE product_number LIKE 'MNPERF-P-%'");
    if ($rows < 1000) {
        $fail(sprintf('The perf seed has %d product rows; the outage check needs the 1,000-product seed.', $rows));
    }
    if (count(is_array($perf['cartProductIds']) ? $perf['cartProductIds'] : []) < 10) {
        $fail('The perf seed has fewer than 10 cart products.');
    }
    // before anything changes: placement settings set aside by an interrupted measure.php run
    // belong to that run (seed-catalogue.php remove restores them), never to this check
    if (isset($perf['placementSnapshot']) || isset($perf['outageLayoutSnapshot'])) {
        $fail('The perf state file holds placement settings or layouts set aside by an interrupted run (measure.php or an outage check): run `outage-check.sh recover` or `seed-catalogue.php remove` first.');
    }
    $log(sprintf('Perf seed: %d product rows.', $rows));
    exit(0);
}

// ----------------------------------------------------------------------------------- summarize
if ($step === 'summarize') {
    $mode = $options['mode'] ?? '';
    $pass = ['mode' => $mode, 'date' => date('c'), 'interrupted' => true, 'environment' => null, 'environmentByPhase' => [], 'results' => [], 'logs' => []];
    while (($line = fgets(STDIN)) !== false) {
        $record = json_decode(trim($line), true);
        if (!is_array($record)) {
            continue;
        }
        $kind = $record['kind'] ?? null;
        if ($kind === 'environment' && is_array($record['environment'] ?? null)) {
            $pass['environment'] ??= $record['environment'];
            $pass['environmentByPhase'][(string) ($record['environment']['phase'] ?? '?')] = $record['environment'];
        } elseif ($kind === 'result') {
            $pass['results'][] = $record['result'];
        } elseif ($kind === 'logs') {
            $pass['logs'][] = $record['logs'];
        }
    }
    // complete: every phase wrote its log line (written after its last request)
    $phases = array_column($pass['logs'], 'phase');
    $pass['interrupted'] = array_diff(MN_OUTAGE_PHASES, $phases) !== [];
    $pass['summary'] = array_map(static fn (array $result): string => sprintf(
        '%s %s: %s, %.2f s%s, %d products',
        $result['phase'], $result['surface'], $result['status'] === 0 ? 'no response' : (string) $result['status'], $result['seconds'],
        $result['timedOut'] ? ' (timed out)' : '', count($result['productIds']),
    ), $pass['results']);
    echo json_encode($pass, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    exit(0);
}

$perf = $readJson($perfStateFile);
$salesChannelId = $str($perf['salesChannelId']);
$setupIds = $perf['setupIds'];
$layoutIds = $perf['layoutIds'];
assert(is_array($setupIds) && is_array($layoutIds));
$ruleBased = $str($setupIds['ruleBased'] ?? null);
$productId = $str($perf['productId']);
$parentProductId = $str($perf['parentProductId']);
$placementNames = ['cart', 'offcanvasCart', 'checkout', 'autoRecentlyViewed'];
$context = Context::createCLIContext();

// ------------------------------------------------------------------------------------- prepare
if ($step === 'prepare') {
    if (isset($perf['placementSnapshot'])) {
        $fail('The perf state file already holds set-aside placement settings (an interrupted measure.php or outage check): run `outage-check.sh recover` or `seed-catalogue.php remove` first.');
    }
    if (!is_dir($workDir) && !mkdir($workDir, 0700) && !is_dir($workDir)) {
        $fail('Cannot create ' . $workDir);
    }
    $perf['placementSnapshot'] = array_map(static fn (array $row): array => [
        'id' => strtolower((string) $row['id']),
        'placement' => (string) $row['placement'],
        'salesChannelId' => strtolower((string) $row['sales_channel_id']),
        'setupId' => is_string($row['setup_id']) ? strtolower($row['setup_id']) : null,
        'active' => (bool) $row['active'],
    ], $connection()->fetchAllAssociative(
        'SELECT HEX(id) AS id, placement, HEX(sales_channel_id) AS sales_channel_id, HEX(setup_id) AS setup_id, active
         FROM mn_recommendation_placement_setting WHERE sales_channel_id = UNHEX(:sc)',
        ['sc' => $salesChannelId],
    ));
    // the layouts as they are (null: none), restored exactly by `restore`
    $perf['outageLayoutSnapshot'] = [];
    foreach ([$productId, $parentProductId] as $id) {
        $layoutId = $connection()->fetchOne('SELECT LOWER(HEX(cms_page_id)) FROM product WHERE id = UNHEX(:id) AND version_id = UNHEX(:version)', ['id' => $id, 'version' => Shopware\Core\Defaults::LIVE_VERSION]);
        $perf['outageLayoutSnapshot'][$id] = is_string($layoutId) && $layoutId !== '' ? $layoutId : null;
    }
    $writeJson($perfStateFile, $perf);
    $writeJson($workStateFile, ['prepared' => date('c')]);

    $connection()->executeStatement('DELETE FROM mn_recommendation_placement_setting WHERE sales_channel_id = UNHEX(:sc)', ['sc' => $salesChannelId]);
    $active = ['cart' => $ruleBased, 'offcanvasCart' => $ruleBased, 'checkout' => $ruleBased];
    $repository('mn_recommendation_placement_setting')->upsert(array_map(static fn (string $placement): array => [
        'id' => Uuid::fromStringToHex('mn-perf:placement:' . $placement),
        'placement' => $placement,
        'salesChannelId' => $salesChannelId,
        'setupId' => $active[$placement] ?? null,
        'active' => isset($active[$placement]),
    ], $placementNames), $context);
    $layout = $str($layoutIds['ruleBased'] ?? null);
    $repository('product')->update([
        ['id' => $productId, 'cmsPageId' => $layout],
        ['id' => $parentProductId, 'cmsPageId' => $layout],
    ], $context);
    $log(sprintf('Placements cart, offcanvasCart, checkout -> MNPERF ruleBased; product layout -> fixed ruleBased (%d placement row(s) set aside).', count($perf['placementSnapshot'])));
    exit(0);
}

// ------------------------------------------------------------------------------------- restore
if ($step === 'restore') {
    $snapshot = $perf['placementSnapshot'] ?? null;
    if (is_array($snapshot)) {
        $connection()->executeStatement('DELETE FROM mn_recommendation_placement_setting WHERE sales_channel_id = UNHEX(:sc)', ['sc' => $salesChannelId]);
        $rows = array_values(array_filter($snapshot, 'is_array'));
        if ($rows !== []) {
            $repository('mn_recommendation_placement_setting')->upsert($rows, $context);
        }
        $log(sprintf('Restored %d placement setting(s).', count($rows)));
    } else {
        $log('No placement settings set aside.');
    }
    $layouts = $perf['outageLayoutSnapshot'] ?? null;
    if (is_array($layouts)) {
        $repository('product')->update(array_map(
            static fn (string $id, mixed $layoutId): array => ['id' => $id, 'cmsPageId' => is_string($layoutId) ? $layoutId : null],
            array_map('strval', array_keys($layouts)),
            array_values($layouts),
        ), $context);
        $log('Restored the product layouts (' . implode(', ', array_map(static fn (mixed $layoutId): string => is_string($layoutId) ? $layoutId : 'none', array_values($layouts))) . ').');
    } else {
        $log('No product layouts set aside.');
    }
    // the customer's carts (storefront and Store API tokens)
    $connection()->executeStatement(
        'DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = (SELECT id FROM customer WHERE email = :email))',
        ['email' => $str($perf['customerEmail'])],
    );
    unset($perf['placementSnapshot'], $perf['outageLayoutSnapshot']);
    $writeJson($perfStateFile, $perf);
    foreach (glob($workDir . '/*') ?: [] as $file) {
        unlink($file);
    }
    if (is_dir($workDir)) {
        rmdir($workDir);
    }
    exit(0);
}

// ------------------------------------------------------------------------------- HTTP requests
$work = $readJson($workStateFile);
$baseUrl = rtrim($options['base-url'] ?? (getenv('MN_STOREFRONT_URL') ?: 'http://localhost'), '/');
$maxTime = max(1, (int) ($options['max-time'] ?? 30));
$jar = $workDir . '/customer-cookies.txt';
$accessKey = null;

/**
 * @param list<string> $headers
 *
 * @return array{status: int, seconds: float, ttfbSeconds: float, timedOut: bool, curlError: ?string, headers: string, body: string}
 */
$request = static function (string $path, ?string $cookieJar, ?string $post = null, array $headers = [], ?int $timeout = null) use ($baseUrl, $maxTime): array {
    $curl = curl_init($baseUrl . $path);
    if ($curl === false) {
        throw new RuntimeException('curl_init failed');
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        // curl --max-time: the whole request, connect included
        CURLOPT_TIMEOUT => $timeout ?? $maxTime,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($cookieJar !== null && $cookieJar !== '') {
        curl_setopt_array($curl, [CURLOPT_COOKIEFILE => $cookieJar, CURLOPT_COOKIEJAR => $cookieJar]);
    }
    if ($post !== null) {
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
    }
    $response = curl_exec($curl);
    $errno = curl_errno($curl);
    $headerSize = (int) curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $result = [
        'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'seconds' => round((int) curl_getinfo($curl, CURLINFO_TOTAL_TIME_T) / 1_000_000, 3),
        'ttfbSeconds' => round((int) curl_getinfo($curl, CURLINFO_STARTTRANSFER_TIME_T) / 1_000_000, 3),
        'timedOut' => $errno === CURLE_OPERATION_TIMEDOUT,
        'curlError' => $errno !== 0 ? curl_error($curl) : null,
        'headers' => is_string($response) ? substr($response, 0, $headerSize) : '',
        'body' => is_string($response) ? substr($response, $headerSize) : '',
    ];
    curl_close($curl);

    return $result;
};
$header = static function (string $headers, string $name): ?string {
    // the last value: after a 100 Continue or a redirect the final response's
    $count = preg_match_all('/^' . preg_quote($name, '/') . ':\s*(.*?)\s*$/mi', $headers, $matches);

    return $count > 0 ? $matches[1][$count - 1] : null;
};
$api = static function (string $path, ?string $token, ?string $body = null, ?int $timeout = null) use ($request, &$accessKey): array {
    return $request($path, null, $body, [
        'Accept: application/json',
        'Content-Type: application/json',
        'sw-access-key: ' . $accessKey,
        ...($token !== null ? ['sw-context-token: ' . $token] : []),
    ], $timeout);
};

// ------------------------------------------------------------------------------------ sessions
if ($step === 'sessions') {
    $cartProductIds = array_slice(array_values(array_map('strval', (array) $perf['cartProductIds'])), 0, 10);
    $customerEmail = $str($perf['customerEmail']);
    $customerPassword = $str($perf['customerPassword']);
    $accessKey = $str($connection()->fetchOne('SELECT access_key FROM sales_channel WHERE id = UNHEX(:id)', ['id' => $salesChannelId]));
    $customerId = $connection()->fetchOne('SELECT id FROM customer WHERE email = :email', ['email' => $customerEmail]);
    if (!is_string($customerId)) {
        $fail('The perf customer is missing: seed again.');
    }
    // generous caps here: the first requests after a cache clear compile the container and Twig
    $warm = 120;

    // storefront: login, then the 10 products (the add redirects; the cart isn't rendered)
    $connection()->executeStatement('DELETE FROM cart WHERE token IN (SELECT token FROM sales_channel_api_context WHERE customer_id = :id)', ['id' => $customerId]);
    @unlink($jar);
    $request('/', $jar, null, [], $warm);
    $login = $request('/account/login', $jar, http_build_query(['username' => $customerEmail, 'password' => $customerPassword]), [], $warm);
    $account = $request('/account', $jar, null, [], $warm);
    if ($account['status'] !== 200) {
        $fail(sprintf('Storefront login of the perf customer failed (login %d, /account %d).', $login['status'], $account['status']));
    }
    $add = ['redirectTo' => 'frontend.checkout.cart.page'];
    foreach ($cartProductIds as $id) {
        $add["lineItems[$id][id]"] = $id;
        $add["lineItems[$id][type]"] = 'product';
        $add["lineItems[$id][referencedId]"] = $id;
        $add["lineItems[$id][quantity]"] = '1';
    }
    $added = $request('/checkout/line-item/add', $jar, http_build_query($add), [], $warm);
    if (!in_array($added['status'], [200, 302], true)) {
        $fail('Adding the cart products failed (status ' . $added['status'] . ').');
    }

    // Store API: login (the response carries the customer's context token), the same 10 products
    $tokenOf = static function (array $response) use ($header, $fail): string {
        $token = $header($response['headers'], 'sw-context-token');
        if ($token === null || $token === '') {
            $fail('Store API response without sw-context-token (status ' . $response['status'] . ').');
        }

        return $token;
    };
    $token = $tokenOf($api('/store-api/context', null, null, $warm));
    $apiLogin = $api('/store-api/account/login', $token, json_encode(['email' => $customerEmail, 'password' => $customerPassword], JSON_THROW_ON_ERROR), $warm);
    if ($apiLogin['status'] !== 200) {
        $fail('Store API login of the perf customer failed (status ' . $apiLogin['status'] . ').');
    }
    $token = $tokenOf($apiLogin);
    $connection()->executeStatement('DELETE FROM cart WHERE token = :token', ['token' => $token]);
    $cart = $api('/store-api/checkout/cart/line-item', $token, json_encode(['items' => array_map(
        static fn (string $id): array => ['type' => 'product', 'referencedId' => $id, 'quantity' => 1],
        $cartProductIds,
    )], JSON_THROW_ON_ERROR), $warm);
    $decoded = json_decode($cart['body'], true);
    if ($cart['status'] !== 200 || !is_array($decoded) || count(is_array($decoded['lineItems'] ?? null) ? $decoded['lineItems'] : []) !== 10) {
        $fail('Filling the Store API cart failed (status ' . $cart['status'] . ').');
    }

    // the product page redirects to its SEO URL: request that URL (its Age header is the page's)
    $redirect = $request('/detail/' . $productId, null, null, [], $warm);
    $productPath = '/detail/' . $productId;
    $location = $header($redirect['headers'], 'Location');
    if (in_array($redirect['status'], [301, 302], true) && $location !== null) {
        $target = parse_url($location);
        $productPath = ($target['path'] ?? '/') . (isset($target['query']) ? '?' . $target['query'] : '');
    }

    $writeJson($workStateFile, [...$work, 'accessKey' => $accessKey, 'token' => $token, 'productPath' => $productPath, 'sessions' => date('c')]);
    $log(sprintf('Storefront and Store API sessions of the perf customer with %d products; product page %s.', count($cartProductIds), $productPath));
    exit(0);
}

// ------------------------------------------------------------------------------------- request
$phase = $options['phase'] ?? '';
$mode = $options['mode'] ?? '';
if (!in_array($phase, MN_OUTAGE_PHASES, true) || !in_array($mode, MN_OUTAGE_MODES, true)) {
    $fail('request needs --phase=' . implode('|', MN_OUTAGE_PHASES) . ' and --mode=' . implode('|', MN_OUTAGE_MODES));
}
$accessKey = $str($work['accessKey'] ?? null);
$token = $str($work['token'] ?? null);
$productPath = $str($work['productPath'] ?? null);

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    flush();
};

// log entries written during this phase: the size of every log file now, the appended part later
$logSizes = [];
foreach (glob($root . '/var/log/*.log') ?: [] as $file) {
    $logSizes[$file] = (int) filesize($file);
}
clearstatcache();

// OpenSearch's own count of search queries (all indices); null when it doesn't answer in 3 s
$openSearchQueries = static function (): ?int {
    $url = getenv('OPENSEARCH_URL');
    if (!is_string($url) || $url === '') {
        return null;
    }
    $curl = curl_init(rtrim(explode(',', $url)[0], '/') . '/_stats/search');
    if ($curl === false) {
        return null;
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
    $body = curl_exec($curl);
    curl_close($curl);
    $decoded = is_string($body) ? json_decode($body, true) : null;
    $total = is_array($decoded) ? ($decoded['_all']['total']['search']['query_total'] ?? null) : null;

    return is_int($total) ? $total : null;
};
$queriesBefore = $openSearchQueries();

$emit(['kind' => 'environment', 'environment' => [
    'phase' => $phase,
    // as PHP-FPM sees them: .env and .env.local
    'APP_ENV' => getenv('APP_ENV') ?: null,
    'SHOPWARE_HTTP_CACHE_ENABLED' => getenv('SHOPWARE_HTTP_CACHE_ENABLED') === false ? null : (string) getenv('SHOPWARE_HTTP_CACHE_ENABLED'),
    'SHOPWARE_ES_ENABLED' => getenv('SHOPWARE_ES_ENABLED') === false ? null : (string) getenv('SHOPWARE_ES_ENABLED'),
    'SHOPWARE_ES_THROW_EXCEPTION' => getenv('SHOPWARE_ES_THROW_EXCEPTION') === false ? null : (string) getenv('SHOPWARE_ES_THROW_EXCEPTION'),
    'maxTimeSeconds' => $maxTime,
    'baseUrl' => $baseUrl,
    'productPath' => $productPath,
    'ruleBasedSetupId' => $ruleBased,
]]);

/**
 * The rule-based items of the setup "MNPERF ruleBased" in page order (the attributes of
 * recommendations.html.twig, as SurfacesTest::items() reads them).
 *
 * @return list<string>
 */
$htmlProductIds = static function (string $html) use ($ruleBased): array {
    preg_match_all(
        '/data-mn-recommendation-setup="([0-9a-f]{32})"\s+data-mn-recommendation-placement="[^"]*"\s+data-mn-recommendation-type="([^"]*)"\s+data-mn-recommendation-product="([0-9a-f]{32})"/',
        $html,
        $matches,
        PREG_SET_ORDER,
    );
    if ($matches === [] && str_contains($html, 'data-mn-recommendation-product=')) {
        throw new RuntimeException('Recommendation items are in the page, but the attribute pattern no longer matches recommendations.html.twig: update outage-check.php.');
    }

    return array_values(array_map(static fn (array $match): string => $match[3], array_filter($matches, static fn (array $match): bool => $match[1] === $ruleBased && $match[2] === 'ruleBased')));
};

$surfaces = [
    'cart' => ['path' => '/checkout/cart', 'jar' => $jar, 'headers' => [], 'marker' => 'data-mn-recommendation-placement="cart"'],
    'offcanvasCart' => ['path' => '/checkout/offcanvas', 'jar' => $jar, 'headers' => ['X-Requested-With: XMLHttpRequest'], 'marker' => 'data-mn-recommendation-placement="offcanvasCart"'],
    'confirm' => ['path' => '/checkout/confirm', 'jar' => $jar, 'headers' => [], 'marker' => 'data-mn-recommendation-placement="checkout"'],
    // a guest without cookies, like a first visitor (the HTTP cache serves it)
    'product' => ['path' => $productPath, 'jar' => null, 'headers' => [], 'marker' => 'data-mn-recommendation-setup="' . $ruleBased . '"'],
    'productRepeat' => ['path' => $productPath, 'jar' => null, 'headers' => [], 'marker' => 'data-mn-recommendation-setup="' . $ruleBased . '"'],
    'storeApiCart' => ['path' => '/store-api/mn-recommendations/placement/cart', 'jar' => null, 'headers' => [], 'marker' => null],
];
if ($mode === 'paused' && $phase === 'during') {
    // each timed-out request holds a PHP-FPM worker until the unpause (5 in dockware's pool)
    unset($surfaces['productRepeat']);
}

foreach ($surfaces as $surface => $definition) {
    $response = $definition['marker'] === null
        ? $api($definition['path'], $token)
        : $request($definition['path'], $definition['jar'], null, $definition['headers']);
    $productIds = [];
    $markerPresent = false;
    if ($definition['marker'] === null) {
        $decoded = json_decode($response['body'], true);
        if (is_array($decoded) && ($decoded['apiAlias'] ?? null) === 'mn_recommendations_recommendation') {
            $markerPresent = true;
            foreach (is_array($decoded['products'] ?? null) ? $decoded['products'] : [] as $product) {
                if (is_array($product) && is_string($product['id'] ?? null)) {
                    $productIds[] = $product['id'];
                }
            }
        }
    } else {
        $markerPresent = str_contains($response['body'], $definition['marker']);
        $productIds = $htmlProductIds($response['body']);
    }
    $age = $header($response['headers'], 'Age');
    $emit(['kind' => 'result', 'result' => [
        'phase' => $phase,
        'surface' => $surface,
        'path' => $definition['path'],
        'status' => $response['status'],
        'seconds' => $response['seconds'],
        'ttfbSeconds' => $response['ttfbSeconds'],
        'timedOut' => $response['timedOut'],
        'curlError' => $response['curlError'],
        'markerPresent' => $markerPresent,
        'productIds' => $productIds,
        'cacheControl' => $header($response['headers'], 'Cache-Control'),
        'age' => $age === null ? null : (int) $age,
        'symfonyCache' => $header($response['headers'], 'X-Symfony-Cache'),
        'bytes' => strlen($response['body']),
        'at' => date('c'),
    ]]);
    $log(sprintf('%s %s: %s in %.2f s%s, %d products, Cache-Control %s, Age %s', $phase, $surface,
        $response['status'] === 0 ? 'no response' : (string) $response['status'], $response['seconds'], $response['timedOut'] ? ' (timed out)' : '',
        count($productIds), $header($response['headers'], 'Cache-Control') ?? '-', $age ?? '-'));
}

clearstatcache();
// the same entry can be in several files (prod: elasticsearch_prod-<date>.log and prod-<date>.log)
$critical = 0;
$warnings = 0;
$byFile = [];
foreach (glob($root . '/var/log/*.log') ?: [] as $file) {
    $from = $logSizes[$file] ?? 0;
    $size = (int) filesize($file);
    if ($size <= $from) {
        continue;
    }
    $handle = fopen($file, 'rb');
    if ($handle === false) {
        continue;
    }
    fseek($handle, $from);
    $counts = ['elasticsearchCritical' => 0, 'pluginWarnings' => 0];
    while (($line = fgets($handle)) !== false) {
        if (str_contains($line, 'elasticsearch.CRITICAL')) {
            ++$counts['elasticsearchCritical'];
        }
        if (str_contains($line, MN_OUTAGE_PLUGIN_WARNING)) {
            ++$counts['pluginWarnings'];
        }
    }
    fclose($handle);
    if (array_sum($counts) > 0) {
        $byFile[basename($file)] = $counts;
    }
    // Shopware's own OpenSearch channel file: one entry per failed call
    if (str_starts_with(basename($file), 'elasticsearch_')) {
        $critical += $counts['elasticsearchCritical'];
    }
    // the plugin's warning: in the main log of the environment (dev.log, <env>-<date>.log)
    $warnings = max($warnings, $counts['pluginWarnings']);
}
$queriesAfter = $openSearchQueries();
$emit(['kind' => 'logs', 'logs' => [
    'phase' => $phase,
    'elasticsearchCritical' => $critical,
    'pluginWarnings' => $warnings,
    'byFile' => $byFile,
    'openSearchQueries' => $queriesBefore !== null && $queriesAfter !== null ? $queriesAfter - $queriesBefore : null,
]]);
$log(sprintf('%s: %d elasticsearch.CRITICAL entries, %d plugin warnings in var/log; OpenSearch search queries: %s.', $phase, $critical, $warnings,
    $queriesBefore !== null && $queriesAfter !== null ? (string) ($queriesAfter - $queriesBefore) : 'unknown (no answer)'));
exit(0);
