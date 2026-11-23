<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\AlsoBought;

use Mn\Recommendations\Type\AlsoBought\CoPurchaseSource;

/**
 * Co-purchase pairs given per test, for any sales channel. Applies the
 * threshold and limit it is asked for, like the table query, and records
 * every call.
 */
final class StaticCoPurchaseSource implements CoPurchaseSource
{
    /** @var list<array{salesChannelId: string, productIds: list<string>, minOrderCount: int, limit: int}> */
    public array $calls = [];

    /**
     * @param array<string, array<string, int>> $pairs source product id => related product id => shared orders
     */
    public function __construct(private readonly array $pairs)
    {
    }

    public function related(string $salesChannelId, array $productIds, int $minOrderCount, int $limit): array
    {
        $this->calls[] = ['salesChannelId' => $salesChannelId, 'productIds' => $productIds, 'minOrderCount' => $minOrderCount, 'limit' => $limit];

        $result = [];
        foreach ($productIds as $productId) {
            $related = array_filter($this->pairs[$productId] ?? [], static fn (int $count): bool => $count >= $minOrderCount);
            arsort($related);
            if ($related !== []) {
                $result[$productId] = \array_slice($related, 0, $limit, true);
            }
        }

        return $result;
    }
}
