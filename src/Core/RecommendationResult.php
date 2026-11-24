<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Content\Product\ProductCollection;

/**
 * The products to show for a setup in a placement, in the type's order and
 * cut to the setup's maximum. Templates render nothing for an empty result.
 *
 * Results of a placement (RecommendationService::recommendForPlacement())
 * carry the merchandiser's box settings for the placement and sales channel;
 * null means not customised.
 *
 * Public API: stable within a major version
 */
final class RecommendationResult
{
    public function __construct(
        private readonly string $placement,
        private readonly ?SetupEntity $setup,
        private readonly ProductCollection $products,
        private readonly ?BoxSettings $boxSettings = null,
    ) {
    }

    public static function empty(string $placement, ?SetupEntity $setup = null, ?BoxSettings $boxSettings = null): self
    {
        return new self($placement, $setup, new ProductCollection(), $boxSettings);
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
        return new self($this->placement, $this->setup, $products, $this->boxSettings);
    }

    /**
     * How the boxes look: the merchandiser's settings for the placement, or
     * null if they weren't customised (the boxes look as without settings).
     *
     * Public API: stable within a major version
     */
    public function getBoxSettings(): ?BoxSettings
    {
        return $this->boxSettings;
    }

    /**
     * A copy with other box settings (null: not customised).
     *
     * Public API: stable within a major version
     */
    public function withBoxSettings(?BoxSettings $boxSettings): self
    {
        return new self($this->placement, $this->setup, $this->products, $boxSettings);
    }

    public function isEmpty(): bool
    {
        return $this->setup === null || $this->products->count() === 0;
    }
}
