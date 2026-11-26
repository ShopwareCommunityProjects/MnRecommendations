<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\OpenSearch;

use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use OpenSearch\Client;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexer;
use Shopware\Core\Content\Product\DataAbstractionLayer\ProductIndexingMessage;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 *
 * Base class of the OpenSearch integration tests (FEAT-0009). They run only in a shop where core
 * uses OpenSearch for product searches: in the test shop inside a locked slot after
 * `tests/opensearch/switch.sh on` (which also sets refresh_after_bulk, so documents written by a
 * test are searchable at once), in CI in the `integration-opensearch` job.
 *
 * Without OpenSearch every test of a subclass is skipped; with
 * MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1 it fails instead (no silent green, LRN-0043).
 *
 * Helpers:
 *   - requireOpenSearch(): skip or fail (called by setUp());
 *   - recorder(): the started CandidateSearchRecorder (rule-based candidate searches OpenSearch served);
 *   - withCoreSearchOff($callable): runs $callable with core's OpenSearch switched off (the MySQL
 *     reference path for parity, R2 at kernel level);
 *   - withIndexFrozen($callable): runs $callable (a write) without updating the index, to simulate
 *     an index that hasn't caught up (R4, R5);
 *   - reindex($ids): brings the index up to date for these products (also deleted ones), then refreshIndex();
 *   - refreshIndex(): makes indexed documents searchable now;
 *   - resetRequestState(): services_resetter->reset() (called in setUp() and tearDown()); resets the
 *     plugin's per-request failure breaker, which otherwise leaks between tests.
 *
 * withCoreSearchOff() and withIndexFrozen() use ElasticsearchHelper::setEnabled(false), core's
 * switch for tests. It switches searching and indexing together; the previous values of both are
 * restored exactly (through reflection, the helper has no getter) in finally.
 */
abstract class OpenSearchTestCase extends IntegrationTestCase
{
    public const REQUIRED_ENV = 'MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED';

    private ?CandidateSearchRecorder $candidateRecorder = null;

    protected function setUp(): void
    {
        static::requireOpenSearch();
        parent::setUp();
        static::resetRequestState();
    }

    protected function tearDown(): void
    {
        try {
            $this->candidateRecorder?->stop();
            $this->candidateRecorder = null;
            static::resetRequestState();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Resets the services tagged kernel.reset, as the kernel does between requests. Among them is
     * the plugin's per-request OpenSearch failure breaker (OpenSearchUsage, a private service),
     * which would otherwise leak from one test (or one simulated request) into the next. Call it
     * between two requests inside a test too, for example between the "on" and the "off" run.
     */
    protected static function resetRequestState(): void
    {
        $resetter = static::container()->get('services_resetter');
        static::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
    }

    /**
     * Skips the test unless core searches products in OpenSearch and the product index exists;
     * fails instead with MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1.
     */
    protected static function requireOpenSearch(): void
    {
        $reason = self::openSearchUnavailableReason();
        if ($reason === null) {
            return;
        }
        if (getenv(self::REQUIRED_ENV) === '1') {
            static::fail('OpenSearch is required (' . self::REQUIRED_ENV . '=1) but unavailable: ' . $reason);
        }
        static::markTestSkipped('OpenSearch unavailable: ' . $reason . ' (tests/opensearch/README.md).');
    }

    protected static function elasticsearchHelper(): ElasticsearchHelper
    {
        return static::service(ElasticsearchHelper::class);
    }

    protected static function openSearchClient(): Client
    {
        return static::service(Client::class);
    }

    /**
     * The product index alias, e.g. "sw_product".
     */
    protected static function productIndexName(): string
    {
        return static::elasticsearchHelper()->getIndexName(static::service(ProductDefinition::class));
    }

    /**
     * Makes every document written so far searchable (the index refreshes on its own only every second).
     */
    protected static function refreshIndex(): void
    {
        static::openSearchClient()->indices()->refresh(['index' => static::productIndexName()]);
    }

    /**
     * Updates the index for these products the way a product write does (the product indexer,
     * whose ProductIndexerEvent core's ProductUpdater turns into index updates; deleted products
     * are removed from the index), then refreshes it. Also for cleanup, in finally.
     *
     * @param list<string> $productIds
     */
    protected static function reindex(array $productIds): void
    {
        $productIds = array_values(array_unique(array_map('strtolower', $productIds)));
        if ($productIds === []) {
            return;
        }
        $indexer = static::service(EntityIndexerRegistry::class)->getIndexer('product.indexer');
        static::assertInstanceOf(ProductIndexer::class, $indexer);
        $indexer->handle(new ProductIndexingMessage($productIds, null, Context::createDefaultContext()));
        static::refreshIndex();
    }

    /**
     * Runs $callable with core's OpenSearch search (and indexing) switched off, so core's
     * searcher runs every search on MySQL: the reference path for parity tests.
     *
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     */
    protected static function withCoreSearchOff(callable $callable): mixed
    {
        return self::withHelperDisabled($callable);
    }

    /**
     * Runs $callable (a product write) while core neither indexes nor searches with OpenSearch:
     * MySQL gets the change, the index keeps the old documents. Searches after the callable see
     * the stale index until reindex().
     *
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     */
    protected static function withIndexFrozen(callable $callable): mixed
    {
        return self::withHelperDisabled($callable);
    }

    /**
     * The recorder of rule-based candidate searches served by OpenSearch, started on first use
     * and stopped in tearDown().
     */
    protected function recorder(): CandidateSearchRecorder
    {
        if ($this->candidateRecorder === null) {
            $dispatcher = static::container()->get('event_dispatcher');
            static::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
            $this->candidateRecorder = new CandidateSearchRecorder($dispatcher);
            $this->candidateRecorder->start();
        }

        return $this->candidateRecorder;
    }

    private static function openSearchUnavailableReason(): ?string
    {
        if (!class_exists(ElasticsearchHelper::class)) {
            return 'shopware/elasticsearch is not installed';
        }
        $container = static::container();
        if (!$container->has(ElasticsearchHelper::class) || !$container->has(Client::class)) {
            return 'core\'s OpenSearch services are not in the container';
        }
        $criteria = new Criteria();
        $criteria->addState(Criteria::STATE_ELASTICSEARCH_AWARE);
        if (!static::elasticsearchHelper()->allowSearch(static::service(ProductDefinition::class), Context::createDefaultContext(), $criteria)) {
            return 'core doesn\'t search products in OpenSearch (SHOPWARE_ES_ENABLED is off)';
        }
        try {
            if (!static::openSearchClient()->ping()) {
                return 'OpenSearch doesn\'t answer';
            }
            if (!static::openSearchClient()->indices()->existsAlias(['name' => static::productIndexName()])) {
                return 'no product index alias ' . static::productIndexName() . ' (run bin/console es:index --no-queue)';
            }
        } catch (\Throwable $e) {
            return 'OpenSearch doesn\'t answer (' . $e->getMessage() . ')';
        }

        return null;
    }

    /**
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     */
    private static function withHelperDisabled(callable $callable): mixed
    {
        $helper = static::elasticsearchHelper();
        $search = new \ReflectionProperty(ElasticsearchHelper::class, 'searchEnabled');
        $indexing = new \ReflectionProperty(ElasticsearchHelper::class, 'indexingEnabled');
        $previous = [$search->getValue($helper), $indexing->getValue($helper)];
        $helper->setEnabled(false);
        try {
            return $callable();
        } finally {
            $search->setValue($helper, $previous[0]);
            $indexing->setValue($helper, $previous[1]);
        }
    }
}
