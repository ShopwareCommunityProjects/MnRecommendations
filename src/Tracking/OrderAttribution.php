<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\PlacementRegistry;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Attributes the product lines of a placed order to the most recent
 * recommendation interaction from the origin cookie (R4) and stores the
 * origin with the order (R5 values, R12):
 *
 * - entries count up to 7 days back with the consent cookie, up to 24 h
 *   without (server backstop of the visit, R9), measured on the shopper's
 *   clock (lastSeen - ts; entries newer than lastSeen are dropped) and on
 *   the server's clock (now - ts);
 * - a line matches an entry of the same product or any variant of the same
 *   product (family = COALESCE(parent_id, id), one query, LRN-0004);
 * - the newest matching entry wins, each line gets at most one origin;
 * - entries whose setup doesn't exist or whose placement is unknown are
 *   ignored (as in the counting endpoint);
 * - line_total_gross is in the order currency: gross orders as is, net
 *   orders plus the line's calculated taxes, tax-free orders as is; the
 *   order's currency factor is stored next to it.
 *
 * Store API orders (FEAT-0008 R13) use attributeEntries() with the entries
 * of the API session and the server's timestamps; the rules from the
 * second point on are the same.
 *
 * Exceptions are left to the caller (OrderAttributionSubscriber).
 *
 * @internal
 *
 * @phpstan-import-type OriginEntry from OriginCookie
 */
class OrderAttribution
{
    public function __construct(
        private readonly Connection $connection,
        private readonly OriginCookie $originCookie,
        private readonly PlacementRegistry $placements,
    ) {
    }

    /**
     * @return int the number of attributed lines
     */
    public function attribute(OrderEntity $order, string $cookieValue, bool $consent, \DateTimeImmutable $now): int
    {
        $origins = $this->originCookie->parse($cookieValue);
        if ($origins === null) {
            return 0;
        }

        $window = $consent ? TrackingConventions::CONSENT_WINDOW_SECONDS : TrackingConventions::VISIT_BACKSTOP_SECONDS;
        $lastSeen = $origins['lastSeen'];

        // the age on the shopper's own clock (lastSeen and ts both come from it); the server's clock follows in attributeEntries()
        return $this->attributeEntries($order, array_values(array_filter(
            $origins['entries'],
            static fn (array $entry): bool => $entry['ts'] <= $lastSeen && $lastSeen - $entry['ts'] <= $window,
        )), $window, $now);
    }

    /**
     * Attributes the order's lines to the given interaction entries (any
     * order; `ts` in unix seconds): entries older than $windowSeconds on
     * the server's clock (now - ts), of unknown placements or of setups
     * that don't exist are ignored; the newest matching entry per line wins.
     * Used for the origin cookie (attribute()) and for the Store API session
     * (FEAT-0008 R13).
     *
     * @param list<OriginEntry> $entries
     *
     * @return int the number of attributed lines
     */
    public function attributeEntries(OrderEntity $order, array $entries, int $windowSeconds, \DateTimeImmutable $now): int
    {
        $entries = array_values(array_filter(
            $entries,
            fn (array $entry): bool => $now->getTimestamp() - $entry['ts'] <= $windowSeconds
                && ($entry['placement'] === TrackingConventions::ELEMENT_PLACEMENT || $this->placements->has($entry['placement'])),
        ));
        if ($entries === []) {
            return 0;
        }

        $lines = [];
        foreach ($order->getLineItems() ?? [] as $line) {
            $productId = $line->getProductId();
            if ($line->getType() === LineItem::PRODUCT_LINE_ITEM_TYPE && $productId !== null) {
                $lines[] = [$line, strtolower($productId)];
            }
        }
        if ($lines === []) {
            return 0;
        }

        // entries of setups that don't exist are dropped before the newest match is picked
        $setupNames = $this->setupNames(array_unique(array_column($entries, 'setupId')));
        $entries = array_values(array_filter($entries, static fn (array $entry): bool => \array_key_exists($entry['setupId'], $setupNames)));
        if ($entries === []) {
            return 0;
        }
        // newest first, whatever order the cookie had
        usort($entries, static fn (array $a, array $b): int => $b['ts'] <=> $a['ts']);

        $families = $this->families([...array_column($lines, 1), ...array_column($entries, 'productId')]);

        $rows = [];
        foreach ($lines as [$line, $productId]) {
            $family = $families[$productId] ?? null;
            if ($family === null) {
                continue;
            }
            foreach ($entries as $entry) {
                if (($families[$entry['productId']] ?? null) === $family) {
                    $rows[] = $this->row($order, $line, $entry, $setupNames[$entry['setupId']], $now);

                    break;
                }
            }
        }

        $this->insert($rows);

        return \count($rows);
    }

