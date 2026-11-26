<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Session;

use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tracking\OriginCookie;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;

/**
 * The server-side state of one Store API context token (row of
 * mn_recommendation_api_session), immutable:
 *
 * - the consent statement (R10): recently viewed, statistics; both false
 *   without a statement. hasConsentStatement() tells "never stated" (a row
 *   that only holds origins or a report counter) from "stated false";
 * - customerId: set only while statistics consent is given, for
 *   attribution across the customer's sessions (R13);
 * - the guest's recently viewed list (R9);
 * - origins: the interaction memory for attribution (R13), the newest entry
 *   per product, at most 10, newest first, `ts` in unix seconds of the server;
 * - the report flood counter (R14).
 *
 * Read and written by ApiSessionStore.
 *
 * @internal
 *
 * @phpstan-import-type OriginEntry from OriginCookie
 */
final class ApiSession
{
    /**
     * @param list<OriginEntry> $origins newest first
     */
    public function __construct(
        private readonly bool $stored,
        private readonly bool $consentStated,
        private readonly bool $recentlyViewedConsent,
        private readonly bool $statisticsConsent,
        private readonly ?string $customerId,
        private readonly RecentlyViewedList $guestList,
        private readonly array $origins,
        private readonly ?int $reportWindowStart,
        private readonly int $reportCount,
    ) {
    }

    /**
     * No row: no consent, nothing recorded.
     */
    public static function empty(): self
    {
        return new self(false, false, false, false, null, RecentlyViewedList::empty(), [], null, 0);
    }

    /**
     * Whether a row exists for the token.
     */
    public function isStored(): bool
    {
        return $this->stored;
    }

    /**
     * Whether consent was ever stated for the token (setConsent(), or carried over on login).
     */
    public function hasConsentStatement(): bool
    {
        return $this->consentStated;
    }

    public function hasRecentlyViewedConsent(): bool
    {
        return $this->recentlyViewedConsent;
    }

    public function hasStatisticsConsent(): bool
    {
        return $this->statisticsConsent;
    }

    /**
     * The customer the row is linked to; only while statistics consent is given.
     */
    public function getCustomerId(): ?string
    {
        return $this->customerId;
    }

    public function getGuestList(): RecentlyViewedList
    {
        return $this->guestList;
    }

    /**
     * @return list<OriginEntry> newest first
     */
    public function getOrigins(): array
    {
        return $this->origins;
    }

    /**
     * Start of the current flood window (unix seconds), null before the first report.
     */
    public function getReportWindowStart(): ?int
    {
        return $this->reportWindowStart;
    }

    public function getReportCount(): int
    {
        return $this->reportCount;
    }

    public function withConsent(bool $recentlyViewed, bool $statistics, ?string $customerId): self
    {
        return new self(true, true, $recentlyViewed, $statistics, $statistics ? $customerId : null, $this->guestList, $this->origins, $this->reportWindowStart, $this->reportCount);
    }

    /**
     * The consent statement of $other (flags and whether it was stated), linked to $customerId while statistics consent is given.
     */
    public function withConsentOf(self $other, ?string $customerId): self
    {
        return new self(true, $other->consentStated, $other->recentlyViewedConsent, $other->statisticsConsent, $other->statisticsConsent ? $customerId : null, $this->guestList, $this->origins, $this->reportWindowStart, $this->reportCount);
    }

    public function withGuestList(RecentlyViewedList $guestList): self
    {
        return new self(true, $this->consentStated, $this->recentlyViewedConsent, $this->statisticsConsent, $this->customerId, $guestList, $this->origins, $this->reportWindowStart, $this->reportCount);
    }

    /**
     * @param list<OriginEntry> $origins any order; normalized to the newest per product, newest first, at most 10
     */
    public function withOrigins(array $origins): self
    {
        return new self(true, $this->consentStated, $this->recentlyViewedConsent, $this->statisticsConsent, $this->customerId, $this->guestList, self::normalizeOrigins($origins), $this->reportWindowStart, $this->reportCount);
    }

    public function withReportWindow(?int $start, int $count): self
    {
        return new self(true, $this->consentStated, $this->recentlyViewedConsent, $this->statisticsConsent, $this->customerId, $this->guestList, $this->origins, $start, $count);
    }

    /**
     * The newest entry per product, newest first (stable: of two entries with
     * the same timestamp the earlier in the list wins), at most $limit
     * (default 10, null: all).
     *
     * @param list<OriginEntry> $origins
     *
     * @return list<OriginEntry>
     */
    public static function normalizeOrigins(array $origins, ?int $limit = StoreApiConventions::SESSION_MAX_ORIGINS): array
    {
        // usort is stable: equal timestamps keep their given order
        usort($origins, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);

        $normalized = [];
        foreach ($origins as $entry) {
            if (!isset($normalized[$entry['productId']])) {
                $normalized[$entry['productId']] = $entry;
            }
        }

        return \array_slice(array_values($normalized), 0, $limit);
    }
}
