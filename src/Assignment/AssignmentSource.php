<?php declare(strict_types=1);

namespace Mn\Recommendations\Assignment;

use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * Storage access for AssignmentResolver. Ids are lowercase hex; setup ids are
 * ordered by assignment position.
 *
 * @internal
 */
interface AssignmentSource
{
    /**
     * The product's own assignments and, for a variant, its parent's.
     *
     * @return array{parentId: string|null, own: list<string>, parent: list<string>}|null null for an unknown product
     */
    public function productAssignments(string $productId): ?array;

    /**
     * productAssignments() for several products, in one query.
     *
     * @param list<string> $productIds lowercase
     *
     * @return array<string, array{parentId: string|null, own: list<string>, parent: list<string>}> keyed by product id; unknown products are left out
     */
    public function productAssignmentsMany(array $productIds): array;

    /**
     * The path to the product's category in the sales channel: its main category
     * for the channel, else the category Shopware's SEO breadcrumb picks.
     *
     * @return array<string, string|null> category id => name in the context language,
     *                                    from the root to the product's category; empty when there is none
     */
    public function categoryPath(string $productId, SalesChannelContext $context): array;

    /**
     * categoryPath() for several products, batched: the same category as
     * categoryPath() for each product.
     *
     * @param list<string> $productIds lowercase
     *
     * @return array<string, array<string, string|null>> keyed by product id; products without a category are left out
     */
    public function categoryPaths(array $productIds, SalesChannelContext $context): array;

    /**
     * The assignments of several categories, in one query.
     *
     * @param list<string> $categoryIds
     *
     * @return array<string, list<string>> keyed by category id; categories without assignments are left out
     */
    public function categoryAssignments(array $categoryIds): array;
}
