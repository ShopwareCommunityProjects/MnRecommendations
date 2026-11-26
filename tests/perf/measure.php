<?php declare(strict_types=1);

/*
 * Measures R28/R29 on the data of tests/perf/seed-catalogue.php (see tests/perf/README.md).
 * Run it inside the shop's container, as the web server user, after the seed:
 *
 *   php tests/perf/measure.php <shop root> pages [--n=10] [--rounds=3] [--base-url=http://localhost]
 *                                         [--only=<case>,<case>] [--profile] [--json=<file>]
 *   php tests/perf/measure.php <shop root> indexer [--runs=3]
 *   php tests/perf/measure.php <shop root> statistics [--runs=5] [--json=<file>]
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
 *   profiler: number of SQL queries, their time, and those of the plugin. candidateQueries is the
 *   number of SQL queries titled RuleBasedType::CANDIDATES_TITLE (with the DAL's "::search-ids"
 *   suffix; the rule-based candidate
 *   searches; FEAT-0009 R7: 0 while OpenSearch serves them, one per source product on MySQL).
 *   The JSON (and the first lines of the output) also record the search engine setup:
 *   SHOPWARE_ES_ENABLED, SHOPWARE_ES_THROW_EXCEPTION, the OpenSearch version and the CPU count.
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
 *
 * pages, FEAT-0004 (R22): pdp-tracking, order-tracking and track-beacon switch the setting
 *   "Count recommendation statistics" (MnRecommendations.config.trackingEnabled) for the perf
 *   sales channel between rounds instead of a placement; its sales-channel value is set aside
 *   first (also into the state file) and restored at the end. order-tracking places a real order
 *   per request (customer with 10 products, cart refilled before each request, a 10-entry origin
 *   cookie and consent) and checks the attributed origin rows of each order (10 with, 0 without);
 *   `seed-catalogue.php remove` deletes those orders. track-beacon is informational (no limit).
 *
 * pages, FEAT-0008 (R17): api-cart-placement, api-setup, api-assigned, api-order and api-events
 *   send Store API requests (JSON, the perf sales channel's access key, a context token) and
 *   check each JSON response or 204. api-cart-placement switches the cart placement (logged-in
 *   customer, 10 products in the token's cart); api-setup and api-assigned switch the setup
 *   "MNPERF ruleBased" inactive ("without": the same request returning no recommendations) and
 *   active; api-order places a Store API order per request (cart refilled and 10 session origins
 *   written before each request, statistics consent on the token) with counting off/on;
 *   api-events sends a report of 10 clicks with counting off/on, its flood counter reset before
 *   each request (R17: a report adds at most 10 ms over the same report with counting off).
 *   Every case is judged by its delta; the 10 ms limits have a stated tolerance of 5 ms.
 *   At the end the setup is active again and the session rows of the tokens used are deleted.
 *
 * statistics (FEAT-0004, needs `seed-catalogue.php seed-statistics`): first runs the nightly
 *   rollup of the monthly totals (PurgeStatisticsTaskHandler::rollUp(), timed; then once more,
 *   which must rebuild nothing), then times the Admin API's reader (StatisticsReader::read()
 *   plus currency() and json_encode() of the response) for every filter: period 7, 30, 90 days
 *   and the full 13 months, all sales channels and one, all setups and one, series split
 *   none/setup/placement; --runs measured calls per filter after one cold call; peak memory per
 *   call (memory_reset_peak_usage()). Every filter's response is compared with the response read
 *   from the daily totals only (the rollup markers deleted inside a transaction that is rolled
 *   back); a difference fails the run (exit 1). Informational: the 90-day and 13-month filters
 *   of all sales channels before any rollup (daily totals only) and with the last finished month
 *   not rolled up yet (its first day). Also the setup summary and an order's origins, and
 *   EXPLAIN / EXPLAIN ANALYZE of the reader's SQL for "all sales channels, no setup filter,
 *   13 months" and "90 days, split placement" (captured through a DBAL logging middleware, so
 *   the explained statements are exactly the reader's). --no-rollup skips the rollup (measures
 *   the reader on whatever monthly totals exist).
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
if ($root === '' || !is_file($root . '/vendor/autoload.php') || !in_array($mode, ['pages', 'indexer', 'statistics', 'control-build'], true)) {
    fwrite(STDERR, "Usage: php tests/perf/measure.php <shop root> pages|indexer|statistics [options]\n");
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

// ============================================================================================ statistics
if ($mode === 'statistics') {
    $statistics = $state['statistics'] ?? null;
    if (!is_array($statistics) || !isset($statistics['setupIds'], $statistics['salesChannelIds'])) {
        fwrite(STDERR, "No statistics data: run tests/perf/seed-catalogue.php <shop root> seed-statistics first.\n");
        exit(1);
    }
    $runs = max(1, (int) ($options['runs'] ?? 5));
    $reader = $container->get(Mn\Recommendations\Tracking\StatisticsReader::class);
    assert($reader instanceof Mn\Recommendations\Tracking\StatisticsReader);
    $statSetupIds = $strList($statistics['setupIds']);
    $oneSetup = $statSetupIds[0];

    $today = Mn\Recommendations\Tracking\StatisticsReader::today();
    $todayDay = $today->format('Y-m-d');
    $earliest = Mn\Recommendations\Tracking\TrackingConventions::retentionCutoff($today);
    $periods = [
        '7 days' => $today->modify('-6 days')->format('Y-m-d'),
        '30 days' => $today->modify('-29 days')->format('Y-m-d'),
        '90 days' => $today->modify('-89 days')->format('Y-m-d'),
        '13 months' => $earliest,
    ];
    $volume = [
        'dailyStatRows' => (int) $connection->fetchOne('SELECT COUNT(*) FROM mn_recommendation_daily_stat'),
        'dailyStatRowsInPeriod13Months' => (int) $connection->fetchOne('SELECT COUNT(*) FROM mn_recommendation_daily_stat WHERE day >= :from', ['from' => $earliest]),
        'originRows' => (int) $connection->fetchOne('SELECT COUNT(*) FROM mn_recommendation_order_line_origin'),
        'attributedOrders' => (int) $connection->fetchOne('SELECT COUNT(DISTINCT order_id) FROM mn_recommendation_order_line_origin'),
        'orders' => (int) $connection->fetchOne("SELECT COUNT(*) FROM `order` WHERE order_number LIKE 'MNPERF-O-%'"),
        'salesChannelsWithRows' => (int) $connection->fetchOne('SELECT COUNT(DISTINCT sales_channel_id) FROM mn_recommendation_daily_stat'),
        'setupsWithRows' => (int) $connection->fetchOne('SELECT COUNT(DISTINCT setup_id) FROM mn_recommendation_daily_stat'),
    ];
    $log('Volume: ' . json_encode($volume));

    /**
     * One call as the Admin API makes it: read(), currency(), the JSON response body.
     *
     * @return array{ms: float, peakMb: float, bytes: int}
     */
    $timed = static function (callable $call): array {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $started = hrtime(true);
        $body = json_encode($call(), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $ms = (hrtime(true) - $started) / 1e6;

        return ['ms' => $ms, 'peakMb' => (memory_get_peak_usage() - $before) / 1048576, 'bytes' => strlen($body)];
    };
    $measure = static function (callable $call) use ($timed, $runs, $median): array {
        $cold = $timed($call);
        $times = [];
        $peak = $cold['peakMb'];
        for ($i = 0; $i < $runs; ++$i) {
            $result = $timed($call);
            $times[] = $result['ms'];
            $peak = max($peak, $result['peakMb']);
        }

        return ['firstMs' => round($cold['ms'], 1), 'medianMs' => round($median($times), 1), 'maxMs' => round(max([0.0, ...$times]), 1), 'peakMb' => round($peak, 1), 'responseKb' => round($cold['bytes'] / 1024, 1)];
    };

    // the nightly rollup of the monthly totals (FEAT-0004 T10b)
    $handler = $container->get(Mn\Recommendations\Tracking\PurgeStatisticsTaskHandler::class);
    assert($handler instanceof Mn\Recommendations\Tracking\PurgeStatisticsTaskHandler);
    $rollup = null;
    if (!isset($options['no-rollup'])) {
        $started = hrtime(true);
        $rebuilt = $handler->rollUp($today);
        $firstMs = (hrtime(true) - $started) / 1e6;
        $started = hrtime(true);
        $rebuiltAgain = $handler->rollUp($today);
        $againMs = (hrtime(true) - $started) / 1e6;
        $rollup = ['rebuilt' => $rebuilt, 'ms' => round($firstMs), 'rebuiltAgain' => $rebuiltAgain, 'againMs' => round($againMs),
            'monthlyRows' => (int) $connection->fetchOne('SELECT COUNT(*) FROM mn_recommendation_monthly_stat'),
            'markers' => (int) $connection->fetchOne('SELECT COUNT(*) FROM mn_recommendation_monthly_rollup')];
        $log(sprintf('Rollup: %d month/channel combinations in %.0f ms (%d monthly rows, %d markers); again: %d rebuilt in %.0f ms',
            $rebuilt, $firstMs, $rollup['monthlyRows'], $rollup['markers'], $rebuiltAgain, $againMs));
        if ($rebuiltAgain !== 0) {
            fwrite(STDERR, "The second rollup rebuilt combinations: not idempotent.\n");
            exit(1);
        }
    }

    /** The reader's response with the markers of the given months deleted (all if null), in a rolled-back transaction. */
    $withoutMarkers = static function (callable $call, ?string $fromMonth = null) use ($connection): mixed {
        $connection->beginTransaction();
        try {
            $connection->executeStatement('DELETE FROM mn_recommendation_monthly_rollup' . ($fromMonth === null ? '' : ' WHERE month >= :month'), $fromMonth === null ? [] : ['month' => $fromMonth]);

            return $call();
        } finally {
            $connection->rollBack();
        }
    };

    $results = [];
    $different = [];
    foreach ($periods as $periodName => $from) {
        foreach (['all channels' => null, 'one channel' => $salesChannelId] as $channelName => $channel) {
            foreach (['all setups' => null, 'one setup' => $oneSetup] as $setupName => $setup) {
                foreach (['none', 'setup', 'placement'] as $split) {
                    $name = sprintf('%s, %s, %s, split %s', $periodName, $channelName, $setupName, $split);
                    $result = $measure(static fn (): array => [
                        ...$reader->read($channel, $setup, $from, $todayDay, 'impressions', $split),
                        'currency' => $reader->currency(),
                    ]);
                    $read = static fn (): array => $reader->read($channel, $setup, $from, $todayDay, 'impressions', $split);
                    $identical = $read() === $withoutMarkers($read);
                    if (!$identical) {
                        $different[] = $name;
                    }
                    $results[] = ['period' => $periodName, 'channel' => $channelName, 'setup' => $setupName, 'split' => $split, ...$result, 'identicalToDailyOnly' => $identical];
                    $log(sprintf('%-58s first %7.1f ms, median %7.1f ms, max %7.1f ms, peak %6.1f MB, %7.1f KB%s',
                        $name, $result['firstMs'], $result['medianMs'], $result['maxMs'], $result['peakMb'], $result['responseKb'], $identical ? '' : ', DIFFERENT from daily only'));
                }
            }
        }
    }
    // informational: before any rollup, and on the first day of a month (the finished month not rolled up yet)
    $lastFinished = $today->modify('first day of last month')->format('Y-m-d');
    $beforeRollup = [];
    foreach (['90 days' => $periods['90 days'], '13 months' => $periods['13 months']] as $periodName => $from) {
        foreach (['none', 'setup', 'placement'] as $split) {
            $call = static fn (): array => [...$reader->read(null, null, $from, $todayDay, 'impressions', $split), 'currency' => $reader->currency()];
            foreach (['no monthly totals' => null, 'last finished month not rolled up' => $lastFinished] as $stateName => $fromMonth) {
                $result = $withoutMarkers(static fn (): array => $measure($call), $fromMonth);
                $beforeRollup[] = ['period' => $periodName, 'split' => $split, 'state' => $stateName, ...$result];
                $log(sprintf('%-58s median %7.1f ms', sprintf('%s, all channels, all setups, split %s, %s', $periodName, $split, $stateName), $result['medianMs']));
            }
        }
    }

    $summary = $measure(static fn (): array => $reader->setupSummary($oneSetup));
    $log(sprintf('setup summary (30 days, all channels): median %.1f ms, peak %.1f MB', $summary['medianMs'], $summary['peakMb']));
    $originOrder = $connection->fetchOne('SELECT LOWER(HEX(order_id)) FROM mn_recommendation_order_line_origin LIMIT 1');
    $orderOrigins = is_string($originOrder) ? $measure(static fn (): array => $reader->orderOrigins($originOrder)) : null;
    if ($orderOrigins !== null) {
        $log(sprintf('order origins: median %.1f ms', $orderOrigins['medianMs']));
    }

    // the reader's own SQL for "all sales channels, no setup filter, 13 months, split setup", captured and explained
    $sqlLogger = new class extends Psr\Log\AbstractLogger {
        /** @var list<array<string, mixed>> */
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            if (isset($context['sql'])) {
                $this->records[] = $context;
            }
        }
    };
    $configuration = new Doctrine\DBAL\Configuration();
    $configuration->setMiddlewares([new Doctrine\DBAL\Logging\Middleware($sqlLogger)]);
    $loggedConnection = Doctrine\DBAL\DriverManager::getConnection($connection->getParams(), $configuration);
    $loggedReader = new Mn\Recommendations\Tracking\StatisticsReader($loggedConnection);
    $loggedReader->read(null, null, $earliest, $todayDay, 'impressions', 'setup');
    $loggedReader->read(null, null, $periods['90 days'], $todayDay, 'impressions', 'placement');
    $explained = [];
    foreach ($sqlLogger->records as $record) {
        $sql = (string) $record['sql'];
        $what = str_contains($sql, 'mn_recommendation_order_line_origin') && str_contains($sql, 'state_machine_state') ? 'origins'
            : (str_contains($sql, 'mn_recommendation_daily_stat') ? 'daily totals'
            : (str_contains($sql, 'FROM `mn_recommendation_monthly_stat`') ? 'monthly totals' : null));
        if ($what === null) {
            continue;
        }
        $params = array_values(is_array($record['params'] ?? null) ? $record['params'] : []);
        $types = array_values(is_array($record['types'] ?? null) ? $record['types'] : []);
        $explained[] = [
            'what' => $what,
            'sql' => preg_replace('/\s+/', ' ', $sql),
            'explain' => $connection->fetchAllAssociative('EXPLAIN ' . $sql, $params, $types),
            'tree' => (string) $connection->fetchOne('EXPLAIN FORMAT=TREE ' . $sql, $params, $types),
            'analyze' => (string) $connection->fetchOne('EXPLAIN ANALYZE ' . $sql, $params, $types),
        ];
    }
    foreach ($explained as $entry) {
        echo PHP_EOL . '--- EXPLAIN (' . $entry['what'] . '): ' . $entry['sql'] . PHP_EOL;
        foreach ($entry['explain'] as $row) {
            echo sprintf("  %-8s type=%-7s key=%-22s rows=%-9s filtered=%-6s extra=%s\n", $row['table'], $row['type'] ?? '', $row['key'] ?? 'NULL', $row['rows'] ?? '', $row['filtered'] ?? '', $row['Extra'] ?? '');
        }
        echo $entry['analyze'] . PHP_EOL;
    }

    $out = ['environment' => $environment, 'date' => date('c'), 'runs' => $runs, 'volume' => $volume, 'rollup' => $rollup, 'results' => $results,
        'beforeRollup' => $beforeRollup, 'setupSummary' => $summary, 'orderOrigins' => $orderOrigins, 'explain' => $explained];
    if (isset($options['json'])) {
        file_put_contents($options['json'], json_encode($out, JSON_PRETTY_PRINT));
    }
    $slowest = max(array_column($results, 'medianMs'));
    $log(sprintf('Slowest filter (median): %.1f ms', $slowest));
    if ($different !== []) {
        $log('DIFFERENT from the daily totals only: ' . implode('; ', $different));
        exit(1);
    }
    $log('Every filter is identical to the response from the daily totals only.');
    exit(0);
}

