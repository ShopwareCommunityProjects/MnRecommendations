<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\Setup;

use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentDefinition;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\SetNullOnDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * A recommendation setup (table mn_recommendation_setup): which type
 * recommends, its type config, exclusions, the maximum number of products
 * and a heading translated per language. Reused in every place that shows it.
 *
 * Public API: stable within a major version (entity name and fields)
 */
class SetupDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'mn_recommendation_setup';

    /**
     * @internal not part of the public API
     */
    public const DEFAULT_MAX_PRODUCTS = 8;

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return SetupEntity::class;
    }

    public function getCollectionClass(): string
    {
        return SetupCollection::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaults(): array
    {
        return [
            'maxProducts' => self::DEFAULT_MAX_PRODUCTS,
            'excludeOutOfStock' => false,
            'excludeInCart' => false,
            'active' => true,
        ];
    }

    protected function defineFields(): FieldCollection
    {
        $admin = static fn (): ApiAware => new ApiAware(AdminApiSource::class);

        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags($admin(), new PrimaryKey(), new Required()),
            (new StringField('name', 'name'))->addFlags($admin(), new Required()),
            (new StringField('type', 'type', 64))->addFlags($admin(), new Required()),
            // Owned by the type; carries "v" (config version), see docs/extending.md.
            (new JsonField('config', 'config'))->addFlags($admin()),
            (new IntField('max_products', 'maxProducts', 1))->addFlags($admin(), new Required()),
            (new BoolField('exclude_out_of_stock', 'excludeOutOfStock'))->addFlags($admin()),
            (new BoolField('exclude_in_cart', 'excludeInCart'))->addFlags($admin()),
            (new BoolField('active', 'active'))->addFlags($admin()),
            (new TranslatedField('heading'))->addFlags($admin()),
            (new TranslationsAssociationField(SetupTranslationDefinition::class, 'mn_recommendation_setup_id'))->addFlags($admin()),
            (new OneToManyAssociationField('productAssignments', ProductAssignmentDefinition::class, 'setup_id'))->addFlags($admin(), new CascadeDelete()),
            (new OneToManyAssociationField('categoryAssignments', CategoryAssignmentDefinition::class, 'setup_id'))->addFlags($admin(), new CascadeDelete()),
            (new OneToManyAssociationField('placementSettings', PlacementSettingDefinition::class, 'setup_id'))->addFlags($admin(), new SetNullOnDelete()),
        ]);
    }
}
