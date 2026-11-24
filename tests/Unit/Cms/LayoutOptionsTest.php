<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Cms;

use Mn\Recommendations\Cms\LayoutOptions;
use Mn\Recommendations\Core\BoxSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The element's presentation options, read from the slot config and from the
 * shopper-visible widget query: invalid values fall back safely (FEAT-0002 R3, R5).
 */
class LayoutOptionsTest extends TestCase
{
    public function testDefaultsHaveNoBoxSettings(): void
    {
        $options = LayoutOptions::defaults();

        static::assertSame(['boxLayout' => 'standard', 'displayMode' => 'standard', 'elMinWidth' => '300px'], $options->toArray());
        static::assertNull($options->boxSettings);
    }

    public function testQueryWithoutBoxParametersHasNoBoxSettings(): void
    {
        $options = LayoutOptions::fromQuery(['placement' => 'mn-recommendations', 'boxLayout' => 'minimal', 'displayMode' => 'cover', 'elMinWidth' => '250px']);

        static::assertSame(['boxLayout' => 'minimal', 'displayMode' => 'cover', 'elMinWidth' => '250px'], $options->toArray());
        static::assertNull($options->boxSettings, 'no boxSize/boxParts: the legacy boxes');
    }

    public function testQueryRoundTripOfEverySizeAndPartList(): void
    {
        foreach (BoxSettings::SIZES as $size) {
            foreach ([['image', 'name', 'price'], BoxSettings::PARTS, ['name'], ['image', 'addToCart']] as $parts) {
                $settings = BoxSettings::fromArray(['v' => 1, 'size' => $size, 'parts' => $parts]);
                static::assertNotNull($settings);

                $options = LayoutOptions::fromQuery($settings->toQuery());

                static::assertNotNull($options->boxSettings);
                static::assertSame($settings->toArray(), $options->boxSettings->toArray(), $size . ' ' . implode(',', $parts));
            }
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array{v: int, size: string, parts: list<string>}|null}>
     */
    public static function invalidQueries(): iterable
    {
        yield 'unknown size becomes normal' => [
            ['boxSize' => 'huge', 'boxParts' => 'image,name'],
            ['v' => 1, 'size' => 'normal', 'parts' => ['image', 'name']],
        ];
        yield 'unknown parts are dropped' => [
            ['boxSize' => 'compact', 'boxParts' => 'image,<script>,price,description,name'],
            ['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']],
        ];
        yield 'no name and no image: the name is added' => [
            ['boxSize' => 'compact', 'boxParts' => 'price,addToCart'],
            ['v' => 1, 'size' => 'compact', 'parts' => ['name', 'price', 'addToCart']],
        ];
        yield 'empty parts: the name only' => [
            ['boxSize' => 'compact', 'boxParts' => ''],
            ['v' => 1, 'size' => 'compact', 'parts' => ['name']],
        ];
        yield 'duplicates and spaces' => [
            ['boxSize' => 'normal', 'boxParts' => ' price , price,image '],
            ['v' => 1, 'size' => 'normal', 'parts' => ['image', 'price']],
        ];
        yield 'size only' => [
            ['boxSize' => 'compact'],
            ['v' => 1, 'size' => 'compact', 'parts' => ['name']],
        ];
        yield 'parts only' => [
            ['boxParts' => 'image,price'],
            ['v' => 1, 'size' => 'normal', 'parts' => ['image', 'price']],
        ];
        yield 'array size: no box settings' => [['boxSize' => ['compact'], 'boxParts' => 'image'], null];
        yield 'array parts: no box settings' => [['boxSize' => 'compact', 'boxParts' => ['image', 'name']], null];
        yield 'empty values are ignored as missing' => [['boxSize' => null, 'boxParts' => null], null];
    }

    /**
     * @param array<string, mixed> $query
     * @param array{v: int, size: string, parts: list<string>}|null $expected
     */
    #[DataProvider('invalidQueries')]
    public function testInvalidBoxQueryValuesFallBackSafely(array $query, ?array $expected): void
    {
        $options = LayoutOptions::fromQuery([...$query, 'boxLayout' => 'image']);

        static::assertSame($expected, $options->boxSettings?->toArray());
        static::assertSame('image', $options->boxLayout, 'the other options are unaffected');
    }

    public function testInvalidLegacyQueryValuesFallBackToTheDefaults(): void
    {
        $options = LayoutOptions::fromQuery(['boxLayout' => '"><script>', 'displayMode' => ['cover'], 'elMinWidth' => 'calc(1px)']);

        static::assertSame(['boxLayout' => 'standard', 'displayMode' => 'standard', 'elMinWidth' => '300px'], $options->toArray());
    }

    public function testJsonHasTheLegacyKeysAndTheBoxSettings(): void
    {
        static::assertSame(
            '{"boxLayout":"standard","displayMode":"standard","elMinWidth":"300px","boxSettings":null}',
            json_encode(LayoutOptions::defaults(), \JSON_THROW_ON_ERROR),
        );

        $options = LayoutOptions::create('minimal', null, '200px', BoxSettings::fromArray(['v' => 1, 'size' => 'compact', 'parts' => ['image', 'name', 'price']]));
        static::assertSame(
            '{"boxLayout":"minimal","displayMode":"standard","elMinWidth":"200px","boxSettings":{"v":1,"size":"compact","parts":["image","name","price"]}}',
            json_encode($options, \JSON_THROW_ON_ERROR),
        );
    }
}
