<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;

/**
 * Every convention value of recommendation tracking (FEAT-0004) in one place.
 * The storefront JS (mn-recommendation-tracking/) uses the same values; the
 * formats are shared through tests/fixtures/tracking/*.json.
 *
 * @internal
 */
final class TrackingConventions
{
    /** Config key of the setting "Count recommendation statistics" (R24), per sales channel, default false. */
    public const CONFIG_KEY = 'MnRecommendations.config.trackingEnabled';

    /** Consent cookie of the "Statistics" entry (R11) and its accepted value. */
    public const CONSENT_COOKIE = 'mn-recommendation-statistics';

    public const CONSENT_VALUE = '1';

    /** Origin cookie (interaction memory for attribution, R4), format version 1. */
    public const ORIGIN_COOKIE = 'mn-recommendation-origins';

    public const ORIGIN_COOKIE_VERSION = 1;

    /** Beacon body version. */
    public const BEACON_VERSION = 1;

    /** Placement name of the Shopping Experiences element; the only placement with a page type. */
    public const ELEMENT_PLACEMENT = RecommendationsCmsElementResolver::PLACEMENT;

    /** Page types of the element; '' for every other placement. */
    public const PAGE_TYPES = ['product', 'category', 'home', 'landing', 'other'];

    /** An empty page type in the origin cookie. */
    public const EMPTY_PAGE_TYPE_TOKEN = '-';

    /** Beacon event codes: impression, click, add to cart. */
    public const EVENT_IMPRESSION = 'i';

    public const EVENT_CLICK = 'c';

    public const EVENT_ADD_TO_CART = 'a';

    public const EVENT_TYPES = [self::EVENT_IMPRESSION, self::EVENT_CLICK, self::EVENT_ADD_TO_CART];

    /** Origin cookie: at most this many entries, the newest per product. */
    public const ORIGIN_MAX_ENTRIES = 10;

    /** Attribution window with consent (R4b). */
    public const CONSENT_WINDOW_SECONDS = 7 * 86400;

    /** Server-side backstop for the visit without consent (R4a, R9). */
    public const VISIT_BACKSTOP_SECONDS = 86400;

    /** A visit ends after this long without a page view (JS side). */
    public const VISIT_IDLE_SECONDS = 30 * 60;

    /** Beacon limits (R23). */
    public const BEACON_MAX_EVENTS = 50;

    public const BEACON_MAX_BYTES = 16 * 1024;

    /** Daily totals are kept this many calendar months (R13). */
    public const RETENTION_MONTHS = 13;

    /** Privilege for reading the statistics (R20). */
    public const PRIVILEGE = 'mn_recommendation_statistics:read';

    public const TABLE_DAILY_STAT = 'mn_recommendation_daily_stat';

    public const TABLE_ORDER_LINE_ORIGIN = 'mn_recommendation_order_line_origin';

    private function __construct()
    {
    }

    /**
     * The first day (Y-m-d, UTC) that is still kept: the same day 13 calendar
     * months before today, clamped to the last day of that month (2026-03-31
     * gives 2025-02-28; DateTime's '-13 months' would overflow into March).
     * Shared by the purge and the statistics reader.
     */
    public static function retentionCutoff(\DateTimeImmutable $todayUtc): string
    {
        $today = $todayUtc->setTimezone(new \DateTimeZone('UTC'));
        $month = $today->modify('first day of this month')->modify('-' . self::RETENTION_MONTHS . ' months');
        $day = min((int) $today->format('j'), (int) $month->format('t'));

        return $month->format('Y-m-') . str_pad((string) $day, 2, '0', \STR_PAD_LEFT);
    }
}
