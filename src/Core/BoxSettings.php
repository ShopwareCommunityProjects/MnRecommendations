<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

/**
 * How the product boxes of a place look: the size and the parts each box
 * shows. Saved by the merchandiser per placement and sales channel (field
 * boxSettings of mn_recommendation_placement_setting) and per Shopping
 * Experiences element (slot config key boxSettings).
 *
 * JSON shape, version 1:
 *
 *   {"v": 1, "size": "normal"|"compact", "parts": ["image", "name", "price", "rating", "variantCharacteristics", "addToCart"]}
 *
 * parts is any subset of PARTS, in any order. null (no saved settings) means
 * "not customised": the boxes look as they did before box settings existed.
 * A released version is never reinterpreted: settings of another version
 * read as null.
 *
 * Public API: stable within a major version
 */
final class BoxSettings
{
    public const VERSION = 1;

    public const SIZE_NORMAL = 'normal';

    public const SIZE_COMPACT = 'compact';

    /** @var list<string> */
    public const SIZES = [self::SIZE_NORMAL, self::SIZE_COMPACT];

    public const PART_IMAGE = 'image';

    public const PART_NAME = 'name';

    public const PART_PRICE = 'price';

    public const PART_RATING = 'rating';

    public const PART_VARIANT_CHARACTERISTICS = 'variantCharacteristics';

    public const PART_ADD_TO_CART = 'addToCart';

    /** @var list<string> in display order */
    public const PARTS = [
        self::PART_IMAGE,
        self::PART_NAME,
        self::PART_PRICE,
        self::PART_RATING,
        self::PART_VARIANT_CHARACTERISTICS,
        self::PART_ADD_TO_CART,
    ];

    /** Name and image are both switched off (a box needs one of them to be recognisable and clickable). */
    public const ERROR_NAME_OR_IMAGE_REQUIRED = 'mn-recommendations.boxSettings.errors.nameOrImageRequired';

    /** Not a JSON object, another version, an unknown size or an unknown part. */
    public const ERROR_INVALID = 'mn-recommendations.boxSettings.errors.invalid';

    /**
     * Query parameter names of the widget URL.
     *
     * @internal not part of the public API
     */
    public const QUERY_SIZE = 'boxSize';

    /**
     * @internal not part of the public API
     */
    public const QUERY_PARTS = 'boxParts';

    /**
     * @param list<string> $parts known parts in PARTS order
     */
    private function __construct(
        private readonly string $size,
        private readonly array $parts,
    ) {
    }

    /**
     * Settings from their stored form, repaired for rendering: null for null,
     * a non-array or a version other than 1. Parts that aren't a list read as
     * missing, unknown parts are dropped, an unknown size becomes normal, and
     * without name and image the name is shown.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!\is_array($data) || ($data['v'] ?? null) !== self::VERSION) {
            return null;
        }

        $size = \in_array($data['size'] ?? null, self::SIZES, true) ? $data['size'] : self::SIZE_NORMAL;

        // only a JSON list counts as parts; an object reads as if parts were missing (as validate() and the administration's normalize())
        $requested = \is_array($data['parts'] ?? null) && array_is_list($data['parts']) ? $data['parts'] : [];
        $parts = array_values(array_filter(self::PARTS, static fn (string $part): bool => \in_array($part, $requested, true)));
        if (!\in_array(self::PART_NAME, $parts, true) && !\in_array(self::PART_IMAGE, $parts, true)) {
            $parts = array_values(array_filter(self::PARTS, static fn (string $part): bool => $part === self::PART_NAME || \in_array($part, $parts, true)));
        }

        return new self($size, $parts);
    }

    /**
     * Error keys of settings about to be saved; an empty list if they are
     * valid. null is valid (not customised). ERROR_INVALID comes first if
     * the shape is wrong; a recognisable parts list without name and image
     * adds ERROR_NAME_OR_IMAGE_REQUIRED.
     *
     * @return list<string>
     */
    public static function validate(mixed $data): array
    {
        if ($data === null) {
            return [];
        }
        if (!\is_array($data) || array_is_list($data) || ($data['v'] ?? null) !== self::VERSION) {
            return [self::ERROR_INVALID];
        }

        $errors = [];
        $parts = $data['parts'] ?? null;
        $partsAreList = \is_array($parts) && array_is_list($parts);
        $sizeValid = \in_array($data['size'] ?? null, self::SIZES, true);
        $partsValid = $partsAreList && array_filter($parts, static fn (mixed $part): bool => !\in_array($part, self::PARTS, true)) === [];
        if (!$sizeValid || !$partsValid) {
            $errors[] = self::ERROR_INVALID;
        }
        if ($partsAreList && !\in_array(self::PART_NAME, $parts, true) && !\in_array(self::PART_IMAGE, $parts, true)) {
            $errors[] = self::ERROR_NAME_OR_IMAGE_REQUIRED;
        }

        return $errors;
    }

    /**
     * Settings from widget query parameters (boxSize, boxParts as a comma
     * list), repaired like fromArray(). null if neither parameter is present
     * or a value isn't a string.
     *
     * @internal not part of the public API (the widget URL format is internal)
     *
     * @param array<array-key, mixed> $query e.g. $request->query->all()
     */
    public static function fromQuery(array $query): ?self
    {
        $size = $query[self::QUERY_SIZE] ?? null;
        $parts = $query[self::QUERY_PARTS] ?? null;
        if ($size === null && $parts === null) {
            return null;
        }
        if (($size !== null && !\is_string($size)) || ($parts !== null && !\is_string($parts))) {
            return null;
        }

        return self::fromArray([
            'v' => self::VERSION,
            'size' => $size,
            'parts' => $parts === null || $parts === '' ? [] : array_map(trim(...), explode(',', $parts)),
        ]);
    }

    /**
     * The widget query parameters that fromQuery() reads back.
     *
     * @internal not part of the public API (the widget URL format is internal)
     *
     * @return array{boxSize: string, boxParts: string}
     */
    public function toQuery(): array
    {
        return [self::QUERY_SIZE => $this->size, self::QUERY_PARTS => implode(',', $this->parts)];
    }

    /**
     * The stored form (version 1), parts in PARTS order.
     *
     * @return array{v: int, size: string, parts: list<string>}
     */
    public function toArray(): array
    {
        return ['v' => self::VERSION, 'size' => $this->size, 'parts' => $this->parts];
    }

    /**
     * One of SIZES.
     */
    public function getSize(): string
    {
        return $this->size;
    }

    public function isCompact(): bool
    {
        return $this->size === self::SIZE_COMPACT;
    }

    /**
     * The parts to show, in PARTS order; always contains name or image.
     *
     * @return list<string>
     */
    public function getParts(): array
    {
        return $this->parts;
    }

    public function has(string $part): bool
    {
        return \in_array($part, $this->parts, true);
    }
}
