<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\PlacementSetting;

use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;

/**
 * Which setup a placement shows in a sales channel, and whether it is active
 * (table mn_recommendation_placement_setting, one row per placement and
 * sales channel). A missing row means inactive. Deleting the setup keeps
 * the row with setupId null and switches it off (active false). boxSettings holds the
 * merchandiser's product box settings for the placement (JSON shape v1 of
 * Core\BoxSettings; null: not customised). Admin API writes with invalid box
 * settings are rejected.
 *
 * Public API: stable within a major version (entity name and fields)
 */
class PlacementSettingDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'mn_recommendation_placement_setting';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return PlacementSettingEntity::class;
    }

    public function getCollectionClass(): string
    {
        return PlacementSettingCollection::class;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaults(): array
    {
        return ['active' => false];
    }

    protected function defineFields(): FieldCollection
    {
        $admin = static fn (): ApiAware => new ApiAware(AdminApiSource::class);

        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags($admin(), new PrimaryKey(), new Required()),
            (new StringField('placement', 'placement', 64))->addFlags($admin(), new Required()),
            (new FkField('sales_channel_id', 'salesChannelId', SalesChannelDefinition::class))->addFlags($admin(), new Required()),
            (new FkField('setup_id', 'setupId', SetupDefinition::class))->addFlags($admin()),
            (new BoolField('active', 'active'))->addFlags($admin()),
            (new JsonField('box_settings', 'boxSettings'))->addFlags($admin()),
            (new ManyToOneAssociationField('salesChannel', 'sales_channel_id', SalesChannelDefinition::class, 'id', false))->addFlags($admin()),
            (new ManyToOneAssociationField('setup', 'setup_id', SetupDefinition::class, 'id', false))->addFlags($admin()),
        ]);
    }
}
