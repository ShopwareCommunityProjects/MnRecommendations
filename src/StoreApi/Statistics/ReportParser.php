<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Statistics;

use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tracking\BeaconParser;
use Mn\Recommendations\Tracking\TrackingConventions;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Parses the body of a Store API report (POST events, FEAT-0008 R11, R14):
 *
 *   {"events": [{"type": "impression"|"click"|"addToCart", "setupId": "...",
 *                "placement": "...", "pageType"?: "...", "productId"?: "..."}]}
 *
 * into the storefront beacon's events (BeaconParser's shape, so the same
 * StatisticsWriter adds them to the same daily totals) and the origins for
 * attribution (clicks and add to cart with their product, in report order).
 * It checks the format only: whether the placement is registered and the
 * setup exists is the writer's job, as for the beacon.
 *
 * - A body that is larger than 16 KB, not a JSON object, or has no event
 *   list or more than 50 events gives nothing (dropped whole).
 * - Invalid events are dropped one by one.
 * - Ids are lowercased before they are validated (LRN-0001).
 * - `pageType` is required and must be a known page type for the element
 *   (`mn-recommendations`); for every other placement it is forced to ''.
 * - `productId` is required for clicks and add to cart, and ignored for
 *   impressions.
 *
 * Never throws.
 *
 * @internal
 *
 * @phpstan-import-type BeaconEvent from BeaconParser
 *
 * @phpstan-type ReportOrigin array{productId: string, setupId: string, placement: string, pageType: string}
 * @phpstan-type Report array{events: list<BeaconEvent>, origins: list<ReportOrigin>}
 */
class ReportParser
{
    private const PLACEMENT_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}$/D';

    /**
     * @return Report
     */
    public function parse(string $body): array
    {
        $nothing = ['events' => [], 'origins' => []];
        if ($body === '' || \strlen($body) > StoreApiConventions::REPORT_MAX_BYTES) {
            return $nothing;
        }

        try {
            $data = json_decode($body, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $nothing;
        }

        $events = \is_array($data) ? ($data[StoreApiConventions::PARAM_EVENTS] ?? null) : null;
        if (!\is_array($events) || !array_is_list($events) || \count($events) > StoreApiConventions::REPORT_MAX_EVENTS) {
            return $nothing;
        }

        $parsed = $nothing;
        foreach ($events as $event) {
            $event = \is_array($event) ? self::event($event) : null;
            if ($event === null) {
                continue;
            }
            [$beaconEvent, $productId] = $event;
            $parsed['events'][] = $beaconEvent;
            if ($productId !== null) {
                $parsed['origins'][] = [
                    'productId' => $productId,
                    'setupId' => $beaconEvent['setupId'],
                    'placement' => $beaconEvent['placement'],
                    'pageType' => $beaconEvent['pageType'],
                ];
            }
        }

        return $parsed;
    }

    /**
     * @param array<mixed> $event
     *
     * @return array{BeaconEvent, string|null}|null the event and, for clicks and add to cart, its product
     */
    private static function event(array $event): ?array
    {
        $type = $event[StoreApiConventions::EVENT_FIELD_TYPE] ?? null;
        $setupId = $event[StoreApiConventions::EVENT_FIELD_SETUP_ID] ?? null;
        $placement = $event[StoreApiConventions::EVENT_FIELD_PLACEMENT] ?? null;
        if (!\is_string($type) || !\is_string($setupId) || !\is_string($placement)) {
            return null;
        }

        $code = StoreApiConventions::EVENT_CODES[$type] ?? null;
        if ($code === null) {
            return null;
        }

        // Uuid::isValid() accepts lowercase hex only (LRN-0001)
        $setupId = strtolower($setupId);
        if (!Uuid::isValid($setupId) || preg_match(self::PLACEMENT_PATTERN, $placement) !== 1) {
            return null;
        }

        if ($placement === TrackingConventions::ELEMENT_PLACEMENT) {
            $pageType = $event[StoreApiConventions::EVENT_FIELD_PAGE_TYPE] ?? null;
            if (!\is_string($pageType) || !\in_array($pageType, StoreApiConventions::PAGE_TYPES, true)) {
                return null;
            }
        } else {
            // other placements name where they are; their page type is always ''
            $pageType = '';
        }

        $productId = null;
        if ($code !== TrackingConventions::EVENT_IMPRESSION) {
            $productId = $event[StoreApiConventions::EVENT_FIELD_PRODUCT_ID] ?? null;
            if (!\is_string($productId)) {
                return null;
            }
            $productId = strtolower($productId);
            if (!Uuid::isValid($productId)) {
                return null;
            }
        }

        return [['type' => $code, 'setupId' => $setupId, 'placement' => $placement, 'pageType' => $pageType], $productId];
    }
}
