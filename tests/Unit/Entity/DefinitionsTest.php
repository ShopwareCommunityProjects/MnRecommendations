<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Entity;

use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentCollection;
use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentEntity;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingCollection;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingEntity;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentCollection;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentDefinition;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentEntity;
use Mn\Recommendations\Entity\Setup\SetupCollection;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\Setup\SetupEntity;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationCollection;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationEntity;
use Mn\Recommendations\Extension\CategoryExtension;
use Mn\Recommendations\Extension\ProductExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SalesChannelApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\AssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\ApiAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\CascadeDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\SetNullOnDelete;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IntField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ManyToOneAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\OneToManyAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslatedField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\TranslationsAssociationField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Fields and flags of every plugin entity, compiled the way the DAL compiles them.
 */
class DefinitionsTest extends TestCase
{
    private StaticDefinitionInstanceRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new StaticDefinitionInstanceRegistry(
            [
                SetupDefinition::class,
                SetupTranslationDefinition::class,
                ProductAssignmentDefinition::class,
                CategoryAssignmentDefinition::class,
                PlacementSettingDefinition::class,
                ProductDefinition::class,
                CategoryDefinition::class,
                SalesChannelDefinition::class,
                LanguageDefinition::class,
            ],
            $this->createMock(ValidatorInterface::class),
            $this->createMock(EntityWriteGatewayInterface::class),
        );
    }

    /**
     * @return iterable<string, array{class-string<EntityDefinition>, string, class-string, class-string}>
     */
    public static function definitions(): iterable
    {
        yield 'setup' => [SetupDefinition::class, 'mn_recommendation_setup', SetupEntity::class, SetupCollection::class];
        yield 'setup translation' => [SetupTranslationDefinition::class, 'mn_recommendation_setup_translation', SetupTranslationEntity::class, SetupTranslationCollection::class];
        yield 'product assignment' => [ProductAssignmentDefinition::class, 'mn_recommendation_product_assignment', ProductAssignmentEntity::class, ProductAssignmentCollection::class];
        yield 'category assignment' => [CategoryAssignmentDefinition::class, 'mn_recommendation_category_assignment', CategoryAssignmentEntity::class, CategoryAssignmentCollection::class];
        yield 'placement setting' => [PlacementSettingDefinition::class, 'mn_recommendation_placement_setting', PlacementSettingEntity::class, PlacementSettingCollection::class];
    }

    /**
     * @param class-string<EntityDefinition> $class
     */
    #[DataProvider('definitions')]
    public function testNamesAndClasses(string $class, string $entityName, string $entityClass, string $collectionClass): void
    {
        $definition = $this->registry->get($class);

        static::assertSame($entityName, $definition->getEntityName());
        static::assertSame($entityClass, $definition->getEntityClass());
        static::assertSame($collectionClass, $definition->getCollectionClass());
    }

    /**
     * Every field is readable through the API. The plugin's own fields only through the Admin API,
     * never the Store API; Shopware's base fields (timestamps, translation keys) keep their defaults.
     *
     * @param class-string<EntityDefinition> $class
     */
    #[DataProvider('definitions')]
    public function testEveryFieldIsApiAwareOwnFieldsForTheAdminOnly(string $class): void
    {
        $definition = $this->registry->get($class);
        $defineFields = new \ReflectionMethod($definition, 'defineFields');
        $own = $defineFields->invoke($definition);
        static::assertInstanceOf(FieldCollection::class, $own);
        $ownNames = array_map(static fn (Field $field): string => $field->getPropertyName(), $own->getElements());

        foreach ($definition->getFields() as $field) {
            $flag = $field->getFlag(ApiAware::class);
            static::assertInstanceOf(ApiAware::class, $flag, $field->getPropertyName() . ' is not ApiAware');
            static::assertTrue($flag->isSourceAllowed(AdminApiSource::class), $field->getPropertyName());
            if (\in_array($field->getPropertyName(), $ownNames, true)) {
                static::assertFalse($flag->isSourceAllowed(SalesChannelApiSource::class), $field->getPropertyName());
            }
        }
    }

    public function testSetup(): void
    {
        $definition = $this->registry->get(SetupDefinition::class);

        $this->assertFields($definition, [
            'id' => [IdField::class, 'id', [PrimaryKey::class, Required::class]],
            'name' => [StringField::class, 'name', [Required::class]],
            'type' => [StringField::class, 'type', [Required::class]],
            'config' => [JsonField::class, 'config', []],
            'maxProducts' => [IntField::class, 'max_products', [Required::class]],
            'excludeOutOfStock' => [BoolField::class, 'exclude_out_of_stock', []],
            'excludeInCart' => [BoolField::class, 'exclude_in_cart', []],
            'active' => [BoolField::class, 'active', []],
            'heading' => [TranslatedField::class, 'heading', []],
            'translations' => [TranslationsAssociationField::class, 'translations', [CascadeDelete::class]],
            'productAssignments' => [OneToManyAssociationField::class, 'productAssignments', [CascadeDelete::class]],
            'categoryAssignments' => [OneToManyAssociationField::class, 'categoryAssignments', [CascadeDelete::class]],
            'placementSettings' => [OneToManyAssociationField::class, 'placementSettings', [SetNullOnDelete::class]],
        ]);

        $type = $definition->getField('type');
        static::assertInstanceOf(StringField::class, $type);
        static::assertSame(64, $type->getMaxLength());

        $translations = $definition->getField('translations');
        static::assertInstanceOf(TranslationsAssociationField::class, $translations);
        static::assertSame(SetupTranslationDefinition::class, $translations->getReferenceClass());
        static::assertSame('mn_recommendation_setup_id', $translations->getReferenceField());
        static::assertSame(SetupTranslationDefinition::class, $definition->getTranslationDefinition()?->getClass());

        $this->assertReference($definition, 'productAssignments', ProductAssignmentDefinition::class, 'setup_id');
        $this->assertReference($definition, 'categoryAssignments', CategoryAssignmentDefinition::class, 'setup_id');
        $this->assertReference($definition, 'placementSettings', PlacementSettingDefinition::class, 'setup_id');

        static::assertSame(['maxProducts' => 8, 'excludeOutOfStock' => false, 'excludeInCart' => false, 'active' => true], $definition->getDefaults());
    }

    public function testSetupTranslationCarriesTheHeading(): void
    {
        $definition = $this->registry->get(SetupTranslationDefinition::class);

        $heading = $definition->getField('heading');
        static::assertInstanceOf(StringField::class, $heading);
        static::assertFalse($heading->is(Required::class), 'a heading is optional');
        static::assertSame(SetupDefinition::class, $definition->getParentDefinition()?->getClass());

        $parentId = $definition->getField('mnRecommendationSetupId');
        static::assertInstanceOf(FkField::class, $parentId);
        static::assertSame('mn_recommendation_setup_id', $parentId->getStorageName());
        static::assertInstanceOf(FkField::class, $definition->getField('languageId'));
    }

    public function testProductAssignment(): void
    {
        $definition = $this->registry->get(ProductAssignmentDefinition::class);

        $this->assertFields($definition, [
            'id' => [IdField::class, 'id', [PrimaryKey::class, Required::class]],
            'productId' => [FkField::class, 'product_id', [Required::class]],
            'productVersionId' => [ReferenceVersionField::class, 'product_version_id', [Required::class]],
            'setupId' => [FkField::class, 'setup_id', [Required::class]],
            'position' => [IntField::class, 'position', [Required::class]],
            'product' => [ManyToOneAssociationField::class, 'product_id', []],
            'setup' => [ManyToOneAssociationField::class, 'setup_id', []],
        ]);
        $this->assertReference($definition, 'product', ProductDefinition::class, 'id');
        $this->assertReference($definition, 'setup', SetupDefinition::class, 'id');
        static::assertSame(['position' => 0], $definition->getDefaults());
    }

    public function testCategoryAssignment(): void
    {
        $definition = $this->registry->get(CategoryAssignmentDefinition::class);

        $this->assertFields($definition, [
            'id' => [IdField::class, 'id', [PrimaryKey::class, Required::class]],
            'categoryId' => [FkField::class, 'category_id', [Required::class]],
            'categoryVersionId' => [ReferenceVersionField::class, 'category_version_id', [Required::class]],
            'setupId' => [FkField::class, 'setup_id', [Required::class]],
            'position' => [IntField::class, 'position', [Required::class]],
            'category' => [ManyToOneAssociationField::class, 'category_id', []],
            'setup' => [ManyToOneAssociationField::class, 'setup_id', []],
        ]);
        $this->assertReference($definition, 'category', CategoryDefinition::class, 'id');
        $this->assertReference($definition, 'setup', SetupDefinition::class, 'id');
        static::assertSame(['position' => 0], $definition->getDefaults());
    }

    public function testPlacementSetting(): void
    {
        $definition = $this->registry->get(PlacementSettingDefinition::class);

        $this->assertFields($definition, [
            'id' => [IdField::class, 'id', [PrimaryKey::class, Required::class]],
            'placement' => [StringField::class, 'placement', [Required::class]],
            'salesChannelId' => [FkField::class, 'sales_channel_id', [Required::class]],
            'setupId' => [FkField::class, 'setup_id', []],
            'active' => [BoolField::class, 'active', []],
            'boxSettings' => [JsonField::class, 'box_settings', []],
            'salesChannel' => [ManyToOneAssociationField::class, 'sales_channel_id', []],
            'setup' => [ManyToOneAssociationField::class, 'setup_id', []],
        ]);
        static::assertFalse($definition->getField('setupId')?->is(Required::class), 'a placement may have no setup');
        $this->assertReference($definition, 'salesChannel', SalesChannelDefinition::class, 'id');
        $this->assertReference($definition, 'setup', SetupDefinition::class, 'id');
        static::assertSame(['active' => false], $definition->getDefaults(), 'inactive unless switched on: no default box settings either (null: not customised)');
        $boxSettings = $definition->getField('boxSettings');
        static::assertInstanceOf(JsonField::class, $boxSettings);
        static::assertSame([], $boxSettings->getPropertyMapping(), 'any JSON; BoxSettingsValidator checks Admin API writes');
    }

    /**
     * @return iterable<string, array{class-string<ProductExtension|CategoryExtension>, string, class-string<EntityDefinition>, string}>
     */
    public static function extensions(): iterable
    {
        yield 'product' => [ProductExtension::class, 'product', ProductAssignmentDefinition::class, 'product_id'];
        yield 'category' => [CategoryExtension::class, 'category', CategoryAssignmentDefinition::class, 'category_id'];
    }

    /**
     * @param class-string<ProductExtension|CategoryExtension> $class
     * @param class-string<EntityDefinition> $assignmentDefinition
     */
    #[DataProvider('extensions')]
    public function testExtensionAddsTheAssignments(string $class, string $entityName, string $assignmentDefinition, string $referenceField): void
    {
        $extension = new $class();
        static::assertSame($entityName, $extension->getEntityName());

        $fields = new FieldCollection();
        $extension->extendFields($fields);

        static::assertCount(1, $fields);
        $field = $fields->first();
        static::assertNotNull($field);
        static::assertSame('mnRecommendationAssignments', $field->getPropertyName());
        static::assertInstanceOf(OneToManyAssociationField::class, $field);
        static::assertSame($assignmentDefinition, $field->getReferenceClass());
        static::assertSame($referenceField, $field->getReferenceField());
        static::assertTrue($field->is(CascadeDelete::class), 'deleting the ' . $entityName . ' deletes its assignments');
        $apiAware = $field->getFlag(ApiAware::class);
        static::assertInstanceOf(ApiAware::class, $apiAware);
        static::assertTrue($apiAware->isSourceAllowed(AdminApiSource::class));
        static::assertFalse($apiAware->isSourceAllowed(SalesChannelApiSource::class));
    }

    /**
     * The definition's own fields (timestamps and "translated" are Shopware's base fields), with their types,
     * storage names and flags.
     *
     * @param array<string, array{class-string<Field>, string, list<class-string>}> $expected
     */
    private function assertFields(EntityDefinition $definition, array $expected): void
    {
        $actual = [];
        foreach ($definition->getFields() as $field) {
            if (\in_array($field->getPropertyName(), ['createdAt', 'updatedAt', 'translated'], true)) {
                continue;
            }
            static::assertArrayHasKey($field->getPropertyName(), $expected, 'unexpected field ' . $field->getPropertyName());
            [$type, $storageName, $flags] = $expected[$field->getPropertyName()];
            static::assertInstanceOf($type, $field, $field->getPropertyName());
            if ($field instanceof AssociationField) {
                if ($field instanceof ManyToOneAssociationField) {
                    static::assertSame($storageName, $field->getStorageName(), $field->getPropertyName());
                }
            } elseif ($field instanceof StorageAware) {
                static::assertSame($storageName, $field->getStorageName(), $field->getPropertyName());
            }
            foreach ([PrimaryKey::class, Required::class, CascadeDelete::class, SetNullOnDelete::class] as $flag) {
                static::assertSame(\in_array($flag, $flags, true), $field->is($flag), $field->getPropertyName() . ' ' . $flag);
            }
            $actual[] = $field->getPropertyName();
        }
        static::assertSame(array_keys($expected), $actual);

        static::assertNotNull($definition->getField('createdAt'));
        static::assertNotNull($definition->getField('updatedAt'));
    }

    /**
     * @param class-string<EntityDefinition> $referenceClass
     */
    private function assertReference(EntityDefinition $definition, string $property, string $referenceClass, string $referenceField): void
    {
        $field = $definition->getField($property);
        static::assertInstanceOf(AssociationField::class, $field, $property);
        static::assertSame($referenceClass, $field->getReferenceClass(), $property);
        static::assertSame($referenceField, $field->getReferenceField(), $property);
    }
}
