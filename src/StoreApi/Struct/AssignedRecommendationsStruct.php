<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Struct;

use Mn\Recommendations\StoreApi\StoreApiConventions;
use Shopware\Core\Framework\Struct\Struct;

/**
 * The setups assigned to a product (`mn_recommendations_assigned`, R3): the
 * presentation and box settings of the merchant's `assigned` element, whether
 * counting is on, and the non-empty recommendations in assignment order.
 *
 * @internal
 */
final class AssignedRecommendationsStruct extends Struct
{
    /**
     * @param array<string, mixed>|null $boxSettings BoxSettings::toArray() of the element
     * @param list<RecommendationStruct> $recommendations
     */
    public function __construct(
        protected string $productId,
        protected string $presentation,
        protected ?array $boxSettings,
        protected bool $countingEnabled,
        protected array $recommendations,
    ) {
    }

    public function getProductId(): string
    {
        return $this->productId;
    }

    public function getPresentation(): string
    {
        return $this->presentation;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getBoxSettings(): ?array
    {
        return $this->boxSettings;
    }

    public function isCountingEnabled(): bool
    {
        return $this->countingEnabled;
    }

    /**
     * @return list<RecommendationStruct>
     */
    public function getRecommendations(): array
    {
        return $this->recommendations;
    }

    public function getApiAlias(): string
    {
        return StoreApiConventions::ALIAS_ASSIGNED;
    }
}
