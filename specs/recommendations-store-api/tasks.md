# Tasks: Recommendations in the Store API (FEAT-0008)

Target version: 0.5.0. Test shop: dockware `tier-app` (Shopware 6.7.16, `APP_ENV=dev`), plugin in `custom/plugins/MnRecommendations`. Commands are in CLAUDE.md. Design and conventions are in [architecture.md](architecture.md).

**Shop slot (LRN-0003).** Tasks in the same wave may write code in parallel. In `tier-app`, though, only one task at a time may use the shop for:
- integration runs;
- the perf run;
- administration builds;
- the admin and browser checks.

After a service change, delete `var/cache/{dev,prod}_*/Shopware_Core_Kernel{Dev,Prod}Container.php*`. After a template change, delete `var/cache/{dev,prod}_*/twig` (LRN-0016).

**Test rules.**
- Every route test has a case with uppercase ids (LRN-0001).
- Tests are sized per AC and risk, on one layer (LRN-0027), and each noun of an AC gets its own case (LRN-0014).
- Store API suites use `StoreApiTestTrait`: a throwaway headless channel and their own customers, with cleanup in `finally`.

| ID | Title | Depends on | Requirements | Status |
|---|---|---|---|---|
| T1 | Foundation: conventions, structs, presenter, session table and store, exception, OpenAPI fragment, test trait, purge | – | R1–R10, R12–R16 (shared parts) | done |
| T2 | Setup and placement routes | T1 | R1, R2, R5, R6, R7, R12, R15, R18 | done |
| T3 | Recently viewed and consent through the Store API | T1 | R7, R8, R9, R10, R13 (login transfer), R21 | done |
| T4 | Statistics reports and Store API order attribution | T1 | R10 (attribution part), R11, R13, R14, R15, R21 | done |
| T5 | Assigned-setups route and the element in Store API CMS responses | T1 | R3, R4, R5, R6, R7, R18, R21 | done |
| T6 | Performance: Store API cases (R17) | T2, T3, T4, T5 | R17 | done |
| T7 | Developer guide, public contract docs, OpenAPI descriptions, version 0.5.0 | T2, T3, T4, T5 | R12, R16, R19 (also docs for R1–R14) | done |
| T8 | Guide check and OpenAPI test | T7 | R16, R20 | done |
| T9 | Acceptance: full suites, baselines, raw-byte proof, admin check (R15), verification | T6, T8 | all ACs, mainly R15, R21 | todo |

**Graph (waves):**
- **Wave 1:** T1.
- **Wave 2:** T2, T3, T4 and T5 write code in parallel. They own no files in common, and their shop runs take the slot one at a time.
- **Wave 3:**
  - T6 needs the shop to itself, in prod mode with the perf seed.
  - T7 starts at the same time. Documents need no shop. Capturing example responses needs the shop in dev mode, so it happens before or after T6's run, never during it.
  - T6 is the performance measurement LRN-0013 asks for: it runs as soon as every route exists, before the guide check and acceptance. If a case misses its limit, T6 stops and reports, and the plan gets a T6b before T9.
- **Wave 4:** T8, after T7.
- **Wave 5:** T9, which needs the shop to itself.

**Cross-task conventions** (LRN-0012; details in architecture.md, "Cross-task conventions"):

| Convention | Owner | Verified by |
|---|---|---|
| Route paths and names, apiAliases and response field names, error codes, consent parameter (`recentlyViewed`, `statistics`), report event fields | T1 (`StoreApiConventions`, structs, exception, OpenAPI fragment) | T8 |
| Guide example markers | T7 | T8 |
| Tests that list tables or call the purge handler (LRN-0037) | T1 | T9 |
| Final OpenAPI descriptions | T7 | T8 |

No task in waves 2 to 4 edits a T1 file. A task that needs a convention changed reports it, and T7 makes the change. T7 is sequential to every code task.

---

