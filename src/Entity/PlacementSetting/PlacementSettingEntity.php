<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\PlacementSetting;

use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;

/**
 * Public API: stable within a major version
 */
class PlacementSettingEntity extends Entity
{
    use EntityIdTrait;

    protected string $placement;

    protected string $salesChannelId;

    protected ?string $setupId = null;

    protected bool $active = false;

    /** @var array<string, mixed>|null */
    protected ?array $boxSettings = null;

    protected ?SalesChannelEntity $salesChannel = null;

    protected ?SetupEntity $setup = null;

    public function getPlacement(): string
    {
        return $this->placement;
    }

    public function setPlacement(string $placement): void
    {
        $this->placement = $placement;
    }

    public function getSalesChannelId(): string
    {
        return $this->salesChannelId;
    }

    public function setSalesChannelId(string $salesChannelId): void
    {
        $this->salesChannelId = $salesChannelId;
    }

    public function getSetupId(): ?string
    {
        return $this->setupId;
    }

    public function setSetupId(?string $setupId): void
    {
        $this->setupId = $setupId;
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
     * The stored box settings (JSON shape v1), or null if not customised.
     * Core\BoxSettings::fromArray() reads them.
     *
     * @return array<string, mixed>|null
     */
    public function getBoxSettings(): ?array
    {
        return $this->boxSettings;
    }

    /**
     * @param array<string, mixed>|null $boxSettings
     */
    public function setBoxSettings(?array $boxSettings): void
    {
        $this->boxSettings = $boxSettings;
    }

    public function getSalesChannel(): ?SalesChannelEntity
    {
        return $this->salesChannel;
    }

    public function setSalesChannel(SalesChannelEntity $salesChannel): void
    {
        $this->salesChannel = $salesChannel;
    }

    public function getSetup(): ?SetupEntity
    {
        return $this->setup;
    }

    public function setSetup(?SetupEntity $setup): void
    {
        $this->setup = $setup;
    }
}
