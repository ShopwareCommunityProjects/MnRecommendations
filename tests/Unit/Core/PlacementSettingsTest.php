<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Mn\Recommendations\Core\BoxSettings;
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

    public function testBoxSettingsComeFromTheSameQuery(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('fetchAllAssociative')
            ->with(static::stringContains('box_settings'))
            ->willReturn([
                ['placement' => 'cart', 'setup_id' => Uuid::randomHex(), 'active' => '1', 'box_settings' => '{"v": 1, "size": "compact", "parts": ["price", "image", "name"]}'],
                ['placement' => 'checkout', 'setup_id' => null, 'active' => '0', 'box_settings' => '{"v": 1, "size": "normal", "parts": ["image"]}'],
                ['placement' => 'offcanvasCart', 'setup_id' => null, 'active' => '1', 'box_settings' => null],
            ]);
        $settings = new PlacementSettings($connection);
        $channel = Uuid::randomHex();

        static::assertTrue($settings->isActive('cart', $channel));
        $cart = $settings->boxSettings('cart', strtoupper($channel));
        static::assertInstanceOf(BoxSettings::class, $cart);
        static::assertSame(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']], $cart->toArray());
        static::assertSame(['image'], $settings->boxSettings('checkout', $channel)?->getParts(), 'also of an inactive row');
        static::assertNull($settings->boxSettings('offcanvasCart', $channel), 'null: not customised');
        static::assertNull($settings->boxSettings('autoRecentlyViewed', $channel), 'no row');
    }

    public function testStoredBoxSettingsOfAnotherVersionOrBrokenAreNull(): void
    {
        $settings = new PlacementSettings($this->connection([
            ['placement' => 'cart', 'setup_id' => null, 'active' => '1', 'box_settings' => '{"v": 2, "size": "compact", "parts": ["name"]}'],
            ['placement' => 'checkout', 'setup_id' => null, 'active' => '1', 'box_settings' => '{"v": 1,'],
            ['placement' => 'offcanvasCart', 'setup_id' => null, 'active' => '1', 'box_settings' => '"compact"'],
        ]));
        $channel = Uuid::randomHex();

        static::assertNull($settings->boxSettings('cart', $channel));
        static::assertNull($settings->boxSettings('checkout', $channel));
        static::assertNull($settings->boxSettings('offcanvasCart', $channel));
    }

    public function testStoredBoxSettingsWithoutNameAndImageShowTheName(): void
    {
        $settings = new PlacementSettings($this->connection([
            ['placement' => 'cart', 'setup_id' => null, 'active' => '1', 'box_settings' => '{"v": 1, "size": "compact", "parts": ["price"]}'],
        ]));

        static::assertSame(['name', 'price'], $settings->boxSettings('cart', Uuid::randomHex())?->getParts());
    }

    /**
     * Code deployed before the migration ran: placements keep working, box settings are null.
     */
    public function testWithoutTheBoxSettingsColumnTheRowsAreReadWithoutIt(): void
    {
        $setupId = Uuid::randomHex();
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::exactly(3))->method('fetchAllAssociative')
            ->willReturnCallback(static function (string $sql) use (&$queries, $setupId): array {
                $queries[] = $sql;
                if (str_contains($sql, 'box_settings')) {
                    throw new InvalidFieldNameException(new class('Unknown column \'box_settings\' in \'field list\'') extends AbstractException {}, null);
                }

                return [['placement' => 'cart', 'setup_id' => $setupId, 'active' => '1']];
            });
        $settings = new PlacementSettings($connection);

        static::assertSame($setupId, $settings->activeSetupId('cart', Uuid::randomHex()));
        static::assertNull($settings->boxSettings('cart', Uuid::randomHex()), 'another channel: no second attempt with the column');
        static::assertCount(3, $queries);
        static::assertStringContainsString('box_settings', $queries[0]);
        static::assertStringNotContainsString('box_settings', $queries[1]);
        static::assertStringNotContainsString('box_settings', $queries[2]);
    }

    public function testAfterAResetTheColumnIsTriedAgain(): void
    {
        $calls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(static function (string $sql) use (&$calls): array {
            ++$calls;
            if ($calls === 1) {
                throw new InvalidFieldNameException(new class('Unknown column') extends AbstractException {}, null);
            }

            return [['placement' => 'cart', 'setup_id' => null, 'active' => '1', 'box_settings' => str_contains($sql, 'box_settings') ? '{"v": 1, "size": "compact", "parts": ["name"]}' : null]];
        });
        $settings = new PlacementSettings($connection);
        $channel = Uuid::randomHex();

        static::assertNull($settings->boxSettings('cart', $channel));
        $settings->reset();
        static::assertTrue($settings->boxSettings('cart', $channel)?->isCompact(), 'the migration ran meanwhile');
    }

    public function testOtherDatabaseErrorsAreNotSwallowed(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::once())->method('fetchAllAssociative')->willThrowException(new \RuntimeException('gone away'));

        $this->expectExceptionMessage('gone away');
        (new PlacementSettings($connection))->isActive('cart', Uuid::randomHex());
    }

    public function testAnInvalidSalesChannelIdIsInactiveWithoutAQuery(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(static::never())->method('fetchAllAssociative');

        static::assertFalse((new PlacementSettings($connection))->isActive('cart', 'not-an-id'));
        static::assertNull((new PlacementSettings($connection))->boxSettings('cart', 'not-an-id'));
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
