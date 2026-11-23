<?php declare(strict_types=1);

namespace Mn\Recommendations\Type\RuleBased;

/**
 * What the rules need to know about one source product.
 *
 * @internal
 */
final class SourceProduct
{
    /**
     * @param list<string> $tagIds
     * @param array<string, list<string>> $optionIdsByGroup property group id => the product's option and property ids in it
     *                                                      (a parent product includes its variants' options)
     */
    public function __construct(
        public readonly string $id,
        public readonly float $price,
        public readonly ?string $mainCategoryId = null,
        public readonly ?string $manufacturerId = null,
        public readonly array $tagIds = [],
        public readonly array $optionIdsByGroup = [],
        public readonly ?string $parentId = null,
    ) {
    }

    /**
     * @return list<string>
     */
    public function optionIdsInGroup(string $propertyGroupId): array
    {
        return $this->optionIdsByGroup[strtolower($propertyGroupId)] ?? [];
    }
}
