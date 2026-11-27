<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration;

use Shopware\Elasticsearch\Framework\ElasticsearchHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * @internal
 *
 * Runs a callable with core's OpenSearch search (and indexing) switched off, through core's own
 * test switch ElasticsearchHelper::setEnabled(false), so core's searcher runs every search on
 * MySQL. The previous values of both flags are restored exactly in finally (through reflection:
 * the helper has no getter), also when the callable throws.
 *
 * Without shopware/elasticsearch (or without its helper in the container) there is no OpenSearch
 * to switch off: the callable runs directly.
 *
 * Used by OpenSearchTestCase (withCoreSearchOff(), withIndexFrozen()) and by tests that pin the
 * database path whatever the shop's search engine is (PriceRuleScopeTest).
 */
trait CoreOpenSearchSwitch
{
    abstract protected static function container(): ContainerInterface;

    /**
     * @template T
     *
     * @param callable(): T $callable
     *
     * @return T
     */
    protected static function withCoreOpenSearchOff(callable $callable): mixed
    {
        if (!class_exists(ElasticsearchHelper::class) || !static::container()->has(ElasticsearchHelper::class)) {
            return $callable();
        }
        $helper = static::container()->get(ElasticsearchHelper::class);
        \assert($helper instanceof ElasticsearchHelper);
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
