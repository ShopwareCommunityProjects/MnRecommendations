<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\Admin;

use Mn\Recommendations\Tracking\StatisticsReader;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Recommendation statistics for the administration (FEAT-0004 R14–R20). All
 * routes need the privilege mn_recommendation_statistics:read; the order
 * route also order:read. Ids are accepted in any case and returned in
 * lowercase. Days are UTC days (Y-m-d). Revenue is gross, in the default
 * currency (line total ÷ the order's currency factor), rounded to 2 decimals,
 * always a JSON number with a fraction (15.0); counters are integers;
 * orders cancelled now are excluded from orders and revenue. Rates
 * (click-through, conversion) are not returned: the administration
 * calculates them from the sums. Errors: 400 with
 * {"errors": [{"status": "400", "detail": "..."}]}.
 *
 * POST /api/_action/mn-recommendations/statistics
 *   Body (every key optional):
 *     {"salesChannelId": "<id>"|null,   null or missing: all sales channels
 *      "setupId": "<id>"|null,          null or missing: all setups
 *      "from": "Y-m-d", "to": "Y-m-d",  both inclusive; both or neither (neither: the last 30 days, today included)
 *      "figure": "impressions|clicks|addToCart|orders|revenue",  ranks the groups of a split series (default impressions)
 *      "split": "none|setup|placement"}                          the series split (default none)
 *   The period is clamped to the retention window (earliestDay, 13 months,
 *   the same day the purge keeps) and to today; 400 when nothing is left,
 *   when from > to, or for an invalid id, date, figure or split.
 *   Response:
 *     {"period": {"from", "to", "earliestDay", "today"},   the clamped period actually read
 *      "filter": {"salesChannelId": "<id>"|null, "setupId": "<id>"|null},
 *      "currency": {"id", "isoCode", "symbol", "decimals"}, the default currency
 *      "setups": [{"setupId", "name": string|null, "deleted": bool,
 *                  "impressions", "clicks", "addToCart", "orders", "revenue"}, ...],
 *      "placements": [{"key", "placement", "pageType", "impressions", "clicks", "addToCart", "orders", "revenue"}, ...],
 *      "series": {"figure", "split",
 *                 "granularity": "day"|"month",           "month" for periods longer than 92 days
 *                 "days": ["Y-m-d", ...],                  every day of the period, ascending; for "month"
 *                                                          the first day of every month of the period
 *                                                          (the partial first and last months included)
 *                 "total": Values,
 *                 "groups": [{"key", "setupId": string|null, "name": string|null, "deleted": bool,
 *                             "placement": string|null, "pageType": string|null, "values": Values}, ...],
 *                 "others": Values|null}}
 *     Values = {"impressions": [int per day], "clicks": [...], "addToCart": [...], "orders": [...], "revenue": [float per day]},
 *     aligned with "days" (days without data are 0); for "month" one value per month, summed over
 *     the month's days within the period. The tables don't depend on the granularity.
 *   setups: one row per setup with any figure in the period, sorted by
 *   impressions (descending). A deleted setup has "deleted": true and the
 *   name it had when an attributed order was placed, else null.
 *   placements: one row per placement and page type; "pageType" is "" except
 *   for the Shopping Experiences element ("mn-recommendations"), whose rows
 *   are split by page type (product, category, home, landing, other).
 *   "key" is the placement, or "<placement>|<pageType>" for the element.
 *   series: split "none" has "groups": [] and "others": null; split "setup"
 *   gives groups with setupId/name/deleted (placement and pageType null),
 *   split "placement" groups with placement/pageType (setupId null, deleted
 *   false), "key" as in the tables. At most 10 groups, ranked by the sum of
 *   "figure" over the period; the remaining groups are summed up in "others"
 *   (null when there are none). Orders count distinct orders per day (or
 *   month) and group, so a group's orders may add up to more than the total.
 *   Revenue is rounded per day (or month) in the series and per group in the tables,
 *   so sums of rounded values can differ from a total by a few cents.
 *
 * GET /api/_action/mn-recommendations/statistics/setup/{setupId}
 *   The setup's figures of the last 30 days (today included) over all sales
 *   channels (R18):
 *     {"setupId", "from", "to", "impressions", "clicks", "addToCart", "orders", "revenue",
 *      "currency": {"id", "isoCode", "symbol", "decimals"}}
 *   A setup without figures (or unknown) gets zeros. 400 for an invalid id.
 *
 * GET /api/_action/mn-recommendations/statistics/order/{orderId}
 *   The origins of the order's attributed lines (R19), any order age (R12):
 *     {"<lineItemId>": {"setupId", "setupName": string|null, "deleted": bool, "placement", "pageType"}, ...}
 *   Lines without an origin are not listed; {} for an order without any
 *   (or an unknown order). setupName is the current name, or for a deleted
 *   setup the name at order time. Line item ids are the same in every order
 *   version. 400 for an invalid id.
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class StatisticsController
{
    public function __construct(private readonly StatisticsReader $reader)
    {
    }

    #[Route(
        path: '/api/_action/mn-recommendations/statistics',
        name: 'api.action.mn-recommendations.statistics',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => [TrackingConventions::PRIVILEGE]],
        methods: ['POST'],
    )]
    public function statistics(Request $request): JsonResponse
    {
        $body = $request->request->all();

        $salesChannelId = self::optionalId($body['salesChannelId'] ?? null);
        if ($salesChannelId === false) {
            return self::error('salesChannelId is not a valid id.');
        }
        $setupId = self::optionalId($body['setupId'] ?? null);
        if ($setupId === false) {
            return self::error('setupId is not a valid id.');
        }

        $today = StatisticsReader::today();
        $from = $body['from'] ?? null;
        $to = $body['to'] ?? null;
        if ($from === null && $to === null) {
            $to = $today->format('Y-m-d');
            $from = $today->modify('-' . (StatisticsReader::SUMMARY_DAYS - 1) . ' days')->format('Y-m-d');
        }
        if (!self::isDay($from) || !self::isDay($to)) {
            return self::error('from and to must be dates (Y-m-d).');
        }
        if ($from > $to) {
            return self::error('from must not be after to.');
        }
        $period = StatisticsReader::clampPeriod($from, $to, $today);
        if ($period === null) {
            return self::error('The period has no days between earliestDay (' . TrackingConventions::retentionCutoff($today) . ') and today.');
        }

        $figure = $body['figure'] ?? 'impressions';
        if (!\in_array($figure, StatisticsReader::FIGURES, true)) {
            return self::error('figure must be one of ' . implode(', ', StatisticsReader::FIGURES) . '.');
        }
        $split = $body['split'] ?? 'none';
        if (!\in_array($split, StatisticsReader::SPLITS, true)) {
            return self::error('split must be one of ' . implode(', ', StatisticsReader::SPLITS) . '.');
        }

        return self::response([
            'period' => [...$period, 'earliestDay' => TrackingConventions::retentionCutoff($today), 'today' => $today->format('Y-m-d')],
            'filter' => ['salesChannelId' => $salesChannelId, 'setupId' => $setupId],
            'currency' => $this->reader->currency(),
            ...$this->reader->read($salesChannelId, $setupId, $period['from'], $period['to'], $figure, $split),
        ]);
    }

    #[Route(
        path: '/api/_action/mn-recommendations/statistics/setup/{setupId}',
        name: 'api.action.mn-recommendations.statistics.setup',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => [TrackingConventions::PRIVILEGE]],
        methods: ['GET'],
    )]
    public function setupSummary(string $setupId): JsonResponse
    {
        $setupId = strtolower($setupId);
        if (!Uuid::isValid($setupId)) {
            return self::error('setupId is not a valid id.');
        }

        return self::response([
            'setupId' => $setupId,
            ...$this->reader->setupSummary($setupId),
            'currency' => $this->reader->currency(),
        ]);
    }

    #[Route(
        path: '/api/_action/mn-recommendations/statistics/order/{orderId}',
        name: 'api.action.mn-recommendations.statistics.order',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => [TrackingConventions::PRIVILEGE, 'order:read']],
        methods: ['GET'],
    )]
    public function orderOrigins(string $orderId): JsonResponse
    {
        $orderId = strtolower($orderId);
        if (!Uuid::isValid($orderId)) {
            return self::error('orderId is not a valid id.');
        }

        // an object, also when empty
        return self::response((object) $this->reader->orderOrigins($orderId));
    }

    /**
     * @return string|false|null the lowercase id, null when not given, false when invalid
     */
    private static function optionalId(mixed $value): string|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!\is_string($value)) {
            return false;
        }
        $value = strtolower($value);

        return Uuid::isValid($value) ? $value : false;
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private static function isDay(mixed $value): bool
    {
        if (!\is_string($value)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    /**
     * Revenue stays a float in JSON (15.0, not 15).
     *
     * @param array<string, mixed>|object $data
     */
    private static function response(array|object $data): JsonResponse
    {
        $response = new JsonResponse();
        $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_PRESERVE_ZERO_FRACTION);

        return $response->setData($data);
    }

    private static function error(string $detail): JsonResponse
    {
        return new JsonResponse(['errors' => [['status' => (string) Response::HTTP_BAD_REQUEST, 'detail' => $detail]]], Response::HTTP_BAD_REQUEST);
    }
}
