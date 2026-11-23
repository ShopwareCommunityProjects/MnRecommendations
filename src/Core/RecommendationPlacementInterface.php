<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

/**
 * A place in the storefront that shows the setup the merchandiser configured
 * for it per sales channel (table mn_recommendation_placement_setting).
 * Register an implementation as a service tagged Mn\Recommendations\Tags::PLACEMENT,
 * then load its recommendations with RecommendationService::recommendForPlacement().
 *
 * Public API: stable within a major version
 */
interface RecommendationPlacementInterface
{
    /**
     * The technical name stored in the placement settings. Never rename it.
     */
    public function getName(): string;

    /**
     * The administration snippet key of the placement's label.
     */
    public function getLabelSnippet(): string;

    /**
     * True if the merchandiser configures the placement per sales channel.
     */
    public function supportsSalesChannelSwitch(): bool;

    /**
     * The type names a setup must have to be shown here, or null for all types.
     *
     * @return list<string>|null
     */
    public function allowedTypes(): ?array;
}
