<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\SetupTranslation;

use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

/**
 * Translated fields of a setup (table mn_recommendation_setup_translation).
 *
 * Public API: stable within a major version (entity name and fields)
 */
class SetupTranslationDefinition extends EntityTranslationDefinition
{
    public const ENTITY_NAME = 'mn_recommendation_setup_translation';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return SetupTranslationEntity::class;
    }

    public function getCollectionClass(): string
    {
        return SetupTranslationCollection::class;
    }

    protected function getParentDefinitionClass(): string
    {
        return SetupDefinition::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new StringField('heading', 'heading'))->addFlags(new ApiAware(AdminApiSource::class)),
        ]);
    }
}
