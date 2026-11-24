<?php declare(strict_types=1);

namespace Mn\Recommendations\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Migration\MigrationStep;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Adds an empty translation row in the system default language (heading
 * NULL) to every setup that has none, so headings saved only in another
 * language are read back in that language (FEAT-0001 R26; the DAL reads
 * translated fields starting from the system-language row, see
 * Entity\Setup\SetupDefaultTranslationSubscriber, which does the same for
 * new setups). Setups that have the row are not touched. Runs again safely.
 *
 * @internal
 */
class Migration1795440000SetupDefaultTranslation extends MigrationStep
{
    public const SQL = '
        INSERT INTO `mn_recommendation_setup_translation` (`mn_recommendation_setup_id`, `language_id`, `heading`, `created_at`)
        SELECT `setup`.`id`, :language, NULL, :now
        FROM `mn_recommendation_setup` AS `setup`
        WHERE NOT EXISTS (
            SELECT 1 FROM `mn_recommendation_setup_translation` AS `translation`
            WHERE `translation`.`mn_recommendation_setup_id` = `setup`.`id` AND `translation`.`language_id` = :language
        )';

    public function getCreationTimestamp(): int
    {
        return 1795440000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(self::SQL, [
            'language' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
            'now' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }
}
