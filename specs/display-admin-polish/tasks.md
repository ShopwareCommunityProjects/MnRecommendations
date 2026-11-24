# Tasks: Display and admin polish (FEAT-0002)

Environment for every task: docker container `tier-app` (Shopware 6.7.16), plugin in `custom/plugins/MnRecommendations`, commands as in CLAUDE.md.

Rules for all tasks:
- **Shared test shop (LRN-0003).** Integration suites, perf runs and browser checks run one at a time. Before starting an integration run, check that no other task is running one. Tests own their data, including a second sales channel when one is needed, and clean up in `finally`.
- **Themes.** The two production custom themes are installed in tier-app only on a throwaway storefront sales channel created for the check, and removed afterwards. Setup and teardown are in `tests/visual/README.md` (written by T3). Committed files never name the merchant or its themes (CLAUDE.md); refer to them as "custom theme A (dark)" and "custom theme B".
- **SCSS** changes: `bin/console theme:compile` must succeed for the default theme and both custom themes (LRN-0010).
- **Administration** builds only with `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1`.
- Every new text exists in en-GB and de-DE (R13).
- Cross-task conventions and their owners: architecture.md, section "Cross-task conventions and owners".

| ID | Title | Depends on | Requirements | Status |
|---|---|---|---|---|
| T1 | Backend foundation: box settings contract, storage, result, validation | – | R1, R2, R4, R5, R9 | done |
| T2 | R5 baselines: golden HTML of today's boxes (before any template change) | – | R5 | done |
| T3 | Measurement spike: slider geometry in the default and custom themes, compact constants, visual script | – | R7, R2 | done |
| T4 | Storefront: configurable and compact product boxes for placements | T1, T2, T3 | R1, R2, R4, R5, R6, R7, R8 | todo |
| T5 | Storefront: box settings for the Shopping Experiences element and the widget | T4 | R3, R5 | todo |
| T6 | R7/R6 check and query-count smoke (slimmed) | T4, T5 | R7, R6, R28 (FEAT-0001) | todo |
| T7 | Admin: shared box-settings editor and snippet parity test | – | R1, R2, R13 | done |
| T8 | Admin: box settings in the Shopping Experiences element | T7 | R1, R2, R3, R13 | done |
| T9 | Admin: box settings per placement and sales channel; placements tab aligned with core | T1, T7 | R1, R2, R4, R9, R11, R12, R13 | done |
| T10 | Admin: setup detail page with tabs like the core promotion detail | – | R10, R11, R13 | done |
| T11 | Admin: setups list aligned with the core list structure | T10 | R11, R12, R13 | done |
| T12 | Public contract docs, example plugin proof, changelog and version | T1, T4, T5, T9 | R9 | todo |
| T13 | Final acceptance: all ACs, themes, screenshots, system docs | T6, T8, T9, T11, T12 | R1–R13 | todo |
| T14 | Fix: setup heading shown in every language without a default-language row (FEAT-0001 R26 bug, added during build) | T10 | R13, FEAT-0001 R26 | done |
| T15 | Custom theme A: compact recommendation boxes (separate theme repository, added during build) | T4 | R7 | todo |

Waves:
1. T1, T2, T3, T7, T10 (no shared files).
2. T4, T8, T9, T11.
3. T5, then T6 and T12.
4. T13.

## T1: Backend foundation: box settings contract, storage, result, validation
- Goal: the single owner of the box settings contract (architecture.md §1–2). T1 delivers:
  - the public value object `Core\BoxSettings` (JSON v1, `PARTS`, `SIZES`, `fromArray()`, `validate()`, `fromQuery()`/`toQuery()`, getters, `toArray()`);
  - the migration adding `box_settings JSON NULL`;
  - the DAL field `boxSettings` with entity getter and setter;
  - `PlacementSettings::boxSettings()` from the existing query;
  - `RecommendationResult` `getBoxSettings()`/`withBoxSettings()` (optional constructor argument; `withProducts()` and `empty()` keep it);
  - `recommendForPlacement()` attaching the row's settings to every result it returns, after the loaded event;
  - `BoxSettingsValidator` (Admin API only, violations on `/boxSettings/<n>`, codes `mn-recommendations.boxSettings.errors.nameOrImageRequired|invalid`).
