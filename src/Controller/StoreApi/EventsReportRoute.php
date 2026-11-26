<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\StoreApi;

use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\StoreApi\Session\ApiSessionStore;
use Mn\Recommendations\StoreApi\Statistics\ReportParser;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\StoreApi\StoreApiScope;
use Mn\Recommendations\Tracking\BotFilter;
use Mn\Recommendations\Tracking\StatisticsWriter;
use Mn\Recommendations\Tracking\TrackingConventions;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Routing\StoreApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Statistics reports of headless frontends (FEAT-0008 R11, R13, R14):
 * impressions, clicks and add to cart go into the same daily totals as the
 * storefront's beacons; clicks and add to cart with a product are
 * remembered in the context token's API session for order attribution.
 *
 * POST /store-api/mn-recommendations/events
 *      Always 204, never cached. In order, and nothing is stored when a step
 *      fails:
 *      1. counting is on for the sales channel, and the request is no
 *         administration proxy request (StoreApiScope);
 *      2. the user agent is no bot (BotFilter; server-side frontends forward
 *         the shopper's);
 *      3. the body is at most 16 KB with at most 50 events (ReportParser);
 *      4. the token's flood window takes the report's valid events
 *         (ApiSessionStore::countReport(), 300 per 10 minutes);
 *      5. StatisticsWriter::write() adds the events;
 *      6. ApiSessionStore::addOrigins() remembers clicks and add to cart
 *         of registered placements (or the element) with the server's
 *         time, so unknown placements can't take the token's 10 slots.
 *
 * Note: core's JSON listener answers a body sent as `application/json`
 * that isn't valid JSON with 400 before this route runs; any other content
 * type is read raw here and dropped with 204.
 *
 * @internal
 */
#[Route(defaults: [
    PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StoreApiRouteScope::ID],
    PlatformRequest::ATTRIBUTE_HTTP_CACHE => false,
    PlatformRequest::ATTRIBUTE_NO_STORE => true,
])]
class EventsReportRoute
{
    public function __construct(
        private readonly TrackingSwitch $switch,
        private readonly BotFilter $botFilter,
        private readonly ReportParser $parser,
        private readonly StatisticsWriter $writer,
        private readonly ApiSessionStore $sessionStore,
        private readonly ClockInterface $clock,
        private readonly PlacementRegistry $placements,
    ) {
    }

    #[Route(
        path: StoreApiConventions::PATH_EVENTS,
        name: StoreApiConventions::ROUTE_EVENTS,
        methods: ['POST'],
    )]
    public function report(Request $request, SalesChannelContext $context): Response
    {
        $salesChannelId = $context->getSalesChannelId();

        if (
            StoreApiScope::isStoreApiRequest($request)
            && $this->switch->isEnabled($salesChannelId)
            && !$this->botFilter->isBot($request->headers->get('User-Agent'))
            // a declared oversize body isn't even read
            && (int) $request->headers->get('Content-Length', '0') <= StoreApiConventions::REPORT_MAX_BYTES
        ) {
            $report = $this->parser->parse(self::body($request));
            if ($report['events'] !== [] && $this->sessionStore->countReport($context->getToken(), $salesChannelId, \count($report['events']))) {
                $this->writer->write($salesChannelId, $report['events'], $this->clock->now());
                $origins = array_values(array_filter(
                    $report['origins'],
                    fn (array $origin): bool => $origin['placement'] === TrackingConventions::ELEMENT_PLACEMENT || $this->placements->has($origin['placement']),
                ));
                $this->sessionStore->addOrigins($context->getToken(), $salesChannelId, $origins);
            }
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * At most one byte more than a report may have, so the parser rejects an
     * oversize body without it being read completely (also without a
     * Content-Length header, e.g. chunked).
     */
    private static function body(Request $request): string
    {
        $stream = $request->getContent(true);
        $body = stream_get_contents($stream, StoreApiConventions::REPORT_MAX_BYTES + 1);

        return \is_string($body) ? $body : '';
    }
}
