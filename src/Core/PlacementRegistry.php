<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

/**
 * The registered placements (services tagged Tags::PLACEMENT), by name.
 * If two services share a name, the last one registered wins.
 *
 * @internal
 */
class PlacementRegistry
{
    /** @var array<string, RecommendationPlacementInterface> */
    private array $placements = [];

    /**
     * @param iterable<RecommendationPlacementInterface> $placements
     */
    public function __construct(iterable $placements)
    {
        foreach ($placements as $placement) {
            $this->placements[$placement->getName()] = $placement;
        }
    }

    public function get(string $name): ?RecommendationPlacementInterface
    {
        return $this->placements[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->placements[$name]);
    }

    /**
     * @return array<string, RecommendationPlacementInterface>
     */
    public function all(): array
    {
        return $this->placements;
    }

    /**
     * Whether a setup of the given type may be shown in the placement.
     * Unknown placements allow every type.
     */
    public function allows(string $placement, string $type): bool
    {
        $allowed = $this->get($placement)?->allowedTypes();

        return $allowed === null || \in_array($type, $allowed, true);
    }
}