- Owns files:
  - `src/Core/BoxSettings.php` (new)
  - `src/Core/Validation/BoxSettingsValidator.php` (new)
  - `src/Resources/config/services/box-settings.php` (new)
  - `src/Migration/Migration1795430000PlacementBoxSettings.php` (new)
  - `src/Entity/PlacementSetting/PlacementSettingDefinition.php`
  - `src/Entity/PlacementSetting/PlacementSettingEntity.php`
  - `src/Core/PlacementSettings.php`
  - `src/Core/RecommendationResult.php`
  - `src/Core/RecommendationService.php`
  - `tests/Unit/Core/BoxSettingsTest.php` (new)
  - `tests/Unit/Core/Validation/BoxSettingsValidatorTest.php` (new)
  - `tests/Unit/Core/PlacementSettingsTest.php`
  - `tests/Unit/Core/ValueObjectsTest.php`
  - `tests/Unit/Core/RecommendationServiceTest.php`
  - `tests/Unit/Entity/DefinitionsTest.php`
  - `tests/Unit/Entity/TablesTest.php`
  - `tests/Integration/Core/BoxSettingsStorageTest.php` (new)
- Depends on: –
- Requirements: R1 (server refusal), R2, R4 (storage per placement and sales channel), R5 (`NULL` = legacy), R9 (every placement's result carries its settings)
- Done when:
  - Unit tests cover:
    - `fromArray`: `null`; non-array; `v` ≠ 1 gives `null`; unknown part dropped; unknown size gives `normal`; name and image both missing adds `name`;
    - `validate`: each error key;
    - query round trip;
    - `withProducts()` keeps the settings;
    - `recommendForPlacement` attaches settings to empty and non-empty results, and to a result replaced by a `RecommendationsLoadedEvent` listener.
  - Integration tests in tier-app (own data, sequential):
    - after the migration, existing rows have `boxSettings` `null`;
    - an Admin API write with both name and image off is rejected with code `nameOrImageRequired` on `/boxSettings/0`;
    - an Admin API write with an unknown part is rejected with `invalid`;
    - a valid write is stored and returned by `PlacementSettings::boxSettings()` with no additional query (query count assertion or logger);
    - a write that changes only `boxSettings` invalidates `mn-recommendation-placement-<name>` (LRN-0005);
    - a system-context write is not validated.
  - Unit suite, PHPStan level 8 and the existing integration suites `RecommendationPipelineTest` and `CacheInvalidationTest` pass.
  - Docblocks: `BoxSettings` and the new `RecommendationResult` methods are marked `Public API: stable within a major version`; everything else is `@internal`.

## T2: R5 baselines: golden HTML of today's boxes (before any template change)
- Goal: record what FEAT-0001 renders today, so T4, T5 and T13 can prove R5 ("updated shop, no setting changed, same boxes"). Must be merged before T4 changes a template. Normalise only what varies per run (whitespace, CSRF or nonce values, if any).
- Owns files:
  - `tests/Integration/Regression/BoxBaselineTest.php` (new)
  - `tests/Integration/Regression/fixtures/box-baseline/*.html` (new)
  - `tests/ci/seed/box-baseline.php` (new, only if fixed data is needed; prefixed variables, `isset()` + `assert()`)
- Depends on: –
- Requirements: R5
- Done when:
  - One test case per page named in the R5 AC (LRN-0014):
    - product page with the element (direct setup);
    - category page with the element (a type without source product rendered directly, or the placeholder markup);
    - cart (`cart`);
    - off-canvas cart (`offcanvasCart`, the `minimal`/150px presentation);
    - confirm (`checkout`);
    - the automatic block: the page placeholder HTML and the widget response.
  - Each case compares the recommendation markup (from the `.mn-recommendations` / placeholder root) against a committed fixture.
  - The fixtures were generated from the unchanged FEAT-0001 code (commit `2440c6a`), and the test passes twice in a row and in random order.
  - The test creates its own setups, placement rows and customer, and cleans up in `finally`.
  - A short header in the test explains how to regenerate fixtures, and that regenerating them is a deliberate R5 decision.

## T3: Measurement spike: slider geometry in the default and custom themes, compact constants, visual script
- Goal: before any CSS is written (LRN-0013 applied to R7):
  - measure in tier-app, at window widths 1280 and 390, the inner slider width and the rendered box heights. Places: the automatic block, the cart, the confirm page and a full-width element. Themes: the default theme and both custom themes, on a throwaway sales channel;
  - propose and verify the compact constants by injecting CSS in the browser (no source change): `productboxMinWidth` (px), `gutter`, image height cap and the other overrides from architecture.md §3. Target: ≥ 6 per row at 1280 and ≤ 250 px per box with image, name and price; ≥ 2 per row at 390;
  - write a reusable Playwright script that reports items per row and max box height per place, viewport and theme, and optionally clicks a box (R6);
  - record a perf baseline run of the FEAT-0001 harness cases that T6 will compare against (`--only` cart-ruleBased, offcanvas-alsoBought, confirm-ruleBased, pdp-ruleBased-fixed, widget-auto).
- Owns files:
  - `tests/visual/measure-boxes.mjs` (new)
  - `tests/visual/README.md` (new: usage, throwaway sales channel and theme setup/teardown, no merchant names)
  - `specs/display-admin-polish/measurements.md` (new: numbers per place, viewport and theme; chosen constants with the reason; perf baseline)
- Depends on: –
- Requirements: R7, R2
- Done when:
  - `measurements.md` has the table (3 themes × 2 viewports × 4 places) for today's boxes and for the injected compact CSS.
  - It proposes constants that meet R7 in all three themes in the places R7 covers (architecture Open questions 2). Where a theme can't meet R7, the cause is named.
  - The script runs with `node tests/visual/measure-boxes.mjs --help` and against tier-app.
  - The throwaway sales channel and theme plugins are removed afterwards, and `theme:compile` for the remaining channels still succeeds.

## T4: Storefront: configurable and compact product boxes for placements
- Goal: the rendering in architecture.md §3:
  - `recommendations.html.twig` keeps the legacy branch byte-identical when no box settings are present, and otherwise renders the parts-aware box (variable `boxSettings`, else `result.boxSettings`);
  - the new internal `product-box.html.twig` (`sw_extends` `box-standard`, conditional `parent()` per part, description off, badges and wishlist per Open questions 1, whole-box link without add-to-cart, empty stretched link without name);
  - compact class `mn-recommendations-compact`, compact slider options and SCSS with T3's constants.
- Owns files:
  - `src/Resources/views/storefront/component/mn-recommendations/recommendations.html.twig`
  - `src/Resources/views/storefront/component/mn-recommendations/product-box.html.twig` (new)
  - `src/Resources/app/storefront/src/scss/base.scss`
  - `tests/Integration/Storefront/BoxRenderingTest.php` (new)
  - `tests/Integration/Placement/BoxSettingsPlacementTest.php` (new)
  - `tests/Integration/CrossCutting/CompactPricesTest.php` (new)
- Depends on: T1 (contract, result), T2 (baselines must exist first), T3 (constants)
- Requirements: R1, R2, R4, R5, R6, R7 (constants), R8
- Done when:
  - Integration tests, one case per noun:
    - R1: only image+name+price shows exactly those parts; each of image, name, price, rating (`showReview` on), variant characteristics (variant product) and add-to-cart switched off alone is missing.
    - R2: compact has the class and compact slider options; normal has neither.
    - R4: for each of `autoRecentlyViewed` (widget response), `cart`, `offcanvasCart` and `checkout`, S1 set to compact image+name+price renders compact, and S2 (a second sales channel the test creates) matches T2's baseline.
    - R6: without add-to-cart, the box links to the product's URL with the whole-card modifier, both with and without the name.
    - R8: logged-in customer with a customer-group price, a product with a list price, and a non-default currency: the compact price markup equals the full box's.
  - T2's `BoxBaselineTest` passes unchanged.
  - `theme:compile` succeeds with the default theme and both custom themes (throwaway channel per `tests/visual/README.md`).
  - `measure-boxes.mjs` shows R7 met for the automatic block in the default theme. The full check is T6.
  - Unit suite and PHPStan pass.

## T5: Storefront: box settings for the Shopping Experiences element and the widget
- Goal: slot config `boxSettings` flows through the resolver, `LayoutOptions` (`?BoxSettings`), `RecommendationsElementData`, the element template (variable `boxSettings` to the component and the placeholder), the placeholder (`boxSize`/`boxParts` in the widget query, only when set, so the legacy placeholder HTML stays identical) and `WidgetController` (`BoxSettings::fromQuery()` for the element path; placement paths use the result's settings).
- Owns files:
  - `src/Cms/LayoutOptions.php`
  - `src/Cms/RecommendationsCmsElementResolver.php`
  - `src/Cms/RecommendationsElementData.php`
  - `src/Resources/views/storefront/element/cms-element-mn-recommendations.html.twig`
  - `src/Resources/views/storefront/component/mn-recommendations/placeholder.html.twig`
  - `src/Controller/Storefront/WidgetController.php`
  - `tests/Unit/Cms/RecommendationsCmsElementResolverTest.php`
  - `tests/Unit/Cms/LayoutOptionsTest.php` (new)
  - `tests/Integration/Storefront/WidgetRouteTest.php`
  - `tests/Integration/Storefront/ElementBoxSettingsTest.php` (new)
- Depends on: T4
- Requirements: R3, R5
- Done when:
  - R3: two elements on one page with different `boxSettings` each render their own settings, tested both rendered directly and as placeholders (each widget URL carries its own `boxSize`/`boxParts`, and the widget response is compact or normal accordingly).
  - Invalid query values fall back safely (unit).
  - A slot without the key renders exactly as before (T2's element baselines pass).
  - The cached-page test (`CachedPageTest`) still passes.
  - Unit, PHPStan and the touched integration suites pass.

## T6: R7/R6 check and query-count smoke right after the storefront work (slimmed by owner decision 2026-11-24)
- Goal: catch R7 and R6 problems before the last wave (LRN-0013), and prove FEAT-0001 R28 is not at risk without the full perf run:
  - no full `tests/perf` run on the 10k/50k data (owner, 2026-11-24): FEAT-0002 adds no queries and loads no extra data;
  - instead an integration test that a page with saved compact settings issues exactly as many DB queries as the same page without settings (product page element, cart, off-canvas, confirm, widget for the automatic block), plus one timing comparison on the normal test data (median of 20, prod-like: cache:clear, no profiler), recorded;
  - run `measure-boxes.mjs` for all R7 places and viewports in default theme and custom theme B, en-GB and de-DE (custom theme A after T15);
  - click-check R6 in a browser.
- Owns files:
  - `tests/Integration/CrossCutting/BoxSettingsQueryCountTest.php` (new)
  - `docs/performance.md` (new short FEAT-0002 section: why no full run, query-count result, timing, R7 table with generic theme names)
- Depends on: T4, T5
- Requirements: R7, R6, R28 of FEAT-0001
- Done when:
  - The query-count test passes for every listed place (same count with and without settings); timing difference recorded (informational).
  - `measure-boxes.mjs` shows ≥ 6 per row and ≤ 250 px at 1280, and ≥ 2 per row at 390, for the automatic block, cart, confirm and the element (boxed and full-width section) in the default theme and custom theme B, in de-DE and en-GB. Results recorded in `docs/performance.md`.
  - Clicking the price area of a box without add-to-cart opens the product page.
  - Any miss is reported back as a blocking finding against T4/T5, with numbers, before T13.
  - A future change that loads extra data per box re-triggers the full `tests/perf` run (note in docs/performance.md).

## T7: Admin: shared box-settings editor and snippet parity test
- Goal: component `mn-recommendations-box-settings` (props `modelValue`, `disabled`; emits `update:modelValue`), as in architecture.md §4:
  - "Customise product box" switch (off = `null`), size select, one checkbox per part;
  - deselecting the last of name and image is refused with an inline message;
  - core Meteor components only, no own spacing.
- Also:
  - pure `box-settings.js` mirroring T1's names and semantics (`PARTS`, `SIZES`, `defaultBoxSettings`, `normalize`, `validate`, `canDeselect`, `summary`);
  - snippets `mn-recommendations.boxSettings.*` and error texts `global.error-codes.mn-recommendations.boxSettings.errors.{nameOrImageRequired,invalid}` in en and de;
  - a generic parity test: every `en-GB.json`/`de-DE.json` pair below the admin src, and every storefront snippet pair, has identical keys.
- Owns files:
  - `src/Resources/app/administration/src/box-settings/index.js` (new)
  - `src/Resources/app/administration/src/box-settings/box-settings.js` (new)
  - `src/Resources/app/administration/src/box-settings/mn-recommendations-box-settings/*` (new)
  - `src/Resources/app/administration/src/box-settings/snippet/{en-GB,de-DE}.json` (new)
  - `src/Resources/app/administration/src/main.js`
  - `tests/js/box-settings.test.mjs` (new)
  - `tests/js/snippets.test.mjs` (new)
- Depends on: – (contract fixed in architecture.md §1; T13 cross-checks against T1's `BoxSettings`)
- Requirements: R1, R2, R13
- Done when:
  - Node tests cover: the part and size lists equal architecture.md §1; `normalize` of `null`, legacy and unknown values; `validate` gives `nameOrImageRequired`; `canDeselect` refuses the last of name and image; `summary` texts.
  - The snippet parity test passes on the current tree (it fails if a key exists in only one language).
  - The administration builds and the component renders in tier-app (shown on a scratch route or Storybook-free manual mount, then removed).
  - `node --test tests/js/*.test.mjs` passes.

## T8: Admin: box settings in the Shopping Experiences element
- Goal:
  - defaultConfig `boxSettings: {source: 'static', value: null}`;
  - the Settings tab shows the shared editor (in `sw-cms-inherit-wrapper` like the other fields) and hides the `boxLayout` select while box settings are on (Open questions 7);
  - the element preview and component reflect compact;
  - existing layouts without the key load without errors and stay `null` until changed.
- Owns files:
  - `src/Resources/app/administration/src/cms/elements/mn-recommendations/index.js`
  - `src/Resources/app/administration/src/cms/elements/mn-recommendations/config/*`
  - `src/Resources/app/administration/src/cms/elements/mn-recommendations/component/*`
  - `src/Resources/app/administration/src/cms/snippet/{en-GB,de-DE}.json`
- Depends on: T7
- Requirements: R1, R2, R3, R13
- Done when:
  - In tier-app (after the admin build), on a layout with two elements: set different box settings, save the layout, reload, and both values are kept in the slot configs (checked via Admin API).
  - Trying to switch off name and image shows the message and the state is not reached.
  - An element saved under FEAT-0001 opens with box settings off and, saved unchanged, still has no `boxSettings` value.
  - The snippet parity test passes.
  - Once T5 is merged, the storefront shows each element's settings. If T5 isn't merged yet, T13 checks this.

## T9: Admin: box settings per placement and sales channel; placements tab aligned with core
- Goal:
  - matrix cells carry `boxSettings`/`originalBoxSettings`; `isCellChanged`, `collectChanges` and `validateMatrix` (`boxSettingsInvalid`) are extended;
  - each row gets a "Product box" button and a summary that opens an `sw-modal` with the shared editor (Apply/Cancel); the page Save writes the changes;
  - server violations on `/boxSettings/<n>` are shown on the cell;
  - offered for every registered placement, including third-party ones (R9);
  - layout per R11: rows in `sw-container` with core gaps, and the own grid, `max-width` and `margin-bottom` overrides are removed.
  - The component contract the list page uses (`save()` resolving true, the `loading` event) stays unchanged.
- Owns files:
  - `src/Resources/app/administration/src/module/mn-recommendations/component/mn-recommendations-placements/*`
  - `src/Resources/app/administration/src/module/mn-recommendations/component/mn-recommendations-placements/snippet/{en-GB,de-DE}.json` (new; new `mn-recommendations.placementsTab.*` keys only)
  - `src/Resources/app/administration/src/module/mn-recommendations/service/placement-matrix.js`
  - `tests/js/admin-helpers.test.mjs`
- Depends on: T1 (entity field and server validation), T7 (editor)
- Requirements: R1, R2, R4, R9, R11, R12 (placements tab), R13
- Done when:
  - Node tests cover:
    - a cell changed only in box settings is collected with `boxSettings`;
    - an unchanged cell is not rewritten;
    - invalid box settings block saving;
    - a placement without a sales channel switch keeps its active semantics.
  - In tier-app, setting compact image+name+price for `autoRecentlyViewed` in S1 only stores exactly one row change, and the Admin API shows S2 unchanged.
  - With the example plugin installed, `exampleCheckoutFinish` shows the button too.
  - A forced server violation (invalid value written via a devtools-patched request) shows on the cell.
  - A screenshot at 1280 px next to a core card list shows core spacing.
  - The plugin SCSS for the tab contains no width, margin or padding overrides of core components.

## T10: Admin: setup detail page with tabs like the core promotion detail
- Goal: architecture.md §4 "Setup detail":
  - child routes `general` and `configuration` for `create` and `detail` (redirects keep `mn.recommendations.create`/`.detail` working);
  - the parent page keeps load, save, language switch, shortcuts and discard-changes, and adds `sw-language-info` and tabs as in `sw-promotion-v2-detail` with `has-error` per tab;
  - view `general` (name, type, heading, maximum, active, unknown-type banner; `sw-container` like `sw-promotion-v2-detail-base`);
  - view `configuration` (type config component with the unchanged public props and event, config errors, exclusions card, hint for types without config);
  - tabs also in create mode (Open questions 6);
  - own grid SCSS removed.
  - Owns the module's snippet files: tab titles under `mn-recommendations.detail.tabs.*`, and removes keys that are no longer used.
- Owns files:
  - `src/Resources/app/administration/src/module/mn-recommendations/index.js`
  - `src/Resources/app/administration/src/module/mn-recommendations/page/mn-recommendations-detail/*`
  - `src/Resources/app/administration/src/module/mn-recommendations/view/mn-recommendations-detail-general/*` (new)
  - `src/Resources/app/administration/src/module/mn-recommendations/view/mn-recommendations-detail-configuration/*` (new)
  - `src/Resources/app/administration/src/module/mn-recommendations/snippet/{en-GB,de-DE}.json`
- Depends on: –
- Requirements: R10, R11, R13
- Done when:
  - In tier-app at 1280 px, screenshots of the setup detail and the promotion detail side by side show the title ("New setup" when creating), Cancel/Save, language switch, tabs and cards in the same places. Screenshots are attached to the task report.
  - Every setup field is in General or Configuration.
  - Each of these works:
    - create a `ruleBased` setup with rules: save, then land on `detail.general`;
    - edit and save;
    - change the language and edit the heading;
    - leave with unsaved changes and get the discard prompt;
    - a save error on the name marks the General tab;
    - a config error marks the Configuration tab and shows the message;
    - the example plugin's type config component renders and saves.
  - Opening `#/mn/recommendations/detail/<id>` (old URL) works.
  - The page SCSS has no width, margin or padding overrides of core components.
  - Snippet parity test and admin build pass.

## T11: Admin: setups list aligned with the core list structure
- Goal: the list per architecture.md §4 "Setups list":
  - the smart bar like `sw-promotion-v2-list` (title with count, search, Add; the placements Save on the placements tab);
  - content like `sw-flow-index`: `sw-card-view`, `mt-tabs` (Setups, Placements), then the listing in an `mt-card` (`plain-appearance`, `full-page=false`) or the placements component;
  - empty state kept;
  - own absolute layout and `.mt-tabs` override removed.
- Owns files:
  - `src/Resources/app/administration/src/module/mn-recommendations/page/mn-recommendations-list/*`
  - `src/Resources/app/administration/src/module/mn-recommendations/page/mn-recommendations-list/snippet/{en-GB,de-DE}.json` (new, only if new keys are needed)
- Depends on: T10 (route names; the list links to `mn.recommendations.detail` and `.create`)
- Requirements: R11, R12, R13
- Done when:
  - Screenshots at 1280 px of the setups list next to `sw-promotion-v2-list` and `sw-flow-index` show the smart bar, listing and tabs in the same places.
  - Search, paging, sorting, inline edit, delete, the Add button and the empty state work.
  - Switching tabs keeps the URL (`index`, `placements`), and the placements Save still saves.
  - No own SCSS changes core widths or spacing.
  - Admin build passes.

## T12: Public contract docs, example plugin proof, changelog and version
- Goal:
  - document the public additions (architecture.md "APIs and interfaces") in `docs/compatibility.md`: `BoxSettings`, the result methods, the entity field, the slot key, the JSON v1 schema, the template variables, the CSS hook, and the new `box-standard` block dependency in the internals table;
  - `docs/extending.md`: a "Product box settings" section; placements get the merchandiser's settings through `result.boxSettings`; precedence; how a placement with its own markup reads them;
  - README;
  - CHANGELOG `## 0.2.0` with bold feature names and the new public API named;
  - `composer.json` version `0.2.0`;
  - prove R9 with the example plugin.
- Owns files:
  - `docs/compatibility.md`
  - `docs/extending.md`
  - `README.md`
  - `CHANGELOG.md`
  - `composer.json`
  - `examples/MnRecommendationsExample/**` (only if needed; the template should work unchanged)
  - `tests/Unit/Example/ExamplePluginTest.php`
  - `tests/Integration/Placement/ExamplePlacementBoxSettingsTest.php` (new; skips with a clear message when the example plugin isn't installed, as in CI's setup)
- Depends on: T1, T4, T5, T9
- Requirements: R9
- Done when:
  - With the example plugin installed in tier-app, `exampleCheckoutFinish` with compact image+name+price renders compact boxes on the finish page (integration test).
  - `ExamplePluginTest` passes, and any public class the example uses is listed.
  - The docs mention no merchant or theme names.
  - Every item from the architecture's public list appears in `compatibility.md`.

## T13: Final acceptance: all ACs, themes, screenshots, system docs
- Goal: verify every AC on the integrated build:
  - full unit and integration suites (also in random order), PHPStan, JS tests, admin override check;
  - admin build and `theme:compile` with the default and both custom themes;
  - R5 baselines;
  - `measure-boxes.mjs` for R7 at 1280/390 in all three themes, and the R6 click;
  - R10–R12 side-by-side screenshots;
  - an R13 pass through the new screens in German and English;
  - cross-check that T7's `box-settings.js` names and semantics equal T1's `BoxSettings`, and that an element saved in the admin (T8) renders as configured (T5).
  - Then update the system docs, including the corrections listed under architecture Open questions, and fill in `metrics.md`.
- Owns files:
  - `docs/system/overview.md`
  - `docs/system/modules/{storefront,administration,core,tests-ci}.md`
  - `docs/system/capabilities.md`
  - `specs/display-admin-polish/metrics.md`
  - `CLAUDE.md` (only if a command or convention changed, e.g. `tests/visual`)
- Depends on: T6, T8, T9, T11, T12
- Requirements: R1–R13
- Done when:
  - Every AC R1–R13 is listed in the task report with its evidence (test name, screenshot or measurement), and failures are reported with numbers.
  - The throwaway sales channel and theme plugins are removed from tier-app.
  - The system docs reflect FEAT-0002.- **Added during build (review round 1):** `.github/workflows/tests.yml` — only the v6.7.16.0 integration leg: set `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` and pin the fingerprint config before phpunit.

## T14: Fix: setup heading shown in every language without a default-language row (added during build)
- **Why:** found in T10 (2026-11-23): a setup created without a heading in the system default language returns `heading: null` / `translated.heading: null` in every language, although the German translation row exists. The admin's changeset drops null/'' on create, so the default row is never written. Likely also hides headings in the storefront (FEAT-0001 R26).
- **Goal:** a heading saved in any language is read back in that language in the admin and the storefront, for new and existing setups.
- **Owns files:** `src/Entity/Setup/**` and/or a write subscriber in `src/Core/**` (no changes to T1's BoxSettings files), a migration only if existing data needs repair, `src/Resources/config/services/setup-translation.php` (added at review), `tests/Unit/Entity/**`, `tests/Integration/Core/SetupHeadingTranslationTest.php`.
- **Added during build:** remove the unused key `mn-recommendations.placementsTab.labelSetup` from `module/mn-recommendations/snippet/{en-GB,de-DE}.json` (T9 review).
- **Depends on:** T10 (reported), none technically.
- **Requirements:** FEAT-0002 R13 (texts), FEAT-0001 R26.
- **Done when:**
  - Root cause confirmed (DAL translation fallback rules) and documented in the test.
  - Admin API: create a setup with only a German heading; reading with German language returns it; storefront widget in a German channel shows it.
  - Existing affected setups are repaired or shown correctly (migration or read-time fallback), without changing setups that already have a default row.
  - Unit + integration tests, PHPStan level 8.

## T15: Custom theme A: compact recommendation boxes (added during build, owner decision Resolved 9)
- **Why:** T3 measured 276 px in custom theme A (dark) for compact boxes of products with a reference price: the theme's monospace price typography with letter spacing and an 18 px image margin. The owner chose to fix this in the theme.
- **Owns files:** the dark custom theme's repository only (`../` sibling of this plugin, see the owner's notes); no files in this plugin. No theme or shop names in this plugin's repo.
- **Depends on:** T4 (the `mn-recommendations-compact` class and compact markup exist).
- **Done when:** inside `.mn-recommendations-compact`, the theme uses a compact-friendly price typography and no extra image margin; measured with `tests/visual/measure-boxes.mjs` in tier-app (theme on a throwaway channel, removed afterwards) in de-DE: ≤250 px for every product shape incl. reference and regulation price; the theme compiles; deployed only on the owner's explicit "deploy".

