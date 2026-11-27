<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core\Double;

use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Aggregation\Bucket\TermsAggregation;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\AggregationResultCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\Bucket;
use Shopware\Core\Framework\DataAbstractionLayer\Search\AggregationResult\Bucket\TermsResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\Filter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\RangeFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelRepository;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * A sales channel product repository over in-memory products that evaluates
 * the filters the pipeline uses, so unit tests check what the criteria mean,
 * not how they're built. Products are returned in storage order (not the
 * criteria's id order), like a database would.
 *
 * Extends the (by PHPDoc) final repository like Shopware's own StaticSalesChannelRepository.
 *
 * @extends SalesChannelRepository<ProductCollection>
 */
class InMemoryProductRepository extends SalesChannelRepository // @phpstan-ignore class.extendsFinalByPhpDoc
{
    /** @var list<Criteria> */
    public array $searches = [];

    /** @var array<string, SalesChannelProductEntity> */
    private array $products = [];

    /** @var array<string, array<string, int>> product id => sales channel id => visibility */
    private array $visibilities = [];

    /**
     * @param list<array{product: SalesChannelProductEntity, visibilities: array<string, int>}> $products
     */
    public function __construct(array $products)
    {
        foreach ($products as $entry) {
            $this->products[$entry['product']->getId()] = $entry['product'];
            $this->visibilities[$entry['product']->getId()] = $entry['visibilities'];
        }
    }

    /**
     * @param array<string, int> $visibilities sales channel id => visibility
     *
     * @return array{product: SalesChannelProductEntity, visibilities: array<string, int>}
     */
    public static function product(string $id, array $visibilities, bool $active = true, int $availableStock = 10, ?string $parentId = null, int $childCount = 0, bool $isCloseout = false): array
    {
        $product = new SalesChannelProductEntity();
        // as core's hydrator does; EntitySearchResult asserts the name (zend.assertions=1)
        $product->internalSetEntityData('product', new FieldVisibility([]));
        $product->setId($id);
        $product->setParentId($parentId);
        $product->setActive($active);
        $product->setAvailableStock($availableStock);
        $product->setChildCount($childCount);
        $product->setIsCloseout($isCloseout);
        $product->setAvailable(!$isCloseout || $availableStock > 0);

        return ['product' => $product, 'visibilities' => $visibilities];
    }

    public function search(Criteria $criteria, SalesChannelContext $salesChannelContext): EntitySearchResult
    {
        $this->searches[] = $criteria;
        /** @var ProductCollection $products */
        $products = new ProductCollection($this->matching($criteria, $salesChannelContext));

        return new EntitySearchResult('product', $products->count(), $products, null, $criteria, $salesChannelContext->getContext());
    }

    public function aggregate(Criteria $criteria, SalesChannelContext $salesChannelContext): AggregationResultCollection
    {
        $results = new AggregationResultCollection();
        foreach ($criteria->getAggregations() as $aggregation) {
            if (!$aggregation instanceof TermsAggregation) {
                throw new \LogicException('Only terms aggregations are supported.');
            }
            $counts = [];
            foreach ($this->matching($criteria, $salesChannelContext) as $product) {
                $key = $this->value($product, $aggregation->getField(), $salesChannelContext);
                if (\is_string($key)) {
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
            $buckets = [];
            foreach ($counts as $key => $count) {
                $buckets[] = new Bucket((string) $key, $count, null);
            }
            $results->add(new TermsResult($aggregation->getName(), $buckets));
        }

        return $results;
    }

    public function searchIds(Criteria $criteria, SalesChannelContext $salesChannelContext): IdSearchResult
    {
        throw new \LogicException('Not used by the pipeline.');
    }

    /**
     * @return list<SalesChannelProductEntity>
     */
    private function matching(Criteria $criteria, SalesChannelContext $context): array
    {
        $ids = $criteria->getIds();
        $matching = [];
        foreach ($this->products as $id => $product) {
            if ($ids !== [] && !\in_array($id, $ids, true)) {
                continue;
            }
            foreach ($criteria->getFilters() as $filter) {
                if (!$this->matches($filter, $product, $context)) {
                    continue 2;
                }
            }
            $matching[] = $product;
        }

        return $matching;
    }

    private function matches(Filter $filter, SalesChannelProductEntity $product, SalesChannelContext $context): bool
    {
        if ($filter instanceof MultiFilter) {
            $results = array_map(fn (Filter $query): bool => $this->matches($query, $product, $context), $filter->getQueries());
            $result = match ($filter->getOperator()) {
                MultiFilter::CONNECTION_OR => \in_array(true, $results, true),
                MultiFilter::CONNECTION_XOR => \count(array_filter($results)) === 1,
                default => !\in_array(false, $results, true),
            };

            return $filter instanceof NotFilter ? !$result : $result;
        }

        if ($filter instanceof EqualsFilter) {
            return $this->value($product, $filter->getField(), $context) === $filter->getValue();
        }

        if ($filter instanceof EqualsAnyFilter) {
            return \in_array($this->value($product, $filter->getField(), $context), $filter->getValue(), true);
        }

        if ($filter instanceof RangeFilter) {
            $value = $this->value($product, $filter->getField(), $context);
            if (!\is_int($value)) {
                return false;
            }
            foreach ($filter->getParameters() as $operator => $limit) {
                $ok = match ($operator) {
                    RangeFilter::GT => $value > $limit,
                    RangeFilter::GTE => $value >= $limit,
                    RangeFilter::LT => $value < $limit,
                    RangeFilter::LTE => $value <= $limit,
                    default => throw new \LogicException('Unknown range operator ' . $operator),
                };
                if (!$ok) {
                    return false;
                }
            }

            return true;
        }

        throw new \LogicException('Filter not supported by the in-memory repository: ' . $filter::class);
    }

    private function value(SalesChannelProductEntity $product, string $field, SalesChannelContext $context): mixed
    {
        $visibility = $this->visibilities[$product->getId()][$context->getSalesChannelId()] ?? null;

        return match (preg_replace('/^product\./', '', $field)) {
            'id' => $product->getId(),
            'parentId' => $product->getParentId(),
            'active' => $product->getActive(),
            'availableStock' => $product->getAvailableStock(),
            'available' => $product->getAvailable(),
            'isCloseout' => $product->getIsCloseout(),
            'childCount' => $product->getChildCount(),
            'visibilities.visibility' => $visibility,
            // one visibility row per product and channel in these tests
            'visibilities.salesChannelId' => $visibility !== null ? $context->getSalesChannelId() : null,
            default => throw new \LogicException('Field not supported by the in-memory repository: ' . $field),
        };
    }
}
