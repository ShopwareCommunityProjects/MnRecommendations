<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Type\RecentlyViewed;

use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedStore;

/**
 * In-memory RecentlyViewedStore: customer id => product id => view time (ms), newest first.
 */
class StaticRecentlyViewedStore implements RecentlyViewedStore
{
    /** @var array<string, array<string, int>> */
    public array $lists = [];

    /** @var list<string> */
    public array $writes = [];

    public function fetch(string $customerId, int $sinceMs, int $limit): array
    {
        $entries = array_filter($this->lists[$customerId] ?? [], static fn (int $viewedAt): bool => $viewedAt > $sinceMs);
        arsort($entries);

        return \array_slice($entries, 0, $limit, true);
    }

    public function record(string $customerId, string $productId, int $viewedAtMs, int $sinceMs, int $keep): void
    {
        $this->writes[] = 'record:' . $customerId . ':' . $productId;
        $entries = $this->lists[$customerId] ?? [];
        $entries[$productId] = max($entries[$productId] ?? 0, $viewedAtMs);
        $entries = array_filter($entries, static fn (int $viewedAt): bool => $viewedAt > $sinceMs);
        arsort($entries);
        $this->lists[$customerId] = \array_slice($entries, 0, $keep, true);
    }

    public function replace(string $customerId, RecentlyViewedList $list): void
    {
        $this->writes[] = 'replace:' . $customerId;
        $this->lists[$customerId] = $list->getEntries();
    }

    public function clear(string $customerId): void
    {
        $this->writes[] = 'clear:' . $customerId;
        unset($this->lists[$customerId]);
    }

    public function purge(int $beforeMs): int
    {
        $this->writes[] = 'purge:' . $beforeMs;
        $deleted = 0;
        foreach ($this->lists as $customerId => $entries) {
            $kept = array_filter($entries, static fn (int $viewedAt): bool => $viewedAt >= $beforeMs);
            $deleted += \count($entries) - \count($kept);
            $this->lists[$customerId] = $kept;
        }

        return $deleted;
    }
}