## T1: Foundation: conventions, structs, presenter, session table and store, exception, OpenAPI fragment, test trait, purge
- **Goal:** build everything the route tasks share, so T2 to T5 can work in parallel without touching common files.
- **Owns files:**
  - `src/StoreApi/StoreApiConventions.php` (`@internal`): every route path and name, apiAlias and field name, error code, consent key, report type name and limit (flood: 300 events per token per 10 minutes; `sourceProductIds` at most 10), all from architecture.md "APIs and interfaces" and sections 5 and 7.
  - `src/StoreApi/StoreApiScope.php`: `isStoreApiRequest(?Request)`. The route scope contains `store-api` and the context source isn't `AdminSalesChannelApiSource`.
  - `src/StoreApi/RecommendationsStoreApiException.php`: the codes `MN_RECOMMENDATIONS__INVALID_ID`, `__INVALID_PARAMETER`, `__PLACEMENT_NOT_FOUND`, `__PRODUCT_NOT_FOUND`, with their HTTP statuses.
  - `src/StoreApi/Struct/RecommendationStruct.php`, `AssignedRecommendationsStruct.php`, `RecentlyViewedStruct.php`, `ConsentStruct.php`, `ElementStruct.php`, `ElementItemStruct.php`, with the apiAliases and fields from the architecture. `products` is always a `ProductCollection`.
  - `src/StoreApi/ResultPresenter.php`: `RecommendationResult` to `RecommendationStruct` (heading, box settings, `countingEnabled` from `TrackingSwitch`, products).
  - `src/StoreApi/Session/ApiSession.php`, `src/StoreApi/Session/ApiSessionStore.php`:
    - SHA-256 token hash;
    - `load`, `setConsent`, `saveGuestList`, `addOrigins`, `countReport`, `transfer`, `originsForCustomer`, `purge`;
    - a clock;
    - reads that tolerate a missing table (`TableNotFoundException`), writes that log and drop.
  - `src/Migration/Migration1795480000StoreApiSession.php` (the DDL in architecture.md "Data model").
  - `src/MnRecommendations.php` (`TABLES` gets the table).
  - `src/Type/RecentlyViewed/PurgeRecentlyViewedTaskHandler.php`: also calls `ApiSessionStore::purge()` (30 days; 24 h for rows without consent).
  - `src/Resources/config/services/store-api.php`.
  - `src/Resources/config/config.xml`: one sentence in the EN and DE help text saying that counting covers Store API reports and orders.
  - `src/Resources/Schema/StoreApi/mn-recommendations.json`: OpenAPI 3 fragment with every route, parameter, response schema and error, with short descriptions.
  - `tests/Integration/StoreApi/StoreApiTestTrait.php`:
    - in-kernel Store API request helper (`sw-access-key`, `sw-context-token`, `sw-language-id`);
    - a throwaway headless sales channel, with an optional second language;
    - customer creation and login;
    - cart fill with variants (LRN-0034).
  - `tests/Unit/StoreApi/StoreApiScopeTest.php`, `tests/Integration/StoreApi/ApiSessionStoreTest.php`.
  - `tests/Integration/Foundation/FoundationTest.php`, `tests/Unit/Entity/TablesTest.php`, `tests/Unit/Type/RecentlyViewed/PurgeRecentlyViewedTaskHandlerTest.php`, `tests/Integration/Type/RecentlyViewed/RecentlyViewedStorefrontTest.php`. These are owned only for the new table and the purge side effect (LRN-0037).
- **Depends on:** –
- **Requirements:** the shared parts of R1–R10 and R12–R16: structs (R5), presenter (R6, R12), errors (R7), session (R8–R10, R13, R14), help text (R15), schema (R16).
- **Done when:**
  - In tier-app, `plugin:update MnRecommendations` creates the table: `SHOW CREATE TABLE` shows the FKs to `sales_channel` and `customer` with CASCADE, and no token column.
  - `FoundationTest` and `TablesTest` list the table.
  - `ApiSessionStoreTest` passes, with one case each for:
    - the raw token never appears in the table;
    - consent transitions, including withdrawing statistics, which unlinks `customer_id`;
    - at most 10 origins, newest per product;
    - the flood window, at the limit and over it;
    - the transfer moves consent and origins and empties the guest list;
    - the purge (31 days; 25 h without consent; 23 h kept);
    - a missing table means an empty session.
  - `PurgeRecentlyViewedTaskHandlerTest` and `RecentlyViewedStorefrontTest` pass.
  - The generated `/store-api/_info/openapi3.json` in tier-app contains the plugin's paths (smoke check, curl with the headless channel's access key).
  - PHPStan and the unit suite pass.
  - The structs serialize through `StructEncoder` with their apiAlias. One case in `ApiSessionStoreTest` or a small unit test, no more.

