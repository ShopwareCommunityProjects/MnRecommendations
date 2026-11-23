<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\SetupTranslation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * Public API: stable within a major version
 *
 * @extends EntityCollection<SetupTranslationEntity>
 */
class SetupTranslationCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return SetupTranslationEntity::class;
    }
}
