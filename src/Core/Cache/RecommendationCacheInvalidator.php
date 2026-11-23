<?php declare(strict_types=1);

namespace Mn\Recommendations\Core\Cache;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentDefinition;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps HTTP-cached pages with recommendations current (R12, R29).
 *
 * Pages that render a setup directly carry the tag mn-recommendation-setup-<id>;
 * pages with a placement decided per sales channel carry
 * mn-recommendation-placement-<name>; pages resolving assigned setups carry
 * mn-recommendation-assignments. Invalidated here:
 * - a setup or its heading written or deleted: its setup tag;
 * - an assignment written or deleted: the setup tags of its old and new
 *   setup, and the assignments tag;
 * - a placement setting written or deleted: the placement tag, and the setup
 *   tags of its old and new setup.
 *
 * Old values come from DAL change sets requested before the write. Rows that
 * the database removes by itself (a deleted sales channel or language
 * cascades to placement settings and headings) send no DAL events; their
 * pages disappear with the sales channel or language.
 *
 * @internal
 */
class RecommendationCacheInvalidator implements EventSubscriberInterface
{
    public const SETUP_TAG_PREFIX = 'mn-recommendation-setup-';

    public const PLACEMENT_TAG_PREFIX = 'mn-recommendation-placement-';

    /** Pages showing the alsoBought type; invalidated by the co-purchase rebuild. */
    public const CO_PURCHASE_TAG = 'mn-recommendation-co-purchase';

    /** Pages resolving the effective (assigned) setups of a product. */
    public const ASSIGNMENTS_TAG = 'mn-recommendation-assignments';

    private const ASSIGNMENT_ENTITIES = [ProductAssignmentDefinition::ENTITY_NAME, CategoryAssignmentDefinition::ENTITY_NAME];

    private const CHANGE_SET_ENTITIES = [...self::ASSIGNMENT_ENTITIES, PlacementSettingDefinition::ENTITY_NAME];

    public function __construct(
        private readonly CacheInvalidator $cacheInvalidator,
        private readonly Connection $connection,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            PreWriteValidationEvent::class => 'requestChangeSets',
            EntityWrittenContainerEvent::class => 'invalidate',
        ];
    }

    public static function setupTag(string $setupId): string
    {
        return self::SETUP_TAG_PREFIX . strtolower($setupId);
    }

    public static function placementTag(string $placement): string
    {
        return self::PLACEMENT_TAG_PREFIX . $placement;
    }

    /**
     * Asks the DAL for the previous setup and placement of updated and deleted rows.
     */
    public function requestChangeSets(PreWriteValidationEvent $event): void
    {
        foreach ($event->getCommands() as $command) {
            if (($command instanceof UpdateCommand || $command instanceof DeleteCommand)
                && \in_array($command->getEntityName(), self::CHANGE_SET_ENTITIES, true)
            ) {
                $command->requestChangeSet();
            }
        }
    }

    public function invalidate(EntityWrittenContainerEvent $event): void
    {
        $tags = $this->tagsFor($event);
        if ($tags !== []) {
            $this->cacheInvalidator->invalidate($tags);
        }
    }

    /**
     * @return list<string>
     */
    public function tagsFor(EntityWrittenContainerEvent $event): array
    {
        $tags = [];

        foreach ($event->getResults(SetupDefinition::ENTITY_NAME) as $result) {
            $id = $result->getPrimaryKey();
            if (\is_string($id)) {
                $tags[] = self::setupTag($id);
            }
        }

        foreach ($event->getResults(SetupTranslationDefinition::ENTITY_NAME) as $result) {
            $key = $result->getPrimaryKey();
            $id = \is_array($key) ? ($key['mnRecommendationSetupId'] ?? null) : null;
            $id ??= $result->getPayload()['mnRecommendationSetupId'] ?? null;
            if (\is_string($id)) {
                $tags[] = self::setupTag($id);
            }
        }

        foreach (self::ASSIGNMENT_ENTITIES as $entity) {
            foreach ($event->getResults($entity) as $result) {
                $tags[] = self::ASSIGNMENTS_TAG;
                foreach ($this->setupIds($result) as $setupId) {
                    $tags[] = self::setupTag($setupId);
                }
            }
        }

        $unknownPlacements = [];
        foreach ($event->getResults(PlacementSettingDefinition::ENTITY_NAME) as $result) {
            foreach ($this->setupIds($result) as $setupId) {
                $tags[] = self::setupTag($setupId);
            }
            $placements = $this->placements($result);
            foreach ($placements as $placement) {
                $tags[] = self::placementTag($placement);
            }
            $id = $result->getPrimaryKey();
            // e.g. the setup was deleted and the DAL set setup_id to null: only the id is known
            if ($placements === [] && \is_string($id) && $result->getOperation() !== EntityWriteResult::OPERATION_DELETE) {
                $unknownPlacements[] = $id;
            }
        }

        foreach ($this->loadPlacementSettings($unknownPlacements) as $row) {
            $tags[] = self::placementTag($row['placement']);
            if ($row['setupId'] !== null) {
                $tags[] = self::setupTag($row['setupId']);
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * The new and previous setup of an assignment or placement setting write.
     *
     * @param EntityWriteResult<string> $result
     *
     * @return list<string>
     */
    private function setupIds(EntityWriteResult $result): array
    {
        $ids = [];
        $new = $result->getPayload()['setupId'] ?? null;
        if (\is_string($new) && $new !== '') {
            $ids[] = strtolower($new);
        }
        $old = $result->getChangeSet()?->getBefore('setup_id');
        if (\is_string($old) && \strlen($old) === 16) {
            $ids[] = Uuid::fromBytesToHex($old);
        }

        return array_values(array_unique($ids));
    }

    /**
     * The new and previous placement name of a placement setting write.
     *
     * @param EntityWriteResult<string> $result
     *
     * @return list<string>
     */
    private function placements(EntityWriteResult $result): array
    {
        $names = [];
        $new = $result->getPayload()['placement'] ?? null;
        if (\is_string($new) && $new !== '') {
            $names[] = $new;
        }
        $old = $result->getChangeSet()?->getBefore('placement');
        if (\is_string($old) && $old !== '') {
            $names[] = $old;
        }

        return array_values(array_unique($names));
    }

    /**
     * @param list<string> $ids
     *
     * @return list<array{placement: string, setupId: ?string}>
     */
    private function loadPlacementSettings(array $ids): array
    {
        $ids = array_values(array_filter($ids, Uuid::isValid(...)));
        if ($ids === []) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT placement, LOWER(HEX(setup_id)) AS setup_id FROM mn_recommendation_placement_setting WHERE id IN (:ids)',
            ['ids' => Uuid::fromHexToBytesList($ids)],
            ['ids' => ArrayParameterType::BINARY],
        );

        return array_map(static fn (array $row): array => [
            'placement' => (string) $row['placement'],
            'setupId' => \is_string($row['setup_id'] ?? null) && $row['setup_id'] !== '' ? $row['setup_id'] : null,
        ], $rows);
    }
}
