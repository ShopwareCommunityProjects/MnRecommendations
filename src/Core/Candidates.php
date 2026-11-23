<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

/**
 * The ranked product ids a type returns, best first, with optional scores.
 * Duplicates are dropped (the first occurrence wins).
 *
 * A type may add HTTP cache tags its result depends on (e.g. a precomputed
 * table it reads); the pipeline adds them to the page when it is rendered directly.
 *
 * Public API: stable within a major version
 */
final class Candidates
{
    /** @var list<string> */
    private readonly array $ids;

    /** @var array<string, float> */
    private readonly array $scores;

    /** @var list<string> */
    private array $cacheTags = [];

    /**
     * @param array<string> $ids product ids, best first
     * @param array<string, float> $scores optional score per product id
     */
    public function __construct(array $ids, array $scores = [])
    {
        $unique = [];
        foreach ($ids as $id) {
            if ($id !== '') {
                $unique[strtolower($id)] = true;
            }
        }
        $this->ids = array_keys($unique);

        $normalized = [];
        foreach ($scores as $id => $score) {
            $normalized[strtolower((string) $id)] = $score;
        }
        $this->scores = $normalized;
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @return list<string>
     */
    public function getIds(): array
    {
        return $this->ids;
    }

    /**
     * @return array<string, float>
     */
    public function getScores(): array
    {
        return $this->scores;
    }

    public function getScore(string $id): ?float
    {
        return $this->scores[strtolower($id)] ?? null;
    }

    public function count(): int
    {
        return \count($this->ids);
    }

    public function isEmpty(): bool
    {
        return $this->ids === [];
    }

    /**
     * @return list<string>
     */
    public function getCacheTags(): array
    {
        return $this->cacheTags;
    }

    public function withCacheTags(string ...$tags): self
    {
        $clone = clone $this;
        $clone->cacheTags = array_values(array_unique([...$this->cacheTags, ...$tags]));

        return $clone;
    }
}
