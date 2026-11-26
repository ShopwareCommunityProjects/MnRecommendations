<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Struct;

use Mn\Recommendations\StoreApi\StoreApiConventions;
use Shopware\Core\Content\Product\ProductCollection;
use Shopware\Core\Framework\Struct\Struct;

/**
 * One recommendation result in the Store API (`mn_recommendations_recommendation`,
 * R1, R2, R5, R6): the setup, the placement, the heading in the request's
 * language, the box settings (`{v, size, parts}` or null), whether counting
 * is on for the sales channel, and the products as Store API products.
 * Built by ResultPresenter.
 *
 * @internal
 */
final class RecommendationStruct extends Struct
{
    /**
     * @param array<string, mixed>|null $boxSettings BoxSettings::toArray()
     */
    public function __construct(
        protected ?string $setupId,
        protected ?string $type,
        protected string $placement,
        protected ?string $heading,
        protected ?array $boxSettings,
        protected bool $countingEnabled,
        protected ProductCollection $products,
    ) {
    }

    public function getSetupId(): ?string
    {
        return $this->setupId;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function getPlacement(): string
    {
        return $this->placement;
    }

    public function getHeading(): ?string
    {
        return $this->heading;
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

    public function getProducts(): ProductCollection
    {
        return $this->products;
    }

    public function getApiAlias(): string
    {
        return StoreApiConventions::ALIAS_RECOMMENDATION;
    }
}
