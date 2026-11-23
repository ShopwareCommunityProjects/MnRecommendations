<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\PlacementSetting;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * Public API: stable within a major version
 *
 * @extends EntityCollection<PlacementSettingEntity>
 */
class PlacementSettingCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return PlacementSettingEntity::class;
    }
}
