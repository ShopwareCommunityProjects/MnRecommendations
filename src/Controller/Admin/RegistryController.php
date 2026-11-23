<?php declare(strict_types=1);

namespace Mn\Recommendations\Controller\Admin;

use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\TypeRegistry;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Lists the registered recommendation types and placements for the
 * administration, including those of other extensions (R22, R23).
 *
 * GET /api/_action/mn-recommendations/types: a JSON list of
 *   {name, labelSnippet, configComponent, isShopperSpecific, requiresSourceProduct}
 *   labelSnippet and configComponent follow the naming conventions of
 *   RecommendationTypeInterface; the administration uses the component only if it is registered.
 *
 * GET /api/_action/mn-recommendations/placements: a JSON list of
 *   {name, labelSnippet, supportsSalesChannelSwitch, allowedTypes (list or null)}
 *
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class RegistryController
{
    public function __construct(
        private readonly TypeRegistry $types,
        private readonly PlacementRegistry $placements,
    ) {
    }

    public static function typeLabelSnippet(string $type): string
    {
        return 'mn-recommendations.types.' . $type . '.label';
    }

    public static function typeConfigComponent(string $type): string
    {
        return 'mn-recommendations-type-config-' . $type;
    }

    #[Route(
        path: '/api/_action/mn-recommendations/types',
        name: 'api.action.mn-recommendations.types',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['mn_recommendation_setup:read']],
        methods: ['GET'],
    )]
    public function types(): JsonResponse
    {
        $types = [];
        foreach ($this->types->all() as $name => $type) {
            $types[] = [
                'name' => $name,
                'labelSnippet' => self::typeLabelSnippet($name),
                'configComponent' => self::typeConfigComponent($name),
                'isShopperSpecific' => $type->isShopperSpecific(),
                'requiresSourceProduct' => $type->requiresSourceProduct(),
            ];
        }

        return new JsonResponse($types);
    }

    #[Route(
        path: '/api/_action/mn-recommendations/placements',
        name: 'api.action.mn-recommendations.placements',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['mn_recommendation_placement_setting:read']],
        methods: ['GET'],
    )]
    public function placements(): JsonResponse
    {
        $placements = [];
        foreach ($this->placements->all() as $name => $placement) {
            $placements[] = [
                'name' => $name,
                'labelSnippet' => $placement->getLabelSnippet(),
                'supportsSalesChannelSwitch' => $placement->supportsSalesChannelSwitch(),
                'allowedTypes' => $placement->allowedTypes(),
            ];
        }

        return new JsonResponse($placements);
    }
}
