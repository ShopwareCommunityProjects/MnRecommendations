<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\AlsoBought;

use Mn\Recommendations\Assignment\AssignmentSource;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Own assignments per product, no parents and no categories. Records the
 * products asked for.
 */
final class StaticAssignments implements AssignmentSource
{
    /** @var list<string> */
    public array $asked = [];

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

    public function categoryPath(string $productId, SalesChannelContext $context): array
    {
        return [];
    }

    public function categoryAssignments(array $categoryIds): array
    {
        return [];
    }
}
