<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Tracking;

use Mn\Recommendations\Tracking\BeaconParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The beacon body v1 as the JS tracker sends it: every case of the shared
 * fixture tests/fixtures/tracking/beacon.json parses to its expected events
 * (R7, R23: invalid input never throws and stores nothing).
 */
class BeaconParserTest extends TestCase
{
    /**
     * @param list<array<string, string>> $expected
     */
    #[DataProvider('fixtureCases')]
    public function testFixtureCase(string $body, array $expected): void
    {
        static::assertSame($expected, (new BeaconParser())->parse($body));
    }

    /**
     * @return iterable<string, array{string, list<array<string, string>>}>
     */
    public static function fixtureCases(): iterable
    {
        $fixture = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/fixtures/tracking/beacon.json'), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($fixture));

        foreach (['valid', 'invalid'] as $group) {
            \assert(\is_array($fixture[$group]));
            static::assertGreaterThanOrEqual(6, \count($fixture[$group]), $group . ' cases');
            foreach ($fixture[$group] as $case) {
                \assert(\is_array($case) && \is_string($case['name']) && \is_array($case['expected']));
                $body = \array_key_exists('raw', $case) ? $case['raw'] : json_encode($case['body'], \JSON_THROW_ON_ERROR);
                \assert(\is_string($body));

                /** @var list<array<string, string>> $expected */
                $expected = $case['expected'];

                yield $group . ': ' . $case['name'] => [$body, $expected];
            }
        }
    }
}
