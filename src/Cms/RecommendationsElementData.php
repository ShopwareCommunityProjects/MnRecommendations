<?php declare(strict_types=1);

namespace Mn\Recommendations\Cms;

use Shopware\Core\Framework\Struct\Struct;

/**
 * Slot data of the Shopping Experiences element `mn-recommendations`: the
 * setups to show (one for source `fixed`, the product's effective setups for
 * `assigned`) and the presentation options (LayoutOptions, including the
 * element's box settings). No items: the element renders nothing.
 *
 * @internal
 */
final class RecommendationsElementData extends Struct
{
    /**
     * @param list<RecommendationsElementItem> $items
     */
    public function __construct(
        protected array $items,
        protected LayoutOptions $layout,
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

    public function getApiAlias(): string
    {
        return 'mn_recommendations_element';
    }
}
