<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Parses a beacon body v1 (architecture.md section 3; format and samples in
 * tests/fixtures/tracking/beacon.json). Checks the format only: whether the
 * placement is registered and the setup exists is the writer's job.
 *
 * - A body that is larger than 16 KB, not a JSON object, of another version
 *   or with more than 50 events gives no events.
 * - Invalid events are dropped one by one.
 * - Ids are lowercased; the page type is forced to '' for every placement
 *   other than the element, and must be a known page type for the element.
 *
 * Never throws.
 *
 * @internal
 *
 * @phpstan-type BeaconEvent array{type: string, setupId: string, placement: string, pageType: string}
 */
class BeaconParser
{
    private const PLACEMENT_PATTERN = '/^[A-Za-z0-9_.\-]{1,64}$/D';

    /**
     * @return list<BeaconEvent>
     */
    public function parse(string $body): array
    {
        if ($body === '' || \strlen($body) > TrackingConventions::BEACON_MAX_BYTES) {
            return [];
        }

        try {
            $data = json_decode($body, true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (!\is_array($data) || ($data['v'] ?? null) !== TrackingConventions::BEACON_VERSION) {
            return [];
        }

        $events = $data['e'] ?? null;
        if (!\is_array($events) || !array_is_list($events) || \count($events) > TrackingConventions::BEACON_MAX_EVENTS) {
            return [];
        }

        $parsed = [];
        foreach ($events as $event) {
            $event = \is_array($event) ? self::event($event) : null;
            if ($event !== null) {
                $parsed[] = $event;
            }
        }

        return $parsed;
    }

    /**
     * @param array<mixed> $event
     *
     * @return BeaconEvent|null
     */
    private static function event(array $event): ?array
    {
        $type = $event['t'] ?? null;
        $setupId = $event['s'] ?? null;
        $placement = $event['p'] ?? null;
        $pageType = $event['g'] ?? null;
        if (!\is_string($type) || !\is_string($setupId) || !\is_string($placement) || !\is_string($pageType)) {
            return null;
        }

        if (!\in_array($type, TrackingConventions::EVENT_TYPES, true)) {
            return null;
        }

        // Uuid::isValid() accepts lowercase hex only (LRN-0001)
        $setupId = strtolower($setupId);
        if (!Uuid::isValid($setupId) || preg_match(self::PLACEMENT_PATTERN, $placement) !== 1) {
            return null;
        }

        if ($placement === TrackingConventions::ELEMENT_PLACEMENT) {
            if (!\in_array($pageType, TrackingConventions::PAGE_TYPES, true)) {
                return null;
            }
        } else {
            // other placements name where they are; their page type is always ''
            $pageType = '';
        }

        return ['type' => $type, 'setupId' => $setupId, 'placement' => $placement, 'pageType' => $pageType];
    }
}
