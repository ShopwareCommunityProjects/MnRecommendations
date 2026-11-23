<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Regression;

use Mn\Recommendations\Tags;
use Shopware\Core\Kernel;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * The shop's kernel plus Iteration2DummyType, registered the way an
 * extension adds a type: a service with the tag mn.recommendations.type.
 * It compiles its own container into its own cache directory, which
 * FirstReleaseSetupsTest removes before and after use.
 *
 * @internal
 */
class RegressionKernel extends Kernel
{
    public const CACHE_SUFFIX = '_mn_recommendations_regression';

    public function getCacheDir(): string
    {
        return parent::getCacheDir() . self::CACHE_SUFFIX;
    }

    protected function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->register(Iteration2DummyType::class, Iteration2DummyType::class)
            ->addTag(Tags::TYPE);
    }
}
