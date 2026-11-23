<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

/**
 * The registered recommendation types (services tagged Tags::TYPE), by name.
 * If two services share a name, the last one registered wins.
 *
 * @internal
 */
class TypeRegistry
{
    /** @var array<string, RecommendationTypeInterface> */
    private array $types = [];

    /**
     * @param iterable<RecommendationTypeInterface> $types
     */
    public function __construct(iterable $types)
    {
        foreach ($types as $type) {
            $this->types[$type->getName()] = $type;
        }
    }

    /**
     * The type, or null if no extension registers it (e.g. it was uninstalled).
     */
    public function get(string $name): ?RecommendationTypeInterface
    {
        return $this->types[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->types[$name]);
    }

    /**
     * @return array<string, RecommendationTypeInterface>
     */
    public function all(): array
    {
        return $this->types;
    }
}
