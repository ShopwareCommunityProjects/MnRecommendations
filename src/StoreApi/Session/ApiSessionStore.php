<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Session;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tracking\OriginCookie;
use Mn\Recommendations\Type\RecentlyViewed\DbalRecentlyViewedStore;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Clock\NativeClock;

/**
 * The Store API session (table mn_recommendation_api_session): consent,
 * guest list, origins and flood counter per context token (R9, R10, R13,
 * R14). DBAL only.
 *
 * - The token is hashed (SHA-256, binary) before every query; the raw token
 *   is never stored.
 * - A row belongs to one sales channel; a row of another sales channel
 *   reads as empty and is overwritten by the next write.
 * - Reads tolerate a missing table (code deployed before `plugin:update`):
 *   an empty session, no consent.
 * - Writes never fail the request: database errors are logged at warning
 *   level and the write is dropped.
 * - Every write runs in a transaction on the locked row and sets
 *   updated_at, which the purge uses. The locking read of a token without a
 *   row takes a gap lock, so two first writes of the same token at the same
 *   time can deadlock: a transaction that fails with a retryable error
 *   (deadlock, lock wait timeout) is run again, up to MAX_ATTEMPTS times in
 *   all, unless it runs inside a caller's transaction (which the error has
 *   rolled back).
 * - All times come from the clock (server time, never the client's).
 *
 * @internal
 *
 * @phpstan-import-type OriginEntry from OriginCookie
 *
 * @phpstan-type NewOrigin array{productId: string, setupId: string, placement: string, pageType: string}
 */
class ApiSessionStore
{
    public const TABLE = StoreApiConventions::TABLE_SESSION;

    /** Attempts of a write transaction that fails with a retryable error. */
    public const MAX_ATTEMPTS = 3;

    private const ID_PATTERN = '/^[0-9a-f]{32}$/D';

