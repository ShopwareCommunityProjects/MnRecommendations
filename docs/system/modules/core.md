# Module: core
_Path: plugin root (src/Core, src/Assignment, src/Entity, src/Extension, src/Migration, src/Controller/Admin, src/MnRecommendations.php, src/Tags.php, src/Resources/config/services.php + services/{entities,core,assignment}.php)_

Paths below are relative to the plugin root. Marks: [verified] = read in code/docs/git, [inferred] = deduced.

## Responsibility
The module is the foundation of the plugin `mn/recommendations` (Shopware 6.7 platform plugin, `~6.7.14`, version 0.1.0, unreleased) [verified: composer.json, CHANGELOG.md]. It owns the central pipeline `RecommendationService` (load setup, ask type for candidate ids, apply hard filters, load via the sales channel product repository, dispatch events, set cache tags), the type and placement registries, the DAL entities and the one migration, assignment inheritance (product > parent > category path), HTTP-cache invalidation, and write validation of setup configs. Types, placements, storefront, CMS and the admin UI live in other modules and plug in via the two service tags [verified: src/Core/RecommendationService.php, src/Tags.php, specs/recommendations-foundation/architecture.md].

## Entry points and interfaces
- Pipeline: `src/Core/RecommendationService.php` `recommend(RecommendationRequest, SalesChannelContext)` and `recommendForPlacement(placement, sourceProductIds, context, ?Cart, ?Request)`; docblock "Public API: stable within a major version" [verified]. Constants `CANDIDATE_FACTOR=3`, `MIN_CANDIDATES=24` (type is asked for max(limit*3, 24)) [verified].
- Extension tags in `src/Tags.php`: `mn.recommendations.type` (`Tags::TYPE`, `src/Core/RecommendationTypeInterface.php`: getName, isShopperSpecific, requiresSourceProduct, isAvailable, getCandidates, validateConfig) and `mn.recommendations.placement` (`Tags::PLACEMENT`, `src/Core/RecommendationPlacementInterface.php`: getName, getLabelSnippet, supportsSalesChannelSwitch, allowedTypes) [verified]. Registries `src/Core/TypeRegistry.php`, `src/Core/PlacementRegistry.php` (`allows()`); both `@internal`, last registration with the same name wins [verified].
- Value objects: `src/Core/RecommendationRequest.php`, `RecommendationResult.php`, `Candidates.php` (ids plus cache tags), `PlacementSettings.php` (DBAL lookup of the active setup per placement and channel, kernel.reset), `SetupLoader.php` (setup repository, memoized, kernel.reset), `ProductFilter.php` (exclusions, criteria, variant-family handling, closeout/stock filters) [verified].
- Events (public API): `src/Core/Event/RecommendationCriteriaEvent.php` (before product load; alter criteria) and `RecommendationsLoadedEvent.php` (after load; `setResult()` replaces result without re-filtering; not dispatched on early exit) [verified].
- Cache: `src/Core/Cache/RecommendationCacheInvalidator.php` subscribes to `PreWriteValidationEvent` (requests change sets) and `EntityWrittenContainerEvent`; tags `mn-recommendation-setup-<id>`, `mn-recommendation-placement-<name>`, `mn-recommendation-assignments`, `mn-recommendation-co-purchase` (constant used by the also-bought type) [verified].
- Validation: `src/Core/Validation/SetupConfigValidator.php` subscribes to `PreWriteValidationEvent`; only for `AdminApiSource` writes (incl. Sync API); violations on `/type` and `/config/<n>`; codes `mn-recommendations.setup.errors.unknownType|invalidConfig` [verified].
- Assignment: `src/Assignment/AssignmentResolver.php` `resolve()` (public API) and `resolveMany()` (`@internal`, batched); `AssignmentSource` interface with `DbalAssignmentSource` (alias in services/assignment.php); `EffectiveAssignment`, `ProductLevelAssignment`, `AdminSalesChannelLookup` [verified]. Resolution order: own product setups, parent product, main/SEO category then ancestors deepest to root; first non-empty level wins; no per-product opt-out; returns inactive and all-type setup ids, consumers filter [verified: AssignmentResolver docblock, learnings-log T3].
- Admin API (`ApiRouteScope`): `GET /api/_action/mn-recommendations/types` (ACL `mn_recommendation_setup:read`, `src/Controller/Admin/RegistryController.php`, also exposes placements, label snippet `mn-recommendations.types.<name>.label` and config component `mn-recommendations-type-config-<name>` by convention) and `GET /api/_action/mn-recommendations/effective-assignment/{productId}` (ACL `product:read`, `src/Controller/Admin/EffectiveAssignmentController.php`) [verified]. Routes loaded as attribute routes from `src/Controller` via `src/Resources/config/routes.php` [verified].
- Plugin class `src/MnRecommendations.php`: `uninstall()` drops all 7 tables (`TABLES`, children first) unless `keepUserData()` [verified].
- Public contract docs: docs/compatibility.md (what is stable; pre-1.0 breaking changes possible but named in changelog), docs/extending.md [verified].