    /**
     * Product id => family id (the parent, or the product itself), live version.
     *
     * @param list<string> $productIds
     *
     * @return array<string, string>
     */
    private function families(array $productIds): array
    {
        /** @var array<string, string> $families */
        $families = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), LOWER(HEX(COALESCE(parent_id, id))) FROM product WHERE id IN (:ids) AND version_id = :version',
            ['ids' => Uuid::fromHexToBytesList(array_values(array_unique($productIds))), 'version' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)],
            ['ids' => ArrayParameterType::BINARY],
        );

        return $families;
    }

    /**
     * Setup id => name, only for setups that exist.
     *
     * @param array<string> $setupIds
     *
     * @return array<string, string>
     */
    private function setupNames(array $setupIds): array
    {
        /** @var array<string, string> $names */
        $names = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), name FROM mn_recommendation_setup WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList(array_values($setupIds))],
            ['ids' => ArrayParameterType::BINARY],
        );

        return $names;
    }

    /**
     * @param OriginEntry $entry
     *
     * @return array<string, string|float>
     */
    private function row(OrderEntity $order, OrderLineItemEntity $line, array $entry, string $setupName, \DateTimeImmutable $now): array
    {
        $utc = new \DateTimeZone('UTC');
        $orderedAt = \DateTimeImmutable::createFromInterface($order->getOrderDateTime())->setTimezone($utc);

        return [
            'order_line_item_id' => Uuid::fromHexToBytes($line->getId()),
            'order_line_item_version_id' => Uuid::fromHexToBytes($line->getVersionId() ?? Defaults::LIVE_VERSION),
            'order_id' => Uuid::fromHexToBytes($order->getId()),
            'order_version_id' => Uuid::fromHexToBytes($order->getVersionId() ?? Defaults::LIVE_VERSION),
            'sales_channel_id' => Uuid::fromHexToBytes($order->getSalesChannelId()),
            'setup_id' => Uuid::fromHexToBytes($entry['setupId']),
            'setup_name' => mb_substr($setupName, 0, 255),
            'placement' => $entry['placement'],
            // only the element has a page type, as in the daily totals
            'page_type' => $entry['placement'] === TrackingConventions::ELEMENT_PLACEMENT ? $entry['pageType'] : '',
            'ordered_at' => $orderedAt->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'line_total_gross' => self::grossTotal($order, $line),
            'currency_factor' => $order->getCurrencyFactor(),
            'created_at' => $now->setTimezone($utc)->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ];
    }

    private static function grossTotal(OrderEntity $order, OrderLineItemEntity $line): float
    {
        $price = $line->getPrice();
        if ($price === null) {
            return $line->getTotalPrice();
        }

        $taxStatus = $order->getTaxStatus() ?? $order->getPrice()->getTaxStatus();
        if ($taxStatus === CartPrice::TAX_STATE_NET) {
            return round($price->getTotalPrice() + $price->getCalculatedTaxes()->getAmount(), 4);
        }

        return $price->getTotalPrice();
    }

    /**
     * @param list<array<string, string|float>> $rows
     */
    private function insert(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $columns = array_keys($rows[0]);
        $placeholders = '(' . implode(', ', array_fill(0, \count($columns), '?')) . ')';
        $params = [];
        foreach ($rows as $row) {
            array_push($params, ...array_values($row));
        }

        $this->connection->executeStatement(
            \sprintf(
                'INSERT INTO %s (%s) VALUES %s',
                TrackingConventions::TABLE_ORDER_LINE_ORIGIN,
                implode(', ', $columns),
                implode(', ', array_fill(0, \count($rows), $placeholders)),
            ),
            $params,
        );
    }
}
