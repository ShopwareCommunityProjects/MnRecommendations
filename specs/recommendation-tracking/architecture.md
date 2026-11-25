---
status: approved
prd: ./prd.md
---
# Architecture: Recommendation tracking (FEAT-0004)

## Approach summary
Counting happens in the browser and is stored on the server as anonymous daily totals. One new storefront JS plugin (`MnRecommendationTracking`) runs once per page. It finds every rendered recommendation through the markup that already exists: the root `.mn-recommendations` with `data-mn-recommendation-setup/-placement` and the items with `data-mn-recommendation-product` (FEAT-0001 R24). It counts impressions with an `IntersectionObserver` (at least 50 % for at least 1 s), clicks through one delegated `click` listener, and add to cart through one delegated `submit` listener. It sends the counts in the background with `navigator.sendBeacon` to one uncached storefront route, which adds them to `mn_recommendation_daily_stat` (one row per day, sales channel, setup, placement and page type). For attribution, clicks and add to cart are also written to a small first-party cookie: a session cookie without consent (R4a), a 7-day cookie with the new consent entry *Statistics* (R4b). The server reads this cookie only once, when an order is placed, and stores the origin of each attributed line in `mn_recommendation_order_line_origin` (R12). Orders and revenue are calculated from those origin rows when the figures are read, so cancellations at any later time are excluded without extra bookkeeping. The administration gets a *Statistics* tab with tables, a chart and CSV export, a 30-day card on the setup, and the origin on the order line items, all behind a new privilege.

The recommendation markup (`recommendations.html.twig`, `placeholder.html.twig`, the element template) stays unchanged. The golden-HTML baselines therefore stay byte-identical (LRN-0023), and the only server-side cost on a page is one small hidden mount element (R22).

## Current state (relevant code with paths)
- **Markup hooks already exist.** `src/Resources/views/storefront/component/mn-recommendations/recommendations.html.twig` renders the root `div.mn-recommendations` with `data-mn-recommendation-setup`, `-placement` and `-type`. Each slider item carries the same three attributes plus `data-mn-recommendation-product`. These attributes are public API (docs/compatibility.md "Storefront → Data attributes"). An empty result renders nothing, so "no products, nothing counted" (R1) falls out of the markup.
- **Placeholders**: `placeholder.html.twig` renders `div.mn-recommendations-placeholder` with `data-mn-recommendation-placement` and sometimes `-setup`. Once the widget has filled it, it keeps those attributes (`mn-recommendation-widget.plugin.js` `_replace()` removes only the widget attributes). The tracker must therefore select roots by the class `mn-recommendations`, never by the data attributes alone.
- **Element placement name**: CMS elements report the placement `mn-recommendations` (`RecommendationsCmsElementResolver::PLACEMENT`). The page type (product, category, ...) is not in the markup. R4's AC ("A / product page") needs it, so this feature adds it from the page route (see "Page type").
- **Tabs (FEAT-0007)**: `element/cms-element-mn-recommendations.html.twig` renders each setup in a Bootstrap `.tab-pane`. Inactive panes are `display:none`, so an `IntersectionObserver` reports them as not intersecting until the tab is shown. `MnRecommendationTabs` (`src/Resources/app/storefront/src/mn-recommendation-tabs/`) removes empty tabs.
- **Off-canvas cart, widget responses, third-party placements**: their HTML arrives after page load (off-canvas via core JS, placeholders via `MnRecommendationWidget`). A page-level `MutationObserver` covers all of them without hooking each loader (R7, R21).
- **Per-page JS mount pattern**: `base.html.twig` block `base_body_script` → `mn_recommendations_recently_viewed_script` with a hidden `[data-mn-recently-viewed]` element. `main.js` registers the plugins. The tracker follows the same pattern with its own block and mount.
- **Consent pattern**: `src/Type/RecentlyViewed/CookieGroupSubscriber.php` adds an entry to `cookie.groupComfortFeatures` through `CookieGroupCollectEvent`. Its snippets are in `src/Resources/snippet/mn-recommendations-cookie.{en-GB,de-DE}.json`. Core already registers the group `cookie.groupStatistical` with no entries (`vendor/shopware/core/Content/Cookie/Service/CookieProvider.php` `getCookieGroupStatistical()`). On consent changes, the storefront publishes `CookieConfiguration_Update`, which `mn-recently-viewed.plugin.js` already handles.
- **Storefront routes**: `src/Controller/Storefront/RecentlyViewedController.php` (storefront scope, uncached, `no-store`). Routes are auto-imported from `src/Controller` (`src/Resources/config/routes.php`), and services from `src/Resources/config/services/*.php` (`services.php`). New areas therefore need no shared wiring file.
- **Purge pattern**: `PurgeRecentlyViewedTask` and `...Handler` (`services/recently-viewed.php`).
- **Admin**: the module `src/Resources/app/administration/src/module/mn-recommendations/` has the routes `index` and `placements` (tabs in `page/mn-recommendations-list`), privileges in `acl/index.js` (`mn_recommendation_setup.viewer|editor|creator|deleter`), and pure logic in `service/*.js` tested by `tests/js/admin-helpers.test.mjs`. Core overrides live in `extension/` and are listed in `tests/ci/admin-overrides.json`. Core provides `sw-chart` and `sw-chart-card` (used by `sw-dashboard-statistics`) and the order line grid `sw-order-line-items-grid` (block `sw_order_line_items_grid_grid_columns_label_link`).
- **Admin API pattern**: `src/Controller/Admin/RegistryController.php` (ApiRouteScope, `_acl`). `tests/Integration/CrossCutting/AdminAclTest.php` covers ACL against the real API.
- **ACL migration helper**: core's `MigrationStep::addAdditionalPrivileges()` adds privileges to every saved `acl_role` that contains a role key such as `mn_recommendation_setup.viewer`.
- **Order event**: `Shopware\Core\Checkout\Cart\Event\CheckoutOrderPlacedEvent` provides the order with its line items, `currencyFactor` and tax status, in the storefront request.
- **Perf harness**: `tests/perf/measure.php pages` switches between two states through the DAL per round. Results go to `docs/performance.md`. The FEAT-0001 R28 conditions are 10,000 products, 50,000 orders, prod mode and HTTP cache off.
- **Baselines**: `tests/Integration/Regression/BoxBaselineTest.php` compares the recommendation markup (not the whole page) with fixtures.
- **Version**: 0.3.0 (`composer.json`). The example's constraint is `^0.1 || ^0.2 || ^0.3 || ^1.0` (`examples/MnRecommendationsExample/composer.json`).

