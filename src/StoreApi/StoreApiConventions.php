<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi;

use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Cms\RecommendationsElementData;
use Mn\Recommendations\Tracking\TrackingConventions;
use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedList;

/**
 * Every convention of the Store API (FEAT-0008) in one place: route paths
 * and names, apiAliases, request and response field names, error codes,
 * consent keys, report event types and the limits and windows of the API
 * session. The HTTP contract built from these values is public
 * (docs/compatibility.md); this class is not.
 *
 * Paths are the full request paths; OPENAPI_PATHS holds the same paths
 * without the `/store-api` prefix, as Shopware's OpenAPI schema writes them.
 *
 * @internal
 */
final class StoreApiConventions
{
    public const PATH_PREFIX = '/store-api';

    /* Routes: name, path, methods */

    public const ROUTE_SETUP = 'store-api.mn-recommendations.setup';

    public const PATH_SETUP = '/store-api/mn-recommendations/setup/{setupId}';

    public const ROUTE_PLACEMENT = 'store-api.mn-recommendations.placement';

    public const PATH_PLACEMENT = '/store-api/mn-recommendations/placement/{placement}';

    public const ROUTE_ASSIGNED = 'store-api.mn-recommendations.assigned';

    public const PATH_ASSIGNED = '/store-api/mn-recommendations/product/{productId}/assigned';

    public const ROUTE_RECENTLY_VIEWED = 'store-api.mn-recommendations.recently-viewed';

    public const PATH_RECENTLY_VIEWED = '/store-api/mn-recommendations/recently-viewed';

    public const ROUTE_RECENTLY_VIEWED_RECORD = 'store-api.mn-recommendations.recently-viewed.record';

    public const PATH_RECENTLY_VIEWED_RECORD = '/store-api/mn-recommendations/recently-viewed/record';

    public const ROUTE_RECENTLY_VIEWED_CLEAR = 'store-api.mn-recommendations.recently-viewed.clear';

    public const PATH_RECENTLY_VIEWED_CLEAR = '/store-api/mn-recommendations/recently-viewed';

    public const ROUTE_CONSENT = 'store-api.mn-recommendations.consent';

    public const PATH_CONSENT = '/store-api/mn-recommendations/consent';

    public const ROUTE_CONSENT_UPDATE = 'store-api.mn-recommendations.consent.update';

    public const PATH_CONSENT_UPDATE = '/store-api/mn-recommendations/consent';

    public const ROUTE_EVENTS = 'store-api.mn-recommendations.events';

    public const PATH_EVENTS = '/store-api/mn-recommendations/events';

    /**
     * Every route: name => [path, methods]. The OpenAPI test checks each one.
     *
     * @var array<string, array{string, list<string>}>
     */
    public const ROUTES = [
        self::ROUTE_SETUP => [self::PATH_SETUP, ['GET', 'POST']],
        self::ROUTE_PLACEMENT => [self::PATH_PLACEMENT, ['GET', 'POST']],
        self::ROUTE_ASSIGNED => [self::PATH_ASSIGNED, ['GET', 'POST']],
        self::ROUTE_RECENTLY_VIEWED => [self::PATH_RECENTLY_VIEWED, ['GET', 'POST']],
        self::ROUTE_RECENTLY_VIEWED_RECORD => [self::PATH_RECENTLY_VIEWED_RECORD, ['POST']],
        self::ROUTE_RECENTLY_VIEWED_CLEAR => [self::PATH_RECENTLY_VIEWED_CLEAR, ['DELETE']],
        self::ROUTE_CONSENT => [self::PATH_CONSENT, ['GET']],
        self::ROUTE_CONSENT_UPDATE => [self::PATH_CONSENT_UPDATE, ['POST']],
        self::ROUTE_EVENTS => [self::PATH_EVENTS, ['POST']],
    ];

    /* apiAliases of the response objects */

    public const ALIAS_RECOMMENDATION = 'mn_recommendations_recommendation';

    public const ALIAS_ASSIGNED = 'mn_recommendations_assigned';

    public const ALIAS_RECENTLY_VIEWED = 'mn_recommendations_recently_viewed';

    public const ALIAS_CONSENT = 'mn_recommendations_consent';

    /** The same alias as the storefront's RecommendationsElementData: `layout` stays where docs/compatibility.md promises it. */
    public const ALIAS_ELEMENT = 'mn_recommendations_element';

    public const ALIAS_ELEMENT_ITEM = 'mn_recommendations_element_item';

    /* Request parameters */

    public const PARAM_SETUP_ID = 'setupId';

    public const PARAM_PLACEMENT = 'placement';

    public const PARAM_PRODUCT_ID = 'productId';

