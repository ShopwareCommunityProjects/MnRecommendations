<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Psr\Clock\ClockInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads, records, clears and merges a shopper's recently viewed list (R1–R5):
 * guests in GuestHistoryCookie, logged-in customers in RecentlyViewedStore.
 * Reads and writes require the consent cookie (R2); clearing doesn't.
 *
 * Guest accounts (checkout without registration) count as guests: they can't
 * log in on another device, so their list stays in the cookie.
 *
 * @internal
 */
class RecentlyViewedHistory
{
    public function __construct(
        private readonly RecentlyViewedStore $store,
        private readonly ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * The shopper's recently viewed product ids, newest first; empty without consent.
     *
     * @return list<string>
     */
    public function productIds(?Request $request, SalesChannelContext $context): array
    {
        if ($request === null || !ConsentCookie::isGiven($request)) {
            return [];
        }

        return $this->load($request, $context)->getProductIds();
    }

    /**
     * Records a product view. Without consent nothing is written.
     * For a guest the changed cookie is added to the response.
     *
     * @return bool whether the view was recorded
     */
    public function record(string $productId, Request $request, SalesChannelContext $context, Response $response): bool
    {
        if (!ConsentCookie::isGiven($request)) {
            return false;
        }

        $now = $this->nowMs();
        $productId = strtolower($productId);

        $customerId = self::customerId($context);
        if ($customerId !== null) {
            // one row, not the whole list: concurrent views in several tabs all survive
            $this->store->record($customerId, $productId, $now, $now - RecentlyViewedList::MAX_AGE_MS, RecentlyViewedList::MAX_ENTRIES);

            return true;
        }

        $list = GuestHistoryCookie::read($request, $now)->record($productId, $now);
        $response->headers->setCookie(GuestHistoryCookie::create($list, $request, $now));

        return true;
    }

    /**
     * Deletes the history: the guest cookie and, for a customer, the stored
     * list (consent revoked, resolved Q6). Works without consent.
     */
    public function clear(Request $request, SalesChannelContext $context, Response $response): void
    {
        $response->headers->setCookie(GuestHistoryCookie::expire($request));

        $customerId = self::customerId($context);
        if ($customerId !== null) {
            $this->store->clear($customerId);
        }
    }

    /**
     * Merges the guest cookie's list into the customer's stored list by view
     * time (R5). Without consent nothing is merged. The caller expires the cookie.
     */
    public function mergeGuestHistory(Request $request, string $customerId): void
    {
        if (!ConsentCookie::isGiven($request)) {
            return;
        }

        $this->mergeListIntoCustomer(GuestHistoryCookie::read($request, $this->nowMs()), $customerId);
    }

    /**
     * Merges a guest's list into the customer's stored list by view time (R5):
     * the later view of a product wins, newest first, at most 20. The one
     * merge rule of the storefront login (guest cookie) and the Store API
     * login (the context token's guest list). Doesn't check consent: the
     * caller does.
     */
    public function mergeListIntoCustomer(RecentlyViewedList $list, string $customerId): void
    {
        if ($list->isEmpty()) {
            return;
        }

        $now = $this->nowMs();
        $this->store->replace($customerId, $this->loadCustomer($customerId, $now)->merge($list, $now));
    }

    /**
     * Deletes stored entries older than the maximum age (R3).
     *
     * @return int the number of deleted entries
     */
    public function purge(): int
    {
        return $this->store->purge($this->nowMs() - RecentlyViewedList::MAX_AGE_MS);
    }

    /**
     * The id of a logged-in, registered customer; null for guests and guest accounts.
     */
    public static function customerId(SalesChannelContext $context): ?string
    {
        $customer = $context->getCustomer();
        if ($customer === null || $customer->getGuest()) {
            return null;
        }

        return $customer->getId();
    }

    private function load(Request $request, SalesChannelContext $context): RecentlyViewedList
    {
        $now = $this->nowMs();
        $customerId = self::customerId($context);

        return $customerId !== null ? $this->loadCustomer($customerId, $now) : GuestHistoryCookie::read($request, $now);
    }

    private function loadCustomer(string $customerId, int $now): RecentlyViewedList
    {
        return RecentlyViewedList::fromEntries(
            $this->store->fetch($customerId, $now - RecentlyViewedList::MAX_AGE_MS, RecentlyViewedList::MAX_ENTRIES),
            $now,
        );
    }

    private function nowMs(): int
    {
        $now = $this->clock->now();

        return $now->getTimestamp() * 1000 + (int) $now->format('v');
    }
}
