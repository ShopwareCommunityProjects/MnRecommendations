<?php declare(strict_types=1);

namespace Mn\Recommendations\Assignment;

/**
 * The setups that apply to a product and where they come from (R13–R15):
 *
 * - `own`: the product's own assignments;
 * - `parent`: the parent product's assignments (the product is a variant without own ones);
 * - `category`: the assignments of the product's main category in the sales
 *   channel or of its nearest ancestor that has some (`categoryId`, `categoryName`);
 * - `none`: nothing applies.
 *
 * The first level with assignments wins completely; levels are never combined.
 *
 * Public API: stable within a major version (return value of AssignmentResolver::resolve();
 * the named constructors own(), parent(), category() and none() let tests stub resolve())
 */
final class EffectiveAssignment implements \JsonSerializable
{
    public const SOURCE_OWN = 'own';
    public const SOURCE_PARENT = 'parent';
    public const SOURCE_CATEGORY = 'category';
    public const SOURCE_NONE = 'none';

    /**
     * @param list<string> $setupIds ordered by assignment position
     */
    private function __construct(
        public readonly string $source,
        public readonly array $setupIds,
        public readonly ?string $categoryId = null,
        public readonly ?string $categoryName = null,
    ) {
    }

    /**
     * @param list<string> $setupIds
     */
    public static function own(array $setupIds): self
    {
        return new self(self::SOURCE_OWN, $setupIds);
    }

    /**
     * @param list<string> $setupIds
     */
    public static function parent(array $setupIds): self
    {
        return new self(self::SOURCE_PARENT, $setupIds);
    }

    /**
     * @param list<string> $setupIds
     */
    public static function category(array $setupIds, string $categoryId, ?string $categoryName): self
    {
        return new self(self::SOURCE_CATEGORY, $setupIds, $categoryId, $categoryName);
    }

    public static function none(): self
    {
        return new self(self::SOURCE_NONE, []);
    }

    public function isNone(): bool
    {
        return $this->source === self::SOURCE_NONE;
    }

    /**
     * @return array{source: string, setupIds: list<string>, category: array{id: string, name: string|null}|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'source' => $this->source,
            'setupIds' => $this->setupIds,
            'category' => $this->categoryId === null ? null : ['id' => $this->categoryId, 'name' => $this->categoryName],
        ];
    }
}
