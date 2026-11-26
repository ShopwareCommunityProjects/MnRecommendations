<?php declare(strict_types=1);

/*
 * Parity census of the rule-based candidate search, OpenSearch vs. the database (FEAT-0009 T3, R3).
 * Run it inside the shop's container, as the web server user, from the plugin directory, after
 * `tests/perf/seed-catalogue.php seed` and with OpenSearch on (`tests/opensearch/switch.sh on`):
 *
 *   php tests/perf/parity-census.php <shop root> [--sources=500] [--carts=20] [--json=<file>] [--break] [--break-engine] [--break-cutoff=in|out]
 *
 * In-process, no HTTP and no writes to products or setups. For every source product and every
 * setup config it calls RuleBasedType::getCandidates() (through the public TypeRegistry) twice
 * with the same request, setup and shopper context:
 *   - "on": as the shop runs it (core's OpenSearch searcher serves the candidate searches);
 *   - "off": inside core's OpenSearch switch turned off (ElasticsearchHelper::setEnabled(false),
 *     restored exactly in finally), which is today's database path: the reference (LRN-0007).
 * services_resetter->reset() runs before each call (a new "request": the plugin's per-request
 * breaker and price-rule memo start fresh).
 *
 * Sources: --sources perf products spread over the catalogue, a fifth of them variants (a variant
 * source excludes its family, LRN-0004). Configs (setup entities built in memory, never written;
 * the limit is the pipeline's: max(8 x 3, 24) = 24 candidates):
 *   - "perf": the seeded setup "MNPERF ruleBased" (same category + price +-50 %);
 *   - one per rule type: sameCategory, sameManufacturer, sharedProperty (the perf size group;
 *     only variants have options, so only variant sources search), priceRange (range +-20 %,
 *     cheaperOnly, moreExpensiveOnly), sameTag (the perf products have no tags: no search runs,
 *     counted as "not searched");
 *   - "and": sameCategory + sameManufacturer + priceRange +-50 %, and "andAll": the same plus
 *     sharedProperty (variant sources only).
 * Shopper contexts: the perf customer logged in with the measurement's 10 cart products (the
 * rule-heavy context of LRN-0009: many matching rules, so the price-rule narrowing matters) for
 * every config, and a guest for "perf". --carts carts of 10 sources (the customer, "perf",
 * interleaving): each cart is also searched source by source (same exclusions) to explain
 * differences of the interleaved list.
 *
 * Every pair of candidate lists is classified:
 *   - equal: same ids in the same order;
 *   - (b) representative: the same display groups in the same order, only another variant of a
 *     group (MySQL's choice inside a GROUP BY is undefined; OpenSearch's collapse takes the top hit);
 *   - (a) sales tie: the display groups differ only in order among groups with equal sales, or,
 *     when both lists are full (limit reached), in which groups of the lowest sales value made it
 *     into the list (the cut-off falls inside a tie). (a) may come with (b) for some groups;
 *   - (c) other: anything else (a group with different sales, a missing group in a list that
 *     isn't full, a different length). Every (c) is printed with ids, numbers and sales.
 * A group's sales value is the highest product.sales of its product rows (MySQL sorts groups by
 * MAX(sales)), read from the database (all rows of the group: variants inherit `active`, so the
 * column is NULL for them; every perf product is active and visible). Cart pairs are classified through their per-source lists:
 * the cart difference is explained when every source's pair is equal, (a) or (b), and each side's
 * cart list is the interleaving of its own source lists.
 *
 * Coverage (per searched pair, from the reference list): withTie (two adjacent groups with equal
 * sales), cutoffTie (a full list whose last two groups tie), withVariantGroup (a group with more
 * than one product row, where the representative is a choice).
 *
 * Controls (LRN-0043), for every compared pair (single sources, carts and the per-source lists that
 * explain a cart): OpenSearch-served candidate searches are counted through core's
 * ElasticsearchEntitySearcherSearchedEvent for the candidate title, and candidate SQL through a
 * wrapper around the database connection (statements starting with the title comment the DAL
 * writes, "-- mn-recommendations::rule-based::candidates::search-ids"). A searched source must
 * give exactly one OpenSearch-served search and no candidate SQL "on", and no served search and
 * exactly one candidate SQL statement "off" (carts: 10 each). A source without a search must give
 * none of either on both sides, and no products. A mismatch is reported and fails the run (exit 1).
 * A class (a) whose cut-off falls inside a tie must be proven: every group only one engine has at
 * the cut-off must be in the other engine's result with the limit raised by 24; otherwise it is (c).
 * --break-engine runs the "on" side on the database too (the controls must fail).
 * --break-cutoff=in|out replaces the last id of a full "on" list whose cut-off falls inside a tie
 * with a product of the same sales that is (in) or is not (out) in the database result with the
 * raised limit: "in" must classify as (a), "out" as (c). --break replaces the
 * last id of every non-empty "on" list with the best-selling perf product not in the list (a
 * group and a sales value that can't be a tie at the end of the list), to show that the
 * classifier reports (c).
 *
 * Output: a summary on stdout; --json writes every pair that isn't equal (with the evidence) and
 * the counts. Exit 1 when a control failed, 0 otherwise (a (c) is a finding, not a crash).
 */

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result as DriverResult;
use Doctrine\DBAL\Driver\Statement as DriverStatement;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationService;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Type\RuleBased\RuleBasedType;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Kernel\KernelFactory;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextService;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Elasticsearch\Framework\DataAbstractionLayer\Event\ElasticsearchEntitySearcherSearchedEvent;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$root = $argv[1] ?? '';
if ($root === '' || !is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Usage: php tests/perf/parity-census.php <shop root> [--sources=500] [--carts=20] [--json=<file>] [--break] [--break-engine] [--break-cutoff=in|out]\n");
    exit(2);
}
$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--(sources|carts)=(\d+)$/', $argument, $match) === 1) {
        $options[$match[1]] = (int) $match[2];
    } elseif (preg_match('/^--json=(.+)$/', $argument, $match) === 1) {
        $options['json'] = $match[1];
    } elseif ($argument === '--break') {
        $options['break'] = true;
    } elseif ($argument === '--break-engine') {
        $options['breakEngine'] = true;
    } elseif (preg_match('/^--break-cutoff=(in|out)$/', $argument, $match) === 1) {
        $options['breakCutoff'] = $match[1];
    } else {
        fwrite(STDERR, 'Unknown option ' . $argument . PHP_EOL);
        exit(2);
    }
}
$sourceCount = max(1, $options['sources'] ?? 500);
$cartCount = $options['carts'] ?? 20;
$break = isset($options['break']);
$breakEngine = isset($options['breakEngine']);
$breakCutoff = $options['breakCutoff'] ?? null;

