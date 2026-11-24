<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Tracking;

use Mn\Recommendations\Tracking\TrackingConventions;
use Mn\Recommendations\Tracking\TrackingSwitch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;

/**
 * R24: "Count recommendation statistics" is off unless switched on, for all
 * sales channels or per sales channel; a sales channel's own value wins.
 */
class TrackingSwitchTest extends TestCase
{
    private const CHANNEL = '0190a6f1e3b37c0a9d5a8e3c2b1a0f01';

    /**
     * @param array<string, mixed> $config global values, and per sales channel the merged values as core's loader returns them
     */
    #[DataProvider('cases')]
    public function testIsEnabled(array $config, ?string $salesChannelId, bool $expected): void
    {
        static::assertSame($expected, (new TrackingSwitch(new StaticSystemConfigService($config)))->isEnabled($salesChannelId));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string, bool}>
     */
    public static function cases(): iterable
    {
        $key = TrackingConventions::CONFIG_KEY;

        yield 'unset' => [[], self::CHANNEL, false];
        yield 'global on' => [[$key => true], self::CHANNEL, true];
        yield 'global on, sales channel override off' => [[$key => true, self::CHANNEL => [$key => false]], self::CHANNEL, false];
        yield 'global off, sales channel override on' => [[$key => false, self::CHANNEL => [$key => true]], self::CHANNEL, true];
    }
}
