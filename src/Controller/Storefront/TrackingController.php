<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\Storefront;

use Mn\Recommendations\Tracking\BeaconParser;
use Mn\Recommendations\Tracking\BotFilter;
use Mn\Recommendations\Tracking\StatisticsWriter;
use Mn\Recommendations\Tracking\TrackingConventions;
use Mn\Recommendations\Tracking\TrackingSwitch;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Receives the counts of the storefront tracker (FEAT-0004 R6–R8, R21, R23).
 * Sent in the background with navigator.sendBeacon (text/plain JSON, beacon
 * body v1, see Tracking\BeaconParser); never cached.
 *
 * POST /mn-recommendations/track
 *      Always 204 (also for invalid bodies, bots and when counting is off for
 *      the sales channel), so the route can't be probed and losing counts
 *      never shows an error. Nothing personal is read or stored.
 *
 * @internal
 */
#[Route(defaults: [
    PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID],
    PlatformRequest::ATTRIBUTE_HTTP_CACHE => false,
    PlatformRequest::ATTRIBUTE_NO_STORE => true,
    'XmlHttpRequest' => true,
])]
class TrackingController
{
    public function __construct(
        private readonly TrackingSwitch $switch,
        private readonly BotFilter $botFilter,
        private readonly BeaconParser $parser,
        private readonly StatisticsWriter $writer,
    ) {
    }

    #[Route(
        path: '/mn-recommendations/track',
        name: 'frontend.mn-recommendations.track',
        options: ['seo' => false],
        methods: ['POST'],
    )]
    public function track(Request $request, SalesChannelContext $context): Response
    {
        $salesChannelId = $context->getSalesChannelId();

        if (
            $this->switch->isEnabled($salesChannelId)
            && !$this->botFilter->isBot($request->headers->get('User-Agent'))
            // a declared oversize body isn't even read
            && (int) $request->headers->get('Content-Length', '0') <= TrackingConventions::BEACON_MAX_BYTES
        ) {
            $events = $this->parser->parse(self::body($request));
            if ($events !== []) {
                $this->writer->write($salesChannelId, $events);
            }
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * At most one byte more than a beacon may have, so the parser rejects an
     * oversize body without it being read completely (also without a
     * Content-Length header, e.g. chunked).
     */
    private static function body(Request $request): string
    {
        $stream = $request->getContent(true);
        $body = stream_get_contents($stream, TrackingConventions::BEACON_MAX_BYTES + 1);

        return \is_string($body) ? $body : '';
    }
}