## Data model
Single migration `src/Migration/Migration1795420000RecommendationTables.php` (timestamp 1795420000, `CREATE TABLE IF NOT EXISTS`, no destructive step) creates [verified]:
- `mn_recommendation_setup` (id, name, type, config JSON with CHECK JSON_VALID, max_products default 8, exclude_out_of_stock, exclude_in_cart, active) and `mn_recommendation_setup_translation` (heading per language, cascade).
- `mn_recommendation_product_assignment` / `mn_recommendation_category_assignment` (entity id + version id, setup_id, position; unique per entity+setup; FK cascade to product/category/setup).
- `mn_recommendation_placement_setting` (placement, sales_channel_id, setup_id NULL ON DELETE SET NULL, active; UNIQUE placement+channel).
- DBAL-only (no DAL entity), owned by other modules: `mn_recommendation_recently_viewed` (customer_id, product_id, viewed_at; no product FK), `mn_recommendation_co_purchase` (per sales channel, rebuilt by indexer).
DAL entities in `src/Entity/{Setup,SetupTranslation,ProductAssignment,CategoryAssignment,PlacementSetting}/` (Definition, Entity, Collection), registered in `services/entities.php` with `shopware.entity.definition` [verified]. Entity extensions `src/Extension/ProductExtension.php` (`product.mnRecommendationAssignments`, Admin API only, public API association name) and `CategoryExtension.php` [verified].

## Dependencies
- Uses: Shopware core (`sales_channel.product.repository`, `product.repository`, `CartService`, `CacheInvalidator`, `CacheTagCollector`, `CategoryBreadcrumbBuilder`, `SalesChannelContextFactory`, `SystemConfigService`, `ProductCloseoutFilterFactory`, DBAL `Connection`) [verified: services/core.php, services/assignment.php].
- Used by: `src/Type/AlsoBought` (TypeRegistry, AssignmentResolver, cache tags, CoPurchaseIndexer), `src/Cms/RecommendationsCmsElementResolver.php`, `src/Controller/Storefront/WidgetController.php`, `src/Placement/Cart/PlacementPageSubscriber.php`, `src/Placement/AutoRecentlyViewed/*`, services/{storefront,placements,also-bought,auto-recently-viewed}.php; third-party plugins via tags and events (examples/ and tests/Unit/Example) [verified by grep; examples/ [inferred]]. Core knows no concrete type (types register themselves) [inferred from services/core.php].

## Patterns and conventions
- A typical change: new type/placement = class implementing the interface + a new `src/Resources/config/services/<area>.php` file tagging it; `services.php` auto-imports `services/*.php`, so no shared file edit [verified: services.php]. Types return ids only; the pipeline enforces hard rules (R6, R10, R11, R20, R21, R27) [verified].
- Docblock markers `Public API: stable within a major version` vs `@internal` define the contract; type names, placement names, config version `"v"` are never renamed/reinterpreted (R24) [verified: docs/compatibility.md, CLAUDE.md].
- Per-request caches use `kernel.reset` (SetupLoader, PlacementSettings, AssignmentResolver) [verified].
- Ids lowercase hex before `Uuid::isValid` (recurring learning, T3/T4/T6) [verified: learnings-log].
- Spec-driven: tasks T1..T15b in specs/recommendations-foundation/tasks.md, each followed by "follow-up fixes from review" commits [verified: git log].

