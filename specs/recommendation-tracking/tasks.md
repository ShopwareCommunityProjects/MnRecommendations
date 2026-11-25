# Tasks: Recommendation tracking (FEAT-0004)

Target version 0.4.0. Test shop: dockware `tier-app` (Shopware 6.7.16), plugin in `custom/plugins/MnRecommendations`. Commands are in CLAUDE.md.

**Shared-shop rule (LRN-0003):** tasks in one wave may write code in parallel, but every integration run, admin or storefront build, `theme:compile`, perf run and browser check in `tier-app` takes the shop slot **one task at a time**. After service changes, delete the test kernel's compiled container. After template changes, delete the Twig cache (LRN-0016). Every new endpoint test has an uppercase-id case (LRN-0001). Tests: one per AC and real risk, on one layer (LRN-0027).

| ID | Title | Depends on | Requirements | Status |
|---|---|---|---|---|
| T1 | Foundation: tables, privilege migration, conventions, setting and switch, shared fixtures | – | R4, R7, R12, R13, R20, R22, R24 | done |
| T2 | Counting endpoint, bot filter, daily writer, purge task | T1 | R6, R7, R8, R13, R21, R23 | done |
| T4 | Origin cookie (JS module) and the *Statistics* consent entry | T1 | R4, R8, R9, R10, R11, R24 | done |
| T5 | Order attribution on order placement | T1 | R4, R5, R9, R12, R23 | done |
| T6 | Statistics reader and Admin API (tables, series, setup summary, order origins, ACL) | T1 | R5, R12, R13, R14, R15, R16, R18, R19, R20 | done |
| T3 | Storefront tracker: impressions, clicks, add to cart, beacons, mount block | T1, T2, T4 | R1, R2, R3, R7, R21, R22, R23 | done |
| T7 | Admin: statistics tab (filters, tables, CSV, route, privilege mapping) | T6 | R14, R15, R17, R20 | done |
| T8 | Admin: statistics chart component | T6 | R16 | done |
| T9 | Admin: setup 30-day summary and order line origin | T6, T7 | R18, R19, R20 | done |
| T10 | Performance: R22 cases and statistics read timing | T3, T5, T6 | R22, R7 (volume) | done |
| T10b | Statistics read under 1 s: monthly totals and fewer queries (added 2026-11-25, owner) | T10 | R14–R16, R18, constraint "volume" | done |
| T11 | Acceptance: browser and admin checks, full suites, baselines | T2–T10b | all ACs | done |
| T12 | Public contract docs, README, CHANGELOG, version 0.4.0 | T2–T9 | R7, R11, R20 (docs) | done |

**Graph (waves):**
- Wave 1: T1
- Wave 2 (parallel code; shop slot one at a time): T2, T4, T5, T6
- Wave 3 (parallel code; shop slot one at a time): T3 (after T2 and T4), T7, T8
- Wave 4: T9 (after T7), and in parallel T10 (after T3, T5, T6). T10 needs the shop exclusively in prod mode, so T9's shop work runs before or after it, never during.
- Wave 5: T11 (sequential, exclusive shop), with T12 in parallel (documents only, no shop use)

T10 is the early performance measurement LRN-0013 asks for: it runs as soon as the page path (T3) and the order path (T5) exist, before acceptance.

---