    public const PARAM_SOURCE_PRODUCT_IDS = 'sourceProductIds';

    public const PARAM_EVENTS = 'events';

    /** At most this many `sourceProductIds`; more give MN_RECOMMENDATIONS__INVALID_PARAMETER. */
    public const MAX_SOURCE_PRODUCT_IDS = 10;

    /* Consent keys (request body and ConsentStruct fields) */

    public const CONSENT_RECENTLY_VIEWED = 'recentlyViewed';

    public const CONSENT_STATISTICS = 'statistics';

    /* Element */

    /** Placement name of the setup route's results and of element items. */
    public const ELEMENT_PLACEMENT = RecommendationsCmsElementResolver::PLACEMENT;

    public const PRESENTATION_STACKED = RecommendationsElementData::PRESENTATION_STACKED;

    public const PRESENTATION_TABS = RecommendationsElementData::PRESENTATION_TABS;

    /** Element item carries its recommendation. */
    public const MODE_DIRECT = 'direct';

    /** Element item of a shopper-specific setup: no products, load them through the setup route. */
    public const MODE_DEFERRED = 'deferred';

    /* Report events (POST events) */

    public const EVENT_FIELD_TYPE = 'type';

    public const EVENT_FIELD_SETUP_ID = 'setupId';

    public const EVENT_FIELD_PLACEMENT = 'placement';

    public const EVENT_FIELD_PAGE_TYPE = 'pageType';

    public const EVENT_FIELD_PRODUCT_ID = 'productId';

    public const EVENT_IMPRESSION = 'impression';

    public const EVENT_CLICK = 'click';

    public const EVENT_ADD_TO_CART = 'addToCart';

    /**
     * Report event type => beacon event code (TrackingConventions).
     *
     * @var array<string, string>
     */
    public const EVENT_CODES = [
        self::EVENT_IMPRESSION => TrackingConventions::EVENT_IMPRESSION,
        self::EVENT_CLICK => TrackingConventions::EVENT_CLICK,
        self::EVENT_ADD_TO_CART => TrackingConventions::EVENT_ADD_TO_CART,
    ];

    /** Page types of the element (pageType); empty for every other placement. */
    public const PAGE_TYPES = TrackingConventions::PAGE_TYPES;

    /** Per report, the beacon's limits. */
    public const REPORT_MAX_EVENTS = TrackingConventions::BEACON_MAX_EVENTS;

    public const REPORT_MAX_BYTES = TrackingConventions::BEACON_MAX_BYTES;

    /** Flood window: at most this many events per context token per window; a report over it is dropped whole. */
    public const REPORT_MAX_EVENTS_PER_WINDOW = 300;

    public const REPORT_WINDOW_SECONDS = 600;

    /* Error codes (RecommendationsStoreApiException) */

    public const ERROR_INVALID_ID = 'MN_RECOMMENDATIONS__INVALID_ID';

    public const ERROR_INVALID_PARAMETER = 'MN_RECOMMENDATIONS__INVALID_PARAMETER';

    public const ERROR_PLACEMENT_NOT_FOUND = 'MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND';

    public const ERROR_PRODUCT_NOT_FOUND = 'MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND';

    /* API session (mn_recommendation_api_session) */

    public const TABLE_SESSION = 'mn_recommendation_api_session';

    /** Origins in a session row: the newest per product, at most this many (as the origin cookie). */
    public const SESSION_MAX_ORIGINS = TrackingConventions::ORIGIN_MAX_ENTRIES;

    /** "Same visit" in the Store API: the same context token and at most this long since the interaction (R13). */
    public const VISIT_WINDOW_SECONDS = TrackingConventions::VISIT_BACKSTOP_SECONDS;

    /** Attribution window with statistics consent (R13). */
    public const CONSENT_WINDOW_SECONDS = TrackingConventions::CONSENT_WINDOW_SECONDS;

    /** Purge: rows not updated for this long (the maximum age of recently viewed). */
    public const SESSION_MAX_AGE_SECONDS = RecentlyViewedList::MAX_AGE_DAYS * 86400;

    /** Purge: rows without any consent not updated for this long (they only hold same-visit state). */
    public const SESSION_NO_CONSENT_MAX_AGE_SECONDS = 86400;

    /** Purge: rows per DELETE statement. */
    public const PURGE_BATCH_SIZE = 10000;

    private function __construct()
    {
    }

    /**
     * The path as Shopware's OpenAPI schema writes it (without `/store-api`).
     */
    public static function openApiPath(string $path): string
    {
        return str_starts_with($path, self::PATH_PREFIX) ? substr($path, \strlen(self::PATH_PREFIX)) : $path;
    }
}
