<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core\Cache;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentDefinition;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingDefinition;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentDefinition;
use Mn\Recommendations\Entity\Setup\SetupDefinition;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationDefinition;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\ChangeSet;
use Shopware\Core\Framework\Event\NestedEventCollection;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Which cache tags a write invalidates (R12, R29), with a mocked CacheInvalidator.
 */
class RecommendationCacheInvalidatorTest extends TestCase
{
    /** @var list<list<string>> */
    private array $invalidated = [];

    public function testWritingASetupInvalidatesItsTag(): void
    {
        $setupId = Uuid::randomHex();

        $this->invalidate([
            new EntityWrittenEvent(SetupDefinition::ENTITY_NAME, [
                new EntityWriteResult($setupId, ['id' => $setupId, 'maxProducts' => 4], SetupDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE),
            ], Context::createDefaultContext()),
        ]);

        static::assertSame([['mn-recommendation-setup-' . $setupId]], $this->invalidated);
    }

    public function testWritingAHeadingInvalidatesTheSetupTag(): void
    {
        $setupId = Uuid::randomHex();
        $key = ['mnRecommendationSetupId' => $setupId, 'languageId' => Uuid::randomHex()];

        $this->invalidate([
            new EntityWrittenEvent(SetupTranslationDefinition::ENTITY_NAME, [
                new EntityWriteResult($key, ['heading' => 'New'] + $key, SetupTranslationDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE),
            ], Context::createDefaultContext()),
        ]);

        static::assertSame([['mn-recommendation-setup-' . $setupId]], $this->invalidated);
    }

