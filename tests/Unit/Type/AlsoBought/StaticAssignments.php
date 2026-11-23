<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\AlsoBought;

use Mn\Recommendations\Assignment\AssignmentSource;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Own assignments per product, no parents and no categories. Records the
 * products asked for, and each batched lookup.
 */
final class StaticAssignments implements AssignmentSource
{
    /** @var list<string> */
    public array $asked = [];

    /** @var list<list<string>> the product ids of each productAssignmentsMany() call */
    public array $batches = [];

    /**
     * @param array<string, list<string>> $own product id => setup ids
     */
    public function __construct(private readonly array $own = [])
    {
    }

    public function productAssignments(string $productId): array
    {
        $this->asked[] = $productId;

        return ['parentId' => null, 'own' => $this->own[$productId] ?? [], 'parent' => []];
    }

    public function productAssignmentsMany(array $productIds): array
    {
        $this->batches[] = $productIds;
        $result = [];
        foreach ($productIds as $productId) {
            $result[$productId] = $this->productAssignments($productId);
        }

        return $result;
    }

    public function categoryPath(string $productId, SalesChannelContext $context): array
    {
        return [];
    }

    public function categoryPaths(array $productIds, SalesChannelContext $context): array
    {
        return [];
    }

    public function categoryAssignments(array $categoryIds): array
    {
        return [];
    }
}
