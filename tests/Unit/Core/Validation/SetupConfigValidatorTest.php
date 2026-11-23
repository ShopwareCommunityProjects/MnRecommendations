<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core\Validation;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Core\Validation\SetupConfigValidator;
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
 * Setup writes through the Admin API are checked against the type's
 * validateConfig() (R9, R12, R22), with a mocked database for stored values.
 */
class SetupConfigValidatorTest extends TestCase
{
    private const ERRORS = ['mn-recommendations.fake.errors.missingRule', 'mn-recommendations.fake.errors.negativePercentage'];

    private SetupDefinition $definition;

    private ValidatingFakeType $valid;

    private ValidatingFakeType $invalid;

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
        $definition = $registry->getByEntityName(SetupDefinition::ENTITY_NAME);
        \assert($definition instanceof SetupDefinition);
        $this->definition = $definition;
        $this->valid = new ValidatingFakeType('fakeValid');
        $this->invalid = new ValidatingFakeType('fakeInvalid', self::ERRORS);
    }

    public function testErrorKeysOfTheTypeRejectAnInsertOnConfig(): void
    {
        $exceptions = $this->validate([$this->insert(['type' => 'fakeInvalid', 'config' => '{"v":1,"rules":[]}'], '/0')]);

        static::assertCount(1, $exceptions);
        static::assertSame('/0', $exceptions[0]->getPath());
        static::assertSame([
            ['/config/0', self::ERRORS[0]],
            ['/config/1', self::ERRORS[1]],
        ], $this->violations($exceptions[0]));
        static::assertSame([['v' => 1, 'rules' => []]], $this->invalid->validated, 'the type gets the decoded config');

        $error = iterator_to_array($exceptions[0]->getErrors(), false)[0];
        static::assertSame('/0/config/0', $error['source']['pointer']);
        static::assertSame(self::ERRORS[0], $error['code']);
    }

    public function testAValidConfigPasses(): void
    {
        static::assertSame([], $this->validate([$this->insert(['type' => 'fakeValid', 'config' => '{"v":1}'])]));
        static::assertSame([['v' => 1]], $this->valid->validated);
    }

    public function testAMissingConfigIsValidatedAsEmpty(): void
    {
        static::assertSame([], $this->validate([$this->insert(['type' => 'fakeValid', 'config' => null])]));
        static::assertSame([], $this->validate([$this->insert(['type' => 'fakeValid'])]));
        static::assertSame([[], []], $this->valid->validated);
    }

    public function testAnUnknownTypeIsRejectedOnInsert(): void
    {
        $exceptions = $this->validate([$this->insert(['type' => 'uninstalledType', 'config' => '{"v":1}'])]);

        static::assertCount(1, $exceptions);
        static::assertSame([['/type', SetupConfigValidator::ERROR_UNKNOWN_TYPE]], $this->violations($exceptions[0]));
        static::assertStringContainsString('uninstalledType', (string) $exceptions[0]->getViolations()->get(0)->getMessage());
    }

    public function testAConfigThatIsNoObjectIsRejected(): void
    {
        $exceptions = $this->validate([
            $this->insert(['type' => 'fakeValid', 'config' => '[1,2]'], '/0'),
            $this->insert(['type' => 'fakeValid', 'config' => '"text"'], '/1'),
        ]);

        static::assertCount(2, $exceptions);
        static::assertSame([['/config/0', SetupConfigValidator::ERROR_INVALID_CONFIG]], $this->violations($exceptions[0]));
        static::assertSame([['/config/0', SetupConfigValidator::ERROR_INVALID_CONFIG]], $this->violations($exceptions[1]));
        static::assertSame([], $this->valid->validated);
    }

    public function testAConfigOnlyUpdateUsesTheStoredType(): void
    {
        $id = Uuid::randomBytes();
        $connection = $this->storedRows([['id' => $id, 'type' => 'fakeInvalid', 'config' => '{"v":1}']], [$id]);

        $exceptions = $this->validate([$this->update($id, ['config' => '{"v":1,"rules":["x"]}'])], $connection);

        static::assertCount(1, $exceptions);
        static::assertSame([['/config/0', self::ERRORS[0]], ['/config/1', self::ERRORS[1]]], $this->violations($exceptions[0]));
        static::assertSame([['v' => 1, 'rules' => ['x']]], $this->invalid->validated, 'the new config, not the stored one');
    }

    public function testAConfigOnlyUpdateOfASetupWhoseStoredTypeIsNotRegisteredIsRejectedOnTheType(): void
    {
        // e.g. the extension that added the type was uninstalled
        $id = Uuid::randomBytes();
        $connection = $this->storedRows([['id' => $id, 'type' => 'uninstalledType', 'config' => '{"v":1}']], [$id]);

        $exceptions = $this->validate([$this->update($id, ['config' => '{"v":1}'])], $connection);

        static::assertCount(1, $exceptions);
        static::assertSame([['/type', SetupConfigValidator::ERROR_UNKNOWN_TYPE]], $this->violations($exceptions[0]));
        static::assertSame([], $this->valid->validated);
        static::assertSame([], $this->invalid->validated);
    }

    public function testATypeOnlyUpdateValidatesTheStoredConfigAgainstTheNewType(): void
    {
        $id = Uuid::randomBytes();
        $connection = $this->storedRows([['id' => $id, 'type' => 'fakeInvalid', 'config' => '{"v":1,"stored":true}']], [$id]);

        static::assertSame([], $this->validate([$this->update($id, ['type' => 'fakeValid'])], $connection));
        static::assertSame([['v' => 1, 'stored' => true]], $this->valid->validated);
        static::assertSame([], $this->invalid->validated);
    }

    public function testAnUpdateWithTypeAndConfigReadsNothing(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::never())->method('fetchAllAssociative');

        $exceptions = $this->validate([$this->update(Uuid::randomBytes(), ['type' => 'fakeInvalid', 'config' => '{}'])], $connection);

        static::assertCount(1, $exceptions);
        static::assertSame([[]], $this->invalid->validated);
    }

    public function testWritesWithoutTypeOrConfigAndDeletesAreNotValidated(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::never())->method('fetchAllAssociative');
        $id = Uuid::randomBytes();

        $exceptions = $this->validate([
            $this->update($id, ['name' => 'Renamed', 'active' => 0]),
            new DeleteCommand($this->definition, ['id' => $id], $this->existence($id, true)),
        ], $connection);

        static::assertSame([], $exceptions);
        static::assertSame([], $this->invalid->validated);
    }

    public function testWritesOutsideTheAdminApiAreNotValidated(): void
    {
        $exceptions = $this->validate([$this->insert(['type' => 'uninstalledType'])], null, Context::createDefaultContext());

        static::assertSame([], $exceptions);
    }

    /**
     * @param list<WriteCommand> $commands
     *
     * @return list<WriteConstraintViolationException>
     */
    private function validate(array $commands, ?Connection $connection = null, ?Context $context = null): array
    {
        $context ??= new Context(new AdminApiSource(null, null));
        $event = new PreWriteValidationEvent(WriteContext::createFromContext($context), $commands);
        $validator = new SetupConfigValidator(new TypeRegistry([$this->valid, $this->invalid]), $connection ?? $this->createMock(Connection::class));

        $validator->validate($event);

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

    /**
     * @param array<string, mixed> $payload storage names
     */
    private function insert(array $payload, string $path = '/0'): InsertCommand
    {
        $id = Uuid::randomBytes();

        return new InsertCommand($this->definition, ['id' => $id, 'name' => 'Setup'] + $payload, ['id' => $id], $this->existence($id, false), $path);
    }

    /**
     * @param array<string, mixed> $payload storage names
     */
    private function update(string $id, array $payload): UpdateCommand
    {
        return new UpdateCommand($this->definition, $payload, ['id' => $id], $this->existence($id, true), '/0');
    }

    private function existence(string $id, bool $exists): EntityExistence
    {
        return new EntityExistence(SetupDefinition::ENTITY_NAME, ['id' => Uuid::fromBytesToHex($id)], $exists, false, false, []);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $expectedIds
     */
    private function storedRows(array $rows, array $expectedIds): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())
            ->method('fetchAllAssociative')
            ->with(static::anything(), ['ids' => $expectedIds])
            ->willReturn($rows);

        return $connection;
    }
}
