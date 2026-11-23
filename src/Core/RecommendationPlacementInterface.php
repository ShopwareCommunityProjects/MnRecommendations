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
     * The setting is per sales channel either way (no setting: the placement shows nothing).
     * True: the placements tab shows an active switch next to the setup select.
     * False: no switch; choosing a setup makes the placement active in that sales
     * channel, removing the setup switches it off.
     */
    public function supportsSalesChannelSwitch(): bool;

    /**
     * The type names a setup must have to be shown here, or null for all types.
     *
     * @return list<string>|null
     */
    public function allowedTypes(): ?array;
}
