<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\StoreApi;

use Mn\Recommendations\Tests\Support\StoreApiGuide\GuideComparator;
use Mn\Recommendations\Tests\Support\StoreApiGuide\GuideParser;
use PHPUnit\Framework\TestCase;

/**
 * FEAT-0008 R20: the rules that compare the guide's documented responses
 * with the API's (architecture.md section 8), and the one parser rule that
 * could silently attach the wrong block to an example (204 without body).
 */
class GuideComparatorTest extends TestCase
{
    public function testAgreementPasses(): void
    {
        static::assertSame([], self::compare(self::documented(), self::actual()));
    }

    public function testAFieldRenamedInTheResponseButNotInTheGuideFails(): void
    {
        $actual = self::actual();
        $actual['title'] = $actual['heading'];
        unset($actual['heading']);

        $differences = self::compare(self::documented(), $actual);

        static::assertContains('$.heading: documented, missing in the response', $differences);
        static::assertContains('$.title: in the response, not documented', $differences);
    }

    public function testAnExtraFieldInAPluginObjectFailsAlsoInItsNestedObjects(): void
    {
        $actual = self::actual();
        $actual['debug'] = true;
        $actual['boxSettings']['gap'] = 4;

        $differences = self::compare(self::documented(), $actual);

        static::assertSame(['$.boxSettings.gap: in the response, not documented', '$.debug: in the response, not documented'], $differences);
    }

    public function testExtraProductFieldsPassButMissingOnesAndOtherTypesFail(): void
    {
        $actual = self::actual();
        $actual['products'][0]['cover'] = ['url' => 'x', 'apiAlias' => 'product_media'];
        static::assertSame([], self::compare(self::documented(), $actual), 'extra product fields are allowed');

        unset($actual['products'][0]['translated']['name']);
        $actual['products'][0]['available'] = 'yes';
        static::assertSame([
            '$.products[0].translated.name: documented, missing in the response',
            '$.products[0].available: documented boolean, got string',
        ], self::compare(self::documented(), $actual));
    }

    public function testADocumentedListElementMustExist(): void
    {
        $actual = self::actual();
        $actual['products'] = [];

        static::assertSame(['$.products: documented at least 1 elements, got 0'], self::compare(self::documented(), $actual));
    }

    public function testAWrongErrorCodeOrStatusFails(): void
    {
        $documented = ['errors' => [['status' => '404', 'code' => 'MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND', 'detail' => 'The placement "x" is not registered.']]];
        $actual = ['errors' => [['status' => '404', 'code' => 'FRAMEWORK__ROUTE_NOT_FOUND', 'title' => 'Not Found', 'detail' => 'Not found.']]];
        $comparator = new GuideComparator();

        static::assertSame(
            ['$.errors[0].code: documented \'MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND\', got \'FRAMEWORK__ROUTE_NOT_FOUND\''],
            $comparator->compare(404, $documented, true, 404, $actual, true),
        );
        static::assertSame(['status: documented 404, got 400'], $comparator->compare(404, $documented, true, 400, $documented, true));
        static::assertSame([], $comparator->compare(404, $documented, true, 404, $documented, true));
        static::assertContains(
            '$.errors[0].code: an error example must document its error code',
            $comparator->compare(404, ['errors' => [['status' => '404']]], true, 404, $actual, true),
        );
    }

    public function testALineThatLooksLikeAMarkerButIsNoneFails(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Line 1 mentions an example marker but is not one');

        GuideParser::parse("<!-- mn-example:record -->\n```http\nGET /x\n```\n<!-- mn-response:record status=204 -->\n");
    }

    public function testAResponseWithoutContentIsNotGivenTheNextExamplesBlock(): void
    {
        $guide = <<<'MD'
            <!-- mn-example: record -->
            ```http
            POST /store-api/mn-recommendations/recently-viewed/record
            sw-context-token: {{contextToken}}
            Content-Type: application/json

            {"productId": "{{productId}}"}
            ```

            <!-- mn-response: record status=204 -->

            <!-- mn-example: read -->
            ```http
            GET /store-api/mn-recommendations/recently-viewed
            ```

            <!-- mn-response: read status=200 -->
            ```json
            {"consent": true, "products": [], "apiAlias": "mn_recommendations_recently_viewed"}
            ```
            MD;

        $examples = GuideParser::parse($guide);

        static::assertSame(2, GuideParser::countExampleMarkers($guide));
        static::assertSame(['record', 'read'], array_column($examples, 'name'));
        static::assertSame([204, false, null], [$examples[0]['status'], $examples[0]['hasResponseBody'], $examples[0]['response']]);
        static::assertSame(
            ['method' => 'POST', 'path' => '/store-api/mn-recommendations/recently-viewed/record', 'headers' => ['sw-context-token' => 't', 'content-type' => 'application/json'], 'body' => '{"productId": "p"}'],
            GuideParser::request($examples[0], ['contextToken' => 't', 'productId' => 'p']),
        );
        static::assertSame(200, $examples[1]['status']);
    }

    /**
     * @param array<string, mixed> $documented
     * @param array<string, mixed> $actual
     *
     * @return list<string>
     */
    private static function compare(array $documented, array $actual): array
    {
        return (new GuideComparator())->compare(200, $documented, true, 200, $actual, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function documented(): array
    {
        return [
            'setupId' => '01a2172cb6b670c28e2d10f38960f021',
            'type' => 'ruleBased',
            'placement' => 'cart',
            'heading' => 'Goes well with',
            'boxSettings' => ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name']],
            'countingEnabled' => true,
            'products' => [[
                'id' => '01a2172cb64d72a2a39be96fa9e67b95',
                'translated' => ['name' => 'Linen shirt'],
                'calculatedPrice' => ['unitPrice' => 19.99, 'apiAlias' => 'calculated_price'],
                'available' => true,
                'apiAlias' => 'product',
            ]],
            'apiAlias' => 'mn_recommendations_recommendation',
        ];
    }

    /**
     * The real response: other values, more products and product fields.
     *
     * @return array<string, mixed>
     */
    private static function actual(): array
    {
        $product = static fn (string $id): array => [
            'id' => $id,
            'productNumber' => 'SW-' . $id,
            'translated' => ['name' => 'Product ' . $id, 'description' => null],
            'calculatedPrice' => ['unitPrice' => 20, 'totalPrice' => 20, 'apiAlias' => 'calculated_price'],
            'available' => false,
            'apiAlias' => 'product',
        ];

        return [
            'setupId' => 'b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0',
            'type' => 'alsoBought',
            'placement' => 'offcanvasCart',
            'heading' => 'Customers also bought',
            'boxSettings' => ['v' => 1, 'size' => 'normal', 'parts' => ['name', 'price', 'rating']],
            'countingEnabled' => false,
            'products' => [$product('a'), $product('b')],
            'apiAlias' => 'mn_recommendations_recommendation',
        ];
    }
}
