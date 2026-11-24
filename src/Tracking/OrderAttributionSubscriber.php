<?php declare(strict_types=1);

namespace Mn\Recommendations\Tracking;

use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent;
use Shopware\Core\Framework\Api\Context\AdminSalesChannelApiSource;
use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * On order placement, attributes the order's lines to recommendations from
 * the origin cookie of the main request (R4, R12), only where "Count
 * recommendation statistics" is on (R24), and only for orders placed in the
 * storefront (main request in the storefront route scope, not an
 * administration order through the sales channel proxy). Without the cookie nothing is
 * queried. The checkout never fails because of attribution (R23): every
 * exception is logged at warning level and swallowed.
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
            // only orders the shopper places in the storefront: orders created in the administration
            // (sales channel proxy) or through the Store API would carry the cookie of whoever sends the request
            if ($request === null || !self::isStorefrontRequest($request)
                || $event->getContext()->getSource() instanceof AdminSalesChannelApiSource) {
                return;
            }

            // raw header value: $request->cookies holds url-decoded values (see OriginCookie::rawValue())
            $cookie = OriginCookie::rawValue($request, TrackingConventions::ORIGIN_COOKIE);
            if ($cookie === null || $cookie === '' || !$this->trackingSwitch->isEnabled($event->getSalesChannelId())) {
                return;
            }

            $consent = $request->cookies->get(TrackingConventions::CONSENT_COOKIE) === TrackingConventions::CONSENT_VALUE;

            $this->attribution->attribute($event->getOrder(), $cookie, $consent, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        } catch (\Throwable $e) {
            $this->logger->warning('MnRecommendations: order attribution failed: ' . $e->getMessage(), [
                'orderId' => $event->getOrderId(),
                'exception' => $e,
            ]);
        }
    }

    private static function isStorefrontRequest(Request $request): bool
    {
        $scope = $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE);

        return \in_array(StorefrontRouteScope::ID, \is_array($scope) ? $scope : [$scope], true);
    }
}
