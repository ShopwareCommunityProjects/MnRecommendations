<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Unit\Core\Double;

use Mn\Recommendations\Core\RecommendationPlacementInterface;

class FakePlacement implements RecommendationPlacementInterface
{
    /**
     * @param list<string>|null $allowedTypes
     */
    public function __construct(
        private readonly string $name,
        private readonly ?array $allowedTypes = null,
        private readonly bool $salesChannelSwitch = true,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getLabelSnippet(): string
    {
        return 'fake.placement.' . $this->name;
    }

    public function supportsSalesChannelSwitch(): bool
    {
        return $this->salesChannelSwitch;
    }

    public function allowedTypes(): ?array
    {
        return $this->allowedTypes;
    }
}
