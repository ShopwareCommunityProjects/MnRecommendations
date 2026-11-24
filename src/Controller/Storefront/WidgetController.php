<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\Storefront;

use Mn\Recommendations\Cms\LayoutOptions;
use Mn\Recommendations\Cms\RecommendationsCmsElementResolver;
use Mn\Recommendations\Core\RecommendationRequest;
use Mn\Recommendations\Core\RecommendationResult;
use Mn\Recommendations\Core\RecommendationService;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Storefront\Controller\StorefrontController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Loads shopper-specific recommendations for placeholders on HTTP-cached
 * pages (storefront plugin MnRecommendationWidget). Never cached.
 *
 * Query:
 * - `placement`: `mn-recommendations` (the Shopping Experiences element,
 *   default) uses `setupId`; any other placement (e.g. `autoRecentlyViewed`)
 *   ignores `setupId` and uses the setup configured for the placement in the
 *   sales channel (PlacementSettings), so a client can't pick another setup;
 * - `productId` (current product), `parentProductId` (its parent, the source for variants);
 * - `boxLayout`, `displayMode`, `elMinWidth`;
 * - `boxSize`, `boxParts` (BoxSettings::toQuery(), always both): the element's
 *   box settings, element path only. Repaired like the stored form (unknown
 *   parts dropped, unknown size normal); absent or not a string: no box
 *   settings, the boxes render as in the first release. Placement paths ignore
 *   them: their result carries the box settings the merchandiser saved for the
 *   placement, which a shopper-visible URL can't override.
 *
 * Answers 204 without content when there is nothing to show (R20).
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['storefront']])]
class WidgetController extends StorefrontController
{
    public const TEMPLATE = '@MnRecommendations/storefront/component/mn-recommendations/recommendations.html.twig';

    public function __construct(private readonly RecommendationService $recommendations)
    {
    }

    #[Route(
        path: '/widgets/mn-recommendations',
        name: 'frontend.mn-recommendations.widget',
        defaults: ['XmlHttpRequest' => true, PlatformRequest::ATTRIBUTE_HTTP_CACHE => false, PlatformRequest::ATTRIBUTE_NO_STORE => true],
        methods: ['GET'],
    )]
    public function load(Request $request, SalesChannelContext $context): Response
    {
        $placement = self::placement($request);
        $result = $placement === null ? null : $this->result($placement, $request, $context);
        if ($result === null || $result->isEmpty()) {
            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        $layout = LayoutOptions::fromQuery($request->query->all());
        $parameters = ['result' => $result, ...$layout->toArray()];
        if ($placement === RecommendationsCmsElementResolver::PLACEMENT && $layout->boxSettings !== null) {
            // the element's settings; placements render the settings their result carries
            $parameters['boxSettings'] = $layout->boxSettings;
        }

        return $this->renderStorefront(self::TEMPLATE, $parameters);
    }

    private static function placement(Request $request): ?string
    {
        $placement = $request->query->get('placement', RecommendationsCmsElementResolver::PLACEMENT);
        if (!\is_string($placement) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $placement) !== 1) {
            return null;
        }

        return $placement;
    }

    private function result(string $placement, Request $request, SalesChannelContext $context): ?RecommendationResult
    {
        $productId = self::id($request->query->get('productId'));
        $sourceId = self::id($request->query->get('parentProductId')) ?? $productId;
        $sourceIds = $sourceId === null ? [] : [$sourceId];

        if ($placement !== RecommendationsCmsElementResolver::PLACEMENT) {
            return $this->recommendations->recommendForPlacement($placement, $sourceIds, $context, null, $request);
        }

        $setupId = self::id($request->query->get('setupId'));
        if ($setupId === null) {
            return null;
        }

        $recommendationRequest = (new RecommendationRequest($setupId, $placement))
            ->withCurrentProductId($productId)
            ->withSourceProductIds($sourceIds)
            ->withRequest($request);

        return $this->recommendations->recommend($recommendationRequest, $context);
    }

    private static function id(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        // Uuid::isValid() rejects uppercase hex
        $id = strtolower($value);

        return Uuid::isValid($id) ? $id : null;
    }
}