## Tests
- Unit: tests/Unit/{Core,Assignment,Entity,Controller} (RecommendationServiceTest, RegistryTest, ValueObjectsTest, PlacementSettingsTest, Cache/, Validation/, AssignmentResolverTest, DefinitionsTest, TablesTest). Integration: tests/Integration/{Core,Assignment,Foundation} (RecommendationPipelineTest, CacheInvalidationTest, SetupConfigValidationTest, RegistryEndpointTest, VariantFamilyTest, EffectiveAssignmentTest, ResolveManyParityTest, FoundationTest) [verified].
- Run (not run by me): `composer test` (unit suite), `composer test:integration` after `bin/console cache:clear` and `php tests/ci/seed.php <shop> > env`, exporting the seed variables (without them integration tests skip silently); never two runs in parallel (UNIQUE placement settings) [verified: composer.json, CLAUDE.md]. PHPStan via `composer phpstan`. Perf harness tests/perf/ [verified].
- Coverage impression: each core class has a unit or integration counterpart; no coverage report seen [inferred].

## Hotspots
Repo has only 23 commits, all on 2026-11-23, so counts are weak signals [verified: git log]. For this module's paths: src/Assignment/DbalAssignmentSource.php and AssignmentResolver.php (3 commits each, T3, T15b x2), src/Resources/config/services/core.php, assignment.php, src/Core/ProductFilter.php, SetupConfigValidator.php, RecommendationPlacementInterface.php, AssignmentSource.php, EffectiveAssignmentController.php (2 each) [verified]. Across the repo the test files for RuleBasedType, SetupConfigValidator and docs/performance.md also churn (3 each). Recently active: T15/T15b cart-path performance (batched `resolveMany`, price-rule scope) [verified].

## Risks
- Validation only for `AdminApiSource`; system-context writes (migrations, other plugins, seeds) can store unknown types or invalid configs, so the pipeline silently shows nothing [verified: SetupConfigValidator docblock].
- `resolveMany()`/`DbalAssignmentSource` copy core breadcrumb logic; parity depends on `ResolveManyParityTest` shape coverage, drift risk on Shopware upgrades [verified: learnings T15b].
- Cache invalidation: cascaded DB deletes (sales channel, language) emit no DAL events; relies on page disappearing with the entity [verified: invalidator docblock]. Unit/integration tests depend on `getBefore()` raw binary values [verified].
- `RecommendationsLoadedEvent::setResult` bypasses hard filters by design; a listener can leak inactive products [verified].
- Registries: name collisions silently resolved last-wins [verified].
- `MnRecommendations::TABLES` must be kept in sync with the migration manually (currently 7 = 7) [verified]. Uninstall drops customer data tables unless keep-user-data [verified].
- Compat range `~6.7.14` verified only for 14 and 16 (Q10 in learnings-log) [verified]. Version 0.1.0: API may break before 1.0 [verified].
- Earlier flagged dead code (`strtolower` after `Uuid::isValid`) appears fixed in EffectiveAssignmentController (lowercase first) [verified]; no-channel effective assignment returns `none` without own/parent and a product with own setups but no channel visibility shows "none" (open follow-ups for T14) [verified: learnings-log T3, T11; not re-checked if fixed].
- Test pitfalls: helper names `setup()`/`service()` fatal; stale compiled test container after service file changes [verified: CLAUDE.md].

## Open questions
- Whether T14 follow-ups (restricted-user ACL 403 tests, no-channel cases) were closed [inferred: T14 commit exists, not checked].
- No 1.0 release yet; deprecation policy untested.
- Coverage percentage unknown (tests not run per instructions).

## Learnings (from knowledge/)
- LRN-0004: excluding a product means its parent and whole variant family; types group candidates by `product.displayGroup`; test with a variant as source.
