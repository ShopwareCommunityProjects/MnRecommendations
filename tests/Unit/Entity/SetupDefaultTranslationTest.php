<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentDefinition;
use Mn\Recommendations\Entity\Setup\SetupDefaultTranslationSubscriber;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use Mn\Recommendations\Migration\Migration1795430000PlacementBoxSettings;
use Mn\Recommendations\Migration\Migration1795440000SetupDefaultTranslation;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PostWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Every setup gets a system-language translation row (T14, FEAT-0001 R26):
 * the subscriber for inserts, the migration for setups stored before.
 * The database behaviour is covered by tests/Integration/Core/SetupHeadingTranslationTest.php.
 */
class SetupDefaultTranslationTest extends TestCase
{
    private const GERMAN = '01a1a1776a16734fbdb30c6f00cd1136';

    private SetupDefinition $setups;

    private SetupTranslationDefinition $translations;

    private PlacementSettingDefinition $placementSettings;

    private ProductAssignmentDefinition $productAssignments;

    protected function setUp(): void
    {
        $registry = new StaticDefinitionInstanceRegistry(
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
        $setups = $registry->getByEntityName(SetupDefinition::ENTITY_NAME);
        $translations = $registry->getByEntityName(SetupTranslationDefinition::ENTITY_NAME);
        \assert($setups instanceof SetupDefinition && $translations instanceof SetupTranslationDefinition);
        $this->setups = $setups;
        $this->translations = $translations;
        $placementSettings = $registry->getByEntityName(PlacementSettingDefinition::ENTITY_NAME);
        $productAssignments = $registry->getByEntityName(ProductAssignmentDefinition::ENTITY_NAME);
        \assert($placementSettings instanceof PlacementSettingDefinition && $productAssignments instanceof ProductAssignmentDefinition);
        $this->placementSettings = $placementSettings;
        $this->productAssignments = $productAssignments;
    }

    public function testListensAfterTheCommandsRanInTheTransaction(): void
    {
        static::assertSame(
            [PostWriteValidationEvent::class => 'ensureDefaultTranslation'],
            SetupDefaultTranslationSubscriber::getSubscribedEvents(),
        );
    }

    public function testInsertedSetupsAndSetupsOfInsertedTranslationsGetTheRowIfMissing(): void
    {
        $inserted = Uuid::randomBytes();
        $translated = Uuid::randomBytes();

        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('executeStatement')
            ->with(
                SetupDefaultTranslationSubscriber::INSERT_MISSING_SQL,
                static::callback(static function (array $parameters) use ($inserted, $translated): bool {
                    static::assertSame(Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM), $parameters['language']);
                    static::assertSame([$inserted, $translated], $parameters['ids']);
                    static::assertIsString($parameters['now']);

                    return true;
                }),
                ['ids' => ArrayParameterType::BINARY],
            )
            ->willReturn(1);

        $this->dispatch($connection, [
            $this->command('insert', $this->setups, ['id' => $inserted]),
            // its German translation row in the same write: no second id
            $this->command('insert', $this->translations, ['mn_recommendation_setup_id' => $inserted, 'language_id' => Uuid::fromHexToBytes(self::GERMAN)]),
            $this->command('insert', $this->translations, ['mn_recommendation_setup_id' => $translated, 'language_id' => Uuid::fromHexToBytes(self::GERMAN)]),
        ]);
    }

    public function testTheSqlOnlyAddsMissingRowsWithAnEmptyHeading(): void
    {
        foreach ([SetupDefaultTranslationSubscriber::INSERT_MISSING_SQL, Migration1795440000SetupDefaultTranslation::SQL] as $sql) {
            static::assertStringContainsString('NOT EXISTS', $sql);
            static::assertStringContainsString('`translation`.`language_id` = :language', $sql);
            static::assertMatchesRegularExpression('/SELECT `setup`\.`id`, :language, NULL, :now/', $sql);
            static::assertStringNotContainsString('UPDATE', $sql);
            static::assertStringNotContainsString('REPLACE', $sql);
        }
        static::assertStringContainsString('`setup`.`id` IN (:ids)', SetupDefaultTranslationSubscriber::INSERT_MISSING_SQL);
    }

    public function testUpdatesDeletesSystemLanguageRowsAndOtherEntitiesAddNothing(): void
    {
        $id = Uuid::randomBytes();
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::never())->method('executeStatement');

        $this->dispatch($connection, [
            $this->command('update', $this->setups, ['id' => $id], true),
            $this->command('delete', $this->setups, ['id' => $id], true),
            $this->command('update', $this->translations, ['mn_recommendation_setup_id' => $id, 'language_id' => Uuid::fromHexToBytes(self::GERMAN)], true),
            $this->command('insert', $this->translations, ['mn_recommendation_setup_id' => $id, 'language_id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]),
            // inserts of other entities, including ones that reference a setup
            $this->command('insert', $this->placementSettings, ['id' => Uuid::randomBytes()]),
            $this->command('insert', $this->productAssignments, ['id' => Uuid::randomBytes()]),
        ]);

        $this->dispatch($connection, []);
    }

    public function testTheMigrationRunsTheRepairOnceAfterTheBoxSettingsMigration(): void
    {
        $migration = new Migration1795440000SetupDefaultTranslation();
        static::assertGreaterThan((new Migration1795430000PlacementBoxSettings())->getCreationTimestamp(), $migration->getCreationTimestamp());

        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('executeStatement')
            ->with(
                Migration1795440000SetupDefaultTranslation::SQL,
                static::callback(static fn (array $parameters): bool => $parameters['language'] === Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM) && \is_string($parameters['now'])),
            )
            ->willReturn(0);

        $migration->update($connection);
        $migration->updateDestructive($connection);
    }

    /**
     * @param list<WriteCommand> $commands
     */
    private function dispatch(Connection $connection, array $commands): void
    {
        $event = new PostWriteValidationEvent(WriteContext::createFromContext(Context::createDefaultContext()), $commands);
        (new SetupDefaultTranslationSubscriber($connection))->ensureDefaultTranslation($event);
    }

    /**
     * @param 'insert'|'update'|'delete' $kind
     * @param array<string, string> $primaryKey storage names, binary ids
     */
    private function command(string $kind, EntityDefinition $definition, array $primaryKey, bool $exists = false): WriteCommand
    {
        $existence = new EntityExistence($definition->getEntityName(), array_map(Uuid::fromBytesToHex(...), $primaryKey), $exists, false, false, []);
        return match ($kind) {
            'delete' => new DeleteCommand($definition, $primaryKey, $existence),
            'update' => new UpdateCommand($definition, $primaryKey, $primaryKey, $existence, '/0'),
            'insert' => new InsertCommand($definition, $primaryKey, $primaryKey, $existence, '/0'),
        };
    }
}
