# Module: administration
_Path: src/Resources/app/administration/src/** (plus tests/ci/admin-overrides.json, tests/js/admin-helpers.test.mjs)_

Status: all claims checked by reading the files on 2026-11-23; FEAT-0002 changes added on 2026-11-24 after the extensions-only build, the JS tests and the admin override check passed. [verified] = read in the cited file. [inferred] = concluded from several files or from the specs.

## Responsibility
The administration module gives merchandisers the UI for the plugin: a "Recommendations" module under Marketing (setups list and detail, placements tab), recommendation cards inside the core product and category detail pages, and a Shopping Experiences element and block. It talks to the DAL through the entity repositories and to the plugin's `/api/_action/mn-recommendations/*` endpoints, and it holds no business rules beyond form state. [verified] `src/Resources/app/administration/src/main.js`, `module/mn-recommendations/index.js`

## Entry points and interfaces
- `src/Resources/app/administration/src/main.js` imports `box-settings` (FEAT-0002), `module/mn-recommendations`, `extension`, `cms`. [verified]
- **Module registration**: `module/mn-recommendations/index.js` registers module `mn-recommendations` (entity `mn_recommendation_setup`, Marketing menu item, position 100). Routes `index` (setups), `placements`, `create` and `detail/:id` (the id is lowercased). Since FEAT-0002 `create` and `detail` have the child routes `general` and `configuration` (`mn.recommendations.{create,detail}.{general,configuration}`); the parent names redirect to `.general`, so old links keep working. Index and placements both render `mn-recommendations-list` with prop `view`. [verified]
- **Pages** (structure aligned with core in FEAT-0002, R10–R12): [verified]
  - `page/mn-recommendations-list/`: smart bar like `sw-promotion-v2-list` (title with count, search, Add; on the placements tab the placements Save instead), content like `sw-flow-index` (`sw-card-view`, `mt-tabs` Setups / Placements, the listing in an `mt-card` `#grid` slot, not full page). Search filters `name` OR `heading` (the setup definition has no search ranking). ACL props `allow-view/edit/inline-edit/delete` bound to `acl.can(...)` (viewers get *View* only). No own SCSS.
  - `page/mn-recommendations-detail/`: load, save, language switch, shortcuts, `sw-language-info`, `mt-tabs` with route items and `has-error` per tab, leave prompt via `beforeRouteLeave`/`beforeRouteUpdate` and `sw-discard-changes-modal`; `router-view` passes `setup`, `types`, `configErrors`, `canEdit`, `isLoading`.
  - Views `view/mn-recommendations-detail-general/` (name, type, heading, maximum, active; `sw-container` as `sw-promotion-v2-detail-base`) and `view/mn-recommendations-detail-configuration/` (type config component, config errors, exclusions card). Tabs also in create mode.
- **Placements tab**: `component/mn-recommendations-placements/index.js`, matrix of placement by sales channel with a setup select, an active toggle and (FEAT-0002) a "Product box" button with a one-line summary per row, opening an `mt-modal` with the shared box-settings editor (Apply/Cancel). Offered for every registered placement, third-party ones included. Save writes all changed rows in one `repository.sync()` (all or nothing); server violations on `/boxSettings/<n>` are shown on their row. Own snippet file `component/mn-recommendations-placements/snippet/` (`mn-recommendations.placementsTab.*` keys added in FEAT-0002). [verified]
- **Shared box-settings editor** (FEAT-0002) `box-settings/mn-recommendations-box-settings` (props `modelValue`, `disabled`; emits `update:modelValue` only on change): switch "Customise product box" (off = `null`; on = normal with all six parts), size select, one checkbox per part; switching off the last of name and image is refused with an inline message. Pure logic in `box-settings/box-settings.js` (`PARTS`, `SIZES`, `defaultBoxSettings`, `normalize`, `validate`, `canDeselect`, `withPart`, `withSize`, `summary`), mirroring `Core\BoxSettings` (cross-checked on 29 inputs on 2026-11-24: same lists, error codes and results; only difference: JS accepts `"v": 1.0`, which JSON never distinguishes from 1 when the admin writes it). Snippets `mn-recommendations.boxSettings.*` and `global.error-codes.mn-recommendations.boxSettings.errors.*` in `box-settings/snippet/`. [verified]
- **Services** (pure ES modules, no Shopware globals except `registry.api.js`), in `module/mn-recommendations/service/`: [verified]
  - `registry.api.js`: loads `GET _action/mn-recommendations/types` and `/placements`, cached per session, a failed request is retried.
  - `registry.js`: `normalizeTypes`, `normalizePlacements`, `label`, `isTypeAllowed`, and the prefixes `mn-recommendations.types.` and `mn-recommendations-type-config-`.
  - `placement-matrix.js`: `buildMatrix`, `collectChanges`, `validateMatrix`, `setupsForPlacement`; cells carry `boxSettings`/`originalBoxSettings` (deep compare), `validateMatrix` reports `boxSettingsInvalid`, a box-settings-only change keeps the active state.
  - `rule-based-config.js`: v1 config of the ruleBased type (`toState`, `fromState`, `isSupported`), keeps unknown rules and unknown top-level keys.
  - `config-errors.js`: turns a failed save into messages. Reads violations on `/config` or `/type` and resolves `global.error-codes.<code>`.
- **ACL**: `acl/index.js` adds privilege key `mn_recommendation_setup` with roles viewer, editor, creator, deleter. It also merges extra privileges into the core roles `cms`, `product` and `category` (`extendCoreRole`; it does nothing if the core entry is missing). [verified]
- **Extension point for other plugins (public contract)**: the detail page renders the component `mn-recommendations-type-config-<type name>` if it is registered. Props: `config`, `setup`, `disabled`, `errors`. It listens to `update:config`. Documented in `module/mn-recommendations/index.js` header and `docs/extending.md` lines 65-100. Other contract points: label snippets `mn-recommendations.types.<type>.label` and `mn-recommendations.placements.<placement>.label`, error texts `global.error-codes.<key>`. [verified]
- **Type config component of the ruleBased type**: `component/mn-recommendations-type-config-ruleBased/index.js`. [verified]
- **Core overrides** in `extension/` (listed in `tests/ci/admin-overrides.json`): [verified]
  - `sw-product-detail/index.js` overrides `productCriteria`, adding association `mnRecommendationAssignments` (limit 100, sorted by position) only if `acl.can('mn_recommendation_product_assignment:read')`.
  - `sw-category-detail/index.js` does the same for `categoryCriteria`.
  - `sw-product-detail-cross-selling/` has the template, the scss, and `effective-assignment.api.js` (client for `GET _action/mn-recommendations/effective-assignment/{productId}`). It also holds the "Applies:" logic with a request token against stale answers, and block `sw_product_detail_cross_selling_items_wrapper`.
  - `sw-category-detail-products/` extends block `sw_category_detail_product_assignment`.
  - `component/mn-recommendations-assignment-card/index.js` is the shared ordered setup list. It works on the owner's association collection, so the core save button writes the changes. Without `mn_recommendation_setup:read` it shows only a count.
- **CMS** in `cms/`: [verified]
  - `elements/mn-recommendations/index.js` registers element `mn-recommendations`. The slot config keys `setupId`, `source` (fixed or assigned), `boxLayout`, `displayMode`, `elMinWidth` and (FEAT-0002) `boxSettings` (`{source: 'static', value: null}` by default) are a contract with the storefront resolver. The Settings tab shows the shared editor and hides `boxLayout` while box settings are on; the canvas component shows compact boxes. The core cms-element mixin adds every default key to old slots when opened, so an untouched element has `value: null`, not a missing key. `config/` has the config form and a warning for source-less pages. `type-info.js` has the type metadata.
  - `blocks/mn-recommendations/index.js` registers the block in category `commerce` with one slot `recommendations`.
- **Snippets**: `module/mn-recommendations/snippet`, `extension/snippet`, `cms/snippet`, and since FEAT-0002 per-component files (`box-settings/snippet`, `component/mn-recommendations-placements/snippet`) (en-GB and de-DE). Shopware 6.7's `SnippetFinder` loads every `en-GB.json`/`de-DE.json` below the plugin's administration `src` at any depth and merges them, so a component can own its snippet file. Top-level keys: `mn-recommendations`, `mn-recommendations-assignment`, `mn-recommendations-cms`, `global.error-codes`. They load without a JS build. `tests/js/snippets.test.mjs` checks that every en-GB/de-DE pair (administration and storefront) has the same keys. [verified]

## Statistics (FEAT-0004, 0.4.0)
- Tab *Statistics* as a view of the list page (route `mn.recommendations.statistics`, privilege `mn_recommendation_statistics:read`, mapped into the viewer role in `acl/index.js`): filters, setup and placement tables (`sw-data-grid`, rates computed client-side, "–" for 0 divisors), CSV export (semicolon, BOM), chart `mn-recommendations-statistics-chart` on core `sw-chart` (day series up to 92 days, month series above; month labels as category strings) [verified].
- Setup card `mn-recommendations-setup-statistics` (30 days, own privilege check) and the order line origin (override of `sw-order-line-items-grid`, block `sw_order_line_items_grid_column_payload_options`, listed in `tests/ci/admin-overrides.json`) [verified].
- The setting *Count recommendation statistics* is on the core plugin configuration page (`config.xml`), no own UI [verified].

## Headless sales channels (FEAT-0008, 0.5.0)
- No administration code changed. The placements tab lists every sales channel type (headless included), and the counting switch is a normal per-channel config field; checked by `tests/browser/store-api-admin-check.mjs` (EN/DE, viewer-only user) [verified 2026-11-26].
- Known issue (not headless-specific, follow-up): deleting a setup sets its placement rows' `setup_id` to null but leaves them active; the tab then refuses to save any change in any sales channel until that row is fixed. Test helpers (`CrossCuttingTestCase::restorePlacementSettings()`, `AutoRecentlyViewedPageTest::restoreSettings()`) can leave such a row behind after an interrupted run [verified: FEAT-0008 T9].

## Data model
No tables, migrations or entities of its own. It uses the entities of the PHP side: [verified] `src/Migration/Migration1795420000RecommendationTables.php`
- `mn_recommendation_setup` and `mn_recommendation_setup_translation` (name, type, `config` JSON with `"v"`, translated heading, max products, exclusions).
- `mn_recommendation_product_assignment` and `mn_recommendation_category_assignment`, exposed as `extensions.mnRecommendationAssignments` on product and category.
- `mn_recommendation_placement_setting`: one row per placement and sales channel, unique. A missing row means inactive.
- The same migration also creates `mn_recommendation_recently_viewed` and `mn_recommendation_co_purchase`; the administration does not use them.

State kept only in the UI: the placement matrix cell with `original*` fields for change detection. [verified] `service/placement-matrix.js`

## Dependencies
- Uses:
  - Core administration: `Shopware.Module`, `Component.register` and `override`, `cmsService`, `privileges`, `repositoryFactory`, `loginService`, Meteor components such as `mt-tabs` and `mt-select`. [verified] Learnings log line 38.
  - Core components overridden: `sw-product-detail`, `sw-product-detail-cross-selling`, `sw-category-detail`, `sw-category-detail-products`. [verified] `tests/ci/admin-overrides.json`
  - PHP backend: admin endpoints `types`, `placements`, `effective-assignment` (architecture.md "Administration" and "Admin API"). The controller itself was not read. [inferred]
  - Server-side write validation (type `validateConfig()`), whose violations the admin shows. [verified] `service/config-errors.js`
  - Entity `sales_channel`, `property_group` (ruleBased form). [verified] `acl/index.js`
- Used by:
  - Other plugins add type config components, snippets and placement label snippets. Example: `examples/MnRecommendationsExample`. [inferred] from `docs/extending.md`; the example was not opened.
  - The storefront resolver reads the CMS slot config keys. [verified] `cms/elements/mn-recommendations/index.js` comment
  - CI runs `tests/ci/check-admin-overrides.php` against it. [verified]

## Patterns and conventions
- A typical change adds or edits a component directory with `index.js`, a `.html.twig` and a `.scss`, plus snippets in both en-GB and de-DE. New logic goes into the pure `service/*.js` files and a test in `tests/js/admin-helpers.test.mjs`. [verified] by directory layout and `tests/js`
- Imports in `service/` use `.js` extensions so that node can load them. [verified] learnings-log line 107. In pages, `registry.api` is imported without an extension. [verified] `page/*/index.js` line 3
- Core overrides use the `Shopware.Component.override` call with `$super`. Members are prefixed `mn` (`mnAssignments`, `mnLoadEffective`) to avoid collisions. Every overridden member or block must be added to `tests/ci/admin-overrides.json`. [verified]
- A plugin association is loaded through the page criteria, only behind `acl.can(...:read)`, so the core save button writes it. [verified] learnings-log line 40
- Write violations must use sub-paths (`/config/<n>`), never the root of a JSON field. [verified] `config-errors.js`, CLAUDE.md
- Ids are lowercased before they are sent (route param, `fromState`, effective-assignment API). [verified]
- Type config carries `v`. The admin edits only version 1 and keeps others untouched (R24). [verified] `service/rule-based-config.js`
- Per-privilege design: one key `mn_recommendation_setup` for setups and placements. Core roles are extended by merging into the existing entries. [verified] `acl/index.js`
- Build: only `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh`. A full build can break the admin. [verified] CLAUDE.md

## Tests
- JS unit tests: `tests/js/box-settings.test.mjs` (the pure box-settings logic), `tests/js/snippets.test.mjs` (en/de key parity), `tests/js/admin-helpers.test.mjs` (16 `test()` cases, including the box-settings cases of the placement matrix). They cover registry normalisation, placement filtering, matrix build, changes and validation, the ruleBased round trip, config error resolution and ACL entries (the last one stubs `globalThis.Shopware`). Run with `node --test tests/js/*.test.mjs` (57 tests passed on 2026-11-24; 106 across all JS test files on 2026-11-26). [verified]
- CI check of the core override points: `php tests/ci/check-admin-overrides.php <shop>/vendor/shopware/administration/Resources/app/administration/src`. It checks that directories, `$super` members and Twig blocks still exist. [verified] `tests/ci/check-admin-overrides.php`
- ACL against the real Admin API: `tests/Integration/CrossCutting/AdminAclTest.php` (named in a comment in the JS test; the file was not opened). [inferred]
- Coverage impression: the pure services are covered. The pages, the assignment card, the cross-selling override, the CMS element and `type-info.js` have no automated tests; their checks were manual UI checks in the dev shop (learnings log, T10 to T12). [verified] by listing `tests/js`; manual part [inferred]

## Hotspots
Git history is short: 6 commits touch this area, all on 2026-11-23. [verified] `git log`
- T10 (commits `f43aeb2`, `c5f95bd`): module files, among them `page/mn-recommendations-detail/*`, `service/*`, `module/mn-recommendations/index.js`, snippets. Files changed twice: `registry.api.js`, `placement-matrix.js`, `config-errors.js`, the detail page `index.js` and twig, `mn-recommendations-assignment-card/index.js`.
- T11 (commits `14b8bfd`, `0613f19`): `sw-product-detail-cross-selling/index.js` and `extension/index.js`, `extension/snippet/*`, the assignment card. This is the most intricate component (about 143 and 246 lines).
- T12 (`78693e6`): CMS only.
- By size: `page/mn-recommendations-detail/index.js` (281), `component/mn-recommendations-placements/index.js` (275), `component/mn-recommendations-assignment-card/index.js` (246), `page/mn-recommendations-list/index.js` (208), `cms/elements/mn-recommendations/config/index.js` (185). [verified] `wc -l`
- Likely future change points: `acl/index.js` (every new entity) and the snippet files (every new text, in both languages). [inferred]

## Risks
- **Core coupling**: four core components are overridden. A renamed block or member makes the override do nothing. The CI check is the only guard, and it runs only if someone runs it against the target version. Support is `~6.7.14`, verified on 6.7.16. [verified] `architecture.md` lines 323-325 and CLAUDE.md
- **Duplicate type loading**: `cms/elements/mn-recommendations/type-info.js` has its own normaliser, cache and built-in fallback. `service/registry.api.js` and `service/registry.js` do the same job for the module. Two caches and two normalisers can drift. [verified] both files
- **Different import style**: `.js` is needed for node tests in `service/`, but pages import `../../service/registry.api` without it. This works because `registry.api.js` uses the `Shopware` global and is not node-tested. [inferred]
- **Session caches never invalidate**: types and placements are cached for the admin session, so a newly activated plugin shows up only after a reload. `type-info.js` caches the promise even on failure? Not verified. `registry.api.js` does delete failed entries. [verified for registry.api]
- **ACL mapping is soft**: `extendCoreRole` silently skips a missing core key. Those roles then lack read access, and the failure shows only as a missing list in the CMS or product card. [verified] `acl/index.js`
- **Viewer role holds `user_config:create/update`** and `sales_channel:read`, `property_group:read`. This is broader than "viewer" suggests; probably there for the listing's saved settings. [verified] `acl/index.js`; reason [inferred]
- **Fragile UI areas**: stale-response handling and the `removed` map in the assignment card; learnings log notes known gaps: setup names not translated (R26 gap), the setup select does not mark inactive setups, and an old `setupId` stays in the slot config in `assigned` mode. [verified] learnings-log lines 44, 52. Whether they are fixed was not checked.
- **Product with own setups but no channel visibility shows "none"** in the Applies line (T3 controller behaviour, open for T14). [verified] learnings-log line 58
- **Dead code**: none found by TODO/FIXME search. Not checked for unused exports.
- **No browser tests**: UI behaviour relies on manual checks (FEAT-0002: Playwright screenshots next to the core promotion and flow pages, kept outside the repository). [inferred]
- **Own spacing left in the Configuration tab**: the `ruleBased` config component (FEAT-0001) still sets `margin-left` and `max-width: 640px` on an `sw-entity-single-select` and a bottom margin on an `mt-banner` (nested rule fields). The FEAT-0002 pages themselves have no such overrides. [verified] `mn-recommendations-type-config-ruleBased.scss`

## Open questions
- Are `type-info.js` and `registry.api.js` meant to stay separate?
- Does `type-info.js` retry after a failed request (cache on rejection)?
- Is the `viewer` role's `user_config` write privilege intended?
- Were the T11 follow-ups on R26 (setup names not translated) fixed later?

## Learnings (from knowledge/)
- LRN-0006: never put write violations on a JSON field's root path (`/config`), use `/config/<n>`; error texts under `global.error-codes.<key>`.
- LRN-0019: bind ACL props as plain booleans (incl. `allow-view`); test with a viewer-only user.
- LRN-0020: 6.7 admin pitfalls — `mt-modal` for re-opened modals, stable `mt-tabs` names, `beforeRouteLeave` + `beforeRouteUpdate`, the discard mixin never prompts, check core SCSS before copying slot choices.
