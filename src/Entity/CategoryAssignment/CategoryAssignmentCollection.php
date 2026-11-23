<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\CategoryAssignment;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * Public API: stable within a major version
 *
 * @extends EntityCollection<CategoryAssignmentEntity>
 */
class CategoryAssignmentCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return CategoryAssignmentEntity::class;
    }
}