## T1: Foundation: tables, privilege migration, conventions, switch, shared fixtures
- Goal: create everything other tasks share: the two tables, the privilege migration, the plugin's table list, one constants class with every convention value, the internal switch, and the two format fixtures the JS and PHP tests both read.
- Owns files:
  - `src/Migration/Migration1795450000TrackingTables.php` (DDL as in architecture.md "Data model")
  - `src/Migration/Migration1795460000StatisticsPrivilege.php` (`addAdditionalPrivileges(['mn_recommendation_setup.viewer' => ['mn_recommendation_statistics:read']])`)
  - `src/MnRecommendations.php` (`TABLES`: both new tables first, children before parents)
  - `src/Tracking/TrackingConventions.php` (`@internal`): cookie names `mn-recommendation-statistics` and `mn-recommendation-origins`, consent value `1`, page types `product|category|home|landing|other` and the element placement `mn-recommendations`, event codes `i|c|a`, the limits (10 cookie entries, 7 days with consent, 24 h server backstop without, 30 min visit idle, 50 events and 16 KB per beacon, 13 months retention), the privilege `mn_recommendation_statistics:read`, the table names
  - `src/Resources/config/config.xml` (new: card "Statistics"/"Statistiken", bool `trackingEnabled`, label "Count recommendation statistics"/"Empfehlungsstatistiken erfassen", help text EN/DE, default false; architecture.md section 8)
  - `src/Tracking/TrackingSwitch.php` (`@internal`, reads `MnRecommendations.config.trackingEnabled` through `SystemConfigService`: sales-channel value, else global, else false; `isEnabled(?string $salesChannelId): bool`)
  - `src/Resources/config/services/tracking.php`
  - `tests/fixtures/tracking/beacon.json` and `tests/fixtures/tracking/origin-cookie.json`: valid samples (including uppercase ids, an empty page type `-`, 10 entries) and invalid ones (bad version, bad id, unknown event code, too many events, garbage), each with the expected parse result
  - `tests/Unit/Entity/TablesTest.php` (update), `tests/Unit/Tracking/TrackingSwitchTest.php`
  - `tests/Integration/Tracking/TrackingMigrationTest.php`: both tables exist after the migration; a saved role with `mn_recommendation_setup.viewer` gains the privilege; a role without it is unchanged
- Depends on: –
- Requirements: R4, R7, R12, R13 (storage), R20 (migration), R22 (switch), R24 (setting, default off)
- Done when: `plugin:update MnRecommendations` in tier-app creates both tables (checked with `SHOW CREATE TABLE`: FK on the line item with CASCADE, FK on the sales channel, no FK on the setup); unit tests (incl. `TrackingSwitchTest`: unset → false, global on, per-channel override off and on), `TrackingMigrationTest` and PHPStan pass; after `plugin:update` the setting shows on the plugin configuration page with "All sales channels" off; both fixtures exist with at least 6 valid and 6 invalid cases each and are described at the top of each file.

## T2: Counting endpoint, bot filter, daily writer, purge task
- Goal: the uncached storefront route that receives beacons and adds them to the daily totals, plus the daily cleanup.
- Owns files:
  - `src/Controller/Storefront/TrackingController.php` (`POST /mn-recommendations/track`, route `frontend.mn-recommendations.track`, `_httpCache=false`, `_noStore=true`, `XmlHttpRequest=true`, always 204)
  - `src/Tracking/BeaconParser.php`, `src/Tracking/BotFilter.php`, `src/Tracking/StatisticsWriter.php` (validate setups exist, placement in `PlacementRegistry` or `mn-recommendations`, page type forced to `''` for placements, one multi-row upsert, catches DB errors)
  - `src/Tracking/PurgeStatisticsTask.php`, `src/Tracking/PurgeStatisticsTaskHandler.php` (daily, `mn_recommendations.purge_statistics`, batches of 10,000)
  - `src/Resources/config/services/tracking-endpoint.php`
  - `tests/Unit/Tracking/BeaconParserTest.php` (reads `tests/fixtures/tracking/beacon.json`), `tests/Unit/Tracking/BotFilterTest.php`
  - `tests/Integration/Tracking/TrackingEndpointTest.php`, `tests/Integration/Tracking/PurgeStatisticsTest.php`, `tests/Integration/Placement/ExamplePlacementTrackingTest.php` (skips without the example plugin)
- Depends on: T1
- Requirements: R6, R7, R8, R13, R21, R23
- Done when, in tier-app integration tests:
  - (R6) a crawler user agent and an empty user agent give 204 and no row;
  - (R7) a beacon for the example's placement `exampleCheckoutFinish` is stored under that name; an unknown placement and an unknown setup are dropped;
  - (R8) the stored row has only the dimension and counter columns;
  - (R21) the response is `no-store` and the route is never served from the HTTP cache;
  - (R23) malformed bodies, more than 50 events or more than 16 KB give 204 and no error log above warning;
  - with the switch off, nothing is stored;
  - two beacons on the same day add up in one row;
  - (R13) a row 14 months old is deleted by the handler, a row 12 months old is kept, and `mn_recommendation_order_line_origin` is untouched.
  
  `BeaconParserTest` passes on every fixture case. PHPStan passes.

