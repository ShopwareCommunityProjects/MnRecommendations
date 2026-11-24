<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core\Validation;

use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Core\Validation\BoxSettingsValidator;
use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentDefinition;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Category\CategoryDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityWriteGatewayInterface;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteContext;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\System\Language\LanguageDefinition;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticDefinitionInstanceRegistry;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Placement setting writes through the Admin API with invalid box settings
 * are rejected, one violation per error on /boxSettings/<n> (FEAT-0002 R1, LRN-0006).
 */
class BoxSettingsValidatorTest extends TestCase
{
    private EntityDefinition $placementSetting;

    private EntityDefinition $setup;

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
        $this->placementSetting = $registry->getByEntityName(PlacementSettingDefinition::ENTITY_NAME);
        $this->setup = $registry->getByEntityName(SetupDefinition::ENTITY_NAME);
    }

    public function testSubscribesToPreWriteValidation(): void
    {
        static::assertSame([PreWriteValidationEvent::class => 'validate'], BoxSettingsValidator::getSubscribedEvents());
    }

    public function testNeitherNameNorImageIsRejectedOnTheFirstSubPath(): void
    {
        $exceptions = $this->validate([$this->insert('{"v":1,"size":"compact","parts":["price"]}', '/0')]);

        static::assertCount(1, $exceptions);
        static::assertSame('/0', $exceptions[0]->getPath());
        static::assertSame([['/boxSettings/0', BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED]], $this->violations($exceptions[0]));

        $error = iterator_to_array($exceptions[0]->getErrors(), false)[0];
        static::assertSame('/0/boxSettings/0', $error['source']['pointer'], 'never the JSON field root');
        static::assertSame(BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED, $error['code']);
    }

    public function testAnUnknownPartIsInvalid(): void
    {
        $exceptions = $this->validate([$this->update('{"v":1,"size":"normal","parts":["name","description"]}')]);

        static::assertCount(1, $exceptions);
        static::assertSame([['/boxSettings/0', BoxSettings::ERROR_INVALID]], $this->violations($exceptions[0]));
    }

    public function testEachErrorGetsItsOwnSubPath(): void
    {
        $exceptions = $this->validate([$this->insert('{"v":1,"size":"tiny","parts":["price"]}')]);

        static::assertCount(1, $exceptions);
        static::assertSame([
            ['/boxSettings/0', BoxSettings::ERROR_INVALID],
            ['/boxSettings/1', BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED],
        ], $this->violations($exceptions[0]));
    }

    public function testMalformedJsonAndOtherVersionsAreInvalid(): void
    {
        $exceptions = $this->validate([
            $this->insert('{"v":1,', '/0'),
            $this->insert('{"v":2,"size":"compact","parts":["name"]}', '/1'),
            $this->insert('["name"]', '/2'),
        ]);

        static::assertCount(3, $exceptions);
        foreach ($exceptions as $exception) {
            static::assertSame([['/boxSettings/0', BoxSettings::ERROR_INVALID]], $this->violations($exception));
        }
    }

    public function testValidSettingsAndNullPass(): void
    {
        static::assertSame([], $this->validate([
            $this->insert('{"v":1,"size":"compact","parts":["image","name","price"]}'),
            $this->update('{"v":1,"size":"normal","parts":["image"]}'),
            $this->update(null),
            $this->insert(null),
        ]));
    }

    public function testWritesWithoutBoxSettingsDeletesAndOtherEntitiesAreNotValidated(): void
    {
        $id = Uuid::randomBytes();

        static::assertSame([], $this->validate([
            new UpdateCommand($this->placementSetting, ['active' => 1], ['id' => $id], $this->existence($id, true), '/0'),
            new InsertCommand($this->placementSetting, ['id' => $id, 'placement' => 'cart'], ['id' => $id], $this->existence($id, false), '/1'),
            new DeleteCommand($this->placementSetting, ['id' => $id], $this->existence($id, true)),
            new InsertCommand($this->setup, ['id' => $id, 'box_settings' => '"x"'], ['id' => $id], $this->existence($id, false, SetupDefinition::ENTITY_NAME), '/2'),
        ]));
    }

    public function testWritesOutsideTheAdminApiAreNotValidated(): void
    {
        static::assertSame([], $this->validate([$this->insert('{"v":1,"size":"compact","parts":["price"]}')], Context::createDefaultContext()));
    }

    /**
     * @param list<WriteCommand> $commands
     *
     * @return list<WriteConstraintViolationException>
     */
    private function validate(array $commands, ?Context $context = null): array
    {
        $context ??= new Context(new AdminApiSource(null, null));
        $event = new PreWriteValidationEvent(WriteContext::createFromContext($context), $commands);

        (new BoxSettingsValidator())->validate($event);

        $exceptions = [];
        foreach ($event->getExceptions()->getExceptions() as $exception) {
            static::assertInstanceOf(WriteConstraintViolationException::class, $exception);
            $exceptions[] = $exception;
        }

        return $exceptions;
    }

    /**
     * @return list<array{string, ?string}> property path and code of each violation
     */
    private function violations(WriteConstraintViolationException $exception): array
    {
        $result = [];
        foreach ($exception->getViolations() as $violation) {
            $result[] = [$violation->getPropertyPath(), $violation->getCode()];
        }

        return $result;
    }

    private function insert(?string $boxSettings, string $path = '/0'): InsertCommand
    {
        $id = Uuid::randomBytes();

        return new InsertCommand(
            $this->placementSetting,
            ['id' => $id, 'placement' => 'cart', 'active' => 1, 'box_settings' => $boxSettings],
            ['id' => $id],
            $this->existence($id, false),
            $path,
        );
    }

    private function update(?string $boxSettings): UpdateCommand
    {
        $id = Uuid::randomBytes();

        return new UpdateCommand($this->placementSetting, ['box_settings' => $boxSettings], ['id' => $id], $this->existence($id, true), '/0');
    }

    private function existence(string $id, bool $exists, string $entity = PlacementSettingDefinition::ENTITY_NAME): EntityExistence
    {
        return new EntityExistence($entity, ['id' => Uuid::fromBytesToHex($id)], $exists, false, false, []);
    }
}