// ============================================================================================ pages
// FEAT-0009: the search engine setup the numbers were measured with
$candidatesTitle = defined(Mn\Recommendations\Type\RuleBased\RuleBasedType::class . '::CANDIDATES_TITLE')
    ? (string) constant(Mn\Recommendations\Type\RuleBased\RuleBasedType::class . '::CANDIDATES_TITLE')
    : 'mn-recommendations::rule-based::candidates'; // plugin before 0.6.0
$cpuCount = static function (): ?int {
    $cpuinfo = @file_get_contents('/proc/cpuinfo');
    if (is_string($cpuinfo) && preg_match_all('/^processor\s*:/m', $cpuinfo) > 0) {
        return (int) preg_match_all('/^processor\s*:/m', $cpuinfo);
    }
    $nproc = @shell_exec('nproc 2>/dev/null') ?: @shell_exec('sysctl -n hw.ncpu 2>/dev/null');

    return is_string($nproc) && trim($nproc) !== '' ? (int) trim($nproc) : null;
};
$searchSetup = [
    'SHOPWARE_ES_ENABLED' => getenv('SHOPWARE_ES_ENABLED') === false ? null : (string) getenv('SHOPWARE_ES_ENABLED'),
    'SHOPWARE_ES_THROW_EXCEPTION' => getenv('SHOPWARE_ES_THROW_EXCEPTION') === false ? null : (string) getenv('SHOPWARE_ES_THROW_EXCEPTION'),
    'openSearchVersion' => null,
    'cpus' => $cpuCount(),
];
if (filter_var(getenv('SHOPWARE_ES_ENABLED') ?: '0', FILTER_VALIDATE_BOOL) && $container->has('OpenSearch\Client')) {
    try {
        $client = $container->get('OpenSearch\Client');
        $info = is_object($client) && method_exists($client, 'info') ? $client->info() : null;
        $searchSetup['openSearchVersion'] = is_array($info) && is_array($info['version'] ?? null) ? (string) ($info['version']['number'] ?? '') : null;
    } catch (Throwable $e) {
        $searchSetup['openSearchVersion'] = 'unreachable: ' . $e->getMessage();
    }
}
$log(sprintf('Search engine: SHOPWARE_ES_ENABLED=%s, SHOPWARE_ES_THROW_EXCEPTION=%s, OpenSearch %s; %s CPUs',
    $searchSetup['SHOPWARE_ES_ENABLED'] ?? '(unset)', $searchSetup['SHOPWARE_ES_THROW_EXCEPTION'] ?? '(unset)', $searchSetup['openSearchVersion'] ?? '-', $searchSetup['cpus'] ?? '?'));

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
 * @param array<string, string>|string|null $post form fields, or a raw body
 * @param list<string> $headers additional request headers
 *
 * @return array{status: int, ttfb: float, body: string, headers: string}
 */
