<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\CategoryAssignment;

use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * A setup assigned to a category, ordered by position (table mn_recommendation_category_assignment).
 * Exposed as category.mnRecommendationAssignments.
 *
 * Public API: stable within a major version (entity name and fields)
 */
class CategoryAssignmentDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'mn_recommendation_category_assignment';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return CategoryAssignmentEntity::class;
    }

    public function getCollectionClass(): string
    {
        return CategoryAssignmentCollection::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaults(): array
    {
        return ['position' => 0];
    }

    protected function defineFields(): FieldCollection
    {
        $admin = static fn (): ApiAware => new ApiAware(AdminApiSource::class);

        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags($admin(), new PrimaryKey(), new Required()),
            (new FkField('category_id', 'categoryId', CategoryDefinition::class))->addFlags($admin(), new Required()),
            (new ReferenceVersionField(CategoryDefinition::class))->addFlags($admin(), new Required()),
            (new FkField('setup_id', 'setupId', SetupDefinition::class))->addFlags($admin(), new Required()),
            (new IntField('position', 'position'))->addFlags($admin(), new Required()),
            (new ManyToOneAssociationField('category', 'category_id', CategoryDefinition::class, 'id', false))->addFlags($admin()),
            (new ManyToOneAssociationField('setup', 'setup_id', SetupDefinition::class, 'id', false))->addFlags($admin()),
        ]);
    }
}
