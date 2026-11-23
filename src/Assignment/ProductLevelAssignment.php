<?php declare(strict_types=1);

namespace Mn\Recommendations\Assignment;

/**
 * Levels 1 and 2 of the assignment resolution (R13, R14), which need no
 * sales channel: the product's own assignments, else its parent's (variants).
 * Shared by AssignmentResolver and the effective-assignment admin endpoint.
 *
 * @internal
 */
final class ProductLevelAssignment
{
    /**
     * @param array{parentId: string|null, own: list<string>, parent: list<string>} $product AssignmentSource::productAssignments()
     *
     * @return EffectiveAssignment|null null when neither level has assignments (the category level decides)
     */
    public static function resolve(array $product): ?EffectiveAssignment
    {
        if ($product['own'] !== []) {
            return EffectiveAssignment::own($product['own']);
        }
        if ($product['parentId'] !== null && $product['parent'] !== []) {
            return EffectiveAssignment::parent($product['parent']);
        }

        return null;
    }
}