$request = static function (string $session, string $path, ?string $cookies = null, array|string|null $post = null, array $headers = []) use ($baseUrl, $cookieDir): array {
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
        CURLOPT_HTTPHEADER => [...(str_starts_with($path, '/widgets/') || str_contains($path, 'offcanvas') ? ['X-Requested-With: XMLHttpRequest'] : []), ...$headers],
    ]);
    if ($cookies !== null && $cookies !== '') {
        curl_setopt($curl, CURLOPT_COOKIE, $cookies);
    }
    if ($post !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, is_string($post) ? $post : http_build_query($post));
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
// FEAT-0004: the sales channel's value of "Count recommendation statistics", set aside like the placements
$systemConfig = $container->get(Shopware\Core\System\SystemConfig\SystemConfigService::class);
assert($systemConfig instanceof Shopware\Core\System\SystemConfig\SystemConfigService);
$trackingKey = Mn\Recommendations\Tracking\TrackingConventions::CONFIG_KEY;
if (!isset($state['trackingSnapshot'])) {
    $raw = $connection->fetchOne(
        'SELECT configuration_value FROM system_config WHERE configuration_key = :key AND sales_channel_id = UNHEX(:sc)',
        ['key' => $trackingKey, 'sc' => $salesChannelId],
    );
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $state['trackingSnapshot'] = ['exists' => is_string($raw), 'value' => is_array($decoded) ? ($decoded['_value'] ?? null) : null];
    $saveState($state);
}
$current = ['placements' => null, 'layout' => null, 'tracking' => null];
/**
 * @param array<string, string> $placements placement => setup id (others off)
 * @param bool|null $tracking the sales channel's tracking setting (null: leave as it is)
 */
