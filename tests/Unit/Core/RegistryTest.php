<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core;

use Mn\Recommendations\Controller\Admin\RegistryController;
use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Tags;
use Mn\Recommendations\Tests\Unit\Core\Double\FakePlacement;
use Mn\Recommendations\Tests\Unit\Core\Double\FakeType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Types and placements of other extensions are found through their service
 * tags (R22, R23) and listed by the admin endpoints.
 */
class RegistryTest extends TestCase
{
    public function testAThirdPartyTypeAndPlacementRegisteredByTagAreResolvedAndListed(): void
    {
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(\dirname(__DIR__, 3) . '/src/Resources/config/services')))->load('core.php');

        // an extension's services.php
        $container->setDefinition('acme.type', (new Definition(FakeType::class, ['acmeBestsellers', [], true, true]))->addTag(Tags::TYPE));
        $container->setDefinition('acme.placement', (new Definition(FakePlacement::class, ['acmeSidebar', ['acmeBestsellers'], false]))->addTag(Tags::PLACEMENT));

        $this->stubExternalServices($container);
        $container->compile();

        $types = $container->get(TypeRegistry::class);
        static::assertInstanceOf(TypeRegistry::class, $types);
        static::assertInstanceOf(FakeType::class, $types->get('acmeBestsellers'));
        static::assertNull($types->get('unknown'));
        static::assertSame(['acmeBestsellers'], array_keys($types->all()));

        $placements = $container->get(PlacementRegistry::class);
        static::assertInstanceOf(PlacementRegistry::class, $placements);
        static::assertTrue($placements->allows('acmeSidebar', 'acmeBestsellers'));
        static::assertFalse($placements->allows('acmeSidebar', 'recentlyViewed'));
        static::assertTrue($placements->allows('unknownPlacement', 'recentlyViewed'));

        $controller = $container->get(RegistryController::class);
        static::assertInstanceOf(RegistryController::class, $controller);
        static::assertSame([[
            'name' => 'acmeBestsellers',
            'labelSnippet' => 'mn-recommendations.types.acmeBestsellers.label',
            'configComponent' => 'mn-recommendations-type-config-acmeBestsellers',
            'isShopperSpecific' => true,
            'requiresSourceProduct' => true,
        ]], json_decode((string) $controller->types()->getContent(), true));
        static::assertSame([[
            'name' => 'acmeSidebar',
            'labelSnippet' => 'fake.placement.acmeSidebar',
            'supportsSalesChannelSwitch' => false,
            'allowedTypes' => ['acmeBestsellers'],
        ]], json_decode((string) $controller->placements()->getContent(), true));
    }

    public function testTheLastTypeWithANameWins(): void
    {
        $second = new FakeType('same');
        $registry = new TypeRegistry([new FakeType('same'), $second, new FakeType('other')]);

        static::assertSame($second, $registry->get('same'));
        static::assertSame(['same', 'other'], array_keys($registry->all()));
    }

    /**
     * Shopware's services the core wiring refers to, as synthetic placeholders.
     */
    private function stubExternalServices(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $definition) {
            foreach ($definition->getArguments() as $argument) {
                if ($argument instanceof Reference && !$container->has((string) $argument)) {
                    $container->setDefinition((string) $argument, (new Definition(\stdClass::class))->setSynthetic(true));
                }
            }
        }
    }
}
