<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Shopware\Core\Checkout\Cart\Cart;
use Symfony\Component\HttpFoundation\Request;

/**
 * What to recommend: the setup, where it is shown and the products it is
 * based on. Immutable; every with*() method returns a changed copy.
 *
 * Product ids should be normalized to the parent for variants. The pipeline
 * never returns the current product, the source products, the excluded
 * products or their variants.
 *
 * Public API: stable within a major version
 */
final class RecommendationRequest
{
    /** @var list<string> */
    private array $sourceProductIds = [];

    private ?string $currentProductId = null;

    /** @var list<string> */
    private array $excludeProductIds = [];

    private ?Cart $cart = null;

    private ?Request $request = null;

    public function __construct(
        private string $setupId,
        private string $placement,
    ) {
        $this->setupId = strtolower($setupId);
    }

    /**
     * A request for a product page: the product is the current product and the source.
     */
    public static function forProduct(string $setupId, string $placement, string $productId): self
    {
        return (new self($setupId, $placement))
            ->withCurrentProductId($productId)
            ->withSourceProductIds([$productId]);
    }

    public function getSetupId(): string
    {
        return $this->setupId;
    }

    public function withSetupId(string $setupId): self
    {
        $clone = clone $this;
        $clone->setupId = strtolower($setupId);

        return $clone;
    }

    /**
     * The placement or element the result is shown in (e.g. "cart", "mn-recommendations").
     */
    public function getPlacement(): string
    {
        return $this->placement;
    }

    public function withPlacement(string $placement): self
    {
        $clone = clone $this;
        $clone->placement = $placement;

        return $clone;
    }

    /**
     * The products the recommendation is based on (product page: the product; cart: the cart's products).
     *
     * @return list<string>
     */
    public function getSourceProductIds(): array
    {
        return $this->sourceProductIds;
    }

    /**
     * @param array<string> $ids
     */
    public function withSourceProductIds(array $ids): self
    {
        $clone = clone $this;
        $clone->sourceProductIds = self::normalize($ids);

        return $clone;
    }

    /**
     * The product the shopper is looking at, if any.
     */
    public function getCurrentProductId(): ?string
    {
        return $this->currentProductId;
    }

    public function withCurrentProductId(?string $id): self
    {
        $clone = clone $this;
        $clone->currentProductId = $id === null || $id === '' ? null : strtolower($id);

        return $clone;
    }

    /**
     * More products that must not be shown.
     *
     * @return list<string>
     */
    public function getExcludeProductIds(): array
    {
        return $this->excludeProductIds;
    }

    /**
     * @param array<string> $ids
     */
    public function withExcludeProductIds(array $ids): self
    {
        $clone = clone $this;
        $clone->excludeProductIds = self::normalize($ids);

        return $clone;
    }

    /**
     * The shopper's cart, if the caller has it (cart and checkout pages). Without
     * one, the pipeline loads the cart only for setups excluding products in the cart.
     */
    public function getCart(): ?Cart
    {
        return $this->cart;
    }

    public function withCart(?Cart $cart): self
    {
        $clone = clone $this;
        $clone->cart = $cart;

        return $clone;
    }

    /**
     * The storefront request (cookies), for shopper-specific types.
     */
    public function getRequest(): ?Request
    {
        return $this->request;
    }

    public function withRequest(?Request $request): self
    {
        $clone = clone $this;
        $clone->request = $request;

        return $clone;
    }

    /**
     * The current, source and excluded product ids together.
     *
     * @return list<string>
     */
    public function getAllExcludedProductIds(): array
    {
        $ids = [...$this->sourceProductIds, ...$this->excludeProductIds];
        if ($this->currentProductId !== null) {
            $ids[] = $this->currentProductId;
        }

        return self::normalize($ids);
    }

    /**
     * @param array<string> $ids
     *
     * @return list<string>
     */
    private static function normalize(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            if ($id !== '') {
                $normalized[strtolower($id)] = true;
            }
        }

        return array_keys($normalized);
    }
}
