<?php declare(strict_types=1);

namespace Mn\Recommendations\Cms;

use Mn\Recommendations\Core\RecommendationResult;
use Shopware\Core\Framework\Struct\Struct;

/**
 * One setup shown by the Shopping Experiences element: either a result
 * rendered directly into the page, or a placeholder that the storefront
 * plugin MnRecommendationWidget fills from the uncached widget route
 * (shopper-specific types and setups excluding products in the cart).
 *
 * @internal
 */
final class RecommendationsElementItem extends Struct
{
    public const MODE_DIRECT = 'direct';

    public const MODE_PLACEHOLDER = 'placeholder';

    private function __construct(
        protected string $mode,
        protected string $setupId,
        protected string $type,
        protected ?RecommendationResult $result = null,
        protected ?string $productId = null,
        protected ?string $parentProductId = null,
        protected ?string $requiresCookie = null,
        protected ?string $heading = null,
    ) {
    }

    public static function direct(RecommendationResult $result, string $setupId, string $type): self
    {
        return new self(self::MODE_DIRECT, $setupId, $type, $result, heading: $result->getHeading());
    }

    public static function placeholder(string $setupId, string $type, ?string $productId, ?string $parentProductId, ?string $requiresCookie, ?string $heading = null): self
    {
        return new self(self::MODE_PLACEHOLDER, $setupId, $type, null, $productId, $parentProductId, $requiresCookie, $heading);
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function isPlaceholder(): bool
    {
        return $this->mode === self::MODE_PLACEHOLDER;
    }

    public function getSetupId(): string
    {
        return $this->setupId;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getResult(): ?RecommendationResult
    {
        return $this->result;
    }

    /**
     * The current product (placeholders on product pages), sent to the widget route.
     */
    public function getProductId(): ?string
    {
        return $this->productId;
    }

    public function getParentProductId(): ?string
    {
        return $this->parentProductId;
    }

    /**
     * A consent cookie without which the placeholder sends no request and removes itself.
     */
    public function getRequiresCookie(): ?string
    {
        return $this->requiresCookie;
    }

    /**
     * The setup's heading in the current language (tab title when the element shows tabs); null without one.
     */
    public function getHeading(): ?string
    {
        return $this->heading;
    }

    public function getApiAlias(): string
    {
        return 'mn_recommendations_element_item';
    }
}
