<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

/**
 * A shopper's recently viewed products (R3, R5): product id => view time in
 * unix milliseconds, newest first, without duplicates, at most MAX_ENTRIES,
 * none older than MAX_AGE_MS. Immutable; every change returns a normalized copy.
 *
 * Pure list logic, shared by the guest cookie and the customer table.
 *
 * @internal
 */
final class RecentlyViewedList
{
    public const MAX_ENTRIES = 20;

    public const MAX_AGE_DAYS = 30;

    public const MAX_AGE_MS = self::MAX_AGE_DAYS * 86_400_000;

    /**
     * @param array<string, int> $entries normalized: newest first
     */
    private function __construct(private readonly array $entries)
    {
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Normalizes raw entries: lowercase ids, entries older than MAX_AGE_MS
     * dropped, newest first (ties keep the given order), cut to MAX_ENTRIES.
     *
     * @param array<array-key, int> $entries product id => view time (ms)
     */
    public static function fromEntries(array $entries, int $nowMs): self
    {
        $pairs = [];
        foreach ($entries as $id => $viewedAt) {
            $pairs[] = [(string) $id, $viewedAt];
        }

        return self::fromPairs($pairs, $nowMs);
    }

    /**
     * The product viewed now moves to the front (or is added there).
     */
    public function record(string $productId, int $nowMs): self
    {
        $productId = strtolower($productId);
        $entries = [[$productId, $nowMs]];
        foreach ($this->entries as $id => $viewedAt) {
            if ($id !== $productId) {
                $entries[] = [$id, $viewedAt];
            }
        }

        return self::fromPairs($entries, $nowMs);
    }

    /**
     * Both lists together by view time (the later view of a product wins),
     * newest first, at most MAX_ENTRIES (R5).
     */
    public function merge(self $other, int $nowMs): self
    {
        $entries = [];
        foreach ([$this->entries, $other->entries] as $list) {
            foreach ($list as $id => $viewedAt) {
                $entries[] = [$id, $viewedAt];
            }
        }

        return self::fromPairs($entries, $nowMs);
    }

    /**
     * @param list<array{string, int}> $pairs [product id, view time (ms)]; for a
     *                                       product viewed more than once the latest view counts
     */
    private static function fromPairs(array $pairs, int $nowMs): self
    {
        $latest = [];
        foreach ($pairs as [$id, $viewedAt]) {
            $id = strtolower($id);
            if ($id === '') {
                continue;
            }
            if (!isset($latest[$id]) || $viewedAt > $latest[$id]) {
                $latest[$id] = $viewedAt;
            }
        }

        $cutoff = $nowMs - self::MAX_AGE_MS;
        $latest = array_filter($latest, static fn (int $viewedAt): bool => $viewedAt > $cutoff);

        // uasort is stable: equal view times keep their given order
        uasort($latest, static fn (int $a, int $b): int => $b <=> $a);

        $normalized = [];
        foreach (\array_slice($latest, 0, self::MAX_ENTRIES, true) as $id => $viewedAt) {
            $normalized[(string) $id] = $viewedAt;
        }

        return new self($normalized);
    }

    /**
     * @return array<string, int> product id => view time (ms), newest first
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /**
     * @return list<string> newest first
     */
    public function getProductIds(): array
    {
        return array_map(strval(...), array_keys($this->entries));
    }

    public function count(): int
    {
        return \count($this->entries);
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }
}