$classLoader = require $root . '/vendor/autoload.php';
(new Dotenv())->usePutenv()->bootEnv($root . '/.env');
$kernel = KernelFactory::create(environment: getenv('APP_ENV') ?: 'prod', debug: false, classLoader: $classLoader);
assert($kernel instanceof Symfony\Component\HttpKernel\KernelInterface);
$kernel->boot();
$container = $kernel->getContainer();
$connection = $container->get(Connection::class);
assert($connection instanceof Connection);

$log = static function (string $message): void {
    fwrite(STDOUT, '[' . date('H:i:s') . '] ' . $message . PHP_EOL);
};
$fail = static function (string $message): never {
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
};

if (!class_exists(ElasticsearchHelper::class) || !$container->has(ElasticsearchHelper::class)) {
    $fail('shopware/elasticsearch is not available: nothing to compare.');
}
$helper = $container->get(ElasticsearchHelper::class);
assert($helper instanceof ElasticsearchHelper);
$productDefinition = $container->get(ProductDefinition::class);
assert($productDefinition instanceof ProductDefinition);
$probe = new Criteria();
$probe->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
if (!$helper->allowSearch($productDefinition, Shopware\Core\Framework\Context::createDefaultContext(), $probe)) {
    $fail('Core doesn\'t search products in OpenSearch (SHOPWARE_ES_ENABLED off): run tests/opensearch/switch.sh on first.');
}

$stateFile = $root . '/var/mn-recommendations-perf.json';
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
if (!is_array($state) || !isset($state['setupIds']['ruleBased'], $state['salesChannelId'], $state['cartProductIds'])) {
    $fail('No perf data: run tests/perf/seed-catalogue.php <shop root> seed first.');
}
$salesChannelId = (string) $state['salesChannelId'];
$customerId = Uuid::fromStringToHex('mn-perf:customer');
$perfSetupId = (string) $state['setupIds']['ruleBased'];

$registry = $container->get(TypeRegistry::class);
assert($registry instanceof TypeRegistry);
$type = $registry->get(RuleBasedType::NAME);
assert($type instanceof RuleBasedType);
$resetter = $container->get('services_resetter');
assert($resetter instanceof ResetInterface);
$dispatcher = $container->get('event_dispatcher');
assert($dispatcher instanceof EventDispatcherInterface);
$contextFactory = $container->get(SalesChannelContextFactory::class);
assert($contextFactory instanceof SalesChannelContextFactory);
$cartService = $container->get(CartService::class);
assert($cartService instanceof CartService);

$liveVersion = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
$perfConfig = $connection->fetchOne('SELECT config FROM mn_recommendation_setup WHERE id = :id', ['id' => Uuid::fromHexToBytes($perfSetupId)]);
if (!is_string($perfConfig)) {
    $fail('The setup "MNPERF ruleBased" is missing.');
}
$sizeGroupId = Uuid::fromStringToHex('mn-perf:property-group:size');
$limit = max(8 * RecommendationService::CANDIDATE_FACTOR, RecommendationService::MIN_CANDIDATES);