$apply = static function (array $placements, string $layout, ?bool $tracking = null) use (&$current, $placementNames, $placementRepository, $productRepository, $connection, $salesChannelId, $layoutIds, $productId, $parentProductId, $context, $systemConfig, $trackingKey): void {
    if ($tracking !== null && $current['tracking'] !== $tracking) {
        $systemConfig->set($trackingKey, $tracking, $salesChannelId);
        $current['tracking'] = $tracking;
    }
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
$restore = static function () use ($connection, $salesChannelId, $placementRepository, $productRepository, $productId, $parentProductId, $layoutIds, &$state, $saveState, $context, $log, $systemConfig, $trackingKey): void {
    $tracking = $state['trackingSnapshot'] ?? null;
    if (is_array($tracking)) {
        // a missing value is deleted again (set(null)), so the value for all sales channels applies as before
        $systemConfig->set($trackingKey, $tracking['exists'] ? $tracking['value'] : null, $salesChannelId);
        unset($state['trackingSnapshot']);
        $log(sprintf('Restored the sales channel\'s tracking setting (%s).', $tracking['exists'] ? json_encode($tracking['value']) : 'not set'));
    }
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

// FEAT-0004 (R22): the same requests with "Count recommendation statistics" off and on ('tracking' => true)
$originTable = Mn\Recommendations\Tracking\TrackingConventions::TABLE_ORDER_LINE_ORIGIN;
// the cart's 10 products, clicked in the cart placement of the ruleBased setup, newest first; with consent (7-day window)
$originCookies = static function () use ($cartProductIds, $ruleBased): string {
    $now = time();
    $entries = [];
    foreach ($cartProductIds as $i => $id) {
        $entries[] = $id . '.' . $ruleBased . '.cart.-.' . base_convert((string) ($now - 60 * ($i + 1)), 10, 36);
    }

    return 'mn-recommendation-statistics=1; mn-recommendation-origins=1~' . base_convert((string) $now, 10, 36) . '~' . implode('_', $entries);
};
$beaconEvents = [];
foreach ([[$ruleBased, 'mn-recommendations', 'product'], [$alsoBought, 'mn-recommendations', 'product'], [$ruleBased, 'cart', ''], [$alsoBought, 'offcanvasCart', '']] as [$setup, $placement, $pageType]) {
    $beaconEvents[] = ['t' => 'i', 's' => $setup, 'p' => $placement, 'g' => $pageType];
}
foreach (['c', 'c', 'a', 'i', 'i', 'c'] as $i => $type) {
    $beaconEvents[] = ['t' => $type, 's' => $i % 2 === 0 ? $ruleBased : $alsoBought, 'p' => 'mn-recommendations', 'g' => 'product'];
}
$beaconBody = json_encode(['v' => 1, 'e' => $beaconEvents], JSON_THROW_ON_ERROR);
$browserAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
$dailyClicks = static fn (): int => (int) $connection->fetchOne(
    'SELECT COALESCE(SUM(clicks), 0) FROM mn_recommendation_daily_stat WHERE setup_id IN (UNHEX(:a), UNHEX(:b))',
    ['a' => $ruleBased, 'b' => $alsoBought],
);
$dumpResponse = static function (string $name, string $variant, array $response): string {
    $file = sys_get_temp_dir() . '/mn-perf-failed-' . $name . '-' . $variant . '.html';
    file_put_contents($file, $response['headers'] . $response['body']);

    return $file;
};
$cases += [
    'pdp-tracking' => ['what' => 'product page with the element (fixed ruleBased), tracking off/on (mount, consent entry)', 'session' => 'guest', 'path' => $pdp,
        'tracking' => true, 'limit' => 10,
        'without' => [[], 'ruleBased'], 'with' => [[], 'ruleBased'], 'marker' => 'data-mn-recommendation-tracking="true"'],
    'order-tracking' => ['what' => 'order placement, customer with 10 products, 10-entry origin cookie and consent, tracking off/on (attribution)', 'session' => 'customer', 'path' => '/checkout/order',
        'tracking' => true, 'limit' => 10,
        'without' => [[], 'base'], 'with' => [[], 'base'],
        'send' => static function (string $variant) use ($fillCustomerCart, $cartProductIds, $request, $originCookies, $connection, $originTable, $dumpResponse): array {
            $fillCustomerCart($cartProductIds);
            $response = $request('customer', '/checkout/order', $originCookies(), ['tos' => 'on']);
            if ($response['status'] !== 302 || preg_match('~^Location:\s*\S*/checkout/finish\?orderId=([0-9a-fA-F]{32})~mi', $response['headers'], $match) !== 1) {
                throw new RuntimeException(sprintf('order-tracking/%s: status %d, no redirect to the finish page (response in %s)', $variant, $response['status'], $dumpResponse('order-tracking', $variant, $response)));
            }
            $origins = (int) $connection->fetchOne('SELECT COUNT(*) FROM `' . $originTable . '` WHERE order_id = UNHEX(:id)', ['id' => $match[1]]);
            $lines = (int) $connection->fetchOne("SELECT COUNT(*) FROM order_line_item WHERE order_id = UNHEX(:id) AND type = 'product'", ['id' => $match[1]]);
            $expected = $variant === 'with' ? count($cartProductIds) : 0;
            if ($lines !== count($cartProductIds) || $origins !== $expected) {
                throw new RuntimeException(sprintf('order-tracking/%s: %d product lines, %d origin rows, expected %d and %d', $variant, $lines, $origins, count($cartProductIds), $expected));
            }

            return $response;
        }],
    'track-beacon' => ['what' => 'informational: one beacon (10 events, 2 setups, 3 placements) to the counting endpoint, tracking off/on', 'session' => 'guest', 'path' => '/mn-recommendations/track',
        'tracking' => true, 'limit' => null,
        'without' => [[], 'base'], 'with' => [[], 'base'],
        'send' => static function (string $variant) use ($request, $beaconBody, $browserAgent, $dailyClicks, $dumpResponse): array {
            $before = $dailyClicks();
            $response = $request('guest', '/mn-recommendations/track', null, $beaconBody, ['Content-Type: text/plain;charset=UTF-8', 'User-Agent: ' . $browserAgent]);
            $added = $dailyClicks() - $before;
            if ($response['status'] !== 204 || $added !== ($variant === 'with' ? 3 : 0)) {
                throw new RuntimeException(sprintf('track-beacon/%s: status %d, %d clicks added (response in %s)', $variant, $response['status'], $added, $dumpResponse('track-beacon', $variant, $response)));
            }

            return $response;
        }],
];

// FEAT-0008 (R17): Store API cases, on the perf sales channel (Store API requests work with a storefront channel's access key)
$sessionStore = $container->get(Mn\Recommendations\StoreApi\Session\ApiSessionStore::class);
assert($sessionStore instanceof Mn\Recommendations\StoreApi\Session\ApiSessionStore);
$sessionTable = Mn\Recommendations\StoreApi\StoreApiConventions::TABLE_SESSION;
$accessKey = $str($connection->fetchOne('SELECT access_key FROM sales_channel WHERE id = UNHEX(:id)', ['id' => $salesChannelId]));
/** @var array<string, string> $apiTokens who => context token (guest, customer, reporter), created on first use */
$apiTokens = [];
/**
 * A Store API request; GET without a body.
 *
 * @param array<string, mixed>|null $body
 * @param list<string> $headers
 *
 * @return array{status: int, ttfb: float, body: string, headers: string}
 */
$api = static function (string $path, ?string $token, ?array $body = null, array $headers = []) use ($request, $accessKey): array {
    return $request('store-api', $path, null, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR), [
        'Accept: application/json',
        'Content-Type: application/json',
        'sw-access-key: ' . $accessKey,
        ...($token !== null ? ['sw-context-token: ' . $token] : []),
        ...$headers,
    ]);
};
$responseToken = static function (array $response): string {
    if (preg_match('/^sw-context-token:\s*(\S+)/mi', $response['headers'], $match) !== 1) {
        throw new RuntimeException('Store API response without sw-context-token (status ' . $response['status'] . ')');
    }

    return $match[1];
};
/** @return array<string, mixed> */
$json = static function (string $name, string $variant, array $response, int $status = 200) use ($dumpResponse): array {
    $decoded = json_decode($response['body'], true);
    if ($response['status'] !== $status || !is_array($decoded)) {
        throw new RuntimeException(sprintf('%s/%s: status %d, expected %d (response in %s)', $name, $variant, $response['status'], $status, $dumpResponse($name, $variant, $response)));
    }

    return $decoded;
};
$apiToken = static function (string $who) use (&$apiTokens, $api, $responseToken, $json, $state, $str): string {
    if (isset($apiTokens[$who])) {
        return $apiTokens[$who];
    }
    $token = $responseToken($api('/store-api/context', null));
    if ($who === 'customer') {
        // the login answers with the customer's context token (Shopware may restore the customer's last one)
        $login = $api('/store-api/account/login', $token, ['email' => $str($state['customerEmail']), 'password' => $str($state['customerPassword'])]);
        $json('api-login', 'customer', $login);
        $token = $responseToken($login);
    }

    return $apiTokens[$who] = $token;
};
/** @param list<string> $productIds */
$fillApiCart = static function (string $token, array $productIds) use ($connection, $api, $json): void {
    $connection->executeStatement('DELETE FROM cart WHERE token = :token', ['token' => $token]);
    $cart = $json('api-cart', 'fill', $api('/store-api/checkout/cart/line-item', $token, ['items' => array_map(
        static fn (string $id): array => ['type' => 'product', 'referencedId' => $id, 'quantity' => 1],
        $productIds,
    )]));
    if (count(is_array($cart['lineItems'] ?? null) ? $cart['lineItems'] : []) !== count($productIds)) {
        throw new RuntimeException('Store API cart: ' . count($productIds) . ' products expected');
    }
};
// "MNPERF ruleBased" inactive: the setup and assigned routes answer the same request without recommendations
$ruleBasedActive = null;
$setRuleBasedActive = static function (bool $active) use (&$ruleBasedActive, $repository, $ruleBased, $context): void {
    if ($ruleBasedActive !== $active) {
        $repository('mn_recommendation_setup')->update([['id' => $ruleBased, 'active' => $active]], $context);
        $ruleBasedActive = $active;
    }
};
/**
 * A recommendation response: products "with", none "without".
 *
 * @param Closure(array<string, mixed>): int $count products in the decoded response
 *
 * @return array{status: int, ttfb: float, body: string, headers: string, products: int}
 */
$apiRecommendations = static function (string $name, string $variant, string $path, string $token, string $alias, Closure $count) use ($api, $json, $dumpResponse): array {
    $response = $api($path, $token);
    $decoded = $json($name, $variant, $response);
    $products = $count($decoded);
    if (($decoded['apiAlias'] ?? null) !== $alias || ($products > 0) !== ($variant === 'with')) {
        throw new RuntimeException(sprintf('%s/%s: apiAlias %s, %d products (response in %s)', $name, $variant, json_encode($decoded['apiAlias'] ?? null), $products, $dumpResponse($name, $variant, $response)));
    }

    return [...$response, 'products' => $products];
};
$productCount = static fn (array $decoded): int => count(is_array($decoded['products'] ?? null) ? $decoded['products'] : []);
$assignedCount = static fn (array $decoded): int => array_sum(array_map(
    static fn (mixed $recommendation): int => is_array($recommendation) && is_array($recommendation['products'] ?? null) ? count($recommendation['products']) : 0,
    is_array($decoded['recommendations'] ?? null) ? $decoded['recommendations'] : [],
));
// the 10 cart products, clicked in the cart placement of the ruleBased setup (as the order-tracking cookie)
$sessionOrigins = array_map(static fn (string $id): array => ['productId' => $id, 'setupId' => $ruleBased, 'placement' => 'cart', 'pageType' => ''], $cartProductIds);
// a report of 10 clicks: 2 setups, the element (product page) and the cart placement, one per cart product
$reportEvents = [];
foreach ($cartProductIds as $i => $id) {
    $reportEvents[] = $i % 2 === 0
        ? ['type' => 'click', 'setupId' => $ruleBased, 'placement' => 'mn-recommendations', 'pageType' => 'product', 'productId' => $id]
        : ['type' => 'click', 'setupId' => $alsoBought, 'placement' => 'cart', 'productId' => $id];
}
$cases += [
    'api-cart-placement' => ['what' => 'Store API placement cart, logged-in customer, 10 products in the cart, ruleBased (priceRange), placement off/on', 'session' => 'store-api',
        'path' => '/store-api/mn-recommendations/placement/cart',
        'without' => [[], 'base'], 'with' => [['cart' => $ruleBased], 'base'],
        'prepare' => static function () use ($fillApiCart, $apiToken, $cartProductIds): void {
            $fillApiCart($apiToken('customer'), $cartProductIds);
        },
        'send' => static fn (string $variant): array => $apiRecommendations('api-cart-placement', $variant, '/store-api/mn-recommendations/placement/cart', $apiToken('customer'), 'mn_recommendations_recommendation', $productCount)],
    'api-setup' => ['what' => 'Store API setup route, ruleBased with productId (guest), setup inactive/active', 'session' => 'store-api',
        'path' => '/store-api/mn-recommendations/setup/' . $ruleBased . '?productId=' . $productId,
        'without' => [[], 'base'], 'with' => [[], 'base'],
        'switch' => static fn (string $variant) => $setRuleBasedActive($variant === 'with'),
        'send' => static fn (string $variant): array => $apiRecommendations('api-setup', $variant, '/store-api/mn-recommendations/setup/' . $ruleBased . '?productId=' . $productId, $apiToken('guest'), 'mn_recommendations_recommendation', $productCount)],
    'api-assigned' => ['what' => 'Store API assigned route (category assignment -> ruleBased, layout with the "assigned" element; guest), setup inactive/active', 'session' => 'store-api',
        'path' => '/store-api/mn-recommendations/product/' . $productId . '/assigned',
        'without' => [[], 'assigned'], 'with' => [[], 'assigned'],
        'switch' => static fn (string $variant) => $setRuleBasedActive($variant === 'with'),
        'send' => static fn (string $variant): array => $apiRecommendations('api-assigned', $variant, '/store-api/mn-recommendations/product/' . $productId . '/assigned', $apiToken('guest'), 'mn_recommendations_assigned', $assignedCount)],
    'api-order' => ['what' => 'Store API order, logged-in customer with 10 products, statistics consent and 10 session origins, counting off/on (attribution)', 'session' => 'store-api',
        'path' => '/store-api/checkout/order',
        'tracking' => true, 'limit' => 10, 'tolerance' => 5,
        'without' => [[], 'base'], 'with' => [[], 'base'],
        'prepare' => static function () use ($api, $apiToken, $json): void {
            $consent = $json('api-order', 'consent', $api('/store-api/mn-recommendations/consent', $apiToken('customer'), ['statistics' => true]));
            if (($consent['statistics'] ?? null) !== true) {
                throw new RuntimeException('api-order: statistics consent not stored');
            }
        },
        'send' => static function (string $variant) use ($api, $apiToken, $json, $fillApiCart, $cartProductIds, $sessionStore, $sessionOrigins, $salesChannelId, $connection, $originTable): array {
            $token = $apiToken('customer');
            $fillApiCart($token, $cartProductIds);
            $sessionStore->addOrigins($token, $salesChannelId, $sessionOrigins);
            $response = $api('/store-api/checkout/order', $token, []);
            $order = $json('api-order', $variant, $response);
            $orderId = is_string($order['id'] ?? null) ? $order['id'] : throw new RuntimeException('api-order: no order id');
            $origins = (int) $connection->fetchOne('SELECT COUNT(*) FROM `' . $originTable . '` WHERE order_id = UNHEX(:id)', ['id' => $orderId]);
            $lines = (int) $connection->fetchOne("SELECT COUNT(*) FROM order_line_item WHERE order_id = UNHEX(:id) AND type = 'product'", ['id' => $orderId]);
            $expected = $variant === 'with' ? count($cartProductIds) : 0;
            if ($lines !== count($cartProductIds) || $origins !== $expected) {
                throw new RuntimeException(sprintf('api-order/%s: %d product lines, %d origin rows, expected %d and %d', $variant, $lines, $origins, count($cartProductIds), $expected));
            }

            return $response;
        }],
    'api-events' => ['what' => 'Store API report of 10 clicks (2 setups, element and cart), counting off/on', 'session' => 'store-api',
        'path' => '/store-api/mn-recommendations/events',
        'tracking' => true, 'limit' => 10, 'tolerance' => 5,
        'without' => [[], 'base'], 'with' => [[], 'base'],
        'send' => static function (string $variant) use ($api, $apiToken, $reportEvents, $browserAgent, $dailyClicks, $dumpResponse, $connection, $sessionTable): array {
            $token = $apiToken('reporter');
            // outside the timing: a fresh flood window (300 events per 10 minutes), the row itself stays
            $connection->executeStatement('UPDATE `' . $sessionTable . '` SET report_count = 0, report_window_start = NULL WHERE token_hash = :hash', [
                'hash' => Mn\Recommendations\StoreApi\Session\ApiSessionStore::hashToken($token),
            ]);
            $before = $dailyClicks();
            $response = $api('/store-api/mn-recommendations/events', $token, ['events' => $reportEvents], ['User-Agent: ' . $browserAgent]);
            $added = $dailyClicks() - $before;
            $expected = $variant === 'with' ? count($reportEvents) : 0;
            if ($response['status'] !== 204 || $added !== $expected) {
                throw new RuntimeException(sprintf('api-events/%s: status %d, %d clicks added, expected %d (response in %s)', $variant, $response['status'], $added, $expected, $dumpResponse('api-events', $variant, $response)));
            }

            return $response;
        }],
];
$apiCleanup = static function () use (&$apiTokens, &$ruleBasedActive, $setRuleBasedActive, $connection, $sessionTable, $log): void {
    if ($ruleBasedActive === false) {
        $setRuleBasedActive(true);
    }
    if ($apiTokens !== []) {
        $deleted = $connection->executeStatement('DELETE FROM `' . $sessionTable . '` WHERE token_hash IN (:hashes)', [
            'hashes' => array_values(array_map([Mn\Recommendations\StoreApi\Session\ApiSessionStore::class, 'hashToken'], $apiTokens)),
        ], ['hashes' => Doctrine\DBAL\ArrayParameterType::BINARY]);
        $log(sprintf('Deleted %d Store API session row(s) of the measured tokens.', $deleted));
    }
};
/**
 * @var array<string, array{
 *     what: string, session: string, path: string, marker?: string, cookies?: string, withoutCookies?: string, cart?: list<string>,
 *     without: array{0: array<string, string>, 1: string, 2?: int}, with: array{0: array<string, string>, 1: string, 2?: int},
 *     tracking?: bool, limit?: int|null, tolerance?: int,
 *     prepare?: Closure(): void, switch?: Closure(string): void,
 *     send?: Closure(string): array{status: int, ttfb: float, body: string, headers: string, products?: int}
 * }> $cases
 */
$cases = $only !== null ? array_intersect_key($cases, $only) : $cases;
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
 * candidateQueries: the queries titled RuleBasedType::CANDIDATES_TITLE (FEAT-0009 R7).
 *
 * @return array{queries: int, sqlMs: float, pluginQueries: int, pluginSqlMs: float, candidateQueries: int, slowest: list<array{ms: float, sql: string}>, byTitle: array<string, int>}|null
 */
$readProfile = static function (string $headers) use ($root, $candidatesTitle): ?array {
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
            // the DAL appends the step to the title ("<title>::search-ids", "<title>::read")
            'candidateQueries' => array_sum(array_filter(
                $byTitle,
                static fn (string $title): bool => $title === $candidatesTitle || str_starts_with($title, $candidatesTitle . '::'),
                ARRAY_FILTER_USE_KEY,
            )),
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
        if (isset($case['prepare'])) {
            // Store API cases change the customer's carts (their token may be the storefront session's)
            $case['prepare']();
            $customerCart = null;
        }
        $times = ['without' => [], 'with' => []];
        $profiles = [];
        $rendered = null;
        for ($round = 0; $round < $rounds; ++$round) {
            $variants = $round % 2 === 0 ? ['without', 'with'] : ['with', 'without'];
            foreach ($variants as $variant) {
                [$placements, $layout] = $case[$variant];
                $expectedStatus = $case[$variant][2] ?? 200;
                $apply($placements, $layout, isset($case['tracking']) ? $variant === 'with' : null);
                if (isset($case['switch'])) {
                    $case['switch']($variant);
                }
                $cookies = $variant === 'without' && isset($case['withoutCookies']) ? $case['withoutCookies'] : ($case['cookies'] ?? null);
                for ($i = -2; $i < $n + ($profile && $round === 0 ? 1 : 0); ++$i) {
                    if (isset($case['send'])) {
                        // own request and checks (order placement, beacon)
                        $response = $case['send']($variant);
                        if ($variant === 'with' && isset($response['products'])) {
                            $rendered = $response['products'];
                        }
                        if ($i >= $n) {
                            $profiles[$variant] = $readProfile($response['headers']);
                        } elseif ($i >= 0) {
                            $times[$variant][] = $response['ttfb'];
                        }
                        continue;
                    }
                    $response = $request($case['session'], $case['path'], $cookies);
                    if ($response['status'] !== $expectedStatus) {
                        throw new RuntimeException(sprintf('%s/%s: status %d, expected %d', $name, $variant, $response['status'], $expectedStatus));
                    }
                    $marker = $case['marker'] ?? throw new RuntimeException($name . ': a case without its own request needs a marker');
                    $hasMarker = str_contains($response['body'], $marker);
                    if ($hasMarker !== ($variant === 'with')) {
                        $dump = sys_get_temp_dir() . '/mn-perf-failed-' . $name . '-' . $variant . '.html';
                        file_put_contents($dump, $response['headers'] . $response['body']);
                        throw new RuntimeException(sprintf('%s/%s: marker %s %s (response in %s)', $name, $variant, $marker, $hasMarker ? 'present' : 'missing', $dump));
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
        if (isset($case['send'])) {
            // the case changed the customer's cart (an order empties it)
            $customerCart = null;
        }
        $without = $median($times['without']);
        $with = $median($times['with']);
        // R28: 100 ms per placement; FEAT-0004 R22: 10 ms; null: informational
        $limit = array_key_exists('limit', $case) ? $case['limit'] : 100;
        // FEAT-0008 R17: a stated tolerance for the 10 ms limits
        $tolerance = $case['tolerance'] ?? 0;
        $results[$name] = [
            'what' => $case['what'],
            'n' => count($times['with']),
            'medianWithoutMs' => round($without, 1),
            'medianWithMs' => round($with, 1),
            'deltaMs' => round($with - $without, 1),
            'limitMs' => $limit,
            'toleranceMs' => $tolerance,
            'withinLimit' => $limit === null ? null : $with - $without <= $limit,
            'pass' => $limit === null ? null : $with - $without <= $limit + $tolerance,
            'productsRendered' => $rendered,
            'profile' => $profiles,
        ];
        $log(sprintf('  without %.1f ms, with %.1f ms, delta %.1f ms, %d products rendered%s', $without, $with, $with - $without, (int) $rendered,
            $profiles !== [] ? sprintf(' | queries %d -> %d (plugin %d, %.1f ms SQL; candidate queries %d -> %d)', $profiles['without']['queries'] ?? 0, $profiles['with']['queries'] ?? 0, $profiles['with']['pluginQueries'] ?? 0, $profiles['with']['pluginSqlMs'] ?? 0,
                $profiles['without']['candidateQueries'] ?? 0, $profiles['with']['candidateQueries'] ?? 0) : ''));
    }
} finally {
    // a failing restore must not skip the API cleanup (setup active again, session rows)
    try {
        $restore();
    } finally {
        $apiCleanup();
    }
}

$summary = [
    'environment' => $environment,
    'date' => date('c'),
    'n' => $n * $rounds,
    'productRows' => (int) $connection->fetchOne("SELECT COUNT(*) FROM product WHERE product_number LIKE 'MNPERF-P-%'"),
    'orders' => (int) $connection->fetchOne("SELECT COUNT(*) FROM `order` WHERE order_number LIKE 'MNPERF-O-%'"),
    'searchEngine' => $searchSetup,
    'results' => $results,
];
echo PHP_EOL . sprintf("%-28s %10s %10s %10s %9s %6s\n", 'case', 'without', 'with', 'delta', 'limit', 'result');
foreach ($results as $name => $result) {
    // limit: the allowed delta, "~5" a tolerance; result "tol": over the limit, within the tolerance
    $limitText = $result['limitMs'] === null ? '-' : '+' . $result['limitMs'] . ($result['toleranceMs'] > 0 ? '~' . $result['toleranceMs'] : '');
    echo sprintf("%-28s %8.1fms %8.1fms %8.1fms %9s %6s\n", $name, $result['medianWithoutMs'], $result['medianWithMs'], $result['deltaMs'],
        $limitText, $result['pass'] === null ? 'info' : ($result['withinLimit'] ? 'pass' : ($result['pass'] ? 'tol' : 'FAIL')));
}
if (isset($options['json'])) {
    file_put_contents($options['json'], json_encode($summary, JSON_PRETTY_PRINT));
}
exit(in_array(false, array_column($results, 'pass'), true) ? 1 : 0);
