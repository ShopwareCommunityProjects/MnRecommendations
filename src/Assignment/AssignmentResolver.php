<?php declare(strict_types=1);

namespace Mn\Recommendations\Assignment;

use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves the setups that apply to a product in a sales channel (R13, R14).
 * In this order, the first level with assignments wins completely:
 *
 * 1. the product's own assignments;
 * 2. the parent product's assignments (variants);
 * 3. the product's main category in the sales channel (else Shopware's SEO
 *    category), then its ancestors from the deepest to the root.
 *
 * An empty own assignment means "inherit"; there is no per-product opt-out.
 * Results are memoized per request (reset between requests).
 *
 * Public API: stable within a major version (resolve())
 */
class AssignmentResolver implements ResetInterface
{
    /**
     * @var array<string, EffectiveAssignment>
     */
    private array $resolved = [];

    /**
     * @internal
     */
    public function __construct(private readonly AssignmentSource $source)
    {
    }

    public function resolve(string $productId, SalesChannelContext $context): EffectiveAssignment
    {
        $productId = strtolower($productId);

        return $this->resolved[self::key($productId, $context)] ??= $this->load($productId, $context);
    }

    /**
     * resolve() for several products, batched: the product assignments in one
     * query, the categories of the products without product-level assignments
     * in one product search, their category assignments in one query. The
     * results equal resolve() per id and share its memo.
     *
     * @internal not part of the public API
     *
     * @param array<string> $productIds
     *
     * @return array<string, EffectiveAssignment> by lowercase product id, in the order of the ids
     */
    public function resolveMany(array $productIds, SalesChannelContext $context): array
    {
        $productIds = array_values(array_unique(array_map(strtolower(...), $productIds)));

        $missing = [];
        foreach ($productIds as $productId) {
            if (!isset($this->resolved[self::key($productId, $context)])) {
                $missing[] = $productId;
            }
        }

        if ($missing !== []) {
            $products = $this->source->productAssignmentsMany($missing);
            $byCategory = [];
            foreach ($missing as $productId) {
                $product = $products[$productId] ?? null;
                $productLevel = $product === null ? EffectiveAssignment::none() : ProductLevelAssignment::resolve($product);
                if ($productLevel !== null) {
                    $this->resolved[self::key($productId, $context)] = $productLevel;
                } else {
                    $byCategory[] = $productId;
                }
            }

            $paths = $byCategory === [] ? [] : $this->source->categoryPaths($byCategory, $context);
            $categoryIds = [];
            foreach ($paths as $path) {
                foreach (array_keys($path) as $categoryId) {
                    $categoryIds[(string) $categoryId] = true;
                }
            }
            $assignments = $categoryIds === [] ? [] : $this->source->categoryAssignments(array_map('strval', array_keys($categoryIds)));
            foreach ($byCategory as $productId) {
                $this->resolved[self::key($productId, $context)] = self::fromCategories($paths[$productId] ?? [], $assignments);
            }
        }

        $result = [];
        foreach ($productIds as $productId) {
            $result[$productId] = $this->resolved[self::key($productId, $context)];
        }

        return $result;
    }

    /**
     * @internal called by the service container between requests
     */
    public function reset(): void
    {
        $this->resolved = [];
    }

    private static function key(string $productId, SalesChannelContext $context): string
    {
        return $productId . '-' . $context->getSalesChannelId() . '-' . $context->getLanguageId();
    }

    private function load(string $productId, SalesChannelContext $context): EffectiveAssignment
    {
        $product = $this->source->productAssignments($productId);
        if ($product === null) {
            return EffectiveAssignment::none();
        }
        $productLevel = ProductLevelAssignment::resolve($product);
        if ($productLevel !== null) {
            return $productLevel;
        }

        $path = $this->source->categoryPath($productId, $context);
        if ($path === []) {
            return EffectiveAssignment::none();
        }

        return self::fromCategories($path, $this->source->categoryAssignments(array_map('strval', array_keys($path))));
    }

    /**
     * The deepest category of the path that has assignments.
     *
     * @param array<string, string|null> $path category id => name, from the root
     * @param array<string, list<string>> $assignments category id => setup ids
     */
    private static function fromCategories(array $path, array $assignments): EffectiveAssignment
    {
        foreach (array_reverse($path, true) as $categoryId => $name) {
            $categoryId = (string) $categoryId;
            if (($assignments[$categoryId] ?? []) !== []) {
                return EffectiveAssignment::category($assignments[$categoryId], $categoryId, $name);
            }
        }

        return EffectiveAssignment::none();
    }
}
