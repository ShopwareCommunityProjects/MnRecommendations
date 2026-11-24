<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\Setup;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PostWriteValidationEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Every setup has a translation row in the system default language, so a
 * heading saved only in another language is read back in that language.
 *
 * The DAL reads translated fields starting from the system-language row and
 * joins the context's other languages to it; without that row the heading
 * reads null in every language. Core only demands the row on insert when a
 * translated field is required, and the heading isn't. So when a setup or
 * one of its translations is inserted without it, this adds an empty one
 * (heading NULL: no fallback text) in the same transaction. Existing rows
 * are never changed. Migration1795440000SetupDefaultTranslation repairs
 * setups stored before.
 *
 * Runs for writes from every source.
 *
 * @internal
 */
class SetupDefaultTranslationSubscriber implements EventSubscriberInterface
{
    public const INSERT_MISSING_SQL = '
        INSERT INTO `mn_recommendation_setup_translation` (`mn_recommendation_setup_id`, `language_id`, `heading`, `created_at`)
        SELECT `setup`.`id`, :language, NULL, :now
        FROM `mn_recommendation_setup` AS `setup`
        WHERE `setup`.`id` IN (:ids)
          AND NOT EXISTS (
              SELECT 1 FROM `mn_recommendation_setup_translation` AS `translation`
              WHERE `translation`.`mn_recommendation_setup_id` = `setup`.`id` AND `translation`.`language_id` = :language
          )';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [PostWriteValidationEvent::class => 'ensureDefaultTranslation'];
    }

    public function ensureDefaultTranslation(PostWriteValidationEvent $event): void
    {
        $ids = [];
        foreach ($event->getCommandsForEntity(SetupDefinition::ENTITY_NAME) as $command) {
            if ($command instanceof InsertCommand && !$command->isFailed()) {
                $ids[] = $command->getPrimaryKey()['id'] ?? null;
            }
        }
        foreach ($event->getCommandsForEntity(SetupTranslationDefinition::ENTITY_NAME) as $command) {
            if ($command instanceof InsertCommand && !$command->isFailed() && !self::isSystemLanguage($command)) {
                $ids[] = $command->getPrimaryKey()['mn_recommendation_setup_id'] ?? null;
            }
        }

        $ids = array_values(array_unique(array_filter($ids, \is_string(...))));
        if ($ids === []) {
            return;
        }

        $this->connection->executeStatement(
            self::INSERT_MISSING_SQL,
            [
                'language' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
                'now' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
                'ids' => $ids,
            ],
            ['ids' => ArrayParameterType::BINARY],
        );
    }

    private static function isSystemLanguage(WriteCommand $command): bool
    {
        return ($command->getPrimaryKey()['language_id'] ?? null) === Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM);
    }
}
