<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\StoreApi\StoreApiScope;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Framework\Api\Context\AdminSalesChannelApiSource;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * On order placement, attributes the order's lines to recommendations (R4,
 * R12), only where "Count recommendation statistics" is on (R24), and never
 * for an administration order through the sales channel proxy (LRN-0033):
 *
 * - storefront orders (main request in the storefront route scope): from
 *   the origin cookie of the main request; without the cookie nothing is
 *   queried;
 * - Store API orders (main request in the store-api route scope,
 *   StoreApiScope; FEAT-0008 R13): from the API session of the order's
 *   context token, never from cookies. Without statistics consent on the
 *   token, its own entries of the last 24 hours count (the same visit).
 *   With it, the token's entries and those of the customer's other
 *   sessions with consent in the same sales channel count for 7 days.
 *
 * The checkout never fails because of attribution (R23): every exception is
 * logged at warning level and swallowed.
 *
 * @internal
 */
class OrderAttributionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly TrackingSwitch $trackingSwitch,
        private readonly OrderAttribution $attribution,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
        private readonly ?ApiSessionStore $sessionStore = null,
        private readonly ClockInterface $clock = new NativeClock(),
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [CheckoutOrderPlacedEvent::class => 'onOrderPlaced'];
    }

    public function onOrderPlaced(CheckoutOrderPlacedEvent $event): void
    {
        try {
            $request = $this->requestStack->getMainRequest();
            // orders created in the administration (sales channel proxy) would carry the state of whoever sends the request
            if ($request === null || $event->getContext()->getSource() instanceof AdminSalesChannelApiSource) {
                return;
            }

            if (self::isStorefrontRequest($request)) {
                $this->attributeStorefrontOrder($event, $request);
            } elseif (StoreApiScope::isStoreApiRequest($request)) {
                $this->attributeStoreApiOrder($event);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('MnRecommendations: order attribution failed: ' . $e->getMessage(), [
                'orderId' => $event->getOrderId(),
                'exception' => $e,
            ]);
        }
    }

    private function attributeStorefrontOrder(CheckoutOrderPlacedEvent $event, Request $request): void
    {
        // raw header value: $request->cookies holds url-decoded values (see OriginCookie::rawValue())
        $cookie = OriginCookie::rawValue($request, TrackingConventions::ORIGIN_COOKIE);
        if ($cookie === null || $cookie === '' || !$this->trackingSwitch->isEnabled($event->getSalesChannelId())) {
            return;
        }

        $consent = $request->cookies->get(TrackingConventions::CONSENT_COOKIE) === TrackingConventions::CONSENT_VALUE;

        $this->attribution->attribute($event->getOrder(), $cookie, $consent, $this->now());
    }

    private function attributeStoreApiOrder(CheckoutOrderPlacedEvent $event): void
    {
        $salesChannelId = $event->getSalesChannelId();
        if ($this->sessionStore === null || !$this->trackingSwitch->isEnabled($salesChannelId)) {
            return;
        }

        $context = $event->getSalesChannelContext();
        $session = $this->sessionStore->load($context->getToken(), $salesChannelId);
        $entries = $session->getOrigins();
        $window = StoreApiConventions::VISIT_WINDOW_SECONDS;
        $now = $this->now();

        $customer = $context->getCustomer();
        if ($session->hasStatisticsConsent()) {
            $window = StoreApiConventions::CONSENT_WINDOW_SECONDS;
            if ($customer !== null) {
                $since = $now->modify('-' . StoreApiConventions::CONSENT_WINDOW_SECONDS . ' seconds');
                $entries = [...$entries, ...$this->sessionStore->originsForCustomer($customer->getId(), $since, $salesChannelId)];
            }
        }
        if ($entries === []) {
            return;
        }

        $this->attribution->attributeEntries($event->getOrder(), $entries, $window, $now);
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function isStorefrontRequest(Request $request): bool
    {
        $scope = $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE);

        return \in_array(StorefrontRouteScope::ID, \is_array($scope) ? $scope : [$scope], true);
    }
}
