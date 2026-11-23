<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RecentlyViewed;

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * A guest's recently viewed list, kept on the device for 30 days (R4).
 * Written only by the server (HttpOnly, SameSite=Lax), so it is never
 * trusted beyond its format: product ids are validated, and the pipeline
 * filters unavailable products anyway.
 *
 * Format (internal): "<product id hex>.<view time unix ms>" joined by "_",
 * newest first, about 940 bytes for the maximum of 20 entries.
 *
 * @internal
 */
final class GuestHistoryCookie
{
    public const NAME = 'mn-recently-viewed-list';

    private const ENTRY_SEPARATOR = '_';

    private const FIELD_SEPARATOR = '.';

    /** More entries than this in a cookie means it wasn't written by us. */
    private const MAX_PARSED_ENTRIES = 2 * RecentlyViewedList::MAX_ENTRIES;

    public static function has(Request $request): bool
    {
        return $request->cookies->has(self::NAME);
    }

    public static function read(Request $request, int $nowMs): RecentlyViewedList
    {
        $value = $request->cookies->get(self::NAME);
        if (!\is_string($value) || $value === '') {
            return RecentlyViewedList::empty();
        }

        return self::decode($value, $nowMs);
    }

    public static function decode(string $value, int $nowMs): RecentlyViewedList
    {
        $entries = [];
        foreach (\array_slice(explode(self::ENTRY_SEPARATOR, $value), 0, self::MAX_PARSED_ENTRIES) as $entry) {
            $fields = explode(self::FIELD_SEPARATOR, $entry);
            if (\count($fields) !== 2 || preg_match('/^[0-9a-f]{32}$/i', $fields[0]) !== 1 || !ctype_digit($fields[1])) {
                continue;
            }
            $id = strtolower($fields[0]);
            $entries[$id] = max($entries[$id] ?? 0, (int) $fields[1]);
        }

        return RecentlyViewedList::fromEntries($entries, $nowMs);
    }

    public static function encode(RecentlyViewedList $list): string
    {
        $entries = [];
        foreach ($list->getEntries() as $productId => $viewedAt) {
            $entries[] = $productId . self::FIELD_SEPARATOR . $viewedAt;
        }

        return implode(self::ENTRY_SEPARATOR, $entries);
    }

    /**
     * The cookie holding the list, valid for 30 days from now; an expired cookie for an empty list.
     */
    public static function create(RecentlyViewedList $list, Request $request, int $nowMs): Cookie
    {
        if ($list->isEmpty()) {
            return self::expire($request);
        }

        return Cookie::create(
            self::NAME,
            self::encode($list),
            intdiv($nowMs, 1000) + RecentlyViewedList::MAX_AGE_DAYS * 86_400,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        );
    }

    public static function expire(Request $request): Cookie
    {
        return Cookie::create(self::NAME, null, 1, '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX);
    }
}
