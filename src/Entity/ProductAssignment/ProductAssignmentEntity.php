<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\ProductAssignment;

use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Content\Product\ProductEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

/**
 * Public API: stable within a major version
 */
class ProductAssignmentEntity extends Entity
{
    use EntityIdTrait;

    protected string $productId;

    protected string $productVersionId;

    protected string $setupId;

    protected int $position = 0;

    protected ?ProductEntity $product = null;

    protected ?SetupEntity $setup = null;

    public function getProductId(): string
    {
        return $this->productId;
    }

    public function setProductId(string $productId): void
    {
        $this->productId = $productId;
    }

    public function getProductVersionId(): string
    {
        return $this->productVersionId;
    }

    public function setProductVersionId(string $productVersionId): void
    {
        $this->productVersionId = $productVersionId;
    }

    public function getSetupId(): string
    {
        return $this->setupId;
    }

    public function setSetupId(string $setupId): void
    {
        $this->setupId = $setupId;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    public function getProduct(): ?ProductEntity
    {
        return $this->product;
    }

    public function setProduct(ProductEntity $product): void
    {
        $this->product = $product;
    }

    public function getSetup(): ?SetupEntity
    {
        return $this->setup;
    }

    public function setSetup(SetupEntity $setup): void
    {
        $this->setup = $setup;
    }
}
