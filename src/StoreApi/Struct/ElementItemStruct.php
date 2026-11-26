<?php declare(strict_types=1);

namespace Mn\Recommendations\StoreApi\Struct;

use Mn\Recommendations\StoreApi\StoreApiConventions;
use Shopware\Core\Framework\Struct\Struct;

/**
 * One setup of the element in Store API CMS responses
 * (`mn_recommendations_element_item`, R4): mode `direct` carries the
 * recommendation, mode `deferred` (shopper-specific setups) carries none and
 * is loaded through the setup route.
 *
 * @internal
 */
final class ElementItemStruct extends Struct
{
    private function __construct(
        protected string $setupId,
        protected string $type,
        protected ?string $heading,
        protected string $mode,
        protected ?RecommendationStruct $recommendation,
    ) {
    }

    public static function direct(string $setupId, string $type, RecommendationStruct $recommendation): self
    {
        return new self($setupId, $type, $recommendation->getHeading(), StoreApiConventions::MODE_DIRECT, $recommendation);
    }

    public static function deferred(string $setupId, string $type, ?string $heading): self
    {
        return new self($setupId, $type, $heading, StoreApiConventions::MODE_DEFERRED, null);
    }

    public function getSetupId(): string
    {
        return $this->setupId;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getHeading(): ?string
    {
        return $this->heading;
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getRecommendation(): ?RecommendationStruct
    {
        return $this->recommendation;
    }

    public function getApiAlias(): string
    {
        return StoreApiConventions::ALIAS_ELEMENT_ITEM;
    }
}
