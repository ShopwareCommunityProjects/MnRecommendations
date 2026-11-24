<?php declare(strict_types=1);

namespace Mn\Recommendations\Cms;

use Shopware\Core\Framework\Struct\Struct;

/**
 * Slot data of the Shopping Experiences element `mn-recommendations`: the
 * setups to show (one for source `fixed`, the product's effective setups for
 * `assigned`) and the presentation options (LayoutOptions, including the
 * element's box settings). No items: the element renders nothing.
 *
 * `presentation` is `tabs` only for source `assigned` with that slot config
 * value; the element then shows several items as tabs (isTabs()), one item
 * as a plain slider.
 *
 * @internal
 */
final class RecommendationsElementData extends Struct
{
    public const PRESENTATION_STACKED = 'stacked';

    public const PRESENTATION_TABS = 'tabs';

    /**
     * @param list<RecommendationsElementItem> $items
     */
    public function __construct(
        protected array $items,
        protected LayoutOptions $layout,
        protected string $presentation = self::PRESENTATION_STACKED,
    ) {
    }

    /**
     * @return list<RecommendationsElementItem>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function getLayout(): LayoutOptions
    {
        return $this->layout;
    }

    public function getPresentation(): string
    {
        return $this->presentation;
    }

    /**
     * Tabs need at least two setups; a single one is shown as a plain slider.
     */
    public function isTabs(): bool
    {
        return $this->presentation === self::PRESENTATION_TABS && \count($this->items) > 1;
    }

    public function getApiAlias(): string
    {
        return 'mn_recommendations_element';
    }
}
