<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\Setup;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * Public API: stable within a major version
 *
 * @extends EntityCollection<SetupEntity>
 */
class SetupCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return SetupEntity::class;
    }
}
