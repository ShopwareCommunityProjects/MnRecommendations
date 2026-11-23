<?php declare(strict_types=1);

namespace Mn\Recommendations\Extension;

use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\EntityExtension;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * category.mnRecommendationAssignments: the setups assigned to a category, ordered by position.
 *
 * Public API: stable within a major version (association name)
 */
class CategoryExtension extends EntityExtension
{
    public const FIELD = 'mnRecommendationAssignments';

    public function extendFields(FieldCollection $collection): void
    {
        $collection->add(
            (new OneToManyAssociationField(self::FIELD, CategoryAssignmentDefinition::class, 'category_id'))
                ->addFlags(new ApiAware(AdminApiSource::class), new CascadeDelete())
        );
    }

    public function getEntityName(): string
    {
        return CategoryDefinition::ENTITY_NAME;
    }
}