    public function testWritingAPlacementSettingForAutoRecentlyViewedInvalidatesThePlacementTag(): void
    {
        $setupId = Uuid::randomHex();
        $id = Uuid::randomHex();

        $this->invalidate([
            new EntityWrittenEvent(PlacementSettingDefinition::ENTITY_NAME, [
                new EntityWriteResult($id, ['id' => $id, 'placement' => 'autoRecentlyViewed', 'setupId' => $setupId, 'active' => true], PlacementSettingDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
            ], Context::createDefaultContext()),
        ]);

        static::assertCount(1, $this->invalidated);
        static::assertEqualsCanonicalizing([
            'mn-recommendation-setup-' . $setupId,
            'mn-recommendation-placement-autoRecentlyViewed',
        ], $this->invalidated[0]);
    }

    public function testSwitchingAPlacementOffUsesThePreviousValuesFromTheChangeSet(): void
    {
        $oldSetup = Uuid::randomHex();
        $newSetup = Uuid::randomHex();
        $id = Uuid::randomHex();
        $changeSet = new ChangeSet(
            ['id' => Uuid::fromHexToBytes($id), 'placement' => 'autoRecentlyViewed', 'setup_id' => Uuid::fromHexToBytes($oldSetup), 'active' => 1],
            ['setup_id' => Uuid::fromHexToBytes($newSetup), 'active' => 0],
            false,
        );

        $this->invalidate([
            new EntityWrittenEvent(PlacementSettingDefinition::ENTITY_NAME, [
                new EntityWriteResult($id, ['id' => $id, 'setupId' => $newSetup, 'active' => false], PlacementSettingDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE, null, $changeSet),
            ], Context::createDefaultContext()),
        ]);

        static::assertEqualsCanonicalizing([
            'mn-recommendation-setup-' . $newSetup,
            'mn-recommendation-setup-' . $oldSetup,
            'mn-recommendation-placement-autoRecentlyViewed',
        ], $this->invalidated[0]);
    }

    public function testDeletingAPlacementSettingInvalidatesItsPlacement(): void
    {
        $setupId = Uuid::randomHex();
        $id = Uuid::randomHex();
        $changeSet = new ChangeSet(['placement' => 'cart', 'setup_id' => Uuid::fromHexToBytes($setupId)], [], true);

        $this->invalidate([
            new EntityWrittenEvent(PlacementSettingDefinition::ENTITY_NAME, [
                new EntityWriteResult($id, [], PlacementSettingDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_DELETE, null, $changeSet),
            ], Context::createDefaultContext()),
        ]);

        static::assertEqualsCanonicalizing(['mn-recommendation-setup-' . $setupId, 'mn-recommendation-placement-cart'], $this->invalidated[0]);
    }

    public function testAPlacementSettingWithOnlyItsIdIsLookedUp(): void
    {
        $setupId = Uuid::randomHex();
        $id = Uuid::randomHex();
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('fetchAllAssociative')
            ->willReturn([['placement' => 'checkout', 'setup_id' => null]]);

        $this->invalidate([
            // e.g. the setup was deleted and the DAL set setup_id to null
            new EntityWrittenEvent(PlacementSettingDefinition::ENTITY_NAME, [
                new EntityWriteResult($id, ['id' => $id, 'setupId' => null], PlacementSettingDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE),
            ], Context::createDefaultContext()),
            new EntityWrittenEvent(SetupDefinition::ENTITY_NAME, [
                new EntityWriteResult($setupId, [], SetupDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_DELETE),
            ], Context::createDefaultContext()),
        ], $connection);

        static::assertEqualsCanonicalizing(['mn-recommendation-setup-' . $setupId, 'mn-recommendation-placement-checkout'], $this->invalidated[0]);
    }

    public function testWritingAssignmentsInvalidatesTheirOldAndNewSetups(): void
    {
        $productSetup = Uuid::randomHex();
        $oldCategorySetup = Uuid::randomHex();
        $newCategorySetup = Uuid::randomHex();
        $deletedSetup = Uuid::randomHex();
        $productAssignment = Uuid::randomHex();
        $categoryAssignment = Uuid::randomHex();
        $deletedAssignment = Uuid::randomHex();

        $this->invalidate([
            new EntityWrittenEvent(ProductAssignmentDefinition::ENTITY_NAME, [
                new EntityWriteResult($productAssignment, ['id' => $productAssignment, 'productId' => Uuid::randomHex(), 'setupId' => $productSetup, 'position' => 0], ProductAssignmentDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_INSERT),
                new EntityWriteResult($deletedAssignment, [], ProductAssignmentDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_DELETE, null, new ChangeSet(['setup_id' => Uuid::fromHexToBytes($deletedSetup)], [], true)),
            ], Context::createDefaultContext()),
            new EntityWrittenEvent(CategoryAssignmentDefinition::ENTITY_NAME, [
                new EntityWriteResult($categoryAssignment, ['id' => $categoryAssignment, 'setupId' => $newCategorySetup], CategoryAssignmentDefinition::ENTITY_NAME, EntityWriteResult::OPERATION_UPDATE, null, new ChangeSet(['setup_id' => Uuid::fromHexToBytes($oldCategorySetup)], ['setup_id' => Uuid::fromHexToBytes($newCategorySetup)], false)),
            ], Context::createDefaultContext()),
        ]);

        static::assertEqualsCanonicalizing([
            'mn-recommendation-assignments',
            'mn-recommendation-setup-' . $productSetup,
            'mn-recommendation-setup-' . $deletedSetup,
            'mn-recommendation-setup-' . $newCategorySetup,
            'mn-recommendation-setup-' . $oldCategorySetup,
        ], $this->invalidated[0]);
    }

    public function testOtherWritesInvalidateNothing(): void
    {
        $id = Uuid::randomHex();

        $this->invalidate([
            new EntityWrittenEvent('product', [
                new EntityWriteResult($id, ['id' => $id, 'stock' => 3], 'product', EntityWriteResult::OPERATION_UPDATE),
            ], Context::createDefaultContext()),
        ]);

        static::assertSame([], $this->invalidated);
    }

    /**
     * @param list<EntityWrittenEvent> $events
     */
    private function invalidate(array $events, ?Connection $connection = null): void
    {
        /** @var CacheInvalidator&MockObject $cacheInvalidator */
        $cacheInvalidator = $this->createMock(CacheInvalidator::class);
        $cacheInvalidator->method('invalidate')->willReturnCallback(function (array $tags): void {
            $this->invalidated[] = array_values($tags);
        });

        /** @var NestedEventCollection<EntityWrittenEvent<string>> $collection */
        $collection = new NestedEventCollection($events);
        $invalidator = new RecommendationCacheInvalidator($cacheInvalidator, $connection ?? $this->createMock(Connection::class));
        $invalidator->invalidate(new EntityWrittenContainerEvent(Context::createDefaultContext(), $collection, []));
    }
}
