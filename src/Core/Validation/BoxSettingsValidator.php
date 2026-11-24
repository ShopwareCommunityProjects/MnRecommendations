<?php declare(strict_types=1);

namespace Mn\Recommendations\Core\Validation;

use Mn\Recommendations\Core\BoxSettings;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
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
 * Rejects Admin API and Sync API writes of placement settings with invalid
 * box settings (FEAT-0002 R1: name and image can't both be switched off).
 *
 * Runs when a placement setting is inserted or updated with "boxSettings" in
 * the payload; null (not customised) is valid. Each BoxSettings::validate()
 * error key becomes a violation on its own property path /boxSettings/<n>
 * (n = index of the error), never on the root of the JSON field, which the
 * administration's error resolver can't handle (LRN-0006). The violation
 * code is the error key (an administration snippet key under
 * global.error-codes).
 *
 * Writes from other sources (system context: migrations, other extensions,
 * tests) are not checked; the storefront repairs stored values with
 * BoxSettings::fromArray().
 *
 * @internal
 */
class BoxSettingsValidator implements EventSubscriberInterface
{
    private const STORAGE_NAME = 'box_settings';

    public static function getSubscribedEvents(): array
    {
        return [PreWriteValidationEvent::class => 'validate'];
    }

    public function validate(PreWriteValidationEvent $event): void
    {
        if (!$event->getContext()->getSource() instanceof AdminApiSource) {
            return;
        }

        foreach ($event->getCommandsForEntity(PlacementSettingDefinition::ENTITY_NAME) as $command) {
            if (!self::isRelevant($command)) {
                continue;
            }

            $value = $command->getPayload()[self::STORAGE_NAME] ?? null;
            $violations = $this->violations($value);
            if ($violations->count() > 0) {
                $event->getExceptions()->add(new WriteConstraintViolationException($violations, $command->getPath()));
            }
        }
    }

    private static function isRelevant(WriteCommand $command): bool
    {
        $isWrite = $command instanceof InsertCommand
            || ($command instanceof UpdateCommand && !$command instanceof SetNullOnDeleteCommand && !$command instanceof JsonUpdateCommand);

        return $isWrite && $command->hasField(self::STORAGE_NAME);
    }

    private function violations(mixed $value): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();

        // the DAL hands the JSON field over encoded
        if (\is_string($value)) {
            try {
                $value = json_decode($value, true, 512, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $value = false;
            }
        }

        foreach (BoxSettings::validate($value) as $index => $errorKey) {
            $violations->add(new ConstraintViolation(
                $errorKey,
                $errorKey,
                [],
                null,
                '/boxSettings/' . $index,
                $value,
                null,
                $errorKey,
            ));
        }

        return $violations;
    }
}