    private const PLACEMENT_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}$/D';

    private const COLUMNS = '`sales_channel_id`, `customer_id`, `consent_stated`, `consent_recently_viewed`, `consent_statistics`, `recently_viewed`, `origins`, `report_window_start`, `report_count`';

    public function __construct(
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock = new NativeClock(),
    ) {
    }

    /**
     * The binary SHA-256 of a context token, the table's key.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token, true);
    }

    /**
     * The token's session in the sales channel; empty without a row or table.
     */
    public function load(string $token, string $salesChannelId): ApiSession
    {
        try {
            $row = $this->connection->fetchAssociative(
                'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `token_hash` = :hash',
                ['hash' => self::hashToken($token)],
            );
        } catch (TableNotFoundException) {
            return ApiSession::empty();
        }

        return $this->hydrate($row, $salesChannelId, $this->now());
    }

    /**
     * States consent; null keeps a statement as it is (R10).
     *
     * - Withdrawing recently viewed empties the token's guest list (the
     *   customer's stored list is the caller's: RecentlyViewedHistory).
     * - With statistics consent, $customerId (a logged-in registered
     *   customer) is linked for attribution across sessions; withdrawing it
     *   unlinks the customer and drops origins older than the visit window.
     *
     * @return ApiSession the stored state (the previous one if the write failed)
     */
    public function setConsent(string $token, string $salesChannelId, ?string $customerId, ?bool $recentlyViewed, ?bool $statistics): ApiSession
    {
        $customerId = $customerId !== null ? strtolower($customerId) : null;

        return $this->mutate('setConsent', $token, $salesChannelId, static function (ApiSession $session, \DateTimeImmutable $now) use ($customerId, $recentlyViewed, $statistics): ApiSession {
            $recentlyViewed ??= $session->hasRecentlyViewedConsent();
            $statistics ??= $session->hasStatisticsConsent();

            $changed = $session->withConsent($recentlyViewed, $statistics, $customerId ?? $session->getCustomerId());
            if (!$recentlyViewed) {
                $changed = $changed->withGuestList(RecentlyViewedList::empty());
            }
            if (!$statistics) {
                $visitStart = $now->getTimestamp() - StoreApiConventions::VISIT_WINDOW_SECONDS;
                $changed = $changed->withOrigins(array_values(array_filter(
                    $changed->getOrigins(),
                    static fn (array $entry): bool => $entry['ts'] >= $visitStart,
                )));
            }

            return $changed;
        }) ?? $this->load($token, $salesChannelId);
    }

    /**
     * Stores the guest's recently viewed list (R9). Nothing is stored without
     * recently-viewed consent on the token.
     *
     * @return bool whether the list was stored
     */
    public function saveGuestList(string $token, string $salesChannelId, RecentlyViewedList $list): bool
    {
        $stored = false;
        $this->mutate('saveGuestList', $token, $salesChannelId, static function (ApiSession $session) use ($list, &$stored): ?ApiSession {
            $stored = false; // again on a retried attempt
            if (!$session->hasRecentlyViewedConsent()) {
                return null;
            }
            $stored = true;

            return $session->withGuestList($list);
        });

        return $stored;
    }

    /**
     * Records a guest's product view (R8, R9): the product moves to the front
     * of the token's guest list at the server's time now. Read, changed and
     * written under the row lock, with consent checked there, so a clear or a
     * withdrawal at the same time is never undone. Nothing is stored without
     * recently-viewed consent on the token.
     *
     * @return bool whether the view was recorded
     */
    public function recordGuestView(string $token, string $salesChannelId, string $productId): bool
    {
        $productId = strtolower($productId);
        $stored = false;
        $this->mutate('recordGuestView', $token, $salesChannelId, static function (ApiSession $session, \DateTimeImmutable $now) use ($productId, &$stored): ?ApiSession {
            $stored = false; // again on a retried attempt
            if (!$session->hasRecentlyViewedConsent()) {
                return null;
            }
            $stored = true;

            return $session->withGuestList($session->getGuestList()->record($productId, $now->getTimestamp() * 1000 + (int) $now->format('v')));
        });

        return $stored;
    }

    /**
     * Remembers clicks and add to cart for attribution (R13): each entry gets
     * the server's time now; the newest entry per product wins (within the
     * list, a later entry is newer), at most 10 are kept.
     *
     * @param list<NewOrigin> $entries
     */
    public function addOrigins(string $token, string $salesChannelId, array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $this->mutate('addOrigins', $token, $salesChannelId, static function (ApiSession $session, \DateTimeImmutable $now) use ($entries): ApiSession {
            $ts = $now->getTimestamp();
            $new = [];
            // newest first: the last entry of the report is the most recent interaction
            foreach (array_reverse($entries) as $entry) {
                $new[] = [
                    'productId' => strtolower($entry['productId']),
                    'setupId' => strtolower($entry['setupId']),
                    'placement' => $entry['placement'],
                    'pageType' => $entry['pageType'],
                    'ts' => $ts,
                ];
            }

            return $session->withOrigins([...$new, ...$session->getOrigins()]);
        });
    }

    /**
     * Counts a report of $events events in the token's flood window (R14):
     * at most REPORT_MAX_EVENTS_PER_WINDOW events per REPORT_WINDOW_SECONDS.
     * A report that would exceed it is not counted and gives false; it is
     * dropped whole. A failed write gives false too.
     */
    public function countReport(string $token, string $salesChannelId, int $events): bool
    {
        if ($events < 1) {
            return true;
        }

        $allowed = false;
        $this->mutate('countReport', $token, $salesChannelId, static function (ApiSession $session, \DateTimeImmutable $now) use ($events, &$allowed): ?ApiSession {
            $allowed = false; // again on a retried attempt
            $start = $session->getReportWindowStart();
            $count = $session->getReportCount();
            $nowSeconds = $now->getTimestamp();
            if ($start === null || $start > $nowSeconds || $nowSeconds - $start >= StoreApiConventions::REPORT_WINDOW_SECONDS) {
                $start = $nowSeconds;
                $count = 0;
            }
            if ($count + $events > StoreApiConventions::REPORT_MAX_EVENTS_PER_WINDOW) {
                return null;
            }
            $allowed = true;

            return $session->withReportWindow($start, $count + $events);
        });

        return $allowed;
    }

    /**
     * On login (R9, R13), from the old (guest) token to the new one:
     *
     * - Consent: carried over only when the old token has a consent
     *   statement (setConsent() was called for it, even with false). Then
     *   the old token's flags replace the new token's, so a withdrawal right
     *   before login wins. Without a statement (a row that only holds
     *   origins or a report counter) the new token keeps its own consent.
     * - customer_id: the customer, while the resulting statistics consent is
     *   given; none without it, and none for $customerId null (a guest
     *   account, which can't log in again on another device).
     * - Origins: both tokens' origins, the newest per product, at most 10.
     * - The guest list is emptied (the caller has merged it into the
     *   customer's list); the old row is deleted.
     * - The flood counter: the new token's, or the old one's if the new
     *   token has no row yet.
     *
     * Without a row for the old token nothing happens.
     */
    public function transfer(string $oldToken, string $newToken, string $salesChannelId, ?string $customerId): void
    {
        $customerId = $customerId !== null ? strtolower($customerId) : null;
        $oldHash = self::hashToken($oldToken);
        $newHash = self::hashToken($newToken);

        try {
            $this->transactional(function (Connection $connection) use ($oldHash, $newHash, $salesChannelId, $customerId): void {
                $now = $this->now();
                $old = $this->hydrate($this->lockRow($connection, $oldHash), $salesChannelId, $now);
                if (!$old->isStored()) {
                    return;
                }

                $target = $oldHash === $newHash ? $old : $this->hydrate($this->lockRow($connection, $newHash), $salesChannelId, $now);
                if (!$target->isStored()) {
                    $target = $target->withReportWindow($old->getReportWindowStart(), $old->getReportCount());
                }
                $consent = $old->hasConsentStatement() ? $old : $target;
                $target = $target
                    ->withConsentOf($consent, $customerId)
                    ->withOrigins([...$old->getOrigins(), ...($oldHash === $newHash ? [] : $target->getOrigins())])
                    ->withGuestList(RecentlyViewedList::empty());

                $this->write($connection, $newHash, $salesChannelId, $target, $now);
                if ($oldHash !== $newHash) {
                    $connection->executeStatement('DELETE FROM `' . self::TABLE . '` WHERE `token_hash` = :hash', ['hash' => $oldHash]);
                }
            });
        } catch (DbalException $e) {
            $this->logFailure('transfer', $e);
        }
    }

    /**
     * Origins of the customer's sessions with statistics consent, updated
     * and interacted with since $since, optionally of one sales channel
     * only: the newest entry per product, newest first (attribution across
     * sessions, R13).
     *
     * @return list<OriginEntry>
     */
    public function originsForCustomer(string $customerId, \DateTimeImmutable $since, ?string $salesChannelId = null): array
    {
        $parameters = ['customerId' => Uuid::fromHexToBytes(strtolower($customerId)), 'since' => self::dateTime($since)];
        $channelCondition = '';
        if ($salesChannelId !== null) {
            $channelCondition = ' AND `sales_channel_id` = :salesChannelId';
            $parameters['salesChannelId'] = Uuid::fromHexToBytes(strtolower($salesChannelId));
        }

        try {
            /** @var list<string|null> $values */
            $values = $this->connection->fetchFirstColumn(
                'SELECT `origins` FROM `' . self::TABLE . '`
                 WHERE `customer_id` = :customerId AND `updated_at` >= :since AND `consent_statistics` = 1' . $channelCondition,
                $parameters,
            );
        } catch (TableNotFoundException) {
            return [];
        }

        $sinceSeconds = $since->getTimestamp();
        $entries = [];
        foreach ($values as $value) {
            foreach (self::decodeOrigins($value) as $entry) {
                if ($entry['ts'] >= $sinceSeconds) {
                    $entries[] = $entry;
                }
            }
        }

        return ApiSession::normalizeOrigins($entries, null);
    }

    /**
     * Deletes rows not updated for 30 days, and rows without any consent not
     * updated for 24 hours, in batches.
     *
     * @return int the number of deleted rows
     */
    public function purge(): int
    {
        $now = $this->now()->getTimestamp();
        $deleted = 0;

        try {
            $deleted += $this->deleteInBatches(
                '`updated_at` < :before',
                ['before' => self::dateTime($now - StoreApiConventions::SESSION_MAX_AGE_SECONDS)],
            );
            $deleted += $this->deleteInBatches(
                '`updated_at` < :before AND `consent_recently_viewed` = 0 AND `consent_statistics` = 0',
                ['before' => self::dateTime($now - StoreApiConventions::SESSION_NO_CONSENT_MAX_AGE_SECONDS)],
            );
        } catch (DbalException $e) {
            $this->logFailure('purge', $e);
        }

        return $deleted;
    }

    /**
     * Reads the row under a lock, applies $change and writes the result.
     * $change returns null for "no change".
     *
     * @param \Closure(ApiSession, \DateTimeImmutable): ?ApiSession $change
     *
     * @return ApiSession|null the new state, the unchanged one, or null if the database failed
     */
    private function mutate(string $operation, string $token, string $salesChannelId, \Closure $change): ?ApiSession
    {
        $hash = self::hashToken($token);

        try {
            return $this->transactional(function (Connection $connection) use ($hash, $salesChannelId, $change): ApiSession {
                $now = $this->now();
                $session = $this->hydrate($this->lockRow($connection, $hash), $salesChannelId, $now);
                $changed = $change($session, $now);
                if ($changed === null) {
                    return $session;
                }
                $this->write($connection, $hash, $salesChannelId, $changed, $now);

                return $changed;
            });
        } catch (DbalException $e) {
            $this->logFailure($operation, $e);

            return null;
        }
    }

    /**
     * Connection::transactional(), run again on a retryable error (deadlock,
     * lock wait timeout) up to MAX_ATTEMPTS times in all. Inside a caller's
     * transaction it isn't retried: the error has rolled that back.
     *
     * @template T
     *
     * @param \Closure(Connection): T $func
     *
     * @return T
     */
    private function transactional(\Closure $func): mixed
    {
        $retry = !$this->connection->isTransactionActive();
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $this->connection->transactional($func);
            } catch (RetryableException $e) {
                if (!$retry || $attempt >= self::MAX_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @return array<string, mixed>|false
     */
    private function lockRow(Connection $connection, string $hash): array|false
    {
        return $connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' FROM `' . self::TABLE . '` WHERE `token_hash` = :hash FOR UPDATE',
            ['hash' => $hash],
        );
    }

    private function write(Connection $connection, string $hash, string $salesChannelId, ApiSession $session, \DateTimeImmutable $now): void
    {
        $guestList = $session->getGuestList();
        $origins = array_map(static fn (array $entry): array => [
            'p' => $entry['productId'],
            's' => $entry['setupId'],
            'pl' => $entry['placement'],
            'g' => $entry['pageType'],
            'ts' => $entry['ts'],
        ], $session->getOrigins());
        $windowStart = $session->getReportWindowStart();
        $customerId = $session->hasStatisticsConsent() ? $session->getCustomerId() : null;

        $connection->executeStatement(
            'INSERT INTO `' . self::TABLE . '` (`token_hash`, ' . self::COLUMNS . ', `updated_at`)
             VALUES (:hash, :salesChannelId, :customerId, :consentStated, :consentRecentlyViewed, :consentStatistics, :recentlyViewed, :origins, :windowStart, :reportCount, :updatedAt)
             ON DUPLICATE KEY UPDATE
                `sales_channel_id` = VALUES(`sales_channel_id`),
                `customer_id` = VALUES(`customer_id`),
                `consent_stated` = VALUES(`consent_stated`),
                `consent_recently_viewed` = VALUES(`consent_recently_viewed`),
                `consent_statistics` = VALUES(`consent_statistics`),
                `recently_viewed` = VALUES(`recently_viewed`),
                `origins` = VALUES(`origins`),
                `report_window_start` = VALUES(`report_window_start`),
                `report_count` = VALUES(`report_count`),
                `updated_at` = VALUES(`updated_at`)',
            [
                'hash' => $hash,
                'salesChannelId' => Uuid::fromHexToBytes(strtolower($salesChannelId)),
                'customerId' => $customerId !== null ? Uuid::fromHexToBytes($customerId) : null,
                'consentStated' => $session->hasConsentStatement() ? 1 : 0,
                'consentRecentlyViewed' => $session->hasRecentlyViewedConsent() ? 1 : 0,
                'consentStatistics' => $session->hasStatisticsConsent() ? 1 : 0,
                'recentlyViewed' => $guestList->isEmpty() ? null : json_encode($guestList->getEntries(), \JSON_THROW_ON_ERROR),
                'origins' => $origins === [] ? null : json_encode($origins, \JSON_THROW_ON_ERROR),
                'windowStart' => $windowStart !== null ? self::dateTime($windowStart) : null,
                'reportCount' => $session->getReportCount(),
                'updatedAt' => self::dateTime($now),
            ],
        );
    }

    /**
     * @param array<string, mixed>|false $row
     */
    private function hydrate(array|false $row, string $salesChannelId, \DateTimeImmutable $now): ApiSession
    {
        if ($row === false || !\is_string($row['sales_channel_id']) || $row['sales_channel_id'] !== Uuid::fromHexToBytes(strtolower($salesChannelId))) {
            return ApiSession::empty();
        }

        $statistics = (bool) $row['consent_statistics'];
        $customerId = \is_string($row['customer_id']) && $statistics ? Uuid::fromBytesToHex($row['customer_id']) : null;
        $windowStart = \is_string($row['report_window_start']) ? intdiv(DbalRecentlyViewedStore::toMilliseconds($row['report_window_start']), 1000) : null;
        $nowMs = $now->getTimestamp() * 1000 + (int) $now->format('v');

        return new ApiSession(
            true,
            (bool) $row['consent_stated'],
            (bool) $row['consent_recently_viewed'],
            $statistics,
            $customerId,
            RecentlyViewedList::fromEntries(self::decodeGuestList($row['recently_viewed']), $nowMs),
            ApiSession::normalizeOrigins(self::decodeOrigins($row['origins'])),
            $windowStart,
            (int) $row['report_count'],
        );
    }

    /**
     * @return array<string, int> product id => view time (ms); invalid entries dropped
     */
    private static function decodeGuestList(mixed $value): array
    {
        $data = self::decodeJson($value);
        $entries = [];
        foreach ($data as $productId => $viewedAt) {
            if (\is_string($productId) && preg_match(self::ID_PATTERN, $productId) === 1 && \is_int($viewedAt)) {
                $entries[$productId] = $viewedAt;
            }
        }

        return $entries;
    }

    /**
     * @return list<OriginEntry> invalid entries dropped
     */
    private static function decodeOrigins(mixed $value): array
    {
        $entries = [];
        foreach (self::decodeJson($value) as $entry) {
            if (!\is_array($entry)) {
                continue;
            }
            $productId = $entry['p'] ?? null;
            $setupId = $entry['s'] ?? null;
            $placement = $entry['pl'] ?? null;
            $pageType = $entry['g'] ?? null;
            $ts = $entry['ts'] ?? null;
            if (!\is_string($productId) || preg_match(self::ID_PATTERN, $productId) !== 1
                || !\is_string($setupId) || preg_match(self::ID_PATTERN, $setupId) !== 1
                || !\is_string($placement) || preg_match(self::PLACEMENT_PATTERN, $placement) !== 1
                || !\is_string($pageType) || ($pageType !== '' && !\in_array($pageType, StoreApiConventions::PAGE_TYPES, true))
                || !\is_int($ts)) {
                continue;
            }
            $entries[] = ['productId' => $productId, 'setupId' => $setupId, 'placement' => $placement, 'pageType' => $pageType, 'ts' => $ts];
        }

        return $entries;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decodeJson(mixed $value): array
    {
        if (!\is_string($value) || $value === '') {
            return [];
        }

        try {
            $data = json_decode($value, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return \is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function deleteInBatches(string $condition, array $parameters): int
    {
        $deleted = 0;
        do {
            $affected = (int) $this->connection->executeStatement(
                'DELETE FROM `' . self::TABLE . '` WHERE ' . $condition . ' LIMIT ' . StoreApiConventions::PURGE_BATCH_SIZE,
                $parameters,
            );
            $deleted += $affected;
        } while ($affected >= StoreApiConventions::PURGE_BATCH_SIZE);

        return $deleted;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * A UTC DATETIME(3) string of a time or unix seconds.
     */
    private static function dateTime(\DateTimeImmutable|int $time): string
    {
        if (\is_int($time)) {
            return DbalRecentlyViewedStore::toDateTime($time * 1000);
        }

        return DbalRecentlyViewedStore::toDateTime($time->getTimestamp() * 1000 + (int) $time->format('v'));
    }

    private function logFailure(string $operation, DbalException $e): void
    {
        $this->logger->warning('MnRecommendations: Store API session ' . $operation . ' failed: ' . $e->getMessage(), ['exception' => $e]);
    }
}
