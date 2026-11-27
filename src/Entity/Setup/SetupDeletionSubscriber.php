<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\Setup;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeleteEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Deleting a setup switches its placements off (R4 of the 1.0.0 release).
 *
 * The placement settings keep their row: the foreign key sets setup_id to
 * null (ON DELETE SET NULL, SetNullOnDelete), and this subscriber sets
 * active = false on the rows that were active, so no placement row is left
 * active without a setup (the administration's placements tab rejects such
 * rows, and the storefront and Store API show nothing for them anyway).
 *
 * Before the delete it reads the ids of the active rows that use the deleted
 * setups; after the delete statements, in the same transaction (a failing
 * follow-up write rolls the delete back), it writes active = false through the
 * placement setting repository in system scope, so a deleter whose role
 * lacks the placement setting update privilege can still delete, and
 * RecommendationCacheInvalidator sees a normal write (placement tag).
 * Covers deletes through every DAL path (Admin API, Sync API, code).
 * Migration1795490000PlacementWithoutSetupInactive repairs rows left behind
 * before.
 *
 * @internal
 */
class SetupDeletionSubscriber implements EventSubscriberInterface
{
    public const ACTIVE_ROWS_SQL = '
        SELECT LOWER(HEX(`id`)) FROM `mn_recommendation_placement_setting`
        WHERE `setup_id` IN (:ids) AND `active` = 1';

    /**
     * @param EntityRepository<PlacementSettingCollection> $placementSettingRepository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $placementSettingRepository,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [EntityDeleteEvent::class => 'switchOffPlacements'];
    }

    public function switchOffPlacements(EntityDeleteEvent $event): void
    {
        $setupIds = array_values(array_filter(
            array_map(static fn (mixed $id): string => \is_string($id) ? strtolower($id) : '', $event->getIds(SetupDefinition::ENTITY_NAME)),
            Uuid::isValid(...),
        ));
        if ($setupIds === []) {
            return;
        }

        /** @var list<string> $rowIds */
        $rowIds = $this->connection->fetchFirstColumn(
            self::ACTIVE_ROWS_SQL,
            ['ids' => Uuid::fromHexToBytesList($setupIds)],
            ['ids' => ArrayParameterType::BINARY],
        );
        if ($rowIds === []) {
            return;
        }

        $context = $event->getContext();
        $event->addSuccess(function () use ($rowIds, $context): void {
            $context->scope(Context::SYSTEM_SCOPE, function (Context $context) use ($rowIds): void {
                $this->placementSettingRepository->update(
                    array_map(static fn (string $id): array => ['id' => $id, 'active' => false], $rowIds),
                    $context,
                );
            });
        });
    }
}