## Proposed design

### 1. Storefront tracker (R1–R3, R7, R8, R21–R23)
New plugin `MnRecommendationTracking` in `src/Resources/app/storefront/src/mn-recommendation-tracking/`, registered in `main.js` on `[data-mn-recommendation-tracking]`. The mount is rendered by a new public block `mn_recommendations_tracking_script` inside `base_body_script` in `base.html.twig`, after the recently-viewed block, with `{{ parent() }}` kept. Options: `{ url, pageType }`. The mount is identical for every shopper of a URL, so it is safe in the HTTP cache (ADR-0005). It is not rendered when the internal switch (section 8) is off.

- **Finding recommendations**: on start it scans `.mn-recommendations[data-mn-recommendation-setup][data-mn-recommendation-placement]` roots that contain at least one `[data-mn-recommendation-product]`. A `MutationObserver` on `document.body` (`childList`, `subtree`) checks only added element nodes, batched per animation frame. This picks up widget responses, the off-canvas cart, tabs and third-party placements without per-loader hooks.
- **Impression (R1)**: one `IntersectionObserver` with thresholds `[0, 0.5, 1]` observes each root. A dwell timer starts at ratio ≥ 0.5 (relative to the root, or to the viewport for roots taller than twice the viewport, see Risks). It is cancelled when the ratio drops below 0.5 or `document.visibilityState` becomes `hidden`. After 1000 ms uninterrupted it counts one impression for the key `setup|placement|pageType`, and only once per page view: a `Set` lives for the lifetime of the page, so a re-rendered off-canvas cart or the same setup twice in the same placement counts once. Hidden tab panes never intersect until shown (FEAT-0007), so a tab that is never opened gets nothing.
- **Click (R2)**: a delegated `click` listener on `document` (capture phase) plus `auxclick` for the middle button. It counts when the event target's closest `a[href]` lies inside an item `[data-mn-recommendation-product]` and is not a modal trigger (`data-ajax-modal`, `data-bs-toggle`). This covers the image link, name link, stretched link (FEAT-0002 boxes without add to cart) and the *Details* button. Keyboard activation (Enter) of a link fires `click` in browsers, so it is counted by the same listener.
- **Add to cart (R3)**: a delegated `submit` listener (capture phase) for forms inside an item. It counts one event regardless of quantity. Shopware's `AddToCart` plugin later prevents the default action. This listener runs first and never cancels anything.
- **Interaction memory**: each click and add to cart also calls `OriginStore.record()` (section 2) synchronously before the event continues. This is a cookie write only, with no network request.
- **Sending (R22, R23)**: events queue in memory. The tracker sends them with `navigator.sendBeacon(url, Blob(text/plain))`: immediately on click and add to cart (the page may unload), otherwise after 3 s of quiet or on `visibilitychange: hidden` / `pagehide`. If `sendBeacon` is missing or returns false, it falls back to `fetch(url, {method: 'POST', keepalive: true})` and swallows any error. No `await` is ever on the path of a click or submit, and no console errors or UI feedback are produced.
- **Page type** (only meaningful for `mn-recommendations`): the mount's `pageType` comes from the route in Twig: `frontend.detail.page` → `product`, `frontend.navigation.page` → `category`, `frontend.home.page` → `home`, `frontend.landing.page` → `landing`, anything else → `other`. For all other placements the tracker sends `pageType: ""`. Their name already says where they are.