/** @var array<string, array<mixed>> $configs */
$configs = [
    'perf' => json_decode($perfConfig, true, 512, JSON_THROW_ON_ERROR),
    'sameCategory' => ['v' => 1, 'rules' => [['type' => 'sameCategory']]],
    'sameManufacturer' => ['v' => 1, 'rules' => [['type' => 'sameManufacturer']]],
    'sharedProperty' => ['v' => 1, 'rules' => [['type' => 'sharedProperty', 'propertyGroupId' => $sizeGroupId]]],
    'priceRange' => ['v' => 1, 'rules' => [['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 20, 'percentAbove' => 20]]],
    'cheaperOnly' => ['v' => 1, 'rules' => [['type' => 'priceRange', 'mode' => 'cheaperOnly']]],
    'moreExpensiveOnly' => ['v' => 1, 'rules' => [['type' => 'priceRange', 'mode' => 'moreExpensiveOnly']]],
    'sameTag' => ['v' => 1, 'rules' => [['type' => 'sameTag']]],
    'and' => ['v' => 1, 'rules' => [['type' => 'sameCategory'], ['type' => 'sameManufacturer'], ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 50, 'percentAbove' => 50]]],
    'andAll' => ['v' => 1, 'rules' => [['type' => 'sameCategory'], ['type' => 'sameManufacturer'], ['type' => 'sharedProperty', 'propertyGroupId' => $sizeGroupId], ['type' => 'priceRange', 'mode' => 'range', 'percentBelow' => 50, 'percentAbove' => 50]]],
];
$setups = [];
foreach ($configs as $name => $config) {
    $setup = new SetupEntity();
    $setup->setId($name === 'perf' ? $perfSetupId : Uuid::randomHex());
    $setup->setType(RuleBasedType::NAME);
    $setup->setConfig($config);
    $setup->setMaxProducts(8);
    $setup->setActive(true);
    $setups[$name] = $setup;
}

// sources: perf base products spread over the catalogue, every 5th a variant
$baseIds = array_map('strval', $connection->fetchFirstColumn(
    "SELECT LOWER(HEX(id)) FROM product WHERE product_number LIKE 'MNPERF-P-%' AND parent_id IS NULL AND child_count = 0 AND version_id = :live ORDER BY product_number",
    ['live' => $liveVersion],
));
$variantIds = array_map('strval', $connection->fetchFirstColumn(
    "SELECT LOWER(HEX(id)) FROM product WHERE product_number LIKE 'MNPERF-P-%' AND parent_id IS NOT NULL AND version_id = :live ORDER BY product_number",
    ['live' => $liveVersion],
));
if ($baseIds === [] || $variantIds === []) {
    $fail('The perf seed has no base products or no variants.');
}
$variantSources = intdiv($sourceCount, 5);
$pick = static function (array $ids, int $count, int $offset): array {
    $picked = [];
    $step = max(1, intdiv(count($ids), max(1, $count)));
    for ($i = 0; $i < $count && $i * $step + $offset < count($ids); ++$i) {
        $picked[] = $ids[$i * $step + $offset];
    }

    return $picked;
};
$sources = [...$pick($baseIds, $sourceCount - $variantSources, 7), ...$pick($variantIds, $variantSources, 1)];

// shopper contexts (not persisted; their carts are deleted at the end). The cart calculation
// runs core's rule loader, which sets the context's rule ids.
$tokens = [];
$makeContext = static function (?string $customer) use ($contextFactory, $cartService, $salesChannelId, &$tokens): SalesChannelContext {
    $token = Random::getAlphanumericString(32);
    $tokens[] = $token;
    $context = $contextFactory->create($token, $salesChannelId, $customer === null ? [] : [SalesChannelContextService::CUSTOMER_ID => $customer]);
    $cartService->getCart($token, $context);

    return $context;
};

// the number of rule-based candidate searches OpenSearch served since the last reset
$recorder = new class {
    private int $served = 0;

    private int $sql = 0;

    public function add(): void
    {
        ++$this->served;
    }

    public function addSql(): void
    {
        ++$this->sql;
    }

    public function reset(): void
    {
        $this->served = 0;
        $this->sql = 0;
    }

    public function served(): int
    {
        return $this->served;
    }

    public function sql(): int
    {
        return $this->sql;
    }
};
$listener = static function (ElasticsearchEntitySearcherSearchedEvent $event) use ($recorder): void {
    if ($event->definition->getEntityName() === ProductDefinition::ENTITY_NAME && $event->criteria->getTitle() === RuleBasedType::CANDIDATES_TITLE) {
        $recorder->add();
    }
};
$dispatcher->addListener(ElasticsearchEntitySearcherSearchedEvent::class, $listener);

// candidate SQL: wrap the driver connection of the shop's DBAL connection (restored at the end)
$connection->fetchOne('SELECT 1');
$driverProperty = new ReflectionProperty(Connection::class, '_conn');
$driverConnection = $driverProperty->getValue($connection);
assert($driverConnection instanceof DriverConnection);
$driverProperty->setValue($connection, new class($driverConnection, $recorder->addSql(...)) extends AbstractConnectionMiddleware {
    public function __construct(DriverConnection $wrapped, private readonly Closure $onCandidateSql)
    {
        parent::__construct($wrapped);
    }

    public function prepare(string $sql): DriverStatement
    {
        $this->inspect($sql);

        return parent::prepare($sql);
    }

    public function query(string $sql): DriverResult
    {
        $this->inspect($sql);

        return parent::query($sql);
    }

    public function exec(string $sql): int|string
    {
        $this->inspect($sql);

        return parent::exec($sql);
    }

    private function inspect(string $sql): void
    {
        if (str_starts_with($sql, '-- ' . RuleBasedType::CANDIDATES_TITLE . '::')) {
            ($this->onCandidateSql)();
        }
    }
});

$searchProperty = new ReflectionProperty(ElasticsearchHelper::class, 'searchEnabled');
$indexingProperty = new ReflectionProperty(ElasticsearchHelper::class, 'indexingEnabled');
$timings = ['on' => [], 'off' => []];
/**
 * @return array{ids: list<string>, served: int, sql: int, ms: float}
 */
$run = static function (RecommendationRequest $request, SetupEntity $setup, SalesChannelContext $context, bool $openSearch, int $runLimit = 0) use ($type, $resetter, $helper, $searchProperty, $indexingProperty, $limit, $recorder, $breakEngine, &$timings): array {
    $resetter->reset();
    $recorder->reset();
    $previous = [$searchProperty->getValue($helper), $indexingProperty->getValue($helper)];
    if (!$openSearch || $breakEngine) {
        $helper->setEnabled(false);
    }
    try {
        $started = hrtime(true);
        $ids = $type->getCandidates($request, $setup, $runLimit > 0 ? $runLimit : $limit, $context)->getIds();
        $ms = (hrtime(true) - $started) / 1e6;
    } finally {
        $searchProperty->setValue($helper, $previous[0]);
        $indexingProperty->setValue($helper, $previous[1]);
    }
    if ($runLimit === 0) {
        $timings[$openSearch ? 'on' : 'off'][] = $ms;
    }

    return ['ids' => array_values(array_map('strval', $ids)), 'served' => $recorder->served(), 'sql' => $recorder->sql(), 'ms' => $ms];
};

/** @var array<string, array{group: string|null, parent: string|null, sales: int, number: string}> $metaCache */
$metaCache = [];
/** @var array<string, array{sales: int, minNumber: string, members: int}> $groupCache */
$groupCache = [];
$meta = static function (array $ids) use ($connection, $liveVersion, &$metaCache, &$groupCache): void {
    $missing = array_values(array_filter(array_unique($ids), static fn (string $id): bool => !isset($metaCache[$id])));
    if ($missing !== []) {
        foreach ($connection->fetchAllAssociative(
            'SELECT LOWER(HEX(id)) AS id, LOWER(HEX(parent_id)) AS parent, display_group AS grp, sales, product_number AS number
             FROM product WHERE id IN (:ids) AND version_id = :live',
            ['ids' => Uuid::fromHexToBytesList($missing), 'live' => $liveVersion],
            ['ids' => ArrayParameterType::BINARY],
        ) as $row) {
            $metaCache[(string) $row['id']] = ['group' => $row['grp'] === null ? null : (string) $row['grp'], 'parent' => $row['parent'] === null ? null : (string) $row['parent'], 'sales' => (int) $row['sales'], 'number' => (string) $row['number']];
        }
    }
    $groups = [];
    foreach ($ids as $id) {
        $group = $metaCache[$id]['group'] ?? null;
        if ($group !== null && !isset($groupCache[$group])) {
            $groups[] = $group;
        }
    }
    if ($groups !== []) {
        foreach ($connection->fetchAllAssociative(
            'SELECT display_group AS grp, MAX(sales) AS sales, MIN(product_number) AS minNumber, COUNT(*) AS members
             FROM product WHERE display_group IN (:groups) AND version_id = :live GROUP BY display_group',
            ['groups' => array_values(array_unique($groups)), 'live' => $liveVersion],
            ['groups' => ArrayParameterType::STRING],
        ) as $row) {
            $groupCache[(string) $row['grp']] = ['sales' => (int) $row['sales'], 'minNumber' => (string) $row['minNumber'], 'members' => (int) $row['members']];
        }
    }
};
// closures, not arrow functions: arrow functions capture the caches by value when they are defined
$groupOf = static function (string $id) use (&$metaCache): string {
    return $metaCache[$id]['group'] ?? ('id:' . $id);
};
$salesOf = static function (string $group) use (&$groupCache): int {
    return $groupCache[$group]['sales'] ?? -1;
};

/**
 * @param list<string> $on
 * @param list<string> $off
 * @param (callable(bool): list<string>)|null $wider the same search with the limit raised by 24, on OpenSearch (true) or the database (false)
 *
 * @return array{class: string, representative: bool, detail: string}
 */
$classify = static function (array $on, array $off, ?callable $wider) use ($meta, $groupOf, $salesOf, $limit): array {
    if ($on === $off) {
        return ['class' => 'equal', 'representative' => false, 'detail' => ''];
    }
    $meta([...$on, ...$off]);
    $groupsOn = array_map($groupOf, $on);
    $groupsOff = array_map($groupOf, $off);
    $representative = false;
    foreach ($groupsOn as $position => $group) {
        if (($groupsOff[$position] ?? null) === $group && $on[$position] !== $off[$position]) {
            $representative = true;
        }
    }
    if ($groupsOn === $groupsOff) {
        return ['class' => 'b', 'representative' => true, 'detail' => 'same groups in the same order, another variant chosen'];
    }
    if (count($on) !== count($off)) {
        return ['class' => 'c', 'representative' => $representative, 'detail' => sprintf('different length (on %d, off %d)', count($on), count($off))];
    }
    $salesOn = array_map($salesOf, $groupsOn);
    $salesOff = array_map($salesOf, $groupsOff);
    if ($salesOn !== $salesOff) {
        return ['class' => 'c', 'representative' => $representative, 'detail' => 'the sales sequence differs: ' . json_encode(['on' => $salesOn, 'off' => $salesOff])];
    }
    // same sales sequence: per sales value, the same groups, except at the cut-off of a full list
    $full = count($on) >= $limit;
    $last = $salesOn === [] ? null : $salesOn[array_key_last($salesOn)];
    $byValue = static function (array $groups, array $sales): array {
        $sets = [];
        foreach ($groups as $position => $group) {
            $sets[$sales[$position]][] = $group;
        }

        return array_map(static function (array $set): array {
            sort($set);

            return $set;
        }, $sets);
    };
    $setsOn = $byValue($groupsOn, $salesOn);
    $setsOff = $byValue($groupsOff, $salesOff);
    foreach ($setsOn as $value => $set) {
        if ($set !== ($setsOff[$value] ?? null) && !($full && $value === $last)) {
            return ['class' => 'c', 'representative' => $representative, 'detail' => 'different groups at sales ' . $value . ' (not the cut-off)'];
        }
    }

    if (!$full || $setsOn[$last] === ($setsOff[$last] ?? [])) {
        return ['class' => 'a', 'representative' => $representative, 'detail' => 'order among equal sales'];
    }
    // the cut-off falls inside a tie: each engine's extra groups must be in the other engine's longer result
    if ($wider === null) {
        return ['class' => 'c', 'representative' => $representative, 'detail' => 'different groups at the cut-off, not proven (no wider search)'];
    }
    $onlyOn = array_values(array_diff($setsOn[$last], $setsOff[$last] ?? []));
    $onlyOff = array_values(array_diff($setsOff[$last] ?? [], $setsOn[$last]));
    $widerOff = $wider(false);
    $widerOn = $wider(true);
    $meta([...$widerOff, ...$widerOn]);
    $missingInOff = array_values(array_diff($onlyOn, array_map($groupOf, $widerOff)));
    $missingInOn = array_values(array_diff($onlyOff, array_map($groupOf, $widerOn)));
    if ($missingInOff !== [] || $missingInOn !== []) {
        return ['class' => 'c', 'representative' => $representative, 'detail' => sprintf(
            'different groups at the cut-off (sales %d): %d group(s) of OpenSearch missing in the database result with limit %d, %d the other way round',
            $last, count($missingInOff), $limit + 24, count($missingInOn),
        )];
    }

    return ['class' => 'a', 'representative' => $representative, 'detail' => 'order among equal sales; the cut-off falls inside a tie (proven with limit ' . ($limit + 24) . ')'];
};

/**
 * What the reference list exposes (coverage: an all-equal census only means something if ties and
 * variant groups occurred): adjacent groups with equal sales, a full list whose last two groups tie
 * (the cut-off falls inside a tie, as far as the list shows), a group with more than one product row
 * (a variant group: the representative is a choice).
 *
 * @param list<string> $ids
 *
 * @return array{tie: bool, cutoffTie: bool, variantGroup: bool}
 */
$coverage = static function (array $ids) use ($meta, $groupOf, $salesOf, &$groupCache, $limit): array {
    $meta($ids);
    $groups = array_map($groupOf, $ids);
    $sales = array_map($salesOf, $groups);
    $tie = false;
    for ($i = 1; $i < count($sales); ++$i) {
        $tie = $tie || $sales[$i] === $sales[$i - 1];
    }
    $variantGroup = false;
    foreach ($groups as $group) {
        $variantGroup = $variantGroup || ($groupCache[$group]['members'] ?? 1) > 1;
    }
    $count = count($sales);

    return ['tie' => $tie, 'cutoffTie' => $count >= $limit && $sales[$count - 1] === $sales[$count - 2], 'variantGroup' => $variantGroup];
};

$describe = static function (array $ids) use (&$metaCache, &$groupCache): array {
    return array_map(static function (string $id) use (&$metaCache, &$groupCache): array {
        $row = $metaCache[$id] ?? null;
        $group = $row['group'] ?? null;

        return [
            'id' => $id,
            'number' => $row['number'] ?? null,
            'sales' => $row['sales'] ?? null,
            'groupSales' => $group !== null ? ($groupCache[$group]['sales'] ?? null) : null,
            'groupMinNumber' => $group !== null ? ($groupCache[$group]['minNumber'] ?? null) : null,
        ];
    }, $ids);
};

$breakList = static function (array $ids) use ($connection, $liveVersion): array {
    if ($ids === []) {
        return $ids;
    }
    // a product outside the list that can't be a tie at the end of it: the best-selling perf product not in it
    $foreign = $connection->fetchOne(
        "SELECT LOWER(HEX(id)) FROM product WHERE product_number LIKE 'MNPERF-P-%' AND version_id = :live AND id NOT IN (:ids) AND child_count = 0 ORDER BY sales DESC, product_number ASC LIMIT 1",
        ['live' => $liveVersion, 'ids' => Uuid::fromHexToBytesList($ids)],
        ['ids' => ArrayParameterType::BINARY],
    );
    $ids[array_key_last($ids)] = (string) $foreign;

    return $ids;
};

/**
 * The served/SQL controls of one pair; $searches: the candidate searches the pair should run (0: none).
 *
 * @param array{ids: list<string>, served: int, sql: int, ms: float} $on
 * @param array{ids: list<string>, served: int, sql: int, ms: float} $off
 *
 * @return list<string> the failures
 */
$control = static function (string $label, array $on, array $off, int $searches): array {
    $failures = [];
    $expected = ['on served' => [$on['served'], $searches], 'on SQL' => [$on['sql'], 0], 'off served' => [$off['served'], 0], 'off SQL' => [$off['sql'], $searches]];
    foreach ($expected as $what => [$actual, $want]) {
        if ($actual !== $want) {
            $failures[] = sprintf('%s: %s %d, expected %d', $label, $what, $actual, $want);
        }
    }
    if ($searches === 0 && ($on['ids'] !== [] || $off['ids'] !== [])) {
        $failures[] = $label . ': products without a candidate search';
    }

    return $failures;
};

/**
 * --break-cutoff: replaces the last id of a full list whose last two groups tie with a product of the
 * same sales that is (in) or isn't (out) in the database result with the raised limit. Null: not applicable.
 *
 * @param list<string> $ids
 * @param list<string> $widerOff
 *
 * @return list<string>|null
 */
$breakCutoffList = static function (array $ids, array $widerOff, string $mode) use ($connection, $liveVersion, $meta, $groupOf, $salesOf, $limit): ?array {
    if (count($ids) < $limit) {
        return null;
    }
    $meta([...$ids, ...$widerOff]);
    $groups = array_map($groupOf, $ids);
    $lastSales = $salesOf($groups[count($groups) - 1]);
    if ($lastSales !== $salesOf($groups[count($groups) - 2])) {
        return null;
    }
    $replacement = null;
    if ($mode === 'in') {
        foreach (array_slice($widerOff, $limit) as $id) {
            if ($salesOf($groupOf($id)) === $lastSales && !in_array($groupOf($id), $groups, true)) {
                $replacement = $id;

                break;
            }
        }
    } else {
        $found = $connection->fetchOne(
            "SELECT LOWER(HEX(id)) FROM product WHERE product_number LIKE 'MNPERF-P-%' AND version_id = :live AND child_count = 0 AND parent_id IS NULL
             AND sales = :sales AND id NOT IN (:ids) ORDER BY product_number DESC LIMIT 1",
            ['live' => $liveVersion, 'sales' => $lastSales, 'ids' => Uuid::fromHexToBytesList([...$ids, ...$widerOff])],
            ['ids' => ArrayParameterType::BINARY],
        );
        $replacement = is_string($found) ? $found : null;
    }
    if ($replacement === null) {
        return null;
    }
    $ids[count($ids) - 1] = $replacement;

    return $ids;
};

$counts = [];
$findings = [];
$controlFailures = [];
$brokenCutoff = 0;
$started = microtime(true);

try {
    $log('Building the shopper contexts');
    $customerContext = $makeContext($customerId);
    $items = [];
    foreach (array_slice(array_map('strval', $state['cartProductIds']), 0, 10) as $productId) {
        $item = new LineItem($productId, LineItem::PRODUCT_LINE_ITEM_TYPE, $productId, 1);
        $item->setStackable(true);
        $item->setRemovable(true);
        $items[] = $item;
    }
    $cartService->add($cartService->getCart($customerContext->getToken(), $customerContext), $items, $customerContext);
    $guestContext = $makeContext(null);
    $contexts = ['customer' => $customerContext, 'guest' => $guestContext];
    $log(sprintf('Customer context: %d rule ids (cart of %d products); guest: %d rule ids. %d sources (%d variants), limit %d.',
        count($customerContext->getRuleIds()), count($items), count($guestContext->getRuleIds()), count($sources), $variantSources, $limit));

    $plan = [];
    foreach (array_keys($configs) as $name) {
        $plan[] = ['customer', $name];
    }
    $plan[] = ['guest', 'perf'];

    foreach ($plan as [$contextName, $configName]) {
        $key = $contextName . '/' . $configName;
        $counts[$key] = ['equal' => 0, 'a' => 0, 'b' => 0, 'c' => 0, 'aWithB' => 0, 'notSearched' => 0, 'emptyBoth' => 0, 'withTie' => 0, 'cutoffTie' => 0, 'withVariantGroup' => 0];
        $context = $contexts[$contextName];
        foreach ($sources as $sourceId) {
            $request = RecommendationRequest::forProduct($setups[$configName]->getId(), 'mn-recommendations', $sourceId);
            $on = $run($request, $setups[$configName], $context, true);
            $off = $run($request, $setups[$configName], $context, false);
            // a source either runs one candidate search on each side, or none (a rule without a value for it)
            $searches = $on['served'] > 0 || $on['sql'] > 0 || $off['sql'] > 0 ? 1 : 0;
            array_push($controlFailures, ...$control($key . ' source ' . $sourceId, $on, $off, $searches));
            if ($searches === 0) {
                ++$counts[$key]['notSearched'];

                continue;
            }
            if ($on['ids'] === [] && $off['ids'] === []) {
                ++$counts[$key]['emptyBoth'];
            }
            $exposed = $coverage($off['ids']);
            $counts[$key]['withTie'] += (int) $exposed['tie'];
            $counts[$key]['cutoffTie'] += (int) $exposed['cutoffTie'];
            $counts[$key]['withVariantGroup'] += (int) $exposed['variantGroup'];
            $wider = static fn (bool $openSearch): array => $run($request, $setups[$configName], $context, $openSearch, $limit + 24)['ids'];
            $onIds = $break ? $breakList($on['ids']) : $on['ids'];
            if ($breakCutoff !== null) {
                $brokenIds = $breakCutoffList($onIds, $wider(false), $breakCutoff);
                if ($brokenIds === null) {
                    continue;
                }
                $onIds = $brokenIds;
                ++$brokenCutoff;
            }
            $result = $classify($onIds, $off['ids'], $wider);
            ++$counts[$key][$result['class']];
            if ($result['class'] === 'a' && $result['representative']) {
                ++$counts[$key]['aWithB'];
            }
            if ($result['class'] !== 'equal') {
                $findings[] = [
                    'case' => $key,
                    'source' => $sourceId,
                    'sourceNumber' => (function () use ($sourceId, $meta, &$metaCache): ?string {
                        $meta([$sourceId]);

                        return $metaCache[$sourceId]['number'] ?? null;
                    })(),
                    'class' => $result['class'],
                    'representativeToo' => $result['representative'],
                    'detail' => $result['detail'],
                    'on' => $result['class'] === 'c' ? $describe($onIds) : $onIds,
                    'off' => $result['class'] === 'c' ? $describe($off['ids']) : $off['ids'],
                ];
            }
        }
        $log(sprintf('%-28s %s', $key, json_encode($counts[$key])));
    }

    // carts: 10 sources each, interleaved; explained through the per-source lists
    if ($cartCount > 0) {
        $key = 'customer/perf/cart';
        $counts[$key] = ['equal' => 0, 'explained' => 0, 'c' => 0];
        $cartSources = $pick($baseIds, $cartCount * 10, 3);
        foreach (array_chunk($cartSources, 10) as $cart) {
            if (count($cart) < 10) {
                break;
            }
            $request = (new RecommendationRequest($perfSetupId, 'cart'))->withSourceProductIds($cart);
            $on = $run($request, $setups['perf'], $customerContext, true);
            $off = $run($request, $setups['perf'], $customerContext, false);
            array_push($controlFailures, ...$control('cart ' . $cart[0], $on, $off, count($cart)));
            $onIds = $break ? $breakList($on['ids']) : $on['ids'];
            if ($onIds === $off['ids']) {
                ++$counts[$key]['equal'];

                continue;
            }
            $perSource = ['on' => [], 'off' => []];
            $classes = [];
            foreach ($cart as $sourceId) {
                // the same exclusions as in the cart: every cart product
                $single = (new RecommendationRequest($perfSetupId, 'cart'))->withSourceProductIds([$sourceId])->withExcludeProductIds($cart);
                $singleOnRun = $run($single, $setups['perf'], $customerContext, true);
                $singleOffRun = $run($single, $setups['perf'], $customerContext, false);
                array_push($controlFailures, ...$control('cart ' . $cart[0] . ' source ' . $sourceId, $singleOnRun, $singleOffRun, 1));
                $singleOn = $singleOnRun['ids'];
                $singleOff = $singleOffRun['ids'];
                $perSource['on'][] = $singleOn;
                $perSource['off'][] = $singleOff;
                $classes[] = $classify($singleOn, $singleOff, static fn (bool $openSearch): array => $run($single, $setups['perf'], $customerContext, $openSearch, $limit + 24)['ids'])['class'];
            }
            $consistent = RuleBasedType::interleave($perSource['on'], $limit) === $on['ids']
                && RuleBasedType::interleave($perSource['off'], $limit) === $off['ids'];
            $explained = $consistent && !$break && !in_array('c', $classes, true);
            ++$counts[$key][$explained ? 'explained' : 'c'];
            $findings[] = [
                'case' => $key,
                'source' => implode(',', $cart),
                'class' => $explained ? 'cart explained by ' . implode(',', array_unique($classes)) : 'c',
                'detail' => sprintf('per-source classes %s; interleaving of the per-source lists reproduces both cart lists: %s', json_encode(array_count_values($classes)), $consistent ? 'yes' : 'no'),
                'on' => $onIds,
                'off' => $off['ids'],
            ];
        }
        $log(sprintf('%-28s %s', $key, json_encode($counts[$key])));
    }
} finally {
    $dispatcher->removeListener(ElasticsearchEntitySearcherSearchedEvent::class, $listener);
    $driverProperty->setValue($connection, $driverConnection);
    foreach ($tokens as $token) {
        $connection->executeStatement('DELETE FROM cart WHERE token = :token', ['token' => $token]);
        $connection->executeStatement('DELETE FROM sales_channel_api_context WHERE token = :token', ['token' => $token]);
    }
}

$totals = ['equal' => 0, 'a' => 0, 'b' => 0, 'c' => 0, 'aWithB' => 0, 'notSearched' => 0, 'emptyBoth' => 0, 'withTie' => 0, 'cutoffTie' => 0, 'withVariantGroup' => 0];
foreach ($counts as $key => $row) {
    if (str_ends_with($key, '/cart')) {
        continue;
    }
    foreach (array_keys($totals) as $class) {
        $totals[$class] += $row[$class] ?? 0;
    }
}
$median = static function (array $values): float {
    sort($values);

    return $values === [] ? 0.0 : (float) $values[intdiv(count($values), 2)];
};
$summary = [
    'createdAt' => date(DATE_ATOM),
    'break' => $break,
    'breakEngine' => $breakEngine,
    'breakCutoff' => $breakCutoff,
    'brokenCutoffPairs' => $brokenCutoff,
    'sources' => count($sources),
    'variantSources' => $variantSources,
    'limit' => $limit,
    'customerRuleIds' => count($customerContext->getRuleIds()),
    'seconds' => round(microtime(true) - $started, 1),
    'msPerCall' => ['onMedian' => round($median($timings['on']), 1), 'offMedian' => round($median($timings['off']), 1), 'calls' => count($timings['on'])],
    'totals' => $totals,
    'perCase' => $counts,
    'controlFailures' => $controlFailures,
];
fwrite(STDOUT, json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
$classCExamples = array_values(array_filter($findings, static fn (array $finding): bool => $finding['class'] === 'c'));
foreach (array_slice($classCExamples, 0, 5) as $finding) {
    fwrite(STDOUT, '(c) ' . json_encode($finding, JSON_UNESCAPED_SLASHES) . PHP_EOL);
}
if (isset($options['json'])) {
    file_put_contents($options['json'], json_encode(['summary' => $summary, 'findings' => $findings], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $log('Written: ' . $options['json']);
}

exit($controlFailures === [] ? 0 : 1);
