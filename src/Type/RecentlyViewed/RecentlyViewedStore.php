<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

/**
 * Storage of the logged-in customers' recently viewed lists (R4): the same
 * list on every device. Guests keep theirs in GuestHistoryCookie.
 *
 * @internal
 */
interface RecentlyViewedStore
{
    /**
     * The customer's entries viewed after $sinceMs, newest first, at most $limit.
     *
     * @return array<string, int> product id (lowercase hex) => view time (unix ms)
     */
    public function fetch(string $customerId, int $sinceMs, int $limit): array;

    /**
     * Records one view atomically: upserts only this product's row, then
     * deletes the customer's rows beyond the $keep newest and those viewed
     * before $sinceMs. Concurrent views (several tabs) don't overwrite each other.
     */
    public function record(string $customerId, string $productId, int $viewedAtMs, int $sinceMs, int $keep): void;

    /**
     * Makes the stored list equal to $list: writes its entries and deletes
     * every other entry of the customer (trim to the list's maximum).
     */
    public function replace(string $customerId, RecentlyViewedList $list): void;

    /**
     * Deletes the customer's whole list (consent revoked, resolved Q6).
     */
    public function clear(string $customerId): void;

    /**
     * Deletes the entries of all customers viewed before $beforeMs.
     *
     * @return int the number of deleted entries
     */
    public function purge(int $beforeMs): int;
}