## T2: Setup and placement routes
- **Goal:** recommendations per setup and per placement through the Store API, with the product data of a Store API product list and the merchant's display settings.
- **Owns files:**
  - `src/Controller/StoreApi/SetupRecommendationRoute.php` (`store-api.mn-recommendations.setup`)
  - `src/Controller/StoreApi/PlacementRecommendationRoute.php` (`store-api.mn-recommendations.placement`)
  - `src/Resources/config/services/store-api-recommendations.php`
  - `tests/Integration/StoreApi/SetupRouteTest.php`, `tests/Integration/StoreApi/PlacementRouteTest.php`, `tests/Integration/StoreApi/ExamplePlacementStoreApiTest.php` (skips without the example plugin)
- **Depends on:** T1
- **Requirements:** R1, R2, R5, R6, R7 (setup and placement), R12 (counting flag), R15 (headless channel follows the placement settings), R18
- **Done when:** tests pass in tier-app, each in a throwaway headless channel:
  - **R1**: parity with the pipeline call the element makes, for a logged-in customer of a group with own prices and P's sibling in the cart. The same products in the same order, the group's price, no cart product, no variant of P. A `recentlyViewed` setup without a product gives 200.
  - **R2**: `cart` is on in channel A with 2 cart products and off in channel B: S's products and the box settings in A, empty in B. The empty cart case is covered. The example placement is reachable.
  - **R5**: product keys equal those of `/store-api/product` for the same product and `includes`; no HTML.
  - **R6**: German heading with `sw-language-id`; a compact placement without price; `countingEnabled` both on and off.
  - **R7**: unknown setup gives 200 and empty; malformed and uppercase ids; unknown placement gives 404 with its code; an offline `productId` gives empty; every status is below 500.
  - **R18**: two shoppers in sequence get their own results; `Cache-Control` contains `no-store` and `private`.
  - PHPStan and the unit suite pass. No file outside the owned list changes.

## T3: Recently viewed and consent through the Store API
- **Goal:** consent is stated through the API, recently viewed can be recorded, read and cleared per context token or customer, and the guest history merges on Store API login. The storefront's cookie behaviour stays exactly as it is.
- **Owns files:**
  - `src/Controller/StoreApi/ConsentRoute.php` (`store-api.mn-recommendations.consent`, `.consent.update`)
  - `src/Controller/StoreApi/RecentlyViewedRoute.php` (`.recently-viewed`, `.recently-viewed.record`, `.recently-viewed.clear`)
  - `src/StoreApi/RecentlyViewed/ApiRecentlyViewedHistory.php`, `src/StoreApi/RecentlyViewed/RecentlyViewedProductLoader.php` (reuses `ProductFilter`)
  - `src/StoreApi/Session/ApiLoginSubscriber.php`
  - `src/Type/RecentlyViewed/RecentlyViewedType.php`: Store API branch through `StoreApiScope`.
  - `src/Type/RecentlyViewed/RecentlyViewedHistory.php`: additive `mergeListIntoCustomer()`. `mergeGuestHistory()` delegates to it.
  - `src/Resources/config/services/store-api-recently-viewed.php`, and `src/Resources/config/services/recently-viewed.php` if `RecentlyViewedType`'s arguments change.
  - `tests/Integration/StoreApi/ConsentTest.php`, `tests/Integration/StoreApi/RecentlyViewedRouteTest.php`, `tests/Integration/StoreApi/RecentlyViewedLoginTest.php`
  - `tests/Unit/Type/RecentlyViewed/RecentlyViewedTypeTest.php` and `RecentlyViewedHistoryTest.php`, only where the constructor or the merge refactor needs it.
