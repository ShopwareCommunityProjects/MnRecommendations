<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Mn\Recommendations\Controller\Admin\RegistryController;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;

/**
 * The admin endpoints list exactly the types and placements registered in
 * the shop's container (built-in ones and those of other extensions).
 */
class RegistryEndpointTest extends IntegrationTestCase
{
    public function testTheTypesEndpointListsTheRegisteredTypes(): void
    {
        $expected = [];
        foreach (static::service(TypeRegistry::class)->all() as $name => $type) {
            $expected[] = [
                'name' => $name,
                'labelSnippet' => RegistryController::typeLabelSnippet($name),
                'configComponent' => RegistryController::typeConfigComponent($name),
                'isShopperSpecific' => $type->isShopperSpecific(),
                'requiresSourceProduct' => $type->requiresSourceProduct(),
            ];
        }

        static::assertSame($expected, static::json(static::adminApi('GET', '/api/_action/mn-recommendations/types')));
    }

    public function testThePlacementsEndpointListsTheRegisteredPlacements(): void
    {
        $expected = [];
        foreach (static::service(PlacementRegistry::class)->all() as $name => $placement) {
            $expected[] = [
                'name' => $name,
                'labelSnippet' => $placement->getLabelSnippet(),
                'supportsSalesChannelSwitch' => $placement->supportsSalesChannelSwitch(),
                'allowedTypes' => $placement->allowedTypes(),
            ];
        }

        static::assertSame($expected, static::json(static::adminApi('GET', '/api/_action/mn-recommendations/placements')));
    }

    public function testTheEndpointsNeedAuthentication(): void
    {
        $response = static::kernel()->handle(\Symfony\Component\HttpFoundation\Request::create('/api/_action/mn-recommendations/types'));

        static::assertSame(401, $response->getStatusCode());
    }
}
