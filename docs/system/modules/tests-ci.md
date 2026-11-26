# Module: tests-ci
_Path: tests/**, phpunit.xml.dist, phpstan.neon.dist, .github/workflows/tests.yml, .shopware-extension.yml, examples/MnRecommendationsExample/**, CLAUDE.md (plugin root: MnRecommendations)_

Legend: [verified] = read in the cited file; [inferred] = concluded from structure or the task brief, not confirmed in code. Last full run: 2026-11-26 (FEAT-0008 T9, tier-app, Shopware 6.7.16): unit 487, integration 266 (default and two random orders, example plugin installed, baselines required; 1 opt-in timing skip), JS 106, PHPStan clean, admin override check 5 components 0 problems, guide check 20/20, admin check 13/13 (specs/recommendations-store-api/verification.md) [verified]. Previous full run (2026-11-24, FEAT-0002 T13, tier-app, Shopware 6.7.16): unit 387 OK (default and random order), integration 162 OK (default and random order; 1 skipped: the opt-in timing test; 1 core deprecation from `LandingPageTranslationEntity`), PHPStan level 8 clean, JS 57 pass, admin override check 4 components 0 problems, extensions-only administration build OK, `theme:compile` OK [verified: run by T13]. The example plugin was installed for that run, so `ExamplePlacementBoxSettingsTest` ran too.

## Responsibility
Holds everything that proves the plugin works and that releases are safe: PHPUnit unit and integration suites, JS unit tests, PHPStan, a check that overridden Shopware admin internals still exist, seed scripts for integration data, a performance harness, and the CI/release pipeline. It also ships `examples/MnRecommendationsExample`, a third-party plugin that uses only the public API and doubles as an executable contract test [verified: tests/Unit/Example/ExamplePluginTest.php, examples/MnRecommendationsExample/README.md]. CLAUDE.md is the working agreement (commands, conventions) for agents and humans [verified: CLAUDE.md].

## Entry points and interfaces
- Bootstrap: `tests/bootstrap.php` finds Shopware via `SHOPWARE_DIR`, then the shop the plugin sits in (`dirname(__DIR__, 4)`), then the plugin's own `vendor/`; adds PSR-4 for `Mn\Recommendations\`, `...\Tests\` and `Mn\RecommendationsExample\`; exits 1 if none found [verified].
- `phpunit.xml.dist`: suites `unit` (tests/Unit) and `integration` (tests/Integration); `failOnRisky` and `failOnWarning` on; no `failOnDeprecation`; `<source>` includes `src` but no coverage run is configured anywhere [verified].
- Composer scripts: `test` (unit), `test:integration`, `phpstan` (`--memory-limit=2G`) [verified: composer.json:49-53].
- `phpstan.neon.dist`: level 8 over `src`, `tests`, `examples/MnRecommendationsExample/src`; excludes `src/Resources`; `treatPhpDocTypesAsCertain: false` [verified].
- `tests/Integration/IntegrationTestCase.php`: boots the real kernel (`KernelFactory`, APP_ENV default prod), provides service/connection/admin-API helpers and creates and deletes a throwaway `integration` row; reads `MN_RECOMMENDATIONS_SALES_CHANNEL_ID` (required) and `MN_RECOMMENDATIONS_CUSTOMER_ID` [verified]. Subclasses: `Storefront/StorefrontTestCase.php`, `CrossCutting/CrossCuttingTestCase.php` [verified by file list].
- Seeds: `tests/ci/seed.php` prints `KEY=value` lines for `$GITHUB_ENV`/export; base data is the first storefront sales channel and a reusable customer; includes area files `tests/ci/seed/{assignment,also-bought,auto-recently-viewed,cross-cutting,recently-viewed,rule-based}.php` in its own scope, each returning an array of env vars, idempotent [verified: tests/ci/seed.php header].
- `tests/ci/check-admin-overrides.php <admin src dir>` + `tests/ci/admin-overrides.json`: for each listed component checks directory, `$super()` members and Twig blocks exist; exit 2 if the dir is missing. Lists 4 components: sw-product-detail, sw-product-detail-cross-selling, sw-category-detail, sw-category-detail-products [verified].
- JS: `node --test tests/js/*.test.mjs` (glob form needed on Node 22+); files admin-helpers, box-settings, snippets (en/de key parity of every snippet pair), recently-viewed, widget, storefront-main tests plus `shopware-stub.mjs` (hand-written Shopware JS stub) [verified: CLAUDE.md, tests/js].
- Golden HTML (FEAT-0002): `tests/Integration/Regression/BoxBaselineTest.php` with fixtures in `fixtures/box-baseline/` records the first-release boxes (product and category element, cart, off-canvas, confirm, automatic block placeholder and widget) in its own throwaway sales channel. Fixtures depend on Shopware version, theme and listing config: the test skips on another environment fingerprint, and fails instead with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` (set in the 6.7.16 CI leg). Regenerating the fixtures is a deliberate R5 decision (header of the test) [verified].
- Query count (FEAT-0002): `tests/Integration/CrossCutting/BoxSettingsQueryCountTest.php` counts every statement of a storefront request with MySQL's session counter `Questions`; `MN_RECOMMENDATIONS_TIMING=1` adds an informational timing table (median of 20) [verified].
- Visual script: `tests/visual/measure-boxes.mjs` + `README.md` (FEAT-0002): Playwright (from the dev container's `/var/www/e2e`), creates a throwaway storefront sales channel with its own catalogue through the Admin API (needs an admin user), measures boxes per row and box heights, clicks a box (R6); custom themes are only ever assigned to that channel [verified].
- Perf harness: `tests/perf/seed-catalogue.php <shop> seed|status|remove` (10,000 products, 50,000 orders, tagged `MNPERF`), `tests/perf/measure.php <shop> pages|indexer` (also `--profile`, `--control`); usage in `tests/perf/README.md`, results in `docs/performance.md` [verified].
- CI: `.github/workflows/tests.yml`, jobs `static` (PHPStan + unit; PHP 8.2 lowest, 8.3 and 8.4 highest), `js` (Node 22), `integration` (Shopware v6.7.14.0, v6.7.16.0, trunk; trunk is `continue-on-error`), `release` (tags `v*`, needs all three; `shopware-cli extension package`, uploads zip to GitHub release) [verified].
- `.shopware-extension.yml`: zip build with assets enabled; excludes `.github`, `specs`, `knowledge`, `docs/system`, `tests`, `examples`, `CLAUDE.md`, phpstan/phpunit configs from the release zip [verified].
- `CrossCuttingTestCase::keepPlacementSettings()` sets the base channel's placement rows aside and restores them after the test with every column, `box_settings` included (fixed in FEAT-0002 T13) [verified].
- Example plugin (extension-point showcase): `src/MnRecommendationsExample.php`, `Type/NewArrivalsType.php` (tag `mn.recommendations.type`), `Placement/CheckoutFinishPlacement.php` (tag `mn.recommendations.placement`), `Subscriber/CheckoutFinishSubscriber.php`, `Placement/FinishPageRecommendations.php` (page extension), `Resources/config/services.php`, Twig finish-page template, snippets de-DE/en-GB, admin config component `mn-recommendations-type-config-exampleNewArrivals` [verified by file list and README].

## Data model
No own entities, tables or migrations [verified: no migration under tests/ or examples/]. Test data created in the shop DB:
- Integration tests write plugin tables and core tables (setups, placement settings, assignments, `integration`, customers' recently-viewed rows) and clean up after themselves [verified: IntegrationTestCase docblock and tearDownAfterClass].
- Perf seed: deterministic ids (`Uuid::fromStringToHex('mn-perf:...')`), product numbers `MNPERF-P-*`, orders `MNPERF-O-*`, customer `mn-perf@example.com`; orders are raw DBAL inserts into `order` and `order_line_item` only; state file `<shop>/var/mn-recommendations-perf.json` [verified: tests/perf/README.md].
- Fixture: `tests/Integration/Regression/fixtures/first-release-setups.json` (frozen first-release setup configs, R24) [verified by file list; semantics [inferred] from FirstReleaseSetupsTest docblock].

## Dependencies
- Uses: Shopware core (6.7) classes incl. Kernel, DAL, `KernelFactory` [verified: bootstrap, IntegrationTestCase]; PHPUnit 11.5 schema [verified: phpunit.xml.dist]; PHPStan; Node test runner; shopware-cli and `shopware/github-actions/setup-extension@main` in CI [verified]; every plugin area under `src/` (Core, Entity, Assignment, Cms, Placement, Type/*, Controller/Admin) [verified: test directory layout mirrors them]. Admin override check depends on `vendor/shopware/administration` sources.
- Used by: CI and release (`release` needs the three test jobs); CLAUDE.md is read by agents. `ExamplePluginTest` guards `docs/compatibility.md` (fails when the example uses a non-public or unlisted class) [verified: CLAUDE.md]. Nothing in `src/` depends on tests [inferred].

## Patterns and conventions
Typical change: add a unit test under `tests/Unit/<Area>/` mirroring `src/<Area>/`, using in-memory doubles (`tests/Unit/Core/Double/*`, `Static*`/`Recording*` helpers); if behaviour needs the DB, add an integration test under `tests/Integration/<Area>/` extending `IntegrationTestCase` and, if it needs data, an area seed file in `tests/ci/seed/` (variables prefixed, `isset()` + `assert()` guards) [verified: CLAUDE.md, seed.php]. New extension points go into the example plugin and its test [verified: CLAUDE.md].
Rules from CLAUDE.md [verified]:
- Do not name helpers `setup()` or `service()` (case-insensitive collision, fatal; hit three times per learnings-log T5).
- Lowercase ids before `Uuid::isValid()`.
- Run integration suites sequentially: placement settings are UNIQUE per placement and channel.
- Tests own their data; `parent::tearDown()` in `finally`.
- "Renders nothing" assertions check the placement marker `data-mn-recommendation-placement="..."`.
- In-process storefront requests need `MockArraySessionStorage` and `services_resetter->reset()` between requests.
- Run `cache:clear` before a run; after adding or removing service files also delete the non-debug test kernel's compiled container.
- Update `docs/compatibility.md`, `docs/extending.md`, README, and CHANGELOG with public changes.
Integration tests skip silently when the seed env vars are missing (`markTestSkipped` in IntegrationTestCase.php:59 and in assignment, rule-based, also-bought, recently-viewed, cross-cutting tests) [verified].
Second kernel: `tests/Integration/Regression/RegressionKernel.php` extends `Shopware\Core\Kernel`, appends `_mn_recommendations_regression` to the cache dir, and registers `Iteration2DummyType` with tag `mn.recommendations.type` as an extension would. `FirstReleaseSetupsTest` swaps `KernelFactory::$kernelClass` to it, replays the frozen first-release setups and asserts identical results, and removes that cache dir before and after [verified: RegressionKernel.php, FirstReleaseSetupsTest.php:38,209].
CrossCutting suite: CustomerGroupPrices, MultiChannel, EffectiveAssignmentEdgeCases, HardRulesMatrix, AdminAcl [verified by file list].

## Tests
- FEAT-0008 suites: `tests/Integration/StoreApi/` (routes, consent, login, attribution, CMS element, `GuideExamplesTest`, `OpenApiSchemaTest`, `StoreApiTestTrait` with a throwaway headless channel), `tests/Unit/StoreApi/`, `tests/Support/StoreApiGuide/` (guide parser and comparator). The guide check reads `docs/`, so sync `src tests docs` (and `examples` for PHPStan) into the shop. Browser check `tests/browser/store-api-admin-check.mjs`. Perf cases `api-*` in `tests/perf/measure.php`. Parallel tasks share the shop through the lock `/tmp/mn-shop-lock` in the container [verified].
- Layout (2026-11-24): `tests/Unit` (33 test classes), `tests/Integration` (31 test classes), `tests/js` (6 test files); runs: 387 unit, 162 integration, 57 JS tests (data providers explain the higher run counts) [verified]. FEAT-0001 ended with 293 / 108 / 28.
- Run (plugin dir): `SHOPWARE_DIR=<shop> <shop>/vendor/bin/phpunit --testsuite unit`; integration: `cache:clear`, `php tests/ci/seed.php <shop> > env`, `set -a; . env; set +a`, `vendor/bin/phpunit --testsuite integration`; PHPStan `analyse --memory-limit=2G`; JS and override check as in CLAUDE.md's table [verified: CLAUDE.md].
- CI additionally installs the example plugin into the test shop before integration tests so a third-party type/placement is registered [verified: tests.yml].
- Coverage impression: broad. Unit tests exist for core, registry, validation, cache invalidation, assignment, CMS resolver, placements, each of the three types, the admin controller; integration covers pipeline, cache, storefront routes, cached pages, ACL, multi-channel, price rules, variants, regression. No code-coverage measurement configured [verified: no `coverage` in phpunit.xml.dist or workflow]. Gaps noted in the log: R6 "deleted" not covered, R24 fixture lacked multi-source/excludeInCart and assigned-mode requests at T14 round 2 (may have been fixed after; not re-checked) [verified: learnings-log.md T14 round 2 entry; current state [inferred]].
- Perf outcome (2026-11-23, prod): all 18 R28 cases at most +100 ms after T15b; worst +78 to +79 ms; co-purchase indexer 3.6 s on 50k orders, no row locks [verified: docs/performance.md, learnings-log T15].

## Hotspots
The repo has 23 commits, all on 2026-11-23 and all of the form "recommendations-foundation Tn: ...", so file-level churn is shallow [verified: git log]. Most-touched test files (3 commits each): `tests/Unit/Type/RuleBased/RuleBasedTypeTest.php`, `tests/Unit/Core/Validation/SetupConfigValidatorTest.php`, `tests/Integration/Core/SetupConfigValidationTest.php`, `tests/Integration/Type/RecentlyViewed/RecentlyViewedStorefrontTest.php` [verified: git log --name-only]. Other likely churn points [inferred]: `tests/Integration/IntegrationTestCase.php`, `tests/ci/seed.php` plus `tests/ci/seed/*`, `tests/perf/measure.php` (621 lines) and `seed-catalogue.php` (791), `tests/js/shopware-stub.mjs`, `CLAUDE.md`. Most recent activity: T15/T15b perf and cart-path tests (`PriceRuleScopeTest`, `ResolveManyParityTest`).

## Risks
- Silent skips: without exported seed variables integration tests skip and the run still looks green; learnings-log T10 notes this. CI exports them, local runs may not [verified].
- Order dependence and memoizing services: random-order flakes occurred (`EffectiveAssignmentTest`, `RecentlyViewedStorefrontTest::testLoginMergesTheGuestList...`); T14 round 2 said not fixed, the brief reports random-order green on 2026-11-23, so presumably fixed later [verified: learnings-log lines 119, 136, 141; resolution [inferred]].
- Shared dev shop: parallel integration runs corrupt UNIQUE placement settings; compiled container of the non-debug test kernel is not rebuilt by `cache:clear` [verified: CLAUDE.md].
- Second kernel cache dir (`..._mn_recommendations_regression`) is removed by the test; an aborted run could leave a stale container [inferred].
- Floating CI references: `shopware/github-actions/setup-extension@main` and `trunk` (allowed to fail) [verified: tests.yml]. `allow-insecure-versions: true` for old Shopware, acceptable for throwaway shops.
- The release zip excludes `tests`, `examples`, `docs/system`, but untested per learnings-log T13 ("release zip excludes untested"; the release job is not run locally, CLAUDE.md) [verified].
- Admin override check lists only 4 components; any new `Component.override` must be added to `tests/ci/admin-overrides.json` by hand [inferred].
- Perf results rely on a shop with 584 rules (576 stray "Tiered promotion" rules), which inflates cause 1; numbers are not portable [verified: docs/performance.md]. Perf harness is destructive and must never run in a live shop; OpenSearch not covered [verified: tests/perf/README.md].
- **The example plugin's version constraint** must include the plugin's current 0.x minor (a caret on 0.x excludes the next minor): it includes `^0.5` since 0.5.0 [verified].
- **FEAT-0004 checks:** `tests/browser/tracking-check.mjs` (Playwright in tier-app: storefront, designer, admin incl. a viewer-only and a no-privilege user; creates and removes its own data) and `tests/perf/measure.php` modes `pages` (R22 cases `pdp-tracking`, `order-tracking`, `track-beacon`) and `statistics`; perf seed `seed-statistics`/`remove-statistics`. The integration test kernel in tier-app runs `APP_ENV=dev` (delete `var/cache/dev_*/Shopware_Core_KernelDevContainer.php*` after service changes) [verified 2026-11-25].
- Integration job installs only to Shopware 6.7.14.0 minimum; unit job "lowest" runs PHP 8.2 only, there is no integration run on PHP 8.3/8.4 [inferred from tests.yml].
- One core deprecation appears in the integration run (source not identified) [from brief; not verified in files].
- Dead code: none found; no TODO/FIXME in tests (grep) [verified].

## Open questions
- Which core deprecation shows in the integration run, and should `failOnDeprecation` be enabled?
- Are the T14 round-2 gaps (R6 "deleted", R24 fixture extensions) closed? Check FirstReleaseSetupsTest and fixtures.
- Should CI fail when integration env vars are missing instead of skipping?
- Should coverage be measured (pcov) in CI?

## Learnings (from knowledge/)
- LRN-0016: delete `var/cache/{dev,prod}_*/twig` and the prod kernel container after template/service changes.
- LRN-0023: golden-HTML fingerprint, failing CI leg, raw-byte proof.
- LRN-0027: size tests by acceptance criterion and risk.
