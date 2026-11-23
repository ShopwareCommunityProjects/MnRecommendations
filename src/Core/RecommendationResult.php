<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Content\Product\ProductCollection;

/**
 * The products to show for a setup in a placement, in the type's order and
 * cut to the setup's maximum. Templates render nothing for an empty result.
 *
 * Public API: stable within a major version
 */
final class RecommendationResult
{
    public function __construct(
        private readonly string $placement,
        private readonly ?SetupEntity $setup,
        private readonly ProductCollection $products,
    ) {
    }

    public static function empty(string $placement, ?SetupEntity $setup = null): self
    {
        return new self($placement, $setup, new ProductCollection());
    }

    public function getPlacement(): string
    {
        return $this->placement;
    }

    /**
     * The setup, or null if it doesn't exist (or isn't configured for the placement).
     */
    public function getSetup(): ?SetupEntity
    {
        return $this->setup;
    }

    public function getSetupId(): ?string
    {
        return $this->setup?->getId();
    }

    /**
     * The setup's type name (for data attributes and tracking).
     */
    public function getType(): ?string
    {
        return $this->setup?->getType();
    }

    /**
     * The setup's heading in the sales channel's language (with Shopware's language fallback).
     */
    public function getHeading(): ?string
    {
        if ($this->setup === null) {
            return null;
        }
        $heading = $this->setup->getTranslation('heading');

        return \is_string($heading) && $heading !== '' ? $heading : $this->setup->getHeading();
    }

    /**
     * Sales channel products (SalesChannelProductEntity) with calculated prices.
     */
    public function getProducts(): ProductCollection
    {
        return $this->products;
    }

    /**
     * A copy with other products, e.g. for a RecommendationsLoadedEvent listener.
     */
    public function withProducts(ProductCollection $products): self
    {
        return new self($this->placement, $this->setup, $products);
    }

    public function isEmpty(): bool
    {
        return $this->setup === null || $this->products->count() === 0;
    }
}
