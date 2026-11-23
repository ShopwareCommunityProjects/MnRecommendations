<?php declare(strict_types=1);

namespace Mn\Recommendations\Entity\SetupTranslation;

use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\Framework\DataAbstractionLayer\TranslationEntity;

/**
 * Public API: stable within a major version
 */
class SetupTranslationEntity extends TranslationEntity
{
    protected string $mnRecommendationSetupId;

    protected ?string $heading = null;

    protected ?SetupEntity $mnRecommendationSetup = null;

    public function getMnRecommendationSetupId(): string
    {
        return $this->mnRecommendationSetupId;
    }

    public function setMnRecommendationSetupId(string $mnRecommendationSetupId): void
    {
        $this->mnRecommendationSetupId = $mnRecommendationSetupId;
    }

    public function getHeading(): ?string
    {
        return $this->heading;
    }

    public function setHeading(?string $heading): void
    {
        $this->heading = $heading;
    }

    public function getMnRecommendationSetup(): ?SetupEntity
    {
        return $this->mnRecommendationSetup;
    }

    public function setMnRecommendationSetup(SetupEntity $mnRecommendationSetup): void
    {
        $this->mnRecommendationSetup = $mnRecommendationSetup;
    }
}
