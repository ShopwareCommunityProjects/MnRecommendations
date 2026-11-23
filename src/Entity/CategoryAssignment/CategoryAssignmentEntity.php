<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\CategoryAssignment;

use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Content\Category\CategoryEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

/**
 * Public API: stable within a major version
 */
class CategoryAssignmentEntity extends Entity
{
    use EntityIdTrait;

    protected string $categoryId;

    protected string $categoryVersionId;

    protected string $setupId;

    protected int $position = 0;

    protected ?CategoryEntity $category = null;

    protected ?SetupEntity $setup = null;

    public function getCategoryId(): string
    {
        return $this->categoryId;
    }

    public function setCategoryId(string $categoryId): void
    {
        $this->categoryId = $categoryId;
    }

    public function getCategoryVersionId(): string
    {
        return $this->categoryVersionId;
    }

    public function setCategoryVersionId(string $categoryVersionId): void
    {
        $this->categoryVersionId = $categoryVersionId;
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

    public function getCategory(): ?CategoryEntity
    {
        return $this->category;
    }

    public function setCategory(CategoryEntity $category): void
    {
        $this->category = $category;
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
