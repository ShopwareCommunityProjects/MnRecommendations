<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Tracking;

use Mn\Recommendations\Tracking\OriginCookie;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The origin cookie v1 parser against the fixture the JS origin store test
 * reads too (FEAT-0004 T5).
 */
class OriginCookieTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('fixtureCases')]
    public function testParsesEveryFixtureCase(string $cookie, ?array $expected): void
    {
        static::assertSame($expected, (new OriginCookie())->parse($cookie));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>|null}>
     */
    public static function fixtureCases(): iterable
    {
        $fixture = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/fixtures/tracking/origin-cookie.json'), true, 512, \JSON_THROW_ON_ERROR);
        \assert(\is_array($fixture));
        foreach (['valid', 'invalid'] as $group) {
            foreach ($fixture[$group] as $case) {
                yield $group . ': ' . $case['name'] => [$case['cookie'], $case['expected']];
            }
        }
    }

    public function testGarbageNeverThrows(): void
    {
        foreach (['~~~', '1~~', "1~tozso0\n~", '1~tozso0~' . str_repeat('_', 1000), '1~tozso0~a.b.c.d.e', "1~tozso0~0190a6f1e3b37c0a9d5a8e3c2b1b0001.0190a6f1e3b37c0a9d5a8e3c2b1a0001.cart%0A.-.tozso0", str_repeat('x', 100000)] as $value) {
            $parsed = (new OriginCookie())->parse($value);
            static::assertTrue($parsed === null || $parsed['entries'] === [], $value);
        }
    }

    public function testTheRawValueComesFromTheCookieHeaderNotFromDecodedCookies(): void
    {
        $raw = '1~tozso0~0190a6f1e3b37c0a9d5a8e3c2b1b0005.0190a6f1e3b37c0a9d5a8e3c2b1a0001.my%5Fvendor%2Eplace.-.tozsnt';
        $request = Request::create('/', 'POST', [], ['mn-recommendation-origins' => rawurldecode($raw)], [], ['HTTP_COOKIE' => 'a=1; mn-recommendation-origins=' . $raw . '; mn-recommendation-statistics=1']);

        static::assertSame($raw, OriginCookie::rawValue($request, 'mn-recommendation-origins'));
        static::assertNull(OriginCookie::rawValue($request, 'missing'));
        static::assertNull(OriginCookie::rawValue(Request::create('/'), 'mn-recommendation-origins'));
    }
}