- **Depends on:** T1
- **Requirements:** R7 (recently-viewed routes), R8, R9, R10, R13 (consent and login transfer used by attribution), R21
- **Done when:**
  - **R8**: 22 views, one product offline, one view 31 days old, read for Q: at most 20, newest first, without the offline product, the old view and Q. Empty after clear. Parity with a storefront `recentlyViewed` setup for the same ids.
  - **R9**: guest with 3 views and consent, C with 2 views on token B: after a Store API login all 5 appear on the new token, on token B and in an in-kernel storefront request as C with the consent cookie.
  - **R10**:
    - Without a statement, recording stores nothing and reading is empty.
    - With consent, views are recorded.
    - Withdrawal deletes the guest list and the customer's list in the same request.
    - A login carries consent and origins over, and sets `customer_id` only with statistics consent.
  - The call sites wired and listed in the commit message (LRN-0012): the type branch, `setConsent` with the logged-in customer id, `ApiLoginSubscriber` → `transfer()`.
  - `RecentlyViewedStorefrontTest`, `AutoRecentlyViewedPageTest` and `BoxBaselineTest` (with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`) pass unchanged.
  - PHPStan and the unit suite pass.

## T4: Statistics reports and Store API order attribution
- **Goal:** headless frontends report impressions, clicks and add to cart into the same daily totals, and Store API orders are attributed by the FEAT-0004 rules, with the session record in place of the origin cookie.
- **Owns files:**
  - `src/Controller/StoreApi/EventsReportRoute.php` (`store-api.mn-recommendations.events`, always 204)
  - `src/StoreApi/Statistics/ReportParser.php` (report body to `BeaconEvent`s plus origins; limits from `TrackingConventions` and `StoreApiConventions`)
  - `src/Tracking/OrderAttribution.php`: `attributeEntries()`; `attribute()` delegates to it, no behaviour change.
  - `src/Tracking/OrderAttributionSubscriber.php`: Store API branch through `StoreApiScope`, with the token's origins plus `originsForCustomer()` when there is consent.
  - `src/Resources/config/services/store-api-statistics.php`, `src/Resources/config/services/tracking-attribution.php`
  - `tests/Unit/StoreApi/ReportParserTest.php`, `tests/Integration/StoreApi/EventsReportTest.php`, `tests/Integration/StoreApi/ApiAttributionTest.php`
- **Depends on:** T1. It sets consent through `ApiSessionStore` and the login transfer through `transfer()`, so it doesn't wait for T3.
- **Requirements:** R10 (consent for recently viewed only keeps attribution same-visit), R11, R13, R14, R15 (counting per headless channel), R21
- **Done when:**
  - **R11**: counting on in A and off in B. 3 impressions, 2 clicks and 1 add to cart for S in `cart` appear in `StatisticsReader` for A, nothing for B, and every response is 204.
  - **R14**:
    - A crawler user agent: nothing counted.
    - Malformed body, 51 events, more than 16 KB, over the flood window: dropped, 204.
    - `ReportParserTest` covers `pageType` only for the element, `productId` required for click and add to cart, and uppercase ids.
  - **R13**: the full AC table of the architecture:
    - Store API order of P's variant, same token, 23 h: attributed;
    - 25 h without consent: not attributed;
    - new token without consent: not attributed;
    - new token of the same customer with consent, 6 days: attributed; 8 days: not;
    - S then T: T;
    - administration proxy order: none;
    - counting off: none;
    - recently-viewed consent only: same-visit only;
    - the order origin endpoint returns the line.
  - The call sites are listed (LRN-0012): report → `addOrigins()` and `countReport()`; subscriber → `attributeEntries()`.
  - `OrderAttributionTest`, `TrackingEndpointTest` and `ExamplePlacementTrackingTest` pass unchanged.
  - PHPStan and the unit suite pass.

## T5: Assigned-setups route and the element in Store API CMS responses
- **Goal:** a product's assigned setups with their recommendations and the merchant's presentation, and the Shopping Experiences element's full data in Store API CMS responses, with shopper-specific setups `deferred`.
- **Owns files:**
  - `src/Controller/StoreApi/AssignedRecommendationsRoute.php` (`store-api.mn-recommendations.assigned`)
  - `src/StoreApi/ProductLayoutElementLookup.php`: the first `assigned` element in the product's effective layout, with `slotConfig` overrides and language fallback.
  - `src/Cms/RecommendationsCmsElementResolver.php`: Store API branch. `item()`'s decisions are shared with the storefront branch, and the storefront output is unchanged.
  - `src/Resources/config/services/store-api-assigned.php`, and `src/Resources/config/services/storefront.php` if the resolver's arguments change.
  - `tests/Integration/StoreApi/AssignedRouteTest.php`, `tests/Integration/StoreApi/CmsElementTest.php`
  - `tests/Unit/Cms/RecommendationsCmsElementResolverTest.php`, only where the constructor changes.
- **Depends on:** T1
- **Requirements:** R3, R4, R5 (element items), R6 (presentation and element box settings), R7 (assigned route), R18 (`deferred`), R21
- **Done when:**
  - **R3**: X without products and Y through the category, `assigned` with tabs in the layout: only Y, in order, `presentation: tabs`. A layout without the element gives `stacked` and null.
  - **R4**:
    - Product detail through the Store API with an `assigned`, tabs element: items with products and `presentation: tabs`.
    - A `recentlyViewed` setup in the same element is `deferred`, without products.
    - A `fixed` element on a category (CMS route) has its products.
  - **R5**: element products have exactly the Store API product fields, and there are no setup entity fields in the response. This resolves the [inferred] leak in architecture.md, Risk 6: T5 states what it found.
  - **R7**: unknown, inactive and invisible product gives 404 with the code; malformed and uppercase ids.
  - `ElementTabsTest`, `CachedPageTest`, `ElementBoxSettingsTest` and `BoxBaselineTest` (with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`) pass unchanged.
  - PHPStan and the unit suite pass.

