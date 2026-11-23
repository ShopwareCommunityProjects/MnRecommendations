<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\AlsoBought;

/**
 * Reads the precomputed co-purchase pairs (see CoPurchaseIndexer).
 *
 * @internal
 */
interface CoPurchaseSource
{
    /**
     * The products ordered together with each source product in the sales
     * channel, with the number of shared orders, best first. Only pairs with
     * at least $minOrderCount shared orders, at most $limit per source (each
     * source's top $limit; a caller summing over sources sums these truncated lists).
     * Variant source ids count as their parent (the result is keyed by the
     * parent id, several variants of one parent count once); related ids are
     * parent ids or products without variants.
     *
     * @param list<string> $productIds lowercase hex ids
     *
     * @return array<string, array<string, int>> source product (parent) id => related product id => shared orders
     */
    public function related(string $salesChannelId, array $productIds, int $minOrderCount, int $limit): array;
}
