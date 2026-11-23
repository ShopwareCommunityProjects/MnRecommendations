<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\ProductAssignment;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;

/**
 * Public API: stable within a major version
 *
 * @extends EntityCollection<ProductAssignmentEntity>
 */
class ProductAssignmentCollection extends EntityCollection
{
    protected function getExpectedClass(): string
    {
        return ProductAssignmentEntity::class;
    }
}