## T4: Origin cookie (JS module) and the *Statistics* consent entry
- Goal: the browser-side interaction memory for attribution and the consent entry that allows keeping it for 7 days.
- Owns files:
  - `src/Resources/app/storefront/src/mn-recommendation-tracking/origin-store.js`: pure module, `createOriginStore({ getCookie, setCookie, now, secure })` with `startPage()` (applies the visit and consent rules, refreshes `lastSeen`), `record({ productId, setupId, placement, pageType })`, `setConsent(granted)` (revoke deletes the cookie), `hasConsent()`. Format exactly as in architecture.md section 2 and `tests/fixtures/tracking/origin-cookie.json`
  - `src/Tracking/StatisticsCookieSubscriber.php` (entry `mn-recommendation-statistics`, value `1`, 30 days, group `cookie.groupStatistical`, group created if missing; only when `TrackingSwitch::isEnabled()` for the event's sales channel, R24), `src/Resources/config/services/tracking-consent.php`
  - `src/Resources/snippet/mn-recommendations-cookie.en-GB.json`, `src/Resources/snippet/mn-recommendations-cookie.de-DE.json` (add `mnRecommendations.cookie.statistics` and `statisticsDescription`; describe in plain words that the shop remembers for 7 days which recommendations the shopper clicked, to measure which recommendations lead to purchases)
  - `tests/js/origin-store.test.mjs`, `tests/Unit/Tracking/StatisticsCookieSubscriberTest.php`
- Depends on: T1
- Requirements: R4 (client side), R8, R9, R10, R11, R24 (consent entry only where on)
- Done when:
  - `tests/js/origin-store.test.mjs` covers: no consent gives a session cookie (no `Expires`/`Max-Age`) and no `localStorage`/`sessionStorage` use (R8); 31 min idle at `startPage()` drops entries (R4 new visit); consent gives `Max-Age` 7 days and drops entries older than 7 days (R4b); revoke deletes the cookie (R10); a start without consent removes entries from before the visit (R9); at most 10 entries, the newest per product, newest first; output equals the fixture's valid samples; garbage input never throws;
  - `StatisticsCookieSubscriberTest` passes (R11; R24: no entry when the switch is off for the sales channel);
  - `node --test tests/js/*.test.mjs` passes, including snippet parity;
  - PHPStan passes.

## T5: Order attribution on order placement
- Goal: when an order is placed, attribute its product lines to the most recent recommendation interaction and store the origin with the order.
- Owns files:
  - `src/Tracking/OriginCookie.php` (parser of cookie v1; never throws), `src/Tracking/OrderAttribution.php` (family normalisation with one query, newest wins, window: 7 days with consent cookie, 24 h without; gross line total: net orders add the line's calculated taxes, tax-free orders as is; one insert per attributed line with the setup name snapshot, placement, page type, `ordered_at` UTC and `currency_factor`), `src/Tracking/OrderAttributionSubscriber.php` (`CheckoutOrderPlacedEvent`; switch; catches and logs every exception)
  - `src/Resources/config/services/tracking-attribution.php`
  - `tests/Unit/Tracking/OriginCookieTest.php` (reads `tests/fixtures/tracking/origin-cookie.json`)
  - `tests/Integration/Tracking/OrderAttributionTest.php` (own customer, products with variants, currency; orders placed through the cart service with the cookie on the main request)
- Depends on: T1
- Requirements: R4, R5 (stored values), R9 (server backstop), R12, R23
- Done when, as `OrderAttributionTest` cases (LRN-0014, one per noun):
  - no consent, click on P in A on the product page (`mn-recommendations` / `product`), order of a variant of P in the same visit: attributed to A / product page;
  - no consent, entry 2 days old: not attributed;
  - consent, 6 days: attributed; 8 days: not;
  - clicks in A then B: B only;
  - an order line of a product never interacted with: no origin;
  - a line of 119.00 in a currency with factor 1.1: `line_total_gross` 119.00 and factor 1.1 stored;
  - a net-price order stores the gross line total;
  - a broken cookie and a DB failure (table renamed in a transaction-safe way, or a throwing double) don't fail the order;
  - with the switch off, nothing is stored.
  
  `OriginCookieTest` passes on every fixture case. PHPStan passes.

## T6: Statistics reader and Admin API
- Goal: read the figures for the administration: tables per setup and per placement, the daily series, the setup summary and the order line origins, all behind the new privilege.
- Owns files:
  - `src/Tracking/StatisticsReader.php` (filters: sales channel or all, from/to UTC days within 13 months, optional setup; orders as `COUNT(DISTINCT order_id)` excluding orders in state `cancelled`; revenue `SUM(line_total_gross / currency_factor)`; deleted setups flagged; series total or split by setup or placement, top 10 plus "others")
  - `src/Controller/Admin/StatisticsController.php` (`POST /api/_action/mn-recommendations/statistics`, `GET .../statistics/setup/{setupId}`, `GET .../statistics/order/{orderId}`; `_acl` `mn_recommendation_statistics:read`, the order route also `order:read`; ids lowercased before validation)
  - `src/Resources/config/services/statistics.php`
  - `tests/Integration/Tracking/StatisticsReaderTest.php`, `tests/Integration/Tracking/StatisticsApiTest.php`
  - `tests/Integration/CrossCutting/AdminAclTest.php` (extend)
- Depends on: T1
- Requirements: R5 (read side), R12, R13 (period limit), R14, R15, R16 (data), R18, R19 (data), R20 (API)
- Done when, in tier-app integration tests (origin rows are written by the test for real orders it creates through the DAL and deletes afterwards, so this task doesn't wait for T5):
  - (R5) a 119.00 line with factor 1.1 gives revenue 108.18; cancelling the order through the state machine removes its orders and revenue; reopening brings them back; one order with lines from A and B counts 1 order for A and 1 for B;
  - (R14–R16) two sales channels × 60 days: the channel filter and last 30 days return only that channel and period, both per setup and per placement (the element split by page type), and the series per day, total and split;
  - a deleted setup is returned with `deleted: true`;
  - (R18) the summary sums 30 days over all channels;
  - (R19, R12) the order endpoint returns only attributed lines, also for an order 14 months old;
  - (R20) in `AdminAclTest`, a user without the privilege gets 403 on all three endpoints, and a user with `mn_recommendation_statistics:read` (and `order:read` for the order endpoint) gets 200;
  - an uppercase setup or order id works.
  
  PHPStan passes. The response shapes are written down in the controller's docblock (T7 to T9 rely on them).

## T3: Storefront tracker: impressions, clicks, add to cart, beacons, mount block
- Goal: the page-level JS plugin that counts and sends, and its mount in `base.html.twig`.
- Owns files:
  - `src/Resources/app/storefront/src/mn-recommendation-tracking/mn-recommendation-tracking.plugin.js` and `src/Resources/app/storefront/src/mn-recommendation-tracking/impressions.js` (pure dwell and visibility rules: ≥ 0.5 of the root, or of the viewport for roots taller than twice the viewport, for 1000 ms without interruption; once per `setup|placement|pageType` per page view; `pageshow` with `persisted` starts a new page view)
  - `src/Resources/app/storefront/src/main.js` (register `MnRecommendationTracking` on `[data-mn-recommendation-tracking]`)
  - `src/Resources/views/storefront/base.html.twig` (new block `mn_recommendations_tracking_script` in `base_body_script` after the recently-viewed block, `{{ parent() }}` kept; options `{ url: path('frontend.mn-recommendations.track'), pageType }`, page type from the route as in architecture.md; not rendered when the switch is off)
  - `tests/js/tracking.test.mjs`, `tests/js/storefront-main.test.mjs` (update), `tests/js/shopware-stub.mjs` (add `IntersectionObserver`, `MutationObserver` and `sendBeacon` fakes if needed)
  - `tests/Integration/Storefront/TrackingMountTest.php`
- Depends on: T1, T2 (route for `path()`), T4 (`origin-store.js` API)
- Requirements: R1, R2, R3, R7, R21, R22, R23
- Must not touch: `recommendations.html.twig`, `placeholder.html.twig`, `element/cms-element-mn-recommendations.html.twig`, `product-box.html.twig` (output must stay byte-identical, LRN-0023).
- Done when:
  - `tests/js/tracking.test.mjs` covers:
    - (R1) half visible for 1 s gives one impression; 0.5 s gives none; away and back gives none; a hidden document interrupts the timer; a pane not intersecting gives none until shown; a root without products gives none; a root added later (widget, off-canvas) is picked up; the same key twice on one page gives one;
    - (R2) mouse click and middle click on the image, name, stretched and *Details* links count; modal links and buttons don't;
    - (R3) submit of an item form with quantity 3 gives one add to cart and one `OriginStore.record()`;
    - (R4, R10, added at T4/T5 review, LRN-0012) wiring of T4's `origin-store.js` (`createBrowserOriginStore`): `startPage()` is called once on init (also on a bfcache restore); every counted click (R2) calls `record()` with product, setup, placement and page type; `CookieConfiguration_Update` with `mn-recommendation-statistics` calls `setConsent(true|false)`, and revoke deletes `mn-recommendation-origins`;
    - (R23) `sendBeacon` returning false and `fetch` rejecting never throw or log;
    - the beacon body equals the shape in `tests/fixtures/tracking/beacon.json`;
  - `TrackingMountTest` (R21, in one kernel, LRN-0005): a product page served from the HTTP cache contains the mount with `pageType: product`, a category page has `category`, and with the switch off there is no mount;
  - `BoxBaselineTest` passes with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` without re-recording, and `git diff` shows no change to the four templates above;
  - `bin/build-storefront.sh` and `theme:compile` succeed in tier-app; all JS tests pass.

## T7: Admin: statistics tab (filters, tables, CSV, route, privilege mapping)
- Goal: the *Statistics* tab in *Marketing > Recommendations* with filters, the two tables and CSV export.
- Owns files:
  - `src/Resources/app/administration/src/module/mn-recommendations/page/mn-recommendations-statistics/` (`index.js`, `.html.twig`, `.scss` only if core layout needs it, `snippet/en-GB.json`, `snippet/de-DE.json`)
  - `src/Resources/app/administration/src/module/mn-recommendations/service/statistics.js` (pure: rates with `null` for a divisor of 0 shown as "–", sorting per column, placement and page type labels, deleted marker, CSV rows) and `service/statistics.api.js`
  - `src/Resources/app/administration/src/module/mn-recommendations/index.js` (route `statistics` with `privilege: 'mn_recommendation_statistics:read'`, query `setupId`; import of the page)
  - `src/Resources/app/administration/src/module/mn-recommendations/page/mn-recommendations-list/index.js` and `.html.twig` (third tab item, only with the privilege)
  - `src/Resources/app/administration/src/module/mn-recommendations/acl/index.js` (viewer role gets `mn_recommendation_statistics:read`)
  - `tests/js/statistics.test.mjs`, `tests/js/admin-helpers.test.mjs` (ACL mapping case)
- Snippet ownership: `mn-recommendations.statistics.*` for the page, the element label `mn-recommendations.statistics.element` and `mn-recommendations.statistics.pageTypes.<type>` (EN and DE).
- Depends on: T6
- Requirements: R14, R15, R17, R20 (view hidden without the privilege)
- Done when:
  - `tests/js/statistics.test.mjs` covers sorting by every column, "–" for 0 impressions and for 0 clicks, deleted setups marked, element rows labelled with the page type, CSV with the shown rows, columns and figures and the active filters (R17);
  - the ACL case shows the viewer role contains the privilege;
  - the page uses the chart component tag `mn-recommendations-statistics-chart` with the props documented in T8;
  - the extensions-only admin build succeeds in tier-app;
  - the admin override check is clean;
  - a manual check in tier-app (admin login, EN and DE) shows the tab, filters, both tables and a CSV download; screenshots kept outside the repo.

## T8: Admin: statistics chart component
- Goal: the chart over time for one chosen figure, total or split by setup or placement.
- Owns files:
  - `src/Resources/app/administration/src/statistics-chart/` (new area like `box-settings/`: `index.js`, `mn-recommendations-statistics-chart/index.js`, `.html.twig`, `statistics-chart.js` (pure: series from the API shape, figure options, top 10 plus "others", missing days as 0), `snippet/en-GB.json`, `snippet/de-DE.json`)
  - `src/Resources/app/administration/src/main.js` (one import line for the new area)
  - `tests/js/statistics-chart.test.mjs`
- Interface (fixed here, T7 relies on it): props `series` (the API's `series` object), `figure` (`impressions|clicks|addToCart|orders|revenue`), `split` (`none|setup|placement`), `labels` (map id or placement key to label), `currency`; emits `update:figure` and `update:split`. Uses core `sw-chart`.
- Snippet ownership: `mn-recommendations.statisticsChart.*`.
- Depends on: T6
- Requirements: R16
- Done when:
  - `tests/js/statistics-chart.test.mjs` covers the series for each figure, total and both splits, the top 10 plus "others", and days without data as 0;
  - the extensions-only admin build succeeds;
  - the chart renders in tier-app on the statistics tab (after T7) in EN and DE.

## T9: Admin: setup 30-day summary and order line origin
- Goal: the figures card on the setup and the "from recommendation" note on order lines.
- Owns files:
  - `src/Resources/app/administration/src/extension/component/mn-recommendations-setup-statistics/` (`index.js`, `.html.twig`, `snippet/en-GB.json`, `snippet/de-DE.json`; uses `service/statistics.js` for rates; link to `mn.recommendations.statistics` with `query: { setupId }`)
  - `src/Resources/app/administration/src/module/mn-recommendations/view/mn-recommendations-detail-general/mn-recommendations-detail-general.html.twig` (card in edit mode, `v-if` with `acl.can('mn_recommendation_statistics:read')`)
  - `src/Resources/app/administration/src/extension/sw-order-line-items-grid/` (`index.js` override loading the origins once per order only with the privilege; `.html.twig` extending `sw_order_line_items_grid_grid_columns_label_link` with `{% parent %}`)
  - `src/Resources/app/administration/src/extension/index.js` (imports), `src/Resources/app/administration/src/extension/snippet/en-GB.json` and `de-DE.json` (origin texts)
  - `tests/ci/admin-overrides.json` (add `sw-order-line-items-grid` with its block and members)
- Snippet ownership: `mn-recommendations.setupStatistics.*`, `mn-recommendations-assignment.orderOrigin.*` (or the existing extension namespace).
- Depends on: T6, T7 (`service/statistics.js`, route name)
- Requirements: R18, R19, R20 (card and origin hidden without the privilege)
- Done when:
  - the admin override check is clean with the new entry;
  - the extensions-only build succeeds;
  - a manual check in tier-app shows the card with 30-day figures and a link that opens the statistics tab filtered to the setup (R18), and an order with an attributed line showing setup and placement on that line only (R19), in EN and DE;
  - without the privilege, no request to `/statistics/order` is sent (checked in the browser network log).

## T10: Performance: R22 cases and statistics read timing
- Goal: prove R22 under the FEAT-0001 R28 conditions before acceptance, and check that the statistics view stays usable at the PRD volume.
- Owns files: `tests/perf/measure.php` (new cases `pdp-tracking`: product page with an element, switch on vs. off; `order-tracking`: order placement with a 10-entry origin cookie, switch on vs. off; informational `track-beacon` request time; mode `statistics` timing the Admin API reader on seeded totals), `tests/perf/seed-catalogue.php` (mode or flag to seed about 2 M daily-stat rows (100 setups × 10 placements × 5 channels × 395 days, tagged and removable) and about 10 % attributed lines), `tests/perf/README.md`, `docs/performance.md` (new section FEAT-0004)
- Depends on: T3, T5, T6
- Requirements: R22, PRD volume constraint (R7)
- Done when, in tier-app with `APP_ENV=prod`, `SHOPWARE_HTTP_CACHE_ENABLED=0` and the perf seed (10,000 products, 50,000 orders), N = 30 per state in alternating rounds, with a logged-in customer with a full cart for the order case (LRN-0009):
  - `pdp-tracking` and `order-tracking` have a median delta of ≤ 10 ms;
  - baselines are within the drift band of docs/performance.md, or the drift is explained;
  - the beacon request time is reported;
  - the statistics API answers every filter up to 90 days, all channels and one channel, in ≤ 1 s on the seeded volume;
  - (added at T6 review) also timed and peak memory recorded: all channels, the full 13 months (custom period), split `setup`, with attributed origin rows for about 10 % of the 50,000 orders (StatisticsReader aggregates distinct orders in PHP); and `EXPLAIN` of the origin query for "all sales channels, no setup filter" on that volume (T1's `idx_channel_ordered` can't serve it). A full scan or > 1 s is reported as a failure with the numbers, for a follow-up fix (SQL `COUNT(DISTINCT)` / an `ordered_at` index);
  - the seeded statistics are removed afterwards;
  - results are written to docs/performance.md.
  
  If a case fails, the task stops and reports to the orchestrator; no fix belongs in this task.

## T10b: Statistics read under 1 s: monthly totals and fewer queries
- Goal: every statistics filter up to 13 months, all and one sales channel, any split, answers in ≤ 1 s on T10's seed (1.98 M daily rows), without changing the API response (T6 contract) or the figures.
- Why: T10 measured 1.2 s (90 days, all channels, split) up to 5.9 s (13 months); the time is spent in three temp-table GROUP BYs over the daily table. Owner decision 2026-11-25: speed it up before acceptance.
- Owns files: a new migration for the monthly table `mn_recommendation_monthly_stat` (same dimensions as the daily table with `month` = first day of the month instead of `day`, same counters; FK sales channel CASCADE, no FK on setup; key with `sales_channel_id` usable for one-channel reads) and, if useful, an extra index on the daily table and an `ordered_at` index on the origin table; `src/MnRecommendations.php` (`TABLES`); `src/Tracking/PurgeStatisticsTaskHandler.php` (nightly: rebuild the monthly rows of finished months that are missing or changed — idempotent, from the daily table; purge monthly rows older than the retention cutoff's month; the partially kept oldest month is read from daily rows only); `src/Tracking/StatisticsReader.php` (split the period into: leading partial month and trailing partial month from daily rows, full months in between from monthly rows when they exist, else daily; one grouped query for the setup and placement tables instead of two where possible; the series stays per day for periods up to 92 days; for longer periods it is per month (additive response field `series.granularity: "day"|"month"`, `days` then holds the first day of each month, partial first/last months included) — everything else in the response stays identical);
  `src/Resources/app/administration/src/statistics-chart/` (labels by month when `granularity` is `month`, JS test), `src/Controller/Admin/StatisticsController.php` (docblock: `granularity`); `tests/Integration/Foundation/FoundationTest.php` (new FK); tests: one integration test proving monthly + daily mix gives exactly the same response as daily-only for a period crossing month boundaries and the retention cutoff month, and that late-arriving beacons for a finished month are included after the nightly run (until then they are read from daily: the reader must use monthly rows only for months whose rollup is complete, e.g. a rollup marker per month/channel); `tests/perf/measure.php` statistics mode (rerun); `docs/performance.md`.
- Depends on: T10
- Requirements: R14–R16, R18 (unchanged figures), architecture "Constraints: volume"
- Done when: T10's statistics mode on the same seed shows every filter (7, 30, 90 days, 13 months; all and one channel; split none, setup, placement) at ≤ 1 s median, results written to docs/performance.md; the equality integration test passes; full unit and integration suites, PHPStan pass; FoundationTest updated; the seed is removed afterwards.

## T11: Acceptance: browser and admin checks, full suites, baselines
- Goal: verify every AC on the agreed layer, including the browser-only parts, and the cross-task conventions (LRN-0012).
- Owns files: `tests/browser/tracking-check.mjs`, `tests/browser/README.md` (Playwright from `/var/www/e2e`; creates its own sales-channel-neutral data through the Admin API with the agent login from `~/.config/mn-tier-app-admin.env` via `docker exec --env-file`, never printed; normal desktop user agent; deletes everything afterwards), `specs/recommendation-tracking/verification.md` (AC → result table)
- Depends on: T2–T10
- Requirements: all
- Done when (exclusive shop slot):
  1. Browser check:
     - (R1) below-the-fold slider: 1 impression after half visible ≥ 1 s, 0 after 0.5 s, none on scrolling back; tabs A/B: A only, then B after opening B;
     - (R2) mouse click and Enter on a focused product link both counted;
     - (R3) add to cart with quantity 3 counted once;
     - the off-canvas and widget recommendations are counted;
     - (R6) a `HeadlessChrome` user agent gives no stored count, and opening a layout with the element in the Shopping Experiences designer sends no request to the track route;
     - (R8) the cookie list without consent holds only session cookies from the plugin;
     - (R9/R10) consent, then revoke in the cookie banner: the origin cookie is gone; a click writes `mn-recommendation-origins` (session cookie without consent, Max-Age 7 days with consent);
     - (R11) the *Statistics* entry is shown in EN and DE, off;
     - (R21) counts arrive from a normal page load;
     - (R23) with the track route aborted, clicks navigate and the console has no errors;
     - (R24) default state: no *Statistics* entry and no track requests; switched on for one sales channel only: counts and the entry there, none in another channel; switched off again: stops, figures stay;
     - one end-to-end path (click, order a variant, the statistics API shows click, order and revenue for that setup and placement).
     - (R7, moved from T2 at review) with MnRecommendationsExample installed: `ExamplePlacementTrackingTest` passes (a beacon for `exampleCheckoutFinish` is stored under that name).
  2. Admin UI check in EN and in DE as user interface language, with a non-default-language-only setup heading (LRN-0031): the statistics tab, chart, CSV, setup card, order origin, the setting on the plugin configuration page (default off, per-sales-channel override) (R24); with a viewer-only user (sees everything, edits nothing) and a user without the privilege (tab, card and origin hidden) (R20) — subject to architecture Q7.
  3. Full runs pass:
     - unit;
     - integration in default and random order, with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` and the example plugin installed;
     - JS;
     - PHPStan;
     - the admin override check.
  4. `verification.md` lists every AC with its layer, result and evidence, and the conventions table of architecture.md checked item by item.

## T12: Public contract docs, README, CHANGELOG, version 0.4.0
- Goal: document everything new and public, and release 0.4.0 consistently.
- Owns files: `docs/compatibility.md` (public: block `mn_recommendations_tracking_script`, JS plugin `MnRecommendationTracking`, consent cookie `mn-recommendation-statistics` in group *Statistics*, privilege `mn_recommendation_statistics:read`, config key `MnRecommendations.config.trackingEnabled` (default off, per sales channel), the counting rule for placements; under "What is not": track route, beacon and cookie formats, `mn-recommendation-origins`, Admin API statistics endpoints, both tables, the `TrackingSwitch` class; compatibility table rows for `base_body_script`, `CheckoutOrderPlacedEvent`, `cookie.groupStatistical`, `sw-order-line-items-grid`), `docs/extending.md` (section "Statistics": how other placements are counted, what is counted and when), `README.md` (statistics, consent, privacy model, retention, upgrade and uninstall notes, reverse-proxy note; generic shop only, ADR-0014), `CHANGELOG.md` (`## 0.4.0`: bold feature names, new public API named, upgrade notes: `plugin:update`, `theme:compile`, `cache:clear`, the extensions-only admin build, counting is off by default and must be switched on per sales channel; the cookie banner reappears only in sales channels where it is switched on (R24)), `composer.json` (version 0.4.0), `examples/MnRecommendationsExample/composer.json` (`^0.1 || ^0.2 || ^0.3 || ^0.4 || ^1.0`, LRN-0026), `examples/MnRecommendationsExample/README.md` (its placement is counted), `CLAUDE.md` (commands table: browser check, perf statistics mode)
- Depends on: T2–T9 (final names and behaviour)
- Requirements: R7 (contract statement), R11, R20 (documented privilege), R24 (documented setting), plus the public-contract rules of CLAUDE.md
- Done when:
  - every item in architecture.md "APIs and interfaces" appears in `docs/compatibility.md` as public or under "What is not";
  - `ExamplePluginTest` passes;
  - a grep for `mn/recommendations` constraints (examples, CI, docs) includes 0.4;
  - README and docs name no specific merchant or theme;
  - the corrections listed in architecture.md Q9 are noted for the docs/system update by /build.
