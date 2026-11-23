<?php declare(strict_types=1);

namespace Mn\Recommendations\Core\Validation;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\TypeRegistry;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\JsonUpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\SetNullOnDeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Rejects Admin API and Sync API writes of a setup whose type isn't
 * registered or whose config the type rejects (R9, R12, R22).
 *
 * Runs when a setup is inserted or updated with "type" or "config" in the
 * payload. For partial updates the stored type or config fills the missing
 * value, so changing only the type validates the stored config against the
 * new type. Each of the type's validateConfig() error keys becomes a violation
 * on its own property path /config/<n> (n = index of the error), an invalid
 * config one on /config/0, an unregistered type one on /type. Sub-paths, because
 * the administration's error resolver can't handle a violation on the root of
 * a JSON field (it throws, and the save rejection loses the API response).
 * The violation code is the error key (an administration snippet key).
 *
 * Writes from other sources (system context: migrations, other extensions,
 * tests) are not checked, so code may store setups of a type that is not
 * installed yet; the pipeline shows nothing for them.
 *
 * @internal
 */
class SetupConfigValidator implements EventSubscriberInterface
{
    public const ERROR_UNKNOWN_TYPE = 'mn-recommendations.setup.errors.unknownType';

    /** The config isn't a JSON object. */
    public const ERROR_INVALID_CONFIG = 'mn-recommendations.setup.errors.invalidConfig';

    public function __construct(
        private readonly TypeRegistry $types,
        private readonly Connection $connection,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [PreWriteValidationEvent::class => 'validate'];
    }

    public function validate(PreWriteValidationEvent $event): void
    {
        if (!$event->getContext()->getSource() instanceof AdminApiSource) {
            return;
        }

        $commands = array_values(array_filter(
            $event->getCommandsForEntity(SetupDefinition::ENTITY_NAME),
            static fn (WriteCommand $command): bool => self::isRelevant($command),
        ));
        if ($commands === []) {
            return;
        }

        $stored = $this->loadStored($commands);

        foreach ($commands as $command) {
            $payload = $command->getPayload();
            $id = $command->getPrimaryKey()['id'] ?? '';
            $type = \array_key_exists('type', $payload) ? $payload['type'] : ($stored[$id]['type'] ?? null);
            $config = \array_key_exists('config', $payload) ? $payload['config'] : ($stored[$id]['config'] ?? null);

            $violations = $this->violations($type, $config);
            if ($violations->count() > 0) {
                $event->getExceptions()->add(new WriteConstraintViolationException($violations, $command->getPath()));
            }
        }
    }

    private static function isRelevant(WriteCommand $command): bool
    {
        $isWrite = $command instanceof InsertCommand
            || ($command instanceof UpdateCommand && !$command instanceof SetNullOnDeleteCommand && !$command instanceof JsonUpdateCommand);

        return $isWrite && $command->hasAnyField('type', 'config');
    }

    private function violations(mixed $type, mixed $config): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();

        $registered = \is_string($type) ? $this->types->get($type) : null;
        if ($registered === null) {
            $violations->add($this->violation(
                'The recommendation type "{{ type }}" is not registered.',
                ['{{ type }}' => \is_scalar($type) ? (string) $type : ''],
                '/type',
                $type,
                self::ERROR_UNKNOWN_TYPE,
            ));

            return $violations;
        }

        $decoded = $this->decode($config);
        if ($decoded === null) {
            $violations->add($this->violation('The config must be a JSON object.', [], '/config/0', $config, self::ERROR_INVALID_CONFIG));

            return $violations;
        }

        foreach ($registered->validateConfig($decoded) as $index => $errorKey) {
            $violations->add($this->violation($errorKey, ['{{ type }}' => $registered->getName()], '/config/' . $index, $decoded, $errorKey));
        }

        return $violations;
    }

    /**
     * The config as the type sees it: null and "{}" are an empty config.
     *
     * @return array<string, mixed>|null null if the config isn't a JSON object
     */
    private function decode(mixed $config): ?array
    {
        if ($config === null) {
            return [];
        }
        if (\is_string($config)) {
            try {
                $config = json_decode($config, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }
        }
        if (!\is_array($config) || ($config !== [] && array_is_list($config))) {
            return null;
        }

        /** @var array<string, mixed> $config */
        return $config;
    }

    /**
     * The stored type and config of updated setups that lack one of them in the payload.
     *
     * @param list<WriteCommand> $commands
     *
     * @return array<string, array{type: mixed, config: mixed}> by binary id
     */
    private function loadStored(array $commands): array
    {
        $ids = [];
        foreach ($commands as $command) {
            $id = $command->getPrimaryKey()['id'] ?? null;
            if ($command instanceof UpdateCommand && \is_string($id) && !($command->hasField('type') && $command->hasField('config'))) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, type, config FROM mn_recommendation_setup WHERE id IN (:ids)',
            ['ids' => array_values(array_unique($ids))],
            ['ids' => ArrayParameterType::BINARY],
        );

        $stored = [];
        foreach ($rows as $row) {
            $stored[(string) $row['id']] = ['type' => $row['type'], 'config' => $row['config']];
        }

        return $stored;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function violation(string $message, array $parameters, string $propertyPath, mixed $invalidValue, string $code): ConstraintViolation
    {
        return new ConstraintViolation(
            str_replace(array_keys($parameters), array_values($parameters), $message),
            $message,
            $parameters,
            null,
            $propertyPath,
            $invalidValue,
            null,
            $code,
        );
    }
}
