<?php declare(strict_types=1);

namespace Mn\Recommendations\Core;

use Mn\Recommendations\Entity\Setup\SetupEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * A recommendation type: returns ranked candidate product ids for a request.
 * Register an implementation as a service tagged Mn\Recommendations\Tags::TYPE.
 *
 * Types return ids only. The pipeline (RecommendationService) drops the
 * current and source products, inactive and invisible products, applies the
 * setup's exclusions, loads the products through the sales channel product
 * repository, keeps the type's order and cuts the list to the setup's maximum.
 * A type therefore never has to apply these rules itself.
 *
 * Admin conventions (no method needed): the setup's type select shows the
 * administration snippet "mn-recommendations.types.<name>.label", and a type
 * may register the administration component "mn-recommendations-type-config-<name>"
 * to edit its config.
 *
 * Public API: stable within a major version
 */
interface RecommendationTypeInterface
{
    /**
     * The technical name stored in the setup (mn_recommendation_setup.type).
     * Never rename it: existing setups refer to it.
     */
    public function getName(): string;

    /**
     * True if the result depends on the shopper (history, cookies, customer).
     * Such setups are never rendered into HTTP-cached pages but loaded through the widget route.
     */
    public function isShopperSpecific(): bool;

    /**
     * True if the type needs source products (e.g. the current product).
     * Without source products the pipeline returns an empty result without asking the type.
     */
    public function requiresSourceProduct(): bool;

    /**
     * False to switch the type off for a sales channel; its setups then show nothing.
     */
    public function isAvailable(SalesChannelContext $context): bool;

    /**
     * Ranked candidate product ids, best first. Return up to $limit ids; the
     * pipeline asks for more than it shows, so filtering can't starve the list.
     */
    public function getCandidates(RecommendationRequest $request, SetupEntity $setup, int $limit, SalesChannelContext $context): Candidates;

    /**
     * Validates the setup's type config (stored as JSON, carrying "v" as its version).
     *
     * @param array<string, mixed> $config
     *
     * @return list<string> error keys (administration snippet keys); empty if valid
     */
    public function validateConfig(array $config): array;
}
