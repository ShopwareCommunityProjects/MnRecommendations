<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core;

use Mn\Recommendations\Core\BoxSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The box settings contract (FEAT-0002 architecture §1): JSON v1, repair for
 * rendering, validation for writes, the widget query form.
 */
class BoxSettingsTest extends TestCase
{
    private const ALL = ['image', 'name', 'price', 'rating', 'variantCharacteristics', 'addToCart'];

    public function testThePartAndSizeNames(): void
    {
        // T7's box-settings.js mirrors these lists; change both or neither
        static::assertSame(self::ALL, BoxSettings::PARTS);
        static::assertSame(['normal', 'compact'], BoxSettings::SIZES);
        static::assertSame('mn-recommendations.boxSettings.errors.nameOrImageRequired', BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED);
        static::assertSame('mn-recommendations.boxSettings.errors.invalid', BoxSettings::ERROR_INVALID);
    }

    public function testFromArrayOfNullIsNull(): void
    {
        static::assertNull(BoxSettings::fromArray(null));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notAnArray(): iterable
    {
        yield 'string' => ['{"v":1,"size":"compact","parts":["name"]}'];
        yield 'int' => [1];
        yield 'bool' => [true];
        yield 'object' => [new \stdClass()];
    }

    #[DataProvider('notAnArray')]
    public function testFromArrayOfANonArrayIsNull(mixed $data): void
    {
        static::assertNull(BoxSettings::fromArray($data));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function otherVersions(): iterable
    {
        yield 'missing' => [null];
        yield 'two' => [2];
        yield 'zero' => [0];
        yield 'string one' => ['1'];
        yield 'float one' => [1.0];
    }

    #[DataProvider('otherVersions')]
    public function testFromArrayOfAnotherVersionIsNull(mixed $version): void
    {
        $data = ['size' => 'compact', 'parts' => ['name']];
        if ($version !== null) {
            $data['v'] = $version;
        }

        static::assertNull(BoxSettings::fromArray($data), 'a version is never reinterpreted');
    }

    public function testFromArrayReadsAValidValue(): void
    {
        $settings = BoxSettings::fromArray(['v' => 1, 'size' => 'compact', 'parts' => ['price', 'name', 'image']]);

        static::assertNotNull($settings);
        static::assertSame('compact', $settings->getSize());
        static::assertTrue($settings->isCompact());
        static::assertSame(['image', 'name', 'price'], $settings->getParts(), 'in PARTS order');
        static::assertTrue($settings->has('price'));
        static::assertFalse($settings->has('addToCart'));
        static::assertSame(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']], $settings->toArray());
    }

    public function testFromArrayDropsUnknownAndDuplicateParts(): void
    {
        $settings = BoxSettings::fromArray(['v' => 1, 'size' => 'normal', 'parts' => ['name', 'description', 'name', 7, null, 'addToCart']]);

        static::assertNotNull($settings);
        static::assertSame(['name', 'addToCart'], $settings->getParts());
        static::assertFalse($settings->has('description'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unknownSizes(): iterable
    {
        yield 'unknown' => ['tiny'];
        yield 'missing' => [null];
        yield 'wrong case' => ['Compact'];
        yield 'not a string' => [['compact']];
    }

    #[DataProvider('unknownSizes')]
    public function testFromArrayReadsAnUnknownSizeAsNormal(mixed $size): void
    {
        $settings = BoxSettings::fromArray(['v' => 1, 'size' => $size, 'parts' => ['name']]);

        static::assertNotNull($settings);
        static::assertSame('normal', $settings->getSize());
        static::assertFalse($settings->isCompact());
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function withoutNameAndImage(): iterable
    {
        yield 'other parts' => [['price', 'addToCart'], ['name', 'price', 'addToCart']];
        yield 'empty' => [[], ['name']];
        yield 'missing' => [null, ['name']];
        yield 'only unknown' => [['description'], ['name']];
        yield 'not a list' => ['image', ['name']];
        yield 'an object' => [['a' => 'image', 'b' => 'price'], ['name']];
        yield 'an object with numeric gaps' => [[1 => 'image', 2 => 'price'], ['name']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('withoutNameAndImage')]
    public function testFromArrayAddsTheNameWithoutNameAndImage(mixed $parts, array $expected): void
    {
        $data = ['v' => 1, 'size' => 'compact'];
        if ($parts !== null) {
            $data['parts'] = $parts;
        }
        $settings = BoxSettings::fromArray($data);

        static::assertNotNull($settings);
        static::assertSame($expected, $settings->getParts());
    }

    public function testObjectShapedPartsReadAsMissingAsInValidate(): void
    {
        $data = ['v' => 1, 'size' => 'normal', 'parts' => ['first' => 'image', 'second' => 'addToCart']];

        static::assertSame([BoxSettings::ERROR_INVALID], BoxSettings::validate($data));
        static::assertSame(['name'], BoxSettings::fromArray($data)?->getParts(), 'not image and addToCart');
    }

    public function testFromArrayKeepsOnlyTheImageWithoutTheName(): void
    {
        $settings = BoxSettings::fromArray(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'price']]);

        static::assertNotNull($settings);
        static::assertSame(['image', 'price'], $settings->getParts());
    }

    public function testValidSettingsAndNullValidate(): void
    {
        static::assertSame([], BoxSettings::validate(null), 'null: not customised');
        static::assertSame([], BoxSettings::validate(['v' => 1, 'size' => 'normal', 'parts' => self::ALL]));
        static::assertSame([], BoxSettings::validate(['v' => 1, 'size' => 'compact', 'parts' => ['price', 'image']]));
        static::assertSame([], BoxSettings::validate(['v' => 1, 'size' => 'compact', 'parts' => ['name']]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'not an array' => ['compact'];
        yield 'a list' => [[1, 'compact', ['name']]];
        yield 'empty object' => [[]];
        yield 'version missing' => [['size' => 'compact', 'parts' => ['name']]];
        yield 'version 2' => [['v' => 2, 'size' => 'compact', 'parts' => ['name']]];
        yield 'version as string' => [['v' => '1', 'size' => 'compact', 'parts' => ['name']]];
        yield 'unknown size' => [['v' => 1, 'size' => 'tiny', 'parts' => ['name']]];
        yield 'size missing' => [['v' => 1, 'parts' => ['name']]];
        yield 'unknown part' => [['v' => 1, 'size' => 'normal', 'parts' => ['name', 'description']]];
        yield 'part not a string' => [['v' => 1, 'size' => 'normal', 'parts' => ['name', 1]]];
        yield 'parts an object' => [['v' => 1, 'size' => 'normal', 'parts' => ['a' => 'name']]];
        yield 'parts missing' => [['v' => 1, 'size' => 'normal']];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValuesGiveInvalid(mixed $data): void
    {
        static::assertSame([BoxSettings::ERROR_INVALID], BoxSettings::validate($data));
    }

    public function testNeitherNameNorImageGivesNameOrImageRequired(): void
    {
        static::assertSame([BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED], BoxSettings::validate(['v' => 1, 'size' => 'compact', 'parts' => ['price', 'addToCart']]));
        static::assertSame([BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED], BoxSettings::validate(['v' => 1, 'size' => 'normal', 'parts' => []]));
    }

    public function testAnInvalidShapeAndNeitherNameNorImageGiveBothInvalidFirst(): void
    {
        static::assertSame(
            [BoxSettings::ERROR_INVALID, BoxSettings::ERROR_NAME_OR_IMAGE_REQUIRED],
            BoxSettings::validate(['v' => 1, 'size' => 'tiny', 'parts' => ['price', 'description']]),
        );
    }

    public function testQueryRoundTrip(): void
    {
        $settings = BoxSettings::fromArray(['v' => 1, 'size' => 'compact', 'parts' => ['price', 'image', 'name']]);
        static::assertNotNull($settings);

        $query = $settings->toQuery();
        static::assertSame(['boxSize' => 'compact', 'boxParts' => 'image,name,price'], $query);
        static::assertEquals($settings, BoxSettings::fromQuery($query));
        static::assertSame($settings->toArray(), BoxSettings::fromQuery(['boxSize' => 'compact', 'boxParts' => 'image,name,price', 'other' => 'x'])?->toArray());

        $all = BoxSettings::fromArray(['v' => 1, 'size' => 'normal', 'parts' => self::ALL]);
        static::assertNotNull($all);
        static::assertEquals($all, BoxSettings::fromQuery($all->toQuery()));
    }

    public function testFromQueryWithoutTheParametersIsNull(): void
    {
        static::assertNull(BoxSettings::fromQuery([]));
        static::assertNull(BoxSettings::fromQuery(['boxLayout' => 'minimal']));
    }

    public function testFromQueryRepairsInvalidValues(): void
    {
        static::assertSame(['v' => 1, 'size' => 'normal', 'parts' => ['name', 'price']], BoxSettings::fromQuery(['boxSize' => 'huge', 'boxParts' => 'price, bogus'])?->toArray());
        static::assertSame(['v' => 1, 'size' => 'compact', 'parts' => ['name']], BoxSettings::fromQuery(['boxSize' => 'compact'])?->toArray());
        static::assertSame(['v' => 1, 'size' => 'normal', 'parts' => ['image']], BoxSettings::fromQuery(['boxParts' => 'image'])?->toArray());
        static::assertSame(['v' => 1, 'size' => 'compact', 'parts' => ['name']], BoxSettings::fromQuery(['boxSize' => 'compact', 'boxParts' => ''])?->toArray());
    }

    public function testFromQueryWithNonStringValuesIsNull(): void
    {
        static::assertNull(BoxSettings::fromQuery(['boxSize' => ['compact'], 'boxParts' => 'name']));
        static::assertNull(BoxSettings::fromQuery(['boxSize' => 'compact', 'boxParts' => ['name', 'image']]));
    }

    public function testToArrayIsValidAndReadsBackEqual(): void
    {
        foreach ([['price'], ['image'], self::ALL] as $parts) {
            foreach (BoxSettings::SIZES as $size) {
                $settings = BoxSettings::fromArray(['v' => 1, 'size' => $size, 'parts' => $parts]);
                static::assertNotNull($settings);
                static::assertSame([], BoxSettings::validate($settings->toArray()));
                static::assertEquals($settings, BoxSettings::fromArray($settings->toArray()));
            }
        }
    }
}
