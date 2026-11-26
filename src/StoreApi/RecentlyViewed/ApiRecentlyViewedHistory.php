<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\RecentlyViewed;

use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedStore;
use Psr\Clock\ClockInterface;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\Clock\NativeClock;

/**
 * Recently viewed for Store API requests (R8–R10): the Store API version of
 * RecentlyViewedHistory, with the consent statement of the context token
 * (ApiSessionStore) instead of the consent cookie.
 *
 * - Guests (and guest accounts) keep their list in the context token's
 *   session row.
 * - Logged-in registered customers keep theirs in RecentlyViewedStore, the
 *   same list as in every storefront and headless sales channel of the shop
 *   (R9), written row by row exactly as in the storefront.
 * - Without recently-viewed consent nothing is read or written; clearing
 *   works without consent.
 *
 * @internal
 */
class ApiRecentlyViewedHistory
{
    public function __construct(
        private readonly ApiSessionStore $sessions,
        private readonly RecentlyViewedStore $store,
        private readonly ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * The shopper's recently viewed product ids, newest first; null without
     * recently-viewed consent on the context token.
     *
     * @return list<string>|null
     */
    public function consentedProductIds(SalesChannelContext $context): ?array
    {
        $session = $this->sessions->load($context->getToken(), $context->getSalesChannelId());
        if (!$session->hasRecentlyViewedConsent()) {
            return null;
        }

        $customerId = RecentlyViewedHistory::customerId($context);
        if ($customerId === null) {
            return $session->getGuestList()->getProductIds();
        }

        $now = $this->nowMs();

        return RecentlyViewedList::fromEntries(
            $this->store->fetch($customerId, $now - RecentlyViewedList::MAX_AGE_MS, RecentlyViewedList::MAX_ENTRIES),
            $now,
        )->getProductIds();
    }

    /**
     * Records a product view; without consent nothing is written.
     *
     * @return bool whether the view was recorded
     */
    public function record(string $productId, SalesChannelContext $context): bool
    {
        $productId = strtolower($productId);
        $customerId = RecentlyViewedHistory::customerId($context);
        if ($customerId === null) {
            // consent checked, list changed and written under the row lock: a clear or withdrawal at the same time is never undone
            return $this->sessions->recordGuestView($context->getToken(), $context->getSalesChannelId(), $productId);
        }

        if (!$this->sessions->load($context->getToken(), $context->getSalesChannelId())->hasRecentlyViewedConsent()) {
            return false;
        }

        // one row, not the whole list: concurrent views in several tabs all survive
        $now = $this->nowMs();
        $this->store->record($customerId, $productId, $now, $now - RecentlyViewedList::MAX_AGE_MS, RecentlyViewedList::MAX_ENTRIES);

        return true;
    }

    /**
     * Deletes the history: the context token's guest list and, for a
     * logged-in registered customer, the stored list (also on consent
     * withdrawal). Works without consent.
     */
    public function clear(SalesChannelContext $context): void
    {
        $session = $this->sessions->load($context->getToken(), $context->getSalesChannelId());
        if (!$session->getGuestList()->isEmpty()) {
            // a non-empty guest list implies consent: withdrawing it empties the list
            $this->sessions->saveGuestList($context->getToken(), $context->getSalesChannelId(), RecentlyViewedList::empty());
        }

        $customerId = RecentlyViewedHistory::customerId($context);
        if ($customerId !== null) {
            $this->store->clear($customerId);
        }
    }

    private function nowMs(): int
    {
        $now = $this->clock->now();

        return $now->getTimestamp() * 1000 + (int) $now->format('v');
    }
}
