<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core;

use Doctrine\DBAL\Connection;
use Mn\Recommendations\Core\PlacementSettings;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * A missing row means inactive (R19; R29: the automatic block is off after installation).
 */
class PlacementSettingsTest extends TestCase
{
    public function testAPlacementWithoutARowIsInactive(): void
    {
        $settings = new PlacementSettings($this->connection([]));

        static::assertFalse($settings->isActive('autoRecentlyViewed', Uuid::randomHex()));
        static::assertNull($settings->activeSetupId('autoRecentlyViewed', Uuid::randomHex()));
    }

    public function testOnlyAnActiveRowWithASetupIsActive(): void
    {
        $setupId = Uuid::randomHex();
        $settings = new PlacementSettings($this->connection([
            ['placement' => 'cart', 'setup_id' => $setupId, 'active' => '1'],
            ['placement' => 'checkout', 'setup_id' => $setupId, 'active' => '0'],
            ['placement' => 'offcanvasCart', 'setup_id' => null, 'active' => '1'],
        ]));
        $channel = Uuid::randomHex();

        static::assertSame($setupId, $settings->activeSetupId('cart', $channel));
        static::assertTrue($settings->isActive('cart', $channel));
        static::assertFalse($settings->isActive('checkout', $channel));
        static::assertFalse($settings->isActive('offcanvasCart', $channel));
        static::assertFalse($settings->isActive('autoRecentlyViewed', $channel));
    }

    public function testLoadsOncePerSalesChannelUntilReset(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::exactly(2))->method('fetchAllAssociative')->willReturn([]);
        $settings = new PlacementSettings($connection);
        $channel = Uuid::randomHex();

        $settings->isActive('cart', $channel);
        $settings->isActive('checkout', strtoupper($channel));
        $settings->reset();
        $settings->isActive('cart', $channel);
    }

    public function testAnInvalidSalesChannelIdIsInactiveWithoutAQuery(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::never())->method('fetchAllAssociative');

        static::assertFalse((new PlacementSettings($connection))->isActive('cart', 'not-an-id'));
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function connection(array $rows): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn($rows);

        return $connection;
    }
}
