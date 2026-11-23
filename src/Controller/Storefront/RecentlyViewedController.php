<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\Storefront;

use Mn\Recommendations\Type\RecentlyViewed\RecentlyViewedHistory;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Records and clears the shopper's recently viewed list (R1–R4). Called in
 * the background by the storefront plugin MnRecentlyViewed: product pages
 * are HTTP-cached, so views can't be recorded while rendering them.
 *
 * POST   /mn-recommendations/recently-viewed  productId=<hex id> (form or JSON body)
 *        204; with the consent cookie the view is recorded (guest: Set-Cookie,
 *        customer: table); without it nothing is written. 400 for an invalid id.
 * DELETE /mn-recommendations/recently-viewed
 *        204; expires the guest cookie and deletes a customer's stored list
 *        (consent revoked, resolved Q6). Needs no consent.
 *
 * @internal
 */
#[Route(defaults: [
    PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID],
    PlatformRequest::ATTRIBUTE_HTTP_CACHE => false,
    'XmlHttpRequest' => true,
])]
class RecentlyViewedController
{
    public function __construct(private readonly RecentlyViewedHistory $history)
    {
    }

    #[Route(
        path: '/mn-recommendations/recently-viewed',
        name: 'frontend.mn-recommendations.recently-viewed.record',
        options: ['seo' => false],
        methods: ['POST'],
    )]
    public function record(Request $request, SalesChannelContext $context): Response
    {
        $productId = self::productId($request);
        if ($productId === null) {
            return self::noStore(new Response('', Response::HTTP_BAD_REQUEST));
        }

        $response = self::noStore(new Response('', Response::HTTP_NO_CONTENT));
        $this->history->record($productId, $request, $context, $response);

        return $response;
    }

    #[Route(
        path: '/mn-recommendations/recently-viewed',
        name: 'frontend.mn-recommendations.recently-viewed.clear',
        options: ['seo' => false],
        methods: ['DELETE'],
    )]
    public function clear(Request $request, SalesChannelContext $context): Response
    {
        $response = self::noStore(new Response('', Response::HTTP_NO_CONTENT));
        $this->history->clear($request, $context, $response);

        return $response;
    }

    private static function productId(Request $request): ?string
    {
        $productId = $request->request->get('productId');
        if ($productId === null && $request->getContentTypeFormat() === 'json') {
            $body = json_decode($request->getContent(), true);
            $productId = \is_array($body) ? ($body['productId'] ?? null) : null;
        }

        // Uuid::isValid() accepts lowercase hex only
        $productId = \is_string($productId) ? strtolower($productId) : null;

        return $productId !== null && Uuid::isValid($productId) ? $productId : null;
    }

    private static function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
