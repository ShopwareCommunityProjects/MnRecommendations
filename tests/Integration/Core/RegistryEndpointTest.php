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

        $response = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/types'));
        static::assertSame($expected, $response);

        // the comparison above proves nothing if the registry is empty: the built-in types are listed
        $byName = array_column($expected, null, 'name');
        foreach (['recentlyViewed' => [true, false], 'alsoBought' => [false, true], 'ruleBased' => [false, true]] as $name => [$shopperSpecific, $requiresSource]) {
            static::assertArrayHasKey($name, $byName, $name . ' is listed');
            static::assertSame('mn-recommendations.types.' . $name . '.label', $byName[$name]['labelSnippet']);
            static::assertSame($shopperSpecific, $byName[$name]['isShopperSpecific'], $name);
            static::assertSame($requiresSource, $byName[$name]['requiresSourceProduct'], $name);
        }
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

        $response = static::json(static::adminApi('GET', '/api/_action/mn-recommendations/placements'));
        static::assertSame($expected, $response);

        // the built-in placements are listed (the CMS element is no placement row of the tab)
        $byName = array_column($expected, null, 'name');
        foreach (['cart' => null, 'offcanvasCart' => null, 'checkout' => null, 'autoRecentlyViewed' => ['recentlyViewed']] as $name => $allowedTypes) {
            static::assertArrayHasKey($name, $byName, $name . ' is listed');
            static::assertSame('mn-recommendations.placements.' . $name . '.label', $byName[$name]['labelSnippet']);
            static::assertSame($allowedTypes, $byName[$name]['allowedTypes'], $name);
        }
        static::assertTrue($byName['autoRecentlyViewed']['supportsSalesChannelSwitch']);
    }

    public function testTheEndpointsNeedAuthentication(): void
    {
        $response = static::kernel()->handle(\Symfony\Component\HttpFoundation\Request::create('/api/_action/mn-recommendations/types'));

        static::assertSame(401, $response->getStatusCode());
    }
}
