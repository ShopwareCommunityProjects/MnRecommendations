<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Struct;

use Mn\Recommendations\Cms\LayoutOptions;
use Mn\Recommendations\StoreApi\StoreApiConventions;
use Shopware\Core\Framework\Struct\Struct;

/**
 * Slot data of the element `mn-recommendations` in Store API CMS responses
 * (`mn_recommendations_element`, R4): the element source, the presentation,
 * the unchanged layout options (`{boxLayout, displayMode, elMinWidth,
 * boxSettings}`), whether counting is on, and the items.
 *
 * @internal
 */
final class ElementStruct extends Struct
{
    /**
     * @param list<ElementItemStruct> $items
     */
    public function __construct(
        protected string $source,
        protected string $presentation,
        protected LayoutOptions $layout,
        protected bool $countingEnabled,
        protected array $items,
    ) {
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getPresentation(): string
    {
        return $this->presentation;
    }

    public function getLayout(): LayoutOptions
    {
        return $this->layout;
    }

    public function isCountingEnabled(): bool
    {
        return $this->countingEnabled;
    }

    /**
     * @return list<ElementItemStruct>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    public function getApiAlias(): string
    {
        return StoreApiConventions::ALIAS_ELEMENT;
    }
}
