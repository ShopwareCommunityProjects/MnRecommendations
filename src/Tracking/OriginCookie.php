<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the origin cookie mn-recommendation-origins, format v1, written by
 * the storefront (mn-recommendation-tracking/origin-store.js; format and
 * samples in tests/fixtures/tracking/origin-cookie.json, architecture.md
 * section 2):
 *
 *   1~<lastSeen>~<entry>_<entry>...   entry = <productId>.<setupId>.<placement>.<pageType>.<ts>
 *
 * Invalid entries are dropped one by one; the first entry per product and
 * the first 10 entries are kept. The time windows are applied by the caller.
 * Never throws.
 *
 * @internal
 *
 * @phpstan-type OriginEntry array{productId: string, setupId: string, placement: string, pageType: string, ts: int}
 * @phpstan-type Origins array{lastSeen: int, entries: list<OriginEntry>}
 */
class OriginCookie
{
    private const ID_PATTERN = '/^[0-9a-fA-F]{32}$/D';

    private const BASE36_PATTERN = '/^[0-9a-z]{1,10}$/D';

    private const ENCODED_PLACEMENT_PATTERN = '/^(?:[A-Za-z0-9-]|%[0-9A-Fa-f]{2})+$/D';

    private const PLACEMENT_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}$/D';

    /**
     * The raw value of a cookie, read from the Cookie header. PHP url-decodes
     * cookie values when it fills $_COOKIE (and so $request->cookies), which
     * would turn the percent-encoded separators of a placement into real ones.
     */
    public static function rawValue(Request $request, string $name): ?string
    {
        $header = $request->headers->get('cookie');
        if ($header === null || $header === '') {
            return null;
        }

        foreach (explode(';', $header) as $pair) {
            $index = strpos($pair, '=');
            if ($index !== false && trim(substr($pair, 0, $index)) === $name) {
                return trim(substr($pair, $index + 1));
            }
        }

        return null;
    }

    /**
     * @return Origins|null
     */
    public function parse(string $value): ?array
    {
        if ($value === '') {
            return null;
        }

        $parts = explode('~', $value);
        if (\count($parts) !== 3 || $parts[0] !== (string) TrackingConventions::ORIGIN_COOKIE_VERSION) {
            return null;
        }

        $lastSeen = self::base36($parts[1]);
        if ($lastSeen === null) {
            return null;
        }

        $entries = [];
        $seen = [];
        foreach ($parts[2] === '' ? [] : explode('_', $parts[2]) as $raw) {
            if (\count($entries) >= TrackingConventions::ORIGIN_MAX_ENTRIES) {
                break;
            }
            $entry = self::entry($raw);
            if ($entry !== null && !isset($seen[$entry['productId']])) {
                $seen[$entry['productId']] = true;
                $entries[] = $entry;
            }
        }

        return ['lastSeen' => $lastSeen, 'entries' => $entries];
    }

    /**
     * @return OriginEntry|null
     */
    private static function entry(string $raw): ?array
    {
        $parts = explode('.', $raw);
        if (\count($parts) !== 5) {
            return null;
        }
        [$productId, $setupId, $encodedPlacement, $pageToken, $rawTs] = $parts;

        // Uuid::isValid() accepts lowercase hex only (LRN-0001): the pattern allows both, the result is lowercase
        if (preg_match(self::ID_PATTERN, $productId) !== 1 || preg_match(self::ID_PATTERN, $setupId) !== 1) {
            return null;
        }

        $placement = self::placement($encodedPlacement);
        $ts = self::base36($rawTs);
        if ($placement === null || $ts === null) {
            return null;
        }

        if ($pageToken === TrackingConventions::EMPTY_PAGE_TYPE_TOKEN) {
            $pageType = '';
        } elseif (\in_array($pageToken, TrackingConventions::PAGE_TYPES, true)) {
            $pageType = $pageToken;
        } else {
            return null;
        }

        return [
            'productId' => strtolower($productId),
            'setupId' => strtolower($setupId),
            'placement' => $placement,
            'pageType' => $pageType,
            'ts' => $ts,
        ];
    }

    private static function placement(string $encoded): ?string
    {
        if (preg_match(self::ENCODED_PLACEMENT_PATTERN, $encoded) !== 1) {
            return null;
        }
        $decoded = rawurldecode($encoded);

        return preg_match(self::PLACEMENT_PATTERN, $decoded) === 1 ? $decoded : null;
    }

    private static function base36(string $value): ?int
    {
        if (preg_match(self::BASE36_PATTERN, $value) !== 1) {
            return null;
        }

        return intval($value, 36);
    }
}