## T6: Performance: Store API cases (R17)
- **Goal:** measure R17 on realistic data before the guide check and acceptance (LRN-0013).
- **Owns files:**
  - `tests/perf/measure.php`: new cases in mode `pages`, using the existing `send` mechanism:
    - `api-cart-placement`: logged-in customer, 10 cart products, `ruleBased` with `priceRange`, placement off and on;
    - `api-setup`;
    - `api-assigned`;
    - `api-order`: Store API order with 10 session origins and consent, counting off and on;
    - `api-events`: a report of 10 clicks, counting off and on (delta, owner decision 2026-11-26).
  - `tests/perf/seed-catalogue.php`: only if the cases need a headless channel or other seed data. In that case `remove` deletes its session rows too (LRN-0037).
  - `tests/perf/README.md`, `docs/performance.md` (new section "FEAT-0008").
- **Depends on:** T2, T3, T4, T5
- **Requirements:** R17
- **Done when:**
  - The run uses an exclusive shop slot: `APP_ENV=prod`, HTTP cache off, the perf seed (10,000 products, 50,000 orders), OPcache checked from an FPM request and the FPM master restarted if the cache is full (LRN-0009), N = 30 alternating rounds.
  - `docs/performance.md` records for every case the medians, the baselines and the deltas.
  - The limits hold, with a stated tolerance of 5 ms for the 10 ms limits:
    - `api-cart-placement`, `api-setup` and `api-assigned`: at most +100 ms;
    - `api-order`: at most +10 ms;
    - `api-events`: at most +10 ms over the same report with counting off (owner decision 2026-11-26).
  - If a case fails, T6 reports it with a profile (`--profile`) instead of tuning code it doesn't own, and the plan gets T6b.
  - The shop is back in dev mode afterwards.

## T7: Developer guide, public contract docs, OpenAPI descriptions, version 0.5.0
- **Goal:** the documentation a headless frontend developer needs (R19), the public contract (R16), and the release metadata.
- **Owns files:**
  - `docs/store-api.md` (new, English). One section per capability, as listed in architecture.md section 8:
    - setup, placement and assigned routes and the element;
    - display: headings, box parts, compact, tabs (including the "one remaining setup = plain slider" rule);
    - recently viewed;
    - consent: per token, sent again after logout;
    - counting rules, worded as in FEAT-0004 R1–R3 (R12);
    - attribution and token handling, including forwarding the user agent and the shopper's own token when rendering on a server;
    - errors;
    - caching advice.
    
    Every example uses the marker format of section 8. Example responses are captured from tier-app, in dev mode and outside T6's slot.
  - `src/Resources/Schema/StoreApi/mn-recommendations.json`: final descriptions. The structure comes from T1.
  - `docs/compatibility.md`:
    - the Store API routes, names, parameters, fields, apiAliases and error codes;
    - the Store API data of the element (`items`, `mode`);
    - the attribution sentence changed: Store API orders are attributed from Store API reports when counting is on;
    - the consent rules.
  - `docs/extending.md`: a short section with a link to the guide; events also fire for API calls.
  - `README.md`: the "No Store API" line replaced, a headless section, the uninstall note on the new table.
  - `CHANGELOG.md`: `## 0.5.0`, with the new public API named and the attribution behaviour change.
  - `composer.json`: version 0.5.0.
  - `examples/MnRecommendationsExample/composer.json`: constraint adds `^0.5` (LRN-0026).
  - `.github/workflows/tests.yml`: only if it pins a plugin version.
