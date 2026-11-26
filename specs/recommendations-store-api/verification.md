# Verification: Recommendations in the Store API (FEAT-0008, T9)

Run on 2026-11-26 in the dockware test shop `tier-app` (Shopware 6.7.16, PHP 8.2, Node 22 in the container, `APP_ENV=dev`), plugin at HEAD `ea877fa` (T1–T8) plus T9's working-tree files (`tests/browser/store-api-admin-check.mjs`, `tests/browser/README.md`, `CLAUDE.md`, this file). `src`, `tests`, `docs` and `examples` were synced into `custom/plugins/MnRecommendations`; the test kernel's compiled container and Twig were deleted, then `plugin:refresh` (the shop listed 0.3.0 before), `plugin:update MnRecommendations` (now 0.5.0) and `cache:clear`. The administration assets were current (no administration source changed since 0.4.0, built bundle manifest equal to the installed one), so no build was needed. The example plugin was installed for the suites and the first admin check run, and uninstalled and removed afterwards.

Evidence directory (screenshots, `results.json`, the admin check's `run.log`, the three integration logs):
`/private/tmp/claude-502/-Users-M-Naczenski-Documents-shopware/25e53108-9287-4138-a5d5-7a77ef94f261/scratchpad/shots/feat8-acceptance/` (below: `shots/…`).

## Suites

| Suite | Command (CLAUDE.md) | Result |
|---|---|---|
| Unit | `phpunit --testsuite unit` | **487 OK** (1,860 assertions) |
| Integration, default order | seed (`tests/ci/seed.php`), `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`, example plugin installed | **266 OK**, 1 skipped (the opt-in timing case of `BoxSettingsQueryCountTest`), 1 core deprecation (`LandingPageTranslationEntity::$landingPageVersionId`, Shopware's own) [`shots/mn-t9-int-default.log`]. Run twice, both OK. |
| Integration, random order | same, after `cache:clear`, `--order-by=random` | **266 OK** with seed 1795687246 and with seed 1795687365 [`shots/mn-t9-int-random-*.log`] |
| Example placement suites | in the runs above | `ExamplePlacementStoreApiTest` (1 test, 11 assertions), `ExamplePlacementTrackingTest` (1/2), `ExamplePlacementBoxSettingsTest` (1/25): **ran, not skipped**, OK |
| Golden HTML | `BoxBaselineTest` in the runs above, baselines required | **8 OK**, 0 skipped |
| Guide check | `GuideExamplesTest` | **20 examples run, 20 `mn-example` markers**, OK |
| JS | `node --test tests/js/*.test.mjs` | **106 pass** |
| PHPStan level 8 | wrapper config including `phpstan.neon.dist` with its own `tmpDir` | **no errors** |
| Admin override check | `tests/ci/check-admin-overrides.php` | **5 components, 0 problems** |
| Admin check (R15) | `tests/browser/store-api-admin-check.mjs run` | Final version (after review round 1): **13 of 13 checks pass, 3 informational** (example plugin removed, 4 placement cards; `shots/results.json` with `checks` and `info`, `shots/run.log`). The 13 are the 11 R15 and Store API checks plus "placement rows of other sales channels unchanged after the restore" and "agent user's locale restored". An earlier version of the script (11 checks; the informational entries then counted as passes) also passed with the example plugin installed (5 placement cards, the example's `exampleCheckoutFinish` included) |

**Known flake** (`AutoRecentlyViewedPageTest` failing when first in a random-order process right after `cache:clear`): did not recur. Both random-order runs followed a `cache:clear`; two extra runs of only that suite in random order right after `cache:clear` passed too.

## Raw-byte proof (R21)

The 0.4.0 release commit is `5cd59d7` ("recommendation-tracking T12: … version 0.4.0"). `git diff 5cd59d7..HEAD` and `git diff e45b435..HEAD` (the last commit before FEAT-0008 code) are **empty (0 bytes)** for `src/Resources/views`, `src/Resources/app/storefront`, `src/Controller/Storefront` and `src/Resources/snippet` (the storefront snippet files `mn-recommendations{,-cookie}.{en-GB,de-DE}.json`): 24 tracked files, the working tree clean for them. `BoxBaselineTest` passes with the baselines required (above).

Pre-existing test files changed by FEAT-0008 only add cases or follow constructor wiring; no storefront assertion was removed or changed: `FoundationTest` (two foreign keys of the new table added to the list), `RecentlyViewedStorefrontTest` (the purge test also asserts the Store API sessions, renamed), unit tests `RecommendationsCmsElementResolverTest`, `TablesTest`, `PurgeRecentlyViewedTaskHandlerTest`, `RecentlyViewedTypeTest` (constructor arguments; the purge test renamed). That is the LRN-0037 ownership the plan gave T1.

## Acceptance criteria

| AC | Test(s) | Result 2026-11-26 |
|---|---|---|
| R1 | `StoreApi/SetupRouteTest::testR1TheRouteEqualsThePipelineCallOfTheElementForACustomerWithGroupPricesAndACart` (parity with the element's pipeline call, group prices, cart product and P's variants excluded), `::testR1ARecentlyViewedSetupWithoutAProductAnswers200` | pass |
| R2 | `StoreApi/PlacementRouteTest::testR2TheCartPlacementFollowsTheSettingsOfTheSalesChannelAndTheCart` (headless A on, B off); `StoreApi/ExamplePlacementStoreApiTest::testTheExamplePlacementIsReachable` (example plugin installed, not skipped); admin check "Store API after" (a cart placement set in the administration is followed) | pass |
| R3 | `StoreApi/AssignedRouteTest::testOnlySetupsWithProductsInAssignmentOrderWithTheElementPresentation`, `::testSeveralSetupsKeepTheAssignmentOrder` | pass |
| R4 | `StoreApi/CmsElementTest::testProductPageCarriesAssignedSetupsAsTabsAndDefersRecentlyViewed`, `::testFixedElementOnACategoryCarriesItsProducts` | pass |
| R5 | `SetupRouteTest::testR5ProductsHaveTheKeysOfTheStoreApiProductListAndNoHtml`, `CmsElementTest::testItemsCarryStoreApiProductsAndNoSetupEntityFields` | pass |
| R6 | `PlacementRouteTest::testR6GermanHeadingCompactBoxesWithoutPriceAndTheCountingFlag`; admin check "Store API after" (German heading with `sw-language-id`, compact without price, `countingEnabled`) | pass |
| R7 | `SetupRouteTest::testR7ErrorsAndEmptyResults`, `PlacementRouteTest::testR7ErrorsAndEmptyResults`, `AssignedRouteTest::testErrors`, `RecentlyViewedRouteTest::testErrorCases` (uppercase and malformed ids, every status below 500) | pass |
| R8 | `StoreApi/RecentlyViewedRouteTest::testTwentyNewestWithoutOldOfflineAndCurrentProductsAndEmptyAfterClear` | pass |
| R9 | `StoreApi/RecentlyViewedLoginTest::testGuestViewsMergeIntoTheCustomersListOnEveryTokenAndInTheStorefront` (+ the login and guest-account cases) | pass. The storefront half reads through `RecommendationService` with the consent cookie, not a full storefront page request (architecture.md, Changes during build, T3) |
| R10 | `StoreApi/ConsentTest::testGuestWithoutStatementWithConsentAndAfterWithdrawal`, `::testCustomerWithdrawalDeletesTheStoredListAndStatisticsConsentLinksTheCustomer`; `ApiAttributionTest::testRecentlyViewedConsentAloneKeepsAttributionToTheSameVisit` | pass |
| R11 | `StoreApi/EventsReportTest::testReportsCountInTheChannelWithCountingOnAndNotInTheOneWithCountingOff`; admin check "Store API report counted in the statistics of the headless channel" (1 impression, 1 click after switching counting on in the administration) | pass |
| R12 | T9 read `docs/store-api.md`, section "Counting: impressions, clicks, add to cart", against FEAT-0004 R1–R3: impression (half of the box area visible for 1 s without interruption, once per page view, slider once, only shown tabs, nothing for an empty result), click (click or keyboard activation leading to the product page, per setup and placement), add to cart (one per add, independent of quantity) are worded as in FEAT-0004. The guide adds what a headless frontend needs (the tall-recommendation rule the storefront tracker applies, product ids, a route change in a single-page app is a new page view). The counting flag: `countingEnabled` asserted in the R6 test (on and off) and in the guide's result examples (checked by `GuideExamplesTest`) | pass |
| R13 | `StoreApi/ApiAttributionTest` (10 cases: 23 h same token, 25 h without consent, new token without consent, 6 and 8 days with consent, most recent wins, administration proxy, counting off, recently-viewed consent only; the order origin endpoint returns the line) | pass. The administration's order detail view of a Store API order was not opened in a browser: the endpoint it reads is asserted, and the view itself is FEAT-0004's (checked in its T11) |
| R14 | `EventsReportTest::testACrawlerUserAgentIsNotCounted`, `::testInvalidAndOversizedReportsAreDroppedWith204`, `::testAReportOverTheFloodWindowOfTheTokenIsDroppedWhole`; unit `ReportParserTest` | pass (malformed `application/json` gets core's 400, documented; architecture.md, Changes during build, T4) |
| R15 | `tests/browser/store-api-admin-check.mjs`: placements tab rows of the headless channel in every placement card with setup select, active switch and box settings (EN, DE); setup, active and compact-without-price chosen in the UI and saved (read back via the Admin API); counting switched on for the headless channel only on the plugin configuration (EN), shown on (DE); the Store API follows both; a viewer-only user (created and deleted by the check) sees the rows read only with the saved setup, Save disabled, the box settings modal without Apply (EN, DE) | **pass** (13 of 13 checks, 3 informational). Screenshots: `shots/admin-{en,de}-placements-headless-row.png`, `admin-en-box-settings-modal.png`, `admin-en-placements-saved.png`, `admin-{en,de}-plugin-config-headless.png`, `admin-viewer-{en,de}-*.png` |
| R16 | `StoreApi/OpenApiSchemaTest::testEveryRouteIsInTheGeneratedStoreApiReferenceAndTheRouter`; the same test asserts every route name and path is listed in `docs/compatibility.md` | pass |
| R17 | `tests/perf/measure.php pages` (T6, 2026-11-26, docs/performance.md "FEAT-0008"): cart placement +78.7 / +81.1 ms, setup +18.7 / +20.0, assigned +17.0 / +17.8 (≤ +100); order +3.9 / +1.2 (≤ +10); report +3.5 / +3.7 over counting off (≤ +10, owner's delta limit) | pass (not re-run in T9: T9 changed no code) |
| R18 | `PlacementRouteTest::testR18TwoShoppersInSequenceGetTheirOwnResultsAndNothingIsCached`, `::testR18TwoGuestsInSequenceGetTheirOwnHistory`; `CmsElementTest` (shopper-specific items `deferred`), `AssignedRouteTest::testShopperSpecificSetupsAreResolvedForTheShopper` | pass |
| R19 | `docs/store-api.md` has a section with requests and response examples for setup, placement, assigned, element, display, recently viewed, consent, counting, attribution, errors, caching (T7; every example run by `GuideExamplesTest`) | pass |
| R20 | unit `StoreApi/GuideComparatorTest` (8 cases: renamed field fails, agreement passes, …); `StoreApi/GuideExamplesTest` (20/20). The deliberate renames on a guide copy (response `heading→title`, request `type→eventType`, `pageType→page`) failed as intended in T8 (commit `ea877fa`) | pass |
| R21 | Raw-byte proof above; the existing suites pass in default and random order; `BoxBaselineTest` with the baselines required | pass |

## Not checked, and why

- **R13, the order detail view in a browser** for a Store API order: covered through the endpoint the view reads; the view is unchanged FEAT-0004 code.
- **R15, the plugin configuration for the viewer-only user**: the viewer role (`mn_recommendation_setup.viewer`) doesn't open an extension's configuration page (`shots/admin-viewer-{en,de}-plugin-config.png`). This is the same for storefront channels and for every extension (core's privileges), not a headless gap.
- **R17** was not re-measured in T9 (no code change after T6; the run needs prod mode and the perf seed).
- **Safari/Firefox**: none of FEAT-0008's checks use a storefront browser; the administration check runs in Chromium only.

## Findings for the orchestrator

1. **No administration gap for headless channels** (R15): the placements tab, box settings modal and the counting switch work for a headless channel exactly as for storefronts, in English and German, and read only for a viewer. No follow-up task for R15.
2. **[follow-up candidate, not headless-specific] A deleted setup can block the placements tab's Save.** Deleting a setup sets `setup_id` of its placement rows to null (`SetNullOnDelete`) but leaves them `active`. The tab then shows "Select a setup to activate this placement." on that row and refuses to save any change, in any sales channel, until the merchant fixes that row. In tier-app one such row (`autoRecentlyViewed` / *Storefront*, id `01a21745839b7371a1540c96df3bedb0`, created 2026-11-26 09:52 UTC, before T9's slot) blocked the admin check's first runs. The check now keeps such rows aside and restores them exactly; the row is still in the shop, untouched. Its origin is most likely an interrupted earlier test run: `CrossCuttingTestCase::restorePlacementSettings()` writes exactly this state (active, setup null) when a kept row's setup no longer exists. Fix candidates: (a) deleting a setup switches its placement rows off, or the tab validates only changed rows; (b) in the tests, `CrossCuttingTestCase::restorePlacementSettings()` (and `AutoRecentlyViewedPageTest::restoreSettings()`, which restores the setup id as it was) restores a kept row whose setup no longer exists with `active = false`, or skips it, so an interrupted run can't leave this state behind.
3. **docs/system corrections** (architecture.md, Open question 10, for /build; the files are under `docs/system/modules/`):
   - `modules/core.md`: "the DAL entities and the one migration": `src/Migration/` has 7 migrations; version 0.4.0 → 0.5.0.
   - `modules/storefront.md` and `overview.md`: say that the CMS element's data also goes into Store API CMS responses (`items`, `mode`; shopper-specific items `deferred`). **Correction of the [inferred] risk**: T5 found that in 0.4.0 the Store API element data was **empty, not leaking**: `RecommendationResult` isn't a `Struct`, Shopware's `StructNormalizer` encoded it as `[]`, so the 0.4.0 fields `productId`, `parentProductId`, `requiresCookie` carried no products and fixed setups didn't work headless either. 0.5.0 removes those fields (CHANGELOG).
   - `capabilities.md`: "Store API (headless)" is listed as not built and "statistics are counted only in the storefront"; both are outdated (Store API routes, Store API reports and Store API order attribution in 0.5.0). Test counts 452/201/106 → 487/266/106.
   - `modules/tests-ci.md`: old counts (387/162/57, layout 33/31 classes) → 487 unit, 266 integration, 106 JS (2026-11-26); new suites `tests/Integration/StoreApi/`, `tests/Unit/StoreApi/`, `tests/Support/StoreApiGuide/`; the guide check needs `docs/` synced; the admin check `tests/browser/store-api-admin-check.mjs`.
   - `modules/administration.md`: the placements tab lists every sales channel type (headless included), and the whole tab refuses to save while any row is active without a setup (finding 2); JS count 57 → 106.

## Shop state after the run

- MnRecommendations 0.5.0 installed and active; MnRecommendationsExample uninstalled and its directory removed; compiled test container and Twig deleted, `cache:clear`. Storefront and administration answer 200.
- The agent user's interface language is en-GB. Before review round 1 the check didn't restore it (it read the locale from `attributes`, which `/api/_info/me` doesn't have); every run set en-GB last, so the agent ended on en-GB, and the value before T9 wasn't recorded. The fixed check restores it and asserts that (`agent user's locale restored`). `tests/browser/tracking-check.mjs` (FEAT-0004, not T9's file) has the same read and also never restored the locale.
- The admin check left nothing: no `MN-API-CHECK` channel, products, setup, users or roles; no counting override (only the global `trackingEnabled = false`, unchanged); the one pre-existing placement row (finding 2) restored as it was.
- `examples/` is now also present in the plugin directory in the shop (PHPStan reads `examples/MnRecommendationsExample/src`).
