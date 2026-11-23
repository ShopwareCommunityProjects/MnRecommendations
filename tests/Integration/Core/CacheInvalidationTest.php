<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Core;

use Mn\Recommendations\Core\Cache\RecommendationCacheInvalidator;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Real DAL writes carry what the invalidator needs: setup ids of headings,
 * previous values through change sets, and placement settings the DAL sets
 * to null when their setup is deleted.
 */
class CacheInvalidationTest extends IntegrationTestCase
{
    /** Not a real placement, so the test never touches a shop's settings. */
    private const PLACEMENT = 'mnRecommendationsCacheTest';

    /** @var list<list<string>> tags per write */
    private array $tags = [];

    private ?\Closure $listener = null;

    protected function setUp(): void
    {
        parent::setUp();
        $invalidator = static::service(RecommendationCacheInvalidator::class);
        $this->listener = function (EntityWrittenContainerEvent $event) use ($invalidator): void {
            $this->tags[] = $invalidator->tagsFor($event);
        };
        $this->dispatcher()->addListener(EntityWrittenContainerEvent::class, $this->listener);
    }

    protected function tearDown(): void
    {
        if ($this->listener !== null) {
            $this->dispatcher()->removeListener(EntityWrittenContainerEvent::class, $this->listener);
        }
    }

    public function testSetupHeadingAndPlacementWrites(): void
    {
        $setupA = Uuid::randomHex();
        $setupB = Uuid::randomHex();
        $settingId = Uuid::randomHex();
        $setups = static::repository('mn_recommendation_setup');
        $settings = static::repository('mn_recommendation_placement_setting');
        $context = static::adminContext();

        try {
            $setups->create([
                ['id' => $setupA, 'name' => 'Cache A', 'type' => 'recentlyViewed', 'heading' => 'A'],
                ['id' => $setupB, 'name' => 'Cache B', 'type' => 'recentlyViewed'],
            ], $context);
            static::assertContains(RecommendationCacheInvalidator::setupTag($setupA), $this->last());

            // only the heading (translation) changes
            $setups->update([['id' => $setupA, 'heading' => 'A2']], $context);
            static::assertContains(RecommendationCacheInvalidator::setupTag($setupA), $this->last());

            $settings->create([[
                'id' => $settingId,
                'placement' => self::PLACEMENT,
                'salesChannelId' => static::salesChannelId(),
                'setupId' => $setupA,
                'active' => true,
            ]], $context);
            static::assertEqualsCanonicalizing([
                RecommendationCacheInvalidator::setupTag($setupA),
                RecommendationCacheInvalidator::placementTag(self::PLACEMENT),
            ], $this->last());

            // switching the setup: placement, old and new setup (change set)
            $settings->update([['id' => $settingId, 'setupId' => $setupB]], $context);
            static::assertEqualsCanonicalizing([
                RecommendationCacheInvalidator::setupTag($setupA),
                RecommendationCacheInvalidator::setupTag($setupB),
                RecommendationCacheInvalidator::placementTag(self::PLACEMENT),
            ], $this->last());

            // switching off only sends the id and the flag
            $settings->update([['id' => $settingId, 'active' => false]], $context);
            static::assertContains(RecommendationCacheInvalidator::placementTag(self::PLACEMENT), $this->last());

            // deleting the setup sets the placement's setup to null
            $setups->delete([['id' => $setupB]], $context);
            static::assertContains(RecommendationCacheInvalidator::setupTag($setupB), $this->last());
            static::assertContains(RecommendationCacheInvalidator::placementTag(self::PLACEMENT), $this->last());

            $settings->delete([['id' => $settingId]], $context);
            static::assertContains(RecommendationCacheInvalidator::placementTag(self::PLACEMENT), $this->last());
        } finally {
            static::connection()->executeStatement('DELETE FROM mn_recommendation_placement_setting WHERE id = :id', ['id' => Uuid::fromHexToBytes($settingId)]);
            static::connection()->executeStatement('DELETE FROM mn_recommendation_setup WHERE id IN (:a, :b)', ['a' => Uuid::fromHexToBytes($setupA), 'b' => Uuid::fromHexToBytes($setupB)]);
        }
    }

    public function testAssignmentWrites(): void
    {
        $setupId = Uuid::randomHex();
        $categoryId = Uuid::randomHex();
        $assignmentId = Uuid::randomHex();
        $context = static::adminContext();

        try {
            static::repository('mn_recommendation_setup')->create([['id' => $setupId, 'name' => 'Cache assignment', 'type' => 'ruleBased']], $context);
            static::repository('category')->create([['id' => $categoryId, 'name' => 'MnRecommendations cache test']], $context);

            static::repository('mn_recommendation_category_assignment')->create([[
                'id' => $assignmentId, 'categoryId' => $categoryId, 'setupId' => $setupId, 'position' => 0,
            ]], $context);
            static::assertEqualsCanonicalizing([RecommendationCacheInvalidator::ASSIGNMENTS_TAG, RecommendationCacheInvalidator::setupTag($setupId)], $this->last());

            static::repository('mn_recommendation_category_assignment')->delete([['id' => $assignmentId]], $context);
            static::assertEqualsCanonicalizing([RecommendationCacheInvalidator::ASSIGNMENTS_TAG, RecommendationCacheInvalidator::setupTag($setupId)], $this->last());
        } finally {
            static::connection()->executeStatement('DELETE FROM category WHERE id = :id', ['id' => Uuid::fromHexToBytes($categoryId)]);
            static::connection()->executeStatement('DELETE FROM mn_recommendation_setup WHERE id = :id', ['id' => Uuid::fromHexToBytes($setupId)]);
        }
    }

    /**
     * @return list<string>
     */
    private function last(): array
    {
        $last = end($this->tags);
        static::assertIsArray($last, 'no write event seen');

        return $last;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = static::container()->get('event_dispatcher');
        \assert($dispatcher instanceof EventDispatcherInterface);

        return $dispatcher;
    }
}