- **Depends on:** T2, T3, T4, T5. Behaviour must be final; T6 may run at the same time.
- **Requirements:** R12, R16 (documentation part), R19; documentation for R1–R14.
- **Done when:**
  - The guide has a section and at least one request and response example for each capability in the PRD goals, including consent, counting and attribution.
  - Every example uses the marker format, and every route of `StoreApiConventions` appears in the guide and in `docs/compatibility.md`.
  - `tests/Unit/Example/ExamplePluginTest.php` passes, and the snippet parity tests pass (`node --test tests/js/*.test.mjs`).
  - The OpenAPI fragment is valid JSON and has a description for every route and parameter.

## T8: Guide check and OpenAPI test
- **Goal:** an automated check that runs every example in the guide against the shop and fails when the guide and the API disagree (R20), and a check that the routes are in the generated Store API reference (R16).
- **Owns files:**
  - `tests/Support/StoreApiGuide/GuideParser.php`, `tests/Support/StoreApiGuide/GuideComparator.php` (rules in architecture.md section 8)
  - `tests/Unit/StoreApi/GuideComparatorTest.php`
  - `tests/Integration/StoreApi/GuideExamplesTest.php`: builds its own fixtures in a throwaway headless channel and runs each `mn-example`.
  - `tests/Integration/StoreApi/OpenApiSchemaTest.php`
  - `phpunit.xml.dist` and `composer.json` autoload-dev, only if `tests/Support` needs registering. Check `tests/bootstrap.php` first; the `...\Tests\` PSR-4 entry probably covers it already.
- **Depends on:** T7
- **Requirements:** R16, R20
- **Done when:**
  - `GuideComparatorTest`: a field renamed in the response but not in the guide fails; an extra field in a `mn_recommendations_*` object fails; agreement passes; extra product fields pass; a wrong error code fails.
  - `GuideExamplesTest` runs every example in the guide (the count is printed and equals the number of markers) and passes in tier-app.
  - `OpenApiSchemaTest` finds every route of `StoreApiConventions` with a description in `/store-api/_info/openapi3.json`.
  - A deliberately renamed field in a local copy of the guide makes `GuideExamplesTest` fail. Run once and reverted; recorded in the commit message.
  - PHPStan passes.

## T9: Acceptance: full suites, baselines, raw-byte proof, admin check (R15), verification
- **Goal:** prove every AC, R15 and R21 in particular, and write `verification.md`.
- **Owns files:**
  - `specs/recommendations-store-api/verification.md`
  - `tests/browser/store-api-admin-check.mjs`: Playwright in tier-app. It shows the placements tab with the headless channel (setup select, active switch, box settings) and the plugin configuration with the counting switch for the headless channel, in English and German, and as a viewer-only user if the owner allows it (architecture.md, Open question 7). It creates and removes its own data and refuses any host that isn't local.
  - `tests/browser/README.md`: a section for the new check.
  - `CLAUDE.md`: the commands table, adding the guide check and the Store API perf cases.
- **Depends on:** T6, T8 (and through them every other task)
- **Requirements:** all ACs; R15 and R21 are proved here.
- **Done when:**
  - Unit, integration (default and random order, example plugin installed, `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`), JS, PHPStan and the admin override check all pass.
  - Raw-byte proof: `src/Resources/views/**`, `src/Resources/app/storefront/**`, `src/Controller/Storefront/**` and the storefront snippet files are unchanged since 0.4.0 (diff empty), and `BoxBaselineTest` passes (R21).
  - The admin check passes, with screenshots in EN and DE (R15).
  - T9 reads the guide against FEAT-0004 R1–R3 (R12).
  - `verification.md` lists each AC with its test, result and date, plus anything not checked with the reason.
  - The docs/system corrections from architecture.md (Open question 10) are listed for /build.
  - If a gap is found in the administration for headless channels, it is reported as a follow-up task and not fixed here.

## Added to T9 during build (orchestrator)
- Run `ExamplePlacementStoreApiTest` and `ExamplePlacementTrackingTest` un-skipped with the example plugin installed in tier-app (remove it afterwards), proving the example placement part of R2.
- Note from T8's review: `AutoRecentlyViewedPageTest` failed twice when it ran first in a random-order process right after `cache:clear` and the seed, and passed on re-run with the same seed. Watch for it in the full random-order runs; report it if it recurs.
- Sync `src tests docs` (the guide check reads docs/).
