<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\Setup;

use Mn\Recommendations\Entity\CategoryAssignment\CategoryAssignmentCollection;
use Mn\Recommendations\Entity\PlacementSetting\PlacementSettingCollection;
use Mn\Recommendations\Entity\ProductAssignment\ProductAssignmentCollection;
use Mn\Recommendations\Entity\SetupTranslation\SetupTranslationCollection;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

/**
 * Public API: stable within a major version
 */
class SetupEntity extends Entity
{
    use EntityIdTrait;

    protected string $name;

    protected string $type;

    /**
     * @var array<string, mixed>|null
     */
    protected ?array $config = null;

    protected int $maxProducts = SetupDefinition::DEFAULT_MAX_PRODUCTS;

    protected bool $excludeOutOfStock = false;

    protected bool $excludeInCart = false;

    protected bool $active = true;

    protected ?string $heading = null;

    protected ?SetupTranslationCollection $translations = null;

    protected ?ProductAssignmentCollection $productAssignments = null;

    protected ?CategoryAssignmentCollection $categoryAssignments = null;

    protected ?PlacementSettingCollection $placementSettings = null;

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): void
    {
        $this->type = $type;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getConfig(): ?array
    {
        return $this->config;
    }

    /**
     * @param array<string, mixed>|null $config
     */
    public function setConfig(?array $config): void
    {
        $this->config = $config;
    }

    public function getMaxProducts(): int
    {
        return $this->maxProducts;
    }

    public function setMaxProducts(int $maxProducts): void
    {
        $this->maxProducts = $maxProducts;
    }

    public function getExcludeOutOfStock(): bool
    {
        return $this->excludeOutOfStock;
    }

    public function setExcludeOutOfStock(bool $excludeOutOfStock): void
    {
        $this->excludeOutOfStock = $excludeOutOfStock;
    }

    public function getExcludeInCart(): bool
    {
        return $this->excludeInCart;
    }

    public function setExcludeInCart(bool $excludeInCart): void
    {
        $this->excludeInCart = $excludeInCart;
    }

    public function getActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
    }

    /**
     * The heading in the context's language (with Shopware's language fallback).
     */
    public function getHeading(): ?string
    {
        return $this->heading;
    }

    public function setHeading(?string $heading): void
    {
        $this->heading = $heading;
    }

    public function getTranslations(): ?SetupTranslationCollection
    {
        return $this->translations;
    }

    public function setTranslations(SetupTranslationCollection $translations): void
    {
        $this->translations = $translations;
    }

    public function getProductAssignments(): ?ProductAssignmentCollection
    {
        return $this->productAssignments;
    }

    public function setProductAssignments(ProductAssignmentCollection $productAssignments): void
    {
        $this->productAssignments = $productAssignments;
    }

    public function getCategoryAssignments(): ?CategoryAssignmentCollection
    {
        return $this->categoryAssignments;
    }

    public function setCategoryAssignments(CategoryAssignmentCollection $categoryAssignments): void
    {
        $this->categoryAssignments = $categoryAssignments;
    }

    public function getPlacementSettings(): ?PlacementSettingCollection
    {
        return $this->placementSettings;
    }

    public function setPlacementSettings(PlacementSettingCollection $placementSettings): void
    {
        $this->placementSettings = $placementSettings;
    }
}