### 2. Interaction memory for attribution: the origin cookie (R4, R8–R10)
A pure ES module `origin-store.js` (same directory) owns the cookie `mn-recommendation-origins`.
- Value (version 1, internal): `1~<lastSeen>~<entry>_<entry>...`, with entry = `<productId>.<setupId>.<placement>.<pageType>.<ts>`. Ids are lowercase hex, `ts` and `lastSeen` are base-36 epoch seconds, and an empty page type is written as `-`. The cookie keeps at most 10 entries, the newest per product id, newest first (about 1 KB at most). `SameSite=Lax`, `path=/`, and `Secure` on https. It is written only when the shopper clicks or adds to cart.
- **Without consent**: a session cookie (no `Expires`). On each page start, entries are dropped when `now − lastSeen > 30 min` (end of the visit, so a browser with session restore doesn't keep the visit alive, R4 AC "2 days later"). Then `lastSeen` is refreshed if the cookie exists.
- **With consent** (the consent cookie `mn-recommendation-statistics` = `1`): the same cookie with `Max-Age` 7 days. Entries older than 7 days are dropped.
- **Revoke (R10)**: on `CookieConfiguration_Update` with `mn-recommendation-statistics: false`, the cookie is deleted. If a page starts without consent and the cookie still holds entries older than the visit, they are dropped (covers consent that expired).
- **Why a client-written cookie**: the server needs the interactions only when an order is placed. A cookie gets them there with no server write on the click path. Writing to the PHP session from the beacon would take the session lock exactly when the next page request starts, which conflicts with R22 "never delays the next click". [ADR candidate]

### 3. Counting endpoint (R6, R7, R8, R21, R23)
`POST /mn-recommendations/track`, route `frontend.mn-recommendations.track`, internal (`@internal` `Tracking\TrackingController`). It is in storefront scope with `_httpCache=false`, `_noStore=true` and `XmlHttpRequest=true` (beacons send no `X-Requested-With`, and non-XHR requests are allowed anyway).
- Body (version 1, `text/plain` JSON, at most 16 KB, at most 50 events): `{"v":1,"e":[{"t":"i|c|a","s":"<setupId>","p":"<placement>","g":"<pageType>"}]}`.
- The endpoint always answers `204`, also for invalid input, bots and when switched off (R23, no probing). Steps:
  1. The internal switch (section 8) must be on.
  2. Bot filter: `Tracking\BotFilter` drops the request when the user agent is empty or matches a maintained pattern list (bot, crawl, spider, slurp, HeadlessChrome, Lighthouse, facebookexternalhit, preview, ...) (R6).
  3. Validate each event: lowercase, then `Uuid::isValid` (LRN-0001). The placement must be `mn-recommendations` or a name in `PlacementRegistry` (R7: third-party placements count exactly like built-in ones). The page type must be in the list, and is forced to `''` for placements other than `mn-recommendations`. The type must be in `i|c|a`.
  4. Drop events whose setup doesn't exist (one `SELECT id ... WHERE id IN (...)`), so forged ids can't fill the table.
  5. Aggregate in PHP and write one multi-row `INSERT ... ON DUPLICATE KEY UPDATE impressions = impressions + VALUES(impressions), ...` through `Tracking\StatisticsWriter`. The day is today in UTC, the sales channel comes from the request's `SalesChannelContext`. A DB error is caught and logged at warning level, and the response is still 204.
- Nothing personal is read or stored: no customer, session, IP or user agent goes into the row (R8).

### 4. Order attribution (R4, R5, R12)
`Tracking\OrderAttributionSubscriber` listens to `CheckoutOrderPlacedEvent` and only acts when the switch is on.
- It reads `mn-recommendation-origins` from the main request (`RequestStack`) and parses it with `Tracking\OriginCookie` (the format is shared with the JS through a fixture, see Conventions). With the consent cookie `mn-recommendation-statistics=1` it accepts entries up to 7 days old. Without it, it accepts entries up to 24 h old as a server-side backstop. The JS ends the visit after 30 min without a page view, and a visit never lasts longer than 24 h for this purpose.
- For product line items (`type = product`) it normalises the line's `referencedId` and every entry's product id to the family (`COALESCE(parent_id, id)`) with one query (LRN-0004: any variant of the same product). The newest matching entry wins, and each line gets at most one origin (R4).
- For each attributed line it inserts one row into `mn_recommendation_order_line_origin` with: line item id and version, order id and version, sales channel, setup id, a snapshot of the setup name (so R19 still shows a name after the setup is deleted), placement, page type, `ordered_at` (the order date in UTC), `line_total_gross` in the order currency (for net orders, the line total plus its calculated taxes; for tax-free orders, the line total) and the order's `currency_factor`.
- Any exception is caught and logged at warning level. The checkout never fails because of attribution (R23).
- The cookie is left as is after the order (a second purchase of the same product in the visit is also attributed).

### 5. Figures (R5, R7, R13–R19)
`Tracking\StatisticsReader` (internal, DBAL) returns the figures for a filter `{salesChannelId|null, from, to, setupId|null}`. Dates are UTC days, and the range is limited to the retention window.
- **Impressions, clicks, add to cart** are sums from `mn_recommendation_daily_stat`.
- **Orders and revenue** are read from `mn_recommendation_order_line_origin` joined with `order` (live version) and its state. Lines of orders whose state's technical name is `cancelled` are excluded at read time, so "cancelled now or later" (R5) is always right, and a reopened order comes back. Orders are `COUNT(DISTINCT order_id)` per group, so one order with lines from A and B counts once for each (R5). Revenue is `SUM(line_total_gross / currency_factor)`, in the default currency (R5).
- **Grouping**: by setup, by placement (placement and page type), and as a daily series of one figure, total or split by setup or placement (top 10 plus "others", so 100 setups stay readable).
- **Deleted setups**: rows whose setup no longer exists come back with `deleted: true` (and, for orders, the name snapshot). The admin shows a marker (R15).
- **Rates** (click-through, conversion) are calculated in the admin from the sums, never stored.
- **Admin API**, internal, `ApiRouteScope`, `_acl: ['mn_recommendation_statistics:read']`, controller `Controller/Admin/StatisticsController.php`:
  - `POST /api/_action/mn-recommendations/statistics` → `{ setups: [...], placements: [...], series: {...}, currency: {isoCode} }`;
  - `GET /api/_action/mn-recommendations/statistics/setup/{setupId}` → the 30-day summary over all sales channels (R18);
  - `GET /api/_action/mn-recommendations/statistics/order/{orderId}` → `{ <lineItemId>: {setupId, setupName, placement, pageType} }` (R19; `_acl` also includes `order:read`).
- **Retention (R13)**: the scheduled task `mn_recommendations.purge_statistics` runs daily and deletes `mn_recommendation_daily_stat` rows with `day` older than 13 calendar months (UTC), in batches of 10,000. Origin rows are never purged (R12). They disappear with their order line (FK cascade).

### 6. Administration (R14–R20)
- **Statistics tab** `mn.recommendations.statistics` (new route; third `mt-tabs` item in `page/mn-recommendations-list`, shown only with the privilege). It renders the page `page/mn-recommendations-statistics`:
  - filters: sales channel (all or one), period (7, 30 or 90 days, or a custom range limited to 13 months), and an optional setup filter taken from the route query `setupId` (from R18's link, removable);
  - two `sw-data-grid`/`mt-card` tables (per setup, per placement) with the R15 columns, sorted client-side by any column, "–" for a divisor of 0, and a deleted marker;
  - the chart component `mn-recommendations-statistics-chart` (a `sw-chart` line chart: one figure select, split none/setup/placement);
  - CSV export per table: built client-side from the rows shown, filters applied, UTF-8 with BOM.
  Pure logic (rates, sorting, CSV, series, labels) lives in `module/mn-recommendations/service/statistics.js` (rates, sorting, CSV, labels) and in the new admin area `statistics-chart/statistics-chart.js` (series; the chart component lives in that area, like `box-settings/`, so its import line goes into `main.js` and not into the module index another task owns), each with node tests.
- **Placement labels**: from the registry API (`mn-recommendations.placements.<name>.label`). For the element: `mn-recommendations.statistics.element` plus the page type label `mn-recommendations.statistics.pageTypes.<type>`. An unknown placement (its extension was removed) shows the technical name.
- **Setup summary (R18)**: component `mn-recommendations-setup-statistics` in `extension/component/` (a card in the *General* tab of the setup detail, only in edit mode and only with the privilege) with a link to `mn.recommendations.statistics?setupId=<id>`.
- **Order line origin (R19)**: override `sw-order-line-items-grid`. Without the privilege it makes no request. With it, it loads the origins once per order and shows "From recommendation: <setup> · <placement>" below the product label (block `sw_order_line_items_grid_grid_columns_label_link`, `{% parent %}` kept). It is added to `tests/ci/admin-overrides.json`.
- **ACL (R20)**: privilege `mn_recommendation_statistics:read`, added to the viewer role of `mn_recommendation_setup` in `acl/index.js`. A migration adds it to every saved role that has `mn_recommendation_setup.viewer` (`addAdditionalPrivileges`), because saved roles keep their privilege list until re-saved (docs/system/overview.md). Props are bound as plain booleans (LRN-0019).

### 7. Consent entry (R11)
`Tracking\StatisticsCookieSubscriber` (on `CookieGroupCollectEvent`) adds the entry `mn-recommendation-statistics` (value `1`, expiration 30 days) to the group `cookie.groupStatistical`, creating the group if it is missing (same defensive code as `CookieGroupSubscriber`). The snippets `mnRecommendations.cookie.statistics` and `...statisticsDescription` (en-GB, de-DE) go into the existing cookie snippet files. Shopware entries are off until accepted, so it is off by default. The entry is added only when `TrackingSwitch::isEnabled()` is true for the event's sales channel (R24), so the cookie configuration hash, and with it the banner, changes only in sales channels that switch counting on.

### 8. Setting "Count recommendation statistics" per sales channel (R24; also used to measure R22)
The plugin gets its first `src/Resources/config/config.xml` with one card "Statistics" / "Statistiken" and the bool field `trackingEnabled` (label "Count recommendation statistics" / "Empfehlungsstatistiken erfassen", help text naming what is counted and that the consent entry appears only when on), default `false`. The core plugin configuration page provides "All sales channels" plus per-sales-channel overrides; no own admin UI. The key `MnRecommendations.config.trackingEnabled` is public (documented). Because the default is off, installation and `plugin:update` change nothing for shoppers. `Tracking\TrackingSwitch::isEnabled(?salesChannelId)` reads it through `SystemConfigService` (sales-channel value, else the global value, else false). Cached pages: the mount and the cookie entry depend on the value, so it is read in the request that renders the page and the page carries the config cache tag that core invalidates when the value is saved; verified by an in-kernel test (LRN-0005). It gates the mount block (Twig variable set by a small `StorefrontRenderEvent` listener, or `config()` in the block), the consent entry (section 7), the endpoint and the order subscriber. Figures already collected stay readable when it is off. The perf harness toggles it between rounds (HTTP cache off). Q3 resolved by the owner: merchant setting per sales channel, default off.

## Data model and migrations
Two DBAL-only tables (internal, like `mn_recommendation_co_purchase`, ADR-0002) in `Migration1795450000TrackingTables` (`CREATE TABLE IF NOT EXISTS`):

```sql
CREATE TABLE mn_recommendation_daily_stat (
  day DATE NOT NULL,
  sales_channel_id BINARY(16) NOT NULL,
  setup_id BINARY(16) NOT NULL,           -- no FK: deleted setups keep their figures (R15)
  placement VARCHAR(64) NOT NULL,
  page_type VARCHAR(16) NOT NULL DEFAULT '',
  impressions INT UNSIGNED NOT NULL DEFAULT 0,
  clicks INT UNSIGNED NOT NULL DEFAULT 0,
  add_to_cart INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (day, sales_channel_id, setup_id, placement, page_type),
  KEY idx_setup_day (setup_id, day),
  CONSTRAINT fk_mn_rec_daily_stat_channel FOREIGN KEY (sales_channel_id) REFERENCES sales_channel (id) ON DELETE CASCADE
);

CREATE TABLE mn_recommendation_order_line_origin (
  order_line_item_id BINARY(16) NOT NULL,
  order_line_item_version_id BINARY(16) NOT NULL,
  order_id BINARY(16) NOT NULL,
  order_version_id BINARY(16) NOT NULL,
  sales_channel_id BINARY(16) NOT NULL,
  setup_id BINARY(16) NOT NULL,
  setup_name VARCHAR(255) NULL,
  placement VARCHAR(64) NOT NULL,
  page_type VARCHAR(16) NOT NULL DEFAULT '',
  ordered_at DATETIME(3) NOT NULL,        -- order date, UTC
  line_total_gross DECIMAL(20,4) NOT NULL, -- order currency
  currency_factor DOUBLE NOT NULL,
  created_at DATETIME(3) NOT NULL,
  PRIMARY KEY (order_line_item_id, order_line_item_version_id),
  KEY idx_channel_ordered (sales_channel_id, ordered_at),
  KEY idx_setup_ordered (setup_id, ordered_at),
  KEY idx_order (order_id, order_version_id),
  CONSTRAINT fk_mn_rec_origin_line FOREIGN KEY (order_line_item_id, order_line_item_version_id)
    REFERENCES order_line_item (id, version_id) ON DELETE CASCADE
);
```
- Volume (PRD constraint): at most 100 × 10 × 5 × 395 ≈ 2 M stat rows. Filters scan by `day` range (PK prefix) or `setup_id` (secondary index). The read query target is checked in T10.
- `Migration1795460000StatisticsPrivilege`: `addAdditionalPrivileges($connection, ['mn_recommendation_setup.viewer' => ['mn_recommendation_statistics:read']])`.
- `MnRecommendations::TABLES` gains both tables (children first). Uninstall without *keep user data* drops them, including the order line origins (stated in the README).
- There is no hot-path read of a new column (LRN-0017): the page path reads nothing new. The endpoint and order subscriber catch `TableNotFoundException` when the code runs before `plugin:update`.

## APIs and interfaces
| Item | Public? | Notes |
|---|---|---|
| Twig block `mn_recommendations_tracking_script` (`base.html.twig`) | public | a theme replacing `base_body_script` without `{{ parent() }}` stops counting (compatibility table) |
| JS plugin `MnRecommendationTracking` on `[data-mn-recommendation-tracking]` | public (name) | options internal |
| Consent cookie `mn-recommendation-statistics` (value `1`), group *Statistics* (`cookie.groupStatistical`) | public | like `mn-recently-viewed` |
| Counting contract: a placement is counted when it renders `recommendations.html.twig` (directly or through `placeholder.html.twig`), so that the root `.mn-recommendations` and the item attributes are present | public (documented rule) | R7; custom markup is not counted |
| Privilege `mn_recommendation_statistics:read` (part of `mn_recommendation_setup.viewer`) | public | compatibility "Privileges" |
| Config key `MnRecommendations.config.trackingEnabled` (bool, default false, per sales channel) | public | R24; compatibility "Configuration" |
| Admin snippet keys under `mn-recommendations.statistics.*`; storefront `mnRecommendations.cookie.statistics*` | public (namespaces already public) | |
| Route `frontend.mn-recommendations.track`, beacon body v1, cookie `mn-recommendation-origins` and its format, Admin API `/_action/mn-recommendations/statistics*`, both tables, the `TrackingSwitch` class, page type values | internal | listed under "What is not" |

There is no new PHP extension point and no change to existing public classes or templates, so the example plugin needs no code. It gets one integration test that proves R7 with its `exampleCheckoutFinish` placement, and a README note.

## Cross-task conventions (LRN-0012)
| Convention | Value | Owner | Verifies |
|---|---|---|---|
| Table and column names, migration timestamps | above | T1 | T2, T5, T6 tests |
| PHP constants: cookie names, page type list, event type codes, limits (10 entries, 7 days, 24 h, 30 min, 50 events, 16 KB, 13 months) in `Tracking\TrackingConventions` | above | T1 | T11 |
| Beacon body v1 and origin cookie v1 formats, with shared fixtures `tests/fixtures/tracking/{beacon,origin-cookie}.json` (valid and invalid samples plus expected parse) used by the PHP and the JS tests | above | T1 | T2 (PHP beacon), T3 (JS beacon), T4 (JS cookie), T5 (PHP cookie) |
| Consent cookie name `mn-recommendation-statistics` and its snippets | above | T4 | T11 (browser) |
| Privilege `mn_recommendation_statistics:read` and its role mapping in `acl/index.js` | above | T7 (mapping), T1 (migration) | T6 (`AdminAclTest`), T11 (viewer UI) |
| Admin snippet keys `mn-recommendations.statistics.*` (incl. `pageTypes.<type>`, `element`) | per component snippet dirs | T7 (page, page types), T8 (chart), T9 (card, order origin) | `tests/js/snippets.test.mjs` parity; T11 |
| Mount options `{url, pageType}` | above | T3 | T11 |
| Config key `MnRecommendations.config.trackingEnabled`, its labels (EN/DE) and default false | section 8 | T1 | T4 (consent gating), T11 (browser, admin) |

### 9. Monthly totals for long periods (added 2026-11-25 after T10, owner decision)
T10 measured the aggregate-on-read statistics at 1.2–5.9 s for 90 days to 13 months on the worst-case volume. A table `mn_recommendation_monthly_stat`, filled nightly for finished months from the daily rows (idempotent, with a completeness marker per month), lets the reader combine full months from monthly rows with partial months from daily rows. The API response and the figures stay identical. See T10b.

## Alternatives considered
- **Server-side counting while rendering** (count the impression when the box is rendered): breaks with the HTTP cache (R21), can't measure visibility (R1) and adds DB writes to page requests (R22). Rejected.
- **A per-root JS plugin** (`PluginManager.register(..., '.mn-recommendations')`): this relies on every loader calling `initializePlugins` afterwards. Third-party loaders may not do so, and it creates one observer per root. Rejected for a single page-level tracker with a `MutationObserver`.
- **Same-visit attribution in the PHP session, written by the beacon**: needs no new cookie, but takes the session lock right when the next page loads (file sessions) and starts a session from a beacon. Rejected in favour of a session cookie that only the browser writes. [ADR candidate] This differs from ADR-0004 (a server-written HttpOnly cookie for recently viewed). That ADR's reason (rendering on the server) doesn't apply here, because the server only reads this cookie at order time.
- **localStorage/sessionStorage plus sending the attribution with the checkout form**: breaks with express checkouts and custom checkouts. sessionStorage is per tab, so it would also lose the visit when a product is opened in a new tab. Rejected.
- **Orders and revenue as stored daily totals** (R7 read literally): would need increments on order placement and decrements or re-increments on every transition to and from `cancelled`, plus repair for order deletions and edits. That is easy to get out of step. Reading them from the origin table that R12 needs anyway is always correct. **This deviates from the literal wording of R7** (see Q1). [ADR candidate]
- **Origin in `order_line_item.payload`**: travels with the order, but is visible in customer-facing order APIs, hard to aggregate in SQL, and against ADR-0002. Rejected.
- **A DAL entity for the origin table** (gives Admin API search and entity ACL): more public surface for little gain, since the admin needs three aggregated endpoints anyway. Rejected (ADR-0002 allows DBAL-only tables).
- **A messenger queue for count writes**: still one DB write per request (the queue table) plus a worker dependency. Rejected. One upsert per beacon is enough at the target volume (see Risks).

## Risks and mitigations
1. **Impression timing in real browsers (R1)**: tabs and fade transitions, sliders that re-layout, roots taller than the viewport (on mobile, 50 % of a tall stacked slider may never be visible), background tabs, bfcache restores. *Mitigation*: the rules are in pure functions covered by JS unit tests with a fake observer and fake clock. For roots taller than twice the viewport the threshold is relative to the viewport. A bfcache restore (`pageshow` with `persisted`) starts a new page view. A Playwright check runs in the test shop for scroll, 0.5 s versus 1 s, scroll back, tabs, off-canvas and the widget (T11).
2. **Attribution correctness across variants, visits and consent (R4, R5)**: the cookie format is shared between JS and PHP, the visit rules sit on both sides, net and gross orders differ, and orders can be in foreign currencies. *Mitigation*: shared fixtures (T1), integration tests per AC noun (LRN-0014: same visit, variant, new visit, 6 and 8 days, last wins, foreign currency, net order, cancelled later, two setups in one order), and parsing that never throws.
3. **Load and abuse on the counting endpoint**: each beacon is a full storefront request. Popular rows get concurrent upserts (row lock waits, deadlocks), and forged requests can inflate counts. *Mitigation*: batching (3 s and `pagehide`, at most about 2 beacons per page view), one multi-row upsert, dropped unknown setups and placements, deadlocks caught and dropped (best effort, R23). Abuse is accepted for anonymous figures (Q8). T10 measures the beacon request time in prod mode.
4. **Re-prompting all shoppers for consent**: a new cookie-consent entry changes Shopware's cookie configuration hash, so all shoppers see the banner again after the update. *Mitigation*: counting is off by default per sales channel (R24) and the entry is only added where it is on, so the update changes nothing; the banner reappears only in a sales channel when the merchant switches counting on. Upgrade and README note say so (Q5 resolved).
5. **Themes**: a theme that replaces `base_body_script` without `{{ parent() }}` or drops the data attributes in `component_mn_recommendations_item` stops counting. Custom add-to-cart buttons that are not `<form>` submits are not counted as add to cart. *Mitigation*: documented in the compatibility table. The tracker uses only the plugin's own hooks and core's form and link semantics (ADR-0014).
6. **Reverse proxies**: a proxy configured to bypass its cache when unknown cookies are present would see more misses once `mn-recommendation-origins` exists. Shopware's own HTTP cache ignores foreign cookies. *Mitigation*: README note.
7. **Known gaps accepted at T4/T5 review**: (a) if the consent cookie disappears without a `CookieConfiguration_Update` (expiry, manual deletion) during an active visit, entries from an earlier visit younger than 24 h survive (bounded by the server's 24 h backstop; a full fix needs a visit-start field, cookie v2); (b) the origin cookie uses `path=/`, so on one host with path-prefixed sales channels a click in channel A can be attributed to an order in channel B when both count; (c) switching counting off leaves existing origin and consent cookies in browsers until they expire, while the server stops attributing (R24 holds). *Mitigation*: README notes (T12).
7. **Statistics query time at full volume** (2 M rows): *Mitigation*: the PK and index design above, and a seeded timing check in T10 (target: any filter of up to 90 days answers in ≤ 1 s in the test shop; the custom range is limited to 13 months).

## Test strategy
One test per AC and real risk, on the most suitable layer, no core-behaviour tests (LRN-0027). Integration runs, the perf harness and browser checks in `tier-app` are scheduled one at a time (LRN-0003). Every endpoint test has an uppercase-id case (LRN-0001). Admin checks use a non-default language and a viewer-only user (LRN-0031, LRN-0019).

### How each AC is verified (LRN-0029)
| AC | Layer and test | Needs |
|---|---|---|
| R1 | JS unit (`tests/js/tracking.test.mjs`, fake `IntersectionObserver` and clock): ≥ 50 % for 1 s counts 1; 0.5 s counts 0; away and back adds 0; hidden page interrupts; tab pane not intersecting counts 0 until shown; root without products counts 0. **Browser** (Playwright, `tests/browser/tracking-check.mjs`): a real product page with a slider below the fold, scroll so half is visible, beacons captured with `page.on('request')` (1 after ≥ 1 s, none at 0.5 s, none after scrolling back), tabs A/B, then one end-to-end read through the statistics API | exclusive tier-app slot; `playwright-core` in `/var/www/e2e`; admin login from `~/.config/mn-tier-app-admin.env` to create data and read figures (allowed, test shop only); a non-headless user agent string (R6 filters `HeadlessChrome`) |
| R2 | JS unit: mouse click and middle click on a link in an item count, modal links and add-to-cart buttons don't. Browser: Enter on a focused product link counts (real keyboard activation) | as R1 |
| R3 | JS unit: submit of an item form with quantity 3 counts 1 | none |
| R4 | PHP integration (`Tracking/OrderAttributionTest`): same visit plus variant; new visit (no consent, entry 2 days old) not attributed; consent 6 days attributed, 8 days not; A then B gives B. JS unit: visit end after 30 min idle, session cookie without consent | seed customer per suite |
| R5 | PHP integration (`Tracking/StatisticsReaderTest`): order in a currency with factor 1.1, line 119.00 gives revenue 108.18; cancel through the state machine gives 0 orders and 0 revenue; one order with lines from A and B counts 1 each; net-price order counts gross | a test currency created and deleted by the suite |
| R6 | PHP integration (`Tracking/TrackingEndpointTest`): crawler user agent gives 204 and no row. Previews: in 6.7 the Shopping Experiences designer and other admin previews render administration components and never load the storefront JS, so they can't send counts. The browser check (T11) opens a layout in the designer and asserts zero requests to the track route | admin login (test shop) |
| R7 | PHP integration with the example plugin (`Placement/ExamplePlacementTrackingTest`, skips without it like `ExamplePlacementBoxSettingsTest`): the finish page renders the root with `exampleCheckoutFinish`, a beacon for it is stored, and the statistics API returns it | example plugin installed (CI does this) |
| R8 | JS unit: without consent, the only storage is the session cookie, no `localStorage` or `sessionStorage`. Integration: a stored row holds only the dimension and counter columns. Browser: cookie list after view and click without consent shows only session cookies from the plugin | as R1 |
| R9/R10 | JS unit: revoke deletes the cookie; a start without consent drops old entries. PHP integration: no consent cookie, entry 2 days old, not attributed (shared with R4) | none |
| R11 | PHP unit (`StatisticsCookieSubscriberTest`, pattern of `CookieGroupSubscriberTest`): entry in `cookie.groupStatistical`, group created if missing; snippet parity by `snippets.test.mjs`. Off by default is core behaviour, not tested | none |
| R12/R13 | PHP integration (`Tracking/PurgeStatisticsTest`): a row 14 months old is deleted, one 12 months old is kept, an origin row from 14 months ago is kept and still returned by the order endpoint | none |
| R14–R16 | PHP integration (StatisticsReader/Controller): 2 channels × 60 days, channel and last-30-days filters, grouping, series split. JS unit (`statistics.test.mjs`): sorting per column, "–" for a divisor of 0, deleted marker, series building. Admin UI check (screenshots, EN and DE) | admin login (test shop) |
| R17 | JS unit: CSV of the shown rows with the filters applied, same columns and figures | none |
| R18 | PHP integration: the summary endpoint sums 30 days over all channels. UI check: the card and the link open the filtered view | admin login |
| R19 | PHP integration: the order endpoint returns only attributed lines. UI check: the order detail shows the origin on the line | admin login |
| R20 | PHP integration (extend `AdminAclTest`): without the privilege, 403 on all three endpoints; with the viewer role, 200. JS unit: `acl/index.js` mapping (existing ACL test in `admin-helpers.test.mjs`). Integration: the migration adds the privilege to a saved viewer role. UI check with a viewer-only user and with a user without the privilege (tab, card and origin hidden), in EN and DE | a viewer-only and a no-privilege admin user, created and deleted through the Admin API by the check script in the test shop (Q7) |
| R21 | PHP integration (in one kernel, LRN-0005): a product page served from the HTTP cache contains the tracking mount and the recommendation roots, and the track route is `no-store` and never cached. Browser check: counts arrive from a normal page load | none extra |
| R22 | Perf harness (`tests/perf/measure.php pages`, new cases `pdp-tracking` (product page with an element, switch off → on) and `order-tracking` (order placement with a 10-entry origin cookie, switch off → on); also the timing of the beacon request (informational) and of the statistics read API on about 2 M seeded rows), prod mode, 10,000 products and 50,000 orders, N = 30, alternating rounds. Pass: median delta ≤ 10 ms in each case, baselines compared too (LRN-0009) | exclusive tier-app slot, prod mode (`APP_ENV=prod`, `SHOPWARE_HTTP_CACHE_ENABLED=0`), the perf seed |
| R23 | JS unit: `sendBeacon` returns false and `fetch` rejects without throwing or logging. Browser: track route aborted with `page.route`, clicks still navigate, no console errors. PHP integration: endpoint answers 204 on malformed input; attribution failure doesn't fail the order | as R1 |
| R24 | PHP unit (`TrackingSwitchTest`: unset → false, global on, per-channel override off/on). PHP unit (`StatisticsCookieSubscriberTest`): no entry when off. PHP integration: endpoint and attribution store nothing when off for the channel (extends T2/T5 switch cases); `TrackingMountTest`: no mount when off, a page cached while off gets the mount after switching on (config cache tag). Browser (T11): default state no consent entry and no beacons; switched on for one channel only. Admin (T11): the setting on the plugin configuration page in EN/DE, default off | sequential slot |
| No change to existing output | `BoxBaselineTest` with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` unchanged, and the raw-byte proof that `recommendations.html.twig`, `placeholder.html.twig` and the element template are untouched (git diff empty) (LRN-0023) | sequential slot |

## Requirement traceability
| Requirement | Components | Tasks |
|---|---|---|
| R1 | tracker impressions, mount, page type | T3, T11 |
| R2 | tracker clicks | T3, T11 |
| R3 | tracker add to cart | T3 |
| R4 | origin cookie (JS), OriginCookie parser, OrderAttributionSubscriber | T1, T4, T5 |
| R5 | origin rows (gross, factor), StatisticsReader (cancelled, distinct orders) | T5, T6 |
| R6 | BotFilter, endpoint; previews by construction | T2, T11 |
| R7 | endpoint placement validation via registry, MutationObserver, daily table | T1, T2, T3, T11 |
| R8 | endpoint (no identifiers), origin cookie without consent (session) | T2, T4, T11 |
| R9, R10 | origin cookie consent rules, server 24 h backstop | T4, T5 |
| R11 | StatisticsCookieSubscriber, snippets | T4 |
| R12 | origin table, FK cascade, no purge | T1, T5, T6 |
| R13 | PurgeStatisticsTask | T2 |
| R14, R15 | Statistics page, tables, reader | T6, T7 |
| R16 | chart component, series | T6, T8 |
| R17 | CSV export | T7 |
| R18 | setup summary card, summary endpoint | T6, T9 |
| R19 | order line origin override, order endpoint | T6, T9 |
| R20 | privilege, ACL mapping, migration, `_acl` | T1, T6, T7, T9, T11 |
| R21 | client-side counting, uncached route, mount in cached page | T2, T3, T11 |
| R22 | background beacons, switch, perf harness | T1, T3, T10 |
| R24 | config.xml, TrackingSwitch, gating in mount, consent entry, endpoint, attribution | T1, T2, T3, T4, T5, T11 |
| R23 | best-effort sending, 204 always, attribution errors caught | T2, T3, T5, T11 |

## Open questions
1. **R7 "all figures are stored as totals per day"**: the design stores impressions, clicks and add to cart as daily totals, but calculates orders and revenue from the per-line origins (which R12 requires anyway) at read time, so cancellations at any time are handled correctly. The shown figures are the same. Does the owner accept this reading? If not, a daily recompute or state-transition bookkeeping is needed (one more task). (owner)
2. **Definition of "visit"** (R4a, R8): proposed as the browser session, ended after 30 minutes without a page view, with a server backstop of 24 h. OK? (owner)
3. **Resolved 2026-11-24 (owner): merchant setting per sales channel, default off (R24, section 8).** Original question: internal switch (no UI) is needed to measure R22 within one run (cross-run comparisons vary by 10–27 %, LRN-0009), and it doubles as an emergency off. Keep it internal, or make it a merchant setting "Count recommendation statistics"? Default: internal. (owner)
4. **R20 "core roles that already include the Recommendations module"**: read as saved roles that contain `mn_recommendation_setup.viewer` (migration). The core roles `cms`, `product` and `category`, which the plugin extends only with setup read rights, do **not** get statistics. Correct? (owner)
5. **Resolved 2026-11-24 by R24 (default off, entry only where on).** Original question: consent banner shown again after the update (new entry changes the cookie hash, Risk 4): acceptable? Should the entry rather be added to an existing group? The PRD fixes *Statistics*. (owner)
6. **Legal reading of the same-visit session cookie without consent** (R8 permits storage within the visit): the owner/merchant should confirm that a first-party session cookie used for attribution without consent fits their consent policy. The alternative (PHP session) costs R22 headroom. (owner)
7. **Restricted admin users for UI checks** (R20, LRN-0031): may the check script create and delete a viewer-only user and a user without the privilege in tier-app through the Admin API (agent-ui login)? If not, R20's UI part is reported as covered by integration tests only. (owner)
8. **Abuse**: anonymous counts can be inflated by anyone scripting the endpoint; no rate limit is planned. OK for v1? (owner)
9. **Doc corrections** (docs/system): `overview.md` and `core.md` still say version 0.2.0 and miss FEAT-0007 (0.3.0: `presentation` slot key, `MnRecommendationTabs`, tab blocks); `storefront.md` lists only two JS plugins and says the storefront snippet file holds only `mnRecommendations.element.ariaLabel`; `tests-ci.md` says the example constraint is `^0.1 || ^0.2 || ^1.0` (it is `^0.1 || ^0.2 || ^0.3 || ^1.0`). To be fixed when /build updates docs/system after this feature (T12 notes them).
