<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\StoreApi;

use Mn\Recommendations\StoreApi\Statistics\ReportParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Store API report body (FEAT-0008 R14): the page type only for the
 * element, a product required for clicks and add to cart, uppercase ids,
 * the per-report limits, and which events become origins.
 */
class ReportParserTest extends TestCase
{
    private const SETUP = '0190f1e2a3b4c5d6e7f8a9b0c1d2e3f4';

    private const PRODUCT = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    public function testEventsBecomeBeaconEventsAndClicksAndAddToCartBecomeOriginsWithLowercaseIds(): void
    {
        $report = (new ReportParser())->parse(self::body([
            ['type' => 'impression', 'setupId' => strtoupper(self::SETUP), 'placement' => 'mn-recommendations', 'pageType' => 'product', 'productId' => 'ignored'],
            ['type' => 'click', 'setupId' => strtoupper(self::SETUP), 'placement' => 'cart', 'pageType' => 'product', 'productId' => strtoupper(self::PRODUCT)],
            ['type' => 'addToCart', 'setupId' => self::SETUP, 'placement' => 'mn-recommendations', 'pageType' => 'category', 'productId' => self::PRODUCT],
        ]));

        static::assertSame([
            ['type' => 'i', 'setupId' => self::SETUP, 'placement' => 'mn-recommendations', 'pageType' => 'product'],
            // other placements never have a page type
            ['type' => 'c', 'setupId' => self::SETUP, 'placement' => 'cart', 'pageType' => ''],
            ['type' => 'a', 'setupId' => self::SETUP, 'placement' => 'mn-recommendations', 'pageType' => 'category'],
        ], $report['events']);
        static::assertSame([
            ['productId' => self::PRODUCT, 'setupId' => self::SETUP, 'placement' => 'cart', 'pageType' => ''],
            ['productId' => self::PRODUCT, 'setupId' => self::SETUP, 'placement' => 'mn-recommendations', 'pageType' => 'category'],
        ], $report['origins']);
    }

    /**
     * @param array<string, mixed> $event
     */
    #[DataProvider('invalidEvents')]
    public function testAnInvalidEventIsDroppedAndTheOthersKept(array $event): void
    {
        $valid = ['type' => 'impression', 'setupId' => self::SETUP, 'placement' => 'cart'];

        $report = (new ReportParser())->parse(self::body([$event, $valid]));

        static::assertSame([['type' => 'i', 'setupId' => self::SETUP, 'placement' => 'cart', 'pageType' => '']], $report['events']);
        static::assertSame([], $report['origins']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidEvents(): iterable
    {
        yield 'element without page type' => [['type' => 'impression', 'setupId' => self::SETUP, 'placement' => 'mn-recommendations']];
        yield 'element with an unknown page type' => [['type' => 'impression', 'setupId' => self::SETUP, 'placement' => 'mn-recommendations', 'pageType' => 'checkout']];
        yield 'click without product' => [['type' => 'click', 'setupId' => self::SETUP, 'placement' => 'cart']];
        yield 'add to cart with an invalid product' => [['type' => 'addToCart', 'setupId' => self::SETUP, 'placement' => 'cart', 'productId' => 'nope']];
        yield 'unknown type' => [['type' => 'view', 'setupId' => self::SETUP, 'placement' => 'cart']];
        yield 'beacon code as type' => [['type' => 'i', 'setupId' => self::SETUP, 'placement' => 'cart']];
        yield 'invalid setup id' => [['type' => 'impression', 'setupId' => 'x', 'placement' => 'cart']];
        yield 'invalid placement' => [['type' => 'impression', 'setupId' => self::SETUP, 'placement' => "cart\n"]];
        yield 'not a string' => [['type' => 'impression', 'setupId' => 42, 'placement' => 'cart']];
    }

    #[DataProvider('droppedBodies')]
    public function testABodyIsDroppedWhole(string $body): void
    {
        static::assertSame(['events' => [], 'origins' => []], (new ReportParser())->parse($body));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function droppedBodies(): iterable
    {
        $event = ['type' => 'impression', 'setupId' => self::SETUP, 'placement' => 'cart'];

        yield 'empty' => [''];
        yield 'malformed JSON' => ['{"events": ['];
        yield 'not an object' => ['"events"'];
        yield 'events not a list' => ['{"events": {"a": ' . json_encode($event) . '}}'];
        yield '51 events' => [self::body(array_fill(0, 51, $event))];
        yield 'more than 16 KB' => [self::body([$event + ['padding' => str_repeat('x', 16 * 1024)]])];
    }

    public function testFiftyEventsAreAccepted(): void
    {
        $event = ['type' => 'impression', 'setupId' => self::SETUP, 'placement' => 'cart'];

        static::assertCount(50, (new ReportParser())->parse(self::body(array_fill(0, 50, $event)))['events']);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private static function body(array $events): string
    {
        return json_encode(['events' => $events], \JSON_THROW_ON_ERROR);
    }
}
