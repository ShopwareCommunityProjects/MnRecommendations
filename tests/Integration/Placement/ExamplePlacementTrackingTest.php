<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\Placement;

use Mn\Recommendations\Core\PlacementRegistry;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Mn\Recommendations\Tests\Integration\Tracking\TrackingRequestTrait;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * FEAT-0004 R7: a placement of another extension is counted like a built-in
 * one. With the example plugin (examples/MnRecommendationsExample)
 * installed, a beacon for its placement `exampleCheckoutFinish` is stored
 * under that name. (That the example renders the counted markup on the
 * finish page is shown by ExamplePlacementBoxSettingsTest.)
 *
 * Skipped when the example plugin isn't installed; see CLAUDE.md, "Example plugin".
 */
class ExamplePlacementTrackingTest extends IntegrationTestCase
{
    use TrackingRequestTrait;

    private const PLACEMENT = 'exampleCheckoutFinish';

    private ?string $setupId = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (!static::service(PlacementRegistry::class)->has(self::PLACEMENT)) {
            static::markTestSkipped('The example plugin MnRecommendationsExample is not installed (placement ' . self::PLACEMENT . ' not registered); see CLAUDE.md, "Example plugin".');
        }
        $this->keepTrackingSetting();
        $this->switchTracking(true, static::salesChannelId());
    }

    protected function tearDown(): void
    {
        try {
            if ($this->setupId !== null) {
                static::connection()->executeStatement('DELETE FROM mn_recommendation_daily_stat WHERE setup_id = :id', ['id' => Uuid::fromHexToBytes($this->setupId)]);
                static::repository('mn_recommendation_setup')->delete([['id' => $this->setupId]], static::adminContext());
                $this->setupId = null;
            }
        } finally {
            try {
                $this->restoreTrackingSetting();
            } finally {
                parent::tearDown();
            }
        }
    }

    public function testCountsOfTheExamplePlacementAreStoredUnderItsName(): void
    {
        $this->setupId = Uuid::randomHex();
        static::repository('mn_recommendation_setup')->create([[
            'id' => $this->setupId,
            'name' => 'MN-REC tracking example placement',
            'type' => 'ruleBased',
            'config' => ['v' => 1, 'rules' => []],
            'active' => true,
        ]], static::adminContext());

        $this->track(self::beacon([['i', $this->setupId, self::PLACEMENT, ''], ['c', $this->setupId, self::PLACEMENT, '']]));

        static::assertSame(
            [['placement' => self::PLACEMENT, 'page_type' => '', 'impressions' => '1', 'clicks' => '1']],
            static::connection()->fetchAllAssociative(
                'SELECT placement, page_type, CAST(impressions AS CHAR) AS impressions, CAST(clicks AS CHAR) AS clicks FROM mn_recommendation_daily_stat WHERE setup_id = :id',
                ['id' => Uuid::fromHexToBytes($this->setupId)],
            ),
        );
    }
}
