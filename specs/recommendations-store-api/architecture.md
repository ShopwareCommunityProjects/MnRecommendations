---
status: approved
prd: ./prd.md
---
# Architecture: Recommendations in the Store API (FEAT-0008)

## Approach summary
The Store API becomes a second front door to the same pipeline. Recommendations, counting and attribution are not implemented a second time. New Store API routes under `/store-api/mn-recommendations/` call the existing pieces:
- `RecommendationService` (R1, R2);
- `AssignmentResolver` (R3);
- `RecentlyViewedHistory`/`RecentlyViewedList` (R8, R9);
- `StatisticsWriter` (R11);
- `OrderAttribution` (R13).

The routes return plugin-owned Store API structs. Their `products` field is a real `ProductCollection`, so Shopware's `StructEncoder` encodes the products like any Store API product list, with `ApiAware` filtering and `includes` (R5). The Shopping Experiences element's resolver gets a Store API branch:
- setups that aren't shopper-specific carry their products directly;
- shopper-specific setups are marked `deferred` in the cacheable CMS response, and the frontend loads them per shopper through the setup route. This is the Store API version of ADR-0005 (R4, R18).

A headless frontend has no browser state the server can read: no consent cookies, no guest-history cookie, no origin cookie. All of it moves to one server-side record per Store API context token, in the table `mn_recommendation_api_session`. The record is keyed by a SHA-256 hash of the token and holds four things:
- the consent statement (R10);
- the guest's recently viewed list (R9);
- the interaction memory for attribution (R13);
- a report flood counter (R14).

Logged-in customers keep using the existing customer table for recently viewed, so their history is shared with storefronts (R9). The storefront code paths, templates and cookies stay as they are. Every new branch is taken only when the main request is in the `store-api` route scope and isn't an administration proxy request (R21, LRN-0033).

## Current state (relevant code with paths)
Everything here was checked in the code on 2026-11-26 unless it is marked [inferred].
- **No Store API code exists.**
  - There are no `store-api` routes and no `Resources/Schema/StoreApi`, and the README says "No Store API" (`README.md:157`).
  - Routes are attribute routes auto-imported from `src/Controller` (`src/Resources/config/routes.php`). Services are auto-imported from `src/Resources/config/services/*.php` (`services.php`). New areas therefore need no shared wiring file.
- **Pipeline** (`src/Core/RecommendationService.php`):
  - `recommend(RecommendationRequest, SalesChannelContext)` and `recommendForPlacement(placement, sourceIds, context, ?Cart, ?Request)` are public API.
  - `recommendForPlacement()` attaches the placement row's `BoxSettings`. An empty or inactive placement gives an empty result.
  - `RecommendationResult` (`src/Core/RecommendationResult.php`) is **not a `Struct`**. It carries the `SetupEntity`, a `ProductCollection` and `?BoxSettings`, and `getHeading()` reads the translated heading.
- **CMS element** (`src/Cms/RecommendationsCmsElementResolver.php`):
  - It builds `RecommendationsElementData` (apiAlias `mn_recommendations_element`) with `RecommendationsElementItem`s (apiAlias `mn_recommendations_element_item`, modes `direct`/`placeholder`) and `LayoutOptions` (JSON `{boxLayout, displayMode, elMinWidth, boxSettings}`).
  - Shopper-specific types and setups with *exclude in cart* become placeholders without products.
  - The same resolver runs for Store API CMS responses. `ProductDetailRoute`, `CmsRoute` and `CategoryRoute` all have `_httpCache: true` in 6.7.16.
  - So today the `result` of a fixed setup that isn't shopper-specific is serialized through Symfony's object normalizer, because `RecommendationResult` is not a `Struct` [inferred from `StructEncoder::encodeStruct()`, `vendor/shopware/core/System/SalesChannel/Api/StructEncoder.php`]. The nested products and the setup entity are therefore encoded without `ApiAware` or `includes` handling. The setup's own fields are meant for the Admin API only (`tests/Unit/Entity/DefinitionsTest.php::testEveryFieldIsApiAwareOwnFieldsForTheAdminOnly`).
  - The only documented public Store API data is `layout.boxSettings` (`docs/compatibility.md`).
- **Assigned setups and tabs:** `AssignmentResolver::resolve()` (public) and the element slot keys `source` and `presentation` (`stacked`|`tabs`). `RecommendationsElementData::isTabs()` gives tabs only with at least 2 items.
- **Recently viewed** (ADR-0004, `src/Type/RecentlyViewed/`):
  - `RecentlyViewedHistory` reads consent only from the cookie `mn-recently-viewed` (`ConsentCookie::isGiven(Request)`).
  - Guests are stored in the HttpOnly cookie `mn-recently-viewed-list` (`GuestHistoryCookie`). Customers are stored in `mn_recommendation_recently_viewed` (`DbalRecentlyViewedStore`, row-wise record and trim; `RecentlyViewedList` keeps at most 20 for 30 days).
  - `RecentlyViewedType::getCandidates()` asks the history with the request's cookies, so for a Store API request it returns an empty list today.
  - `LoginMergeSubscriber` merges only when the guest cookie is present.
  - Storefront routes: `frontend.mn-recommendations.recently-viewed.record|clear` (`src/Controller/Storefront/RecentlyViewedController.php`).
  - Daily purge: `PurgeRecentlyViewedTaskHandler::run()` calls `RecentlyViewedHistory::purge()`.
- **Statistics** (FEAT-0004, `src/Tracking/`):
  - `TrackingController` takes beacon v1 (`BeaconParser`; storefront route; always 204), checks `BotFilter::isBot(UA)`, and calls `StatisticsWriter::write(salesChannelId, events)`. The writer validates the placement against `PlacementRegistry`, checks that the setup exists and does one upsert.
  - `TrackingSwitch::isEnabled(salesChannelId)` reads `MnRecommendations.config.trackingEnabled` (default off) and gates all of it.
  - The constants are in `TrackingConventions`.
- **Attribution** (`OrderAttributionSubscriber::onOrderPlaced()`):
  - It acts only when the main request's `_routeScope` contains `storefront` and the source isn't `AdminSalesChannelApiSource` (LRN-0033).
  - It reads the raw origin cookie and calls `OrderAttribution::attribute(order, cookieValue, consent, now)`. That method parses the cookie (`OriginCookie`), filters by window (7 days with consent, a 24 h backstop without), matches variant families with one query, lets the newest entry win and inserts `mn_recommendation_order_line_origin` rows.
  - The order detail origin in the administration reads that table for any order.
  - `docs/compatibility.md` and the README say that orders placed through the administration or the Store API are not attributed.
- **R15 (placements tab and settings):**
  - `module/mn-recommendations/component/mn-recommendations-placements/index.js::loadSalesChannels()` loads **all** sales channels, with no type filter.
  - The statistics filter is an entity select without a type filter.
  - `trackingEnabled` is a normal `config.xml` field that core offers for every sales channel.
  - Headless channels can therefore already be configured. tier-app has one, of type `Headless`.
  - Only `AdminSalesChannelLookup::defaultSalesChannelId()` falls back to the first *storefront* channel. It is used for the "Applies" line of a product without any visibility, which is outside R15.
- **Store API caching (6.7.16):** `CacheResponseSubscriber` caches store-api GET responses only for routes with `_httpCache`, only under the `CACHE_REWORK` flag, and keyed by the context cache hash. Routes without `_httpCache` get `noCache`. A context token lives `shopware.api.store.context_lifetime`, `P1D` by default.
- **OpenAPI:** core loads plugin schema fragments from `<bundle path>/Resources/Schema/StoreApi/` (`BundleSchemaPathCollection`), which is `src/Resources/Schema/StoreApi/` here.
- **Tests and tooling:**
  - `tests/Integration/IntegrationTestCase.php` and `Storefront/StorefrontTestCase.php` make in-kernel storefront requests. There is no Store API helper yet.
  - `tests/perf/measure.php pages` already has request-pair cases with a `send` callback (FEAT-0004 `order-tracking`, `track-beacon`).
  - `tests/Integration/Regression/BoxBaselineTest.php` holds the golden HTML.
  - `FoundationTest` and `TablesTest` list the tables and foreign keys.
  - `RecentlyViewedStorefrontTest` and `PurgeRecentlyViewedTaskHandlerTest` call the purge handler.
  - The example placement is `exampleCheckoutFinish` (`examples/MnRecommendationsExample`).
  - The version is 0.4.0, and the example plugin's constraint is `^0.1 || ^0.2 || ^0.3 || ^0.4 || ^1.0`.

## Proposed design

### 1. Shared foundation (`src/StoreApi/`, T1)
- **`StoreApi\StoreApiConventions`** (@internal): route paths and names, apiAliases, field names, error codes, consent keys, report limits and windows. One owner for all of them (LRN-0012).
- **`StoreApi\StoreApiScope::isStoreApiRequest(?Request)`**: true when `_routeScope` contains `store-api` and the request's context source isn't `AdminSalesChannelApiSource`. Every branch that changes behaviour for headless calls uses only this check (LRN-0033).
- **`StoreApi\RecommendationsStoreApiException extends HttpException`**, with the error codes of section 7.
- **Response structs**: `RecommendationStruct`, `AssignedRecommendationsStruct`, `RecentlyViewedStruct`, `ConsentStruct`, `ElementStruct` and `ElementItemStruct`. They extend `Shopware\Core\Framework\Struct\Struct`, so `StructEncoder` handles them. Their fields are listed under "APIs and interfaces".
- **`StoreApi\ResultPresenter`** turns a `RecommendationResult` into a `RecommendationStruct`. It fills:
  - `heading`: `RecommendationResult::getHeading()`, in the request language;
  - `boxSettings`: `BoxSettings::toArray()` or null. For placements this is the result's value, which is the saved row;
  - `countingEnabled`: `TrackingSwitch::isEnabled(channel)`;
  - `products`: the result's `ProductCollection` itself.
  
  It doesn't sort or filter: the pipeline has already done that. It is shared by the routes (T2, T5) and the element branch (T5), so every result has the same fields.
- **`StoreApi\Session\ApiSessionStore`** (DBAL, table `mn_recommendation_api_session`):
  - `load(token, salesChannelId): ApiSession`, an immutable value with the consent flags, the guest list as a `RecentlyViewedList`, the origins and the flood counter;
  - `setConsent(token, channel, ?customerId, recentlyViewed?, statistics?)`;
  - `saveGuestList(...)`, `addOrigins(...)`;
  - `countReport(token, channel, events, now): bool`, for the flood window;
  - `transfer(oldToken, newToken, customerId)`, on login;
  - `originsForCustomer(customerId, since)`;
  - `purge(now)`.
  
  The token is hashed (`hash('sha256', $token, true)`) before every query, and the raw token is never stored. Reads catch `TableNotFoundException` and return an empty session, so code deployed before `plugin:update` means "no consent" rather than a 500 (LRN-0017). The store takes a clock (`Psr\Clock\ClockInterface`) so tests can set the time.
- **Migration and purge**: the migration, the new entry in `MnRecommendations::TABLES`, and the purge in `PurgeRecentlyViewedTaskHandler`, so one daily task cleans everything shaped like recently viewed.
- **OpenAPI fragment** `src/Resources/Schema/StoreApi/mn-recommendations.json`: every route, parameter, response schema and error, written from this document. T7 finalises the descriptions.
- **Test helper** `tests/Integration/StoreApi/StoreApiTestTrait.php`:
  - in-kernel Store API requests with `sw-access-key`, `sw-context-token` and `sw-language-id`;
  - a throwaway **headless** sales channel, created and deleted per suite, with an optional second language;
  - customer login and cart fill.

### 2. Setup and placement routes (R1, R2, R5–R7, R18; T2)
- **Setup** `GET|POST /store-api/mn-recommendations/setup/{setupId}`, with an optional `productId`.
  - It builds the request exactly as the element does (`RecommendationsCmsElementResolver::item()`): the variant is the current product, its parent is the source, and the request is passed with `withRequest($request)`. Then it calls `recommend()`.
  - An unknown or inactive setup, an unavailable type, or a type that needs a product when there is none gives an empty result (200).
  - A malformed id gives 400.
  - An inactive or invisible `productId` gives an empty result: the pipeline and `SourceProductLoader` already show nothing for it [inferred; T2 tests it].
- **Placement** `GET|POST /store-api/mn-recommendations/placement/{placement}`, with an optional `productId` and optional `sourceProductIds` (at most 10).
  - An unregistered placement name gives 404 `MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND`.
  - `cart`, `offcanvasCart`, `checkout`: the source products are the shopper's cart (`CartService::getCart(token)`, `PlacementPageSubscriber::sourceProductIds()`), and the cart is passed on. An empty cart gives an empty result with no further query, as in the storefront.
  - `autoRecentlyViewed`: `productId` is the current product.
  - Placements of other extensions: the sources are `sourceProductIds`, else `productId`, as in today's widget.
  - Then `recommendForPlacement()`. A placement that is off, or a setup without products, gives an empty result with the placement's box settings.
- **Both routes**:
  - `_routeScope: store-api`, no `_httpCache`, `_noStore: true`. The response is a `StoreApiResponse` with `no-store, private` (R18).
  - `productId` and `setupId` are lowercased before `Uuid::isValid()` (LRN-0001).

### 3. Assigned setups and the element (R3, R4; T5)
- **Assigned** `GET|POST /store-api/mn-recommendations/product/{productId}/assigned`.
  - The product is loaded through `sales_channel.product.repository`, so visibility and active apply. Not found gives 404 `MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND`.
  - Then `AssignmentResolver::resolve()` and `SetupLoader::loadMany()`. Each setup goes through the same decision as the element's `item()`.
  - Every setup is resolved with `recommend()`, the product as current and its parent as source. That includes shopper-specific setups, because this route isn't cached.
  - Empty results are left out; the rest keep the assignment order.
  - `presentation` and `boxSettings` come from the element the merchant configured. `ProductLayoutElementLookup` reads the first `mn-recommendations` slot with `source: assigned` in the product's effective layout. That layout is `product.cmsPageId`, else the sales channel's `core.cms.default_product_cms_page`, with the product's `slotConfig` overrides and the slot translation's language fallback. One DBAL query; without such an element the values are `stacked` and null.
  - `presentation` is returned **as configured**. The guide states the storefront rule that a single remaining setup shows as a plain slider: the R3 AC expects "marked as tabs" when only Y is left (Open question 3).
- **Element in Store API CMS responses.** When `StoreApiScope::isStoreApiRequest($resolverContext->getRequest())` is true, `RecommendationsCmsElementResolver::enrich()` sets an `ElementStruct`. It keeps the apiAlias `mn_recommendations_element`, so `layout` stays where `docs/compatibility.md` promises it. Fields:
  - `source`, `presentation`, `layout` (the unchanged `LayoutOptions` JSON), `countingEnabled`;
  - `items[]` (`ElementItemStruct`): `setupId`, `type`, `heading`, `mode`, `recommendation`.
  
  Item modes:
  - `direct`: carries the setup's `RecommendationStruct` with products.
  - `deferred`: carries no products. Used for shopper-specific types and for *exclude in cart*. The frontend loads these with the setup route (`setupId` plus the page's `productId`). This keeps product, category and landing responses cacheable with the existing tags (R18).
  
  The storefront branch isn't touched: the same `RecommendationsElementData`, the same templates (R21). Both branches share the decision logic in `item()`, so the rules for active setups, types, source products and empty results can't drift apart.

### 4. Recently viewed and consent (R8–R10; T3)
- **Consent**: `GET /store-api/mn-recommendations/consent` and `POST /store-api/mn-recommendations/consent`.
  - The body is `{"recentlyViewed"?: bool, "statistics"?: bool}`. An omitted key stays as it is. The response is the `ConsentStruct`. Without any statement, both are false.
  - Withdrawing `recentlyViewed` deletes, in the same request, the token's guest list and, for a logged-in registered customer, the customer's stored list. This is the storefront's revoke (`RecentlyViewedHistory::clear()` semantics).
  - Withdrawing `statistics` removes `customer_id` from the token's row, so attribution falls back to the same visit, and drops origins older than the visit window.
  - The statement belongs to the context token, like a browser's consent cookie. On login it moves to the new token (below).
  - When a logged-in customer gives statistics consent, `setConsent` stores their customer id.
- **Read**: `GET|POST /store-api/mn-recommendations/recently-viewed`, with an optional `productId` (the current product, which is left out).
  - The ids come from `ApiRecentlyViewedHistory`: consent and the guest list from the API session, the customer's list from `RecentlyViewedStore`.
  - The products are loaded through the same `ProductFilter` criteria as the pipeline: no inactive or invisible products, and not the current product's variant family. They keep the history's order, at most 20.
  - The response is a `RecentlyViewedStruct` with `products` and `consent`. Without consent, the list is empty (R10).
- **Record**: `POST /store-api/mn-recommendations/recently-viewed/record` with `{productId}`. Always 204, and nothing is stored without consent. For guests, `RecentlyViewedList::record()` is written into the session row. For customers, `RecentlyViewedStore::record()` writes row by row, exactly as in the storefront.
- **Clear**: `DELETE /store-api/mn-recommendations/recently-viewed`. Always 204, also without consent.
- **Pipeline**: `RecentlyViewedType::getCandidates()` uses the API history when `StoreApiScope::isStoreApiRequest($request)` is true, and the cookie history otherwise. The storefront path doesn't change. This makes R1 and R2 work in the API for `recentlyViewed` setups and for `autoRecentlyViewed`.
- **Login merge (R9)**: a new `StoreApi\Session\ApiLoginSubscriber` on `CustomerLoginEvent`, active only for Store API main requests.
  - The old token comes from the request header `sw-context-token`, the new one from `$event->getContextToken()`.
  - For a registered customer (not a guest account) with recently-viewed consent and a non-empty guest list, the guest list is merged into the customer's list through a new additive method `RecentlyViewedHistory::mergeListIntoCustomer(RecentlyViewedList, customerId)`. The cookie path `mergeGuestHistory()` calls the same method, so the merge rules exist only once.
  - Then `ApiSessionStore::transfer()`: consent and origins move to the new token, `customer_id` is set when statistics consent is given, and the guest list is emptied.
  - `LoginMergeSubscriber`, the cookie path, stays untouched.

### 5. Statistics reports and attribution (R11, R13, R14; T4)
- **Report**: `POST /store-api/mn-recommendations/events` with `{"events": [{"type": "impression"|"click"|"addToCart", "setupId", "placement", "pageType"?, "productId"?}]}`. Always 204, also for invalid input, bots, floods or counting off (R14, as FEAT-0004 R23). In order:
  1. `TrackingSwitch`.
  2. `BotFilter::isBot(User-Agent)` on the request's user agent. The guide tells frontends that render on the server to forward the shopper's user agent.
  3. Limits: at most 16 KB and 50 events per report, the beacon limits from `TrackingConventions`. Flood window: at most `REPORT_MAX_EVENTS_PER_WINDOW` (300) events per context token per 10 minutes, counted in the session row. A report over the limit is dropped whole.
  4. `ReportParser` maps the events to the existing `BeaconEvent` shape (`i|c|a`). `pageType` is required for `mn-recommendations` and forced to `''` for other placements, as in `BeaconParser`. `productId` is required for `click` and `addToCart`, and is lowercased and validated.
  5. `StatisticsWriter::write()`: the same daily totals and the same checks on placement and setup (R11: one set of figures).
  6. Clicks and add to cart with a product are stored as origins in the session row: the newest per product, at most `TrackingConventions::ORIGIN_MAX_ENTRIES`, with the server's timestamp (no client clock skew).
  
  Which reports count (LRN-0039): Store API reports count, storefront beacons count as before, and the administration and previews send none.
- **Attribution**:
  - `OrderAttribution` gets an internal method `attributeEntries(OrderEntity, list<OriginEntry>, int $windowSeconds, now)`. The existing `attribute()` parses the cookie and delegates to it. This is a pure refactor, pinned by the existing `OrderAttributionTest`.
  - `OrderAttributionSubscriber` gets a second branch for Store API main requests (`StoreApiScope`; administration proxy excluded), only where counting is on. Its entries come from `ApiSessionStore` for `$event->getSalesChannelContext()->getToken()`, with a 24 h window: "same visit" means the same token and at most 24 h (R13).
  - With statistics consent on the token, it adds the entries of the customer's other consenting sessions (`originsForCustomer(customerId, now − 7 d)`), with a 7-day window.
  - The newest entry wins and variant families match, as today.
  
  Which orders count (LRN-0039): storefront orders through the cookie, unchanged; Store API orders through the session. Administration and sales channel proxy orders don't count. Each has its own integration case.
- **Origin in the administration**: unchanged. It reads the origin table for any order (last sentence of R13).

### 6. Administration (R15)
No code change is planned. The placements tab, the box settings modal, the statistics filter and the counting setting already list every sales channel type (see Current state).
- T9 checks this in the administration with a headless channel, in English and German, and as a viewer-only user.
- The R2 and R11 integration tests run in a headless channel.
- If T9 finds a gap, it becomes a follow-up task: no task in this plan owns administration code.
- The `config.xml` help text gets one sentence saying that counting also covers Store API reports and orders (T1).

### 7. Errors (R7)
| Case | Response |
|---|---|
| Malformed id (setup, product, an entry of `sourceProductIds`) | 400 `MN_RECOMMENDATIONS__INVALID_ID` |
| Invalid parameter type, more than 10 `sourceProductIds` | 400 `MN_RECOMMENDATIONS__INVALID_PARAMETER` |
| Unregistered placement name | 404 `MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND` |
| Product of the assigned route not found, inactive or not visible in the sales channel | 404 `MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND` |
| Unknown or inactive setup; placement off; setup without products; type unavailable; `productId` parameter offline | 200 with empty `products` |
| Report, record or clear with any problem | 204 |

Errors use Shopware's Store API error format (`errors[].code`, `status`, `detail`). The routes don't swallow other exceptions: a 500 there is a bug, and each route's tests cover their R7 cases.

### 8. Developer guide and its check (R12, R16, R19, R20; T7, T8)
- **Guide**: `docs/store-api.md`, in English, one section per capability. The capabilities are:
  - recommendations per setup, per placement, per element and for assigned setups with tabs;
  - recently viewed;
  - box settings and headings;
  - consent;
  - counting rules: impression, click and add to cart exactly as in FEAT-0004 R1–R3 and `docs/compatibility.md`;
  - attribution and token handling;
  - errors;
  - caching advice: never cache these responses per URL, and load `deferred` items per shopper.
  
  `docs/extending.md` and the README link to it.
- **Example format** (fixed here so T7 and T8 agree):
  - each example request is a fenced `http` block directly after the line `<!-- mn-example: <name> -->`;
  - its documented response is the next fenced `json` block, after `<!-- mn-response: <name> status=<code> -->`;
  - placeholders are written `{{setupId}}`, `{{productId}}`, `{{placement}}`, `{{contextToken}}`, `{{accessKey}}`, `{{languageId}}`;
  - a response may shorten lists to one element and products to the fields the section talks about.
- **Check** (T8): `GuideExamplesTest` parses the guide, creates its own fixtures in a throwaway headless channel, runs every example in-kernel and compares with `GuideComparator`:
  - every documented field path exists, with the same JSON type;
  - objects with a plugin apiAlias (`mn_recommendations_*`) have no undocumented fields;
  - `product` objects must contain the documented fields, and extra fields are allowed;
  - for errors, the status and `errors[0].code` must match.
  
  `OpenApiSchemaTest` checks that every route of `StoreApiConventions` is in the generated `/store-api/_info/openapi3.json`, with a description.

## Data model and migrations
`Migration1795480000StoreApiSession` uses `CREATE TABLE IF NOT EXISTS` and creates an internal, DBAL-only table (ADR-0002):

```sql
CREATE TABLE mn_recommendation_api_session (
  token_hash BINARY(32) NOT NULL,               -- SHA-256 of the Store API context token, never the token itself
  sales_channel_id BINARY(16) NOT NULL,
  customer_id BINARY(16) NULL,                  -- only while statistics consent is given (attribution across sessions)
  consent_recently_viewed TINYINT(1) NOT NULL DEFAULT 0,
  consent_statistics TINYINT(1) NOT NULL DEFAULT 0,
  recently_viewed JSON NULL,                    -- guests only: {"<product id>": <view ms>, ...}, max 20 / 30 days
  origins JSON NULL,                            -- [{"p","s","pl","g","ts"}], newest per product, max 10
  report_window_start DATETIME(3) NULL,
  report_count INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at DATETIME(3) NOT NULL,
  PRIMARY KEY (token_hash),
  KEY idx_customer (customer_id, updated_at),
  KEY idx_updated (updated_at),
  CONSTRAINT fk_mn_rec_api_session_channel FOREIGN KEY (sales_channel_id) REFERENCES sales_channel (id) ON DELETE CASCADE,
  CONSTRAINT fk_mn_rec_api_session_customer FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE
);
```
- **Volume estimate (LRN-0013)**:
  - There is one row per context token that states consent, records a view or reports events. At 50,000 such tokens a day kept for 30 days, that is 1.5 M rows.
  - Every hot read is a primary-key lookup.
  - The customer lookup (an order with consent) uses `idx_customer` with a 7-day range, which returns a handful of rows.
  - The purge deletes in batches of 10,000 on `idx_updated`.
- **Purge** (daily, in `PurgeRecentlyViewedTaskHandler`):
  - rows not updated for 30 days, the maximum age of recently viewed;
  - rows without any consent not updated for 24 h, because they only hold same-visit origins and flood counters.
- **Hot-path reads are guarded**: `TableNotFoundException` gives an empty session, and failed writes are logged and dropped (LRN-0017). No data repair, initial fill or cache clear is needed.
- **Uninstall**: `MnRecommendations::TABLES` gets the table. Uninstalling without *keep user data* drops it (README note).
- **Personal data**: a token hash is pseudonymous. The customer id is stored only with statistics consent. Customers' recently viewed lists stay in the existing table. Deleting a customer deletes their rows (cascade).

## APIs and interfaces
All routes have `_routeScope: ['store-api']`, `_noStore: true` and no `_httpCache`. They take the standard Store API headers (`sw-access-key`, `sw-context-token`, `sw-language-id`, `sw-currency-id`). Response field names and apiAliases are part of the public contract (ADR-0007). The PHP route and struct classes are `@internal` (see Alternatives).

| Route name | Method, path | Request | Response |
|---|---|---|---|
| `store-api.mn-recommendations.setup` | GET/POST `/store-api/mn-recommendations/setup/{setupId}` | `productId`? | `mn_recommendations_recommendation` |
| `store-api.mn-recommendations.placement` | GET/POST `/store-api/mn-recommendations/placement/{placement}` | `productId`?, `sourceProductIds`? (≤ 10) | `mn_recommendations_recommendation` |
| `store-api.mn-recommendations.assigned` | GET/POST `/store-api/mn-recommendations/product/{productId}/assigned` | none | `mn_recommendations_assigned` |
| `store-api.mn-recommendations.recently-viewed` | GET/POST `/store-api/mn-recommendations/recently-viewed` | `productId`? | `mn_recommendations_recently_viewed` |
| `store-api.mn-recommendations.recently-viewed.record` | POST `/store-api/mn-recommendations/recently-viewed/record` | `productId` | 204 |
| `store-api.mn-recommendations.recently-viewed.clear` | DELETE `/store-api/mn-recommendations/recently-viewed` | none | 204 |
| `store-api.mn-recommendations.consent` | GET `/store-api/mn-recommendations/consent` | none | `mn_recommendations_consent` |
| `store-api.mn-recommendations.consent.update` | POST `/store-api/mn-recommendations/consent` | `recentlyViewed`?, `statistics`? (booleans) | `mn_recommendations_consent` |
| `store-api.mn-recommendations.events` | POST `/store-api/mn-recommendations/events` | `events[]` | 204 |

Response objects:
- `mn_recommendations_recommendation`:
  - `setupId` (string or null), `type` (string or null);
  - `placement` (string; `mn-recommendations` for the setup route);
  - `heading` (string or null);
  - `boxSettings` (`{v, size, parts}` or null);
  - `countingEnabled` (bool);
  - `products` (a list of Store API `product`).
- `mn_recommendations_assigned`:
  - `productId`;
  - `presentation` (`stacked` or `tabs`);
  - `boxSettings` (the element's, or null);
  - `countingEnabled`;
  - `recommendations` (a list of `mn_recommendations_recommendation`, only non-empty ones).
- `mn_recommendations_recently_viewed`: `consent` (bool), `products`.
- `mn_recommendations_consent`: `recentlyViewed`, `statistics` (both bool).
- The CMS slot `data` of `mn-recommendations` in Store API responses is a `mn_recommendations_element`:
  - `source`, `presentation`, `layout` (as today), `countingEnabled`;
  - `items`, each a `mn_recommendations_element_item` with `setupId`, `type`, `heading`, `mode` (`direct` or `deferred`) and `recommendation` (or null).
- A report event:
  - `type`: `impression`, `click` or `addToCart`;
  - `setupId`, `placement`;
  - `pageType` (element only): `product`, `category`, `home`, `landing` or `other`;
  - `productId` (click and add to cart).

Public contract additions (in `docs/compatibility.md`, T7):
- the routes and route names, request parameters, response fields and apiAliases above;
- the error codes;
- the counting and attribution rules for Store API sources;
- the consent rules.

The PHP classes stay internal, and the storefront contract doesn't change.

### Cross-task conventions (LRN-0012)
| Convention | Owner | Verified by |
|---|---|---|
| Route paths and names, apiAliases, response field names, error codes, consent keys `recentlyViewed` and `statistics`, report event fields and type names, limits (`StoreApiConventions`, structs, exception) | T1 | T8 (guide check against the API, OpenAPI test) |
| `ResultPresenter`: which fields every result carries | T1 | T2, T5 (route tests), T8 |
| OpenAPI fragment: structure in T1, final descriptions in T7 | T1, then T7 | T8 |
| `ApiSessionStore` semantics: hashing, consent transitions, origin entry format, windows, purge rules | T1 | T3 (consent, history), T4 (origins), T6 (performance) |
| `StoreApiTestTrait`: headless channel, login, cart, requests | T1 | every StoreApi integration suite |
| Guide example markers and placeholders (format in section 8) | T7 | T8 |
| Call sites of the new state, listed in the done-when of the task that wires them (LRN-0012, second case) | T1: purge; T3: type branch, consent route, login transfer; T4: report origins, order branch | T9 (acceptance run) |
| Tests that list tables or call the purge handler (LRN-0037): `FoundationTest`, `TablesTest`, `PurgeRecentlyViewedTaskHandlerTest`, `RecentlyViewedStorefrontTest` | T1 | T9 (full run) |

## Alternatives considered
- **Consent as a header on every request** (e.g. `mn-consent: recentlyViewed,statistics`, also on core's checkout order route). It is stateless and needs no table. Rejected because:
  - it can't delete the history "immediately" on withdrawal unless the frontend also calls clear;
  - attribution at order time would depend on every frontend remembering the header on core routes;
  - one request without the header would silently drop a view.
  
  Instead, the statement is stored per context token and behaves like the browser's consent cookie. **[ADR candidate: consent and shopper state of the Store API are stored server-side per context token.]** This extends ADR-0004 and ADR-0016 to a channel without browser state; it doesn't replace them. Storefront guests keep the cookie, and storefront attribution keeps the origin cookie.
- **Core's `sales_channel_api_context.payload`** (`SalesChannelContextPersister`) for consent and the guest list. Core would clean it up with the token. Rejected for an own table (ADR-0002) because:
  - it couples to an `@internal` core persister and to the context lifetime (1 day by default) instead of the 30-day history;
  - the payload is rewritten as a whole and read on every request by core.
- **Serializing `RecommendationResult` directly** by making it a `Struct`. Rejected because:
  - it is a public class, and a new parent class changes its contract;
  - it would expose the setup entity, whose fields are for the Admin API only.
  
  Instead, plugin-owned response structs with exactly the documented fields. **[ADR candidate: Store API responses are plugin-owned structs; products always go through `StructEncoder` as a `ProductCollection`.]**
- **Resolving everything in the element and marking the response uncacheable.** Rejected because it costs the cache of every product, category and landing page with a recently-viewed element. Resolving shopper-specific setups into a cached response instead would serve wrong data from the cache (R18). Instead, `deferred` items plus the setup route, the API version of ADR-0005. **[ADR candidate]**
- **Abstract Store API route classes as public PHP extension points** (Shopware's `AbstractXRoute` with `getDecorated()`). This would widen the PHP contract and need example plugin coverage (ADR-0007, LRN-0015). Deferred for 0.5: the HTTP contract is public, the PHP classes are `@internal`, and extensions still hook in through the existing events, which also fire for API calls (Open question 6).
- **Attribution from clicks the frontend sends with the order** (custom field or order payload). Rejected because it depends on every checkout implementation and doesn't work across sessions.
- **Reading recently viewed through a pseudo-setup in `RecommendationService`.** Rejected because it would dispatch `RecommendationsLoadedEvent` for a setup that doesn't exist. Instead, the read reuses the `ProductFilter` criteria, with a parity test against a real `recentlyViewed` setup (LRN-0007).

**Where this plan deviates from accepted learnings and decisions:**
- **LRN-0033** says to act only when the route scope contains `storefront`. This plan deliberately adds the `store-api` scope for attribution and the login merge. It still excludes `AdminSalesChannelApiSource`, and it reads state only from the server-side session of the request's own context token, never from cookies of whoever sends the request. That is the case the learning protects against.
- **ADR-0015** says statistics are "counted in the browser". Store API reports come from whatever client the frontend uses. The anonymous daily totals, the bot filter and the accepted risk of inflated counts stay the same.

## Risks and mitigations
1. **Store API orders attributed to the wrong shopper, or not at all (R13).**
   - Causes: the token changes on login and logout; the default context lifetime is 1 day; a frontend that renders on the server might share one token across shoppers; the windows now use the server clock.
   - *Mitigation*:
     - transfer the state on `CustomerLoginEvent`, with the old token from the request header and the new one from the event;
     - use only server timestamps for the windows;
     - one integration case per noun of the AC (LRN-0014): same token plus variant at 23 h; same token at 25 h without consent; new token without consent; consent and a new token of the same customer at 6 and 8 days; S then T; administration proxy order; counting off;
     - the guide explains token handling, including that a server-rendering frontend must use the shopper's own token;
     - T6 measures the order case.
2. **Storefront regressions through shared code (R21).**
   - The touched files are `RecentlyViewedType`, `RecentlyViewedHistory` (additive method, merge refactor), `OrderAttribution` (refactor), `OrderAttributionSubscriber`, `RecommendationsCmsElementResolver` and `PurgeRecentlyViewedTaskHandler`.
   - *Mitigation*:
     - each branch depends on `StoreApiScope` alone;
     - the existing suites stay unchanged: `OrderAttributionTest`, `RecentlyViewedStorefrontTest`, `ElementTabsTest`, and `BoxBaselineTest` with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`;
     - a raw-byte proof that templates, storefront JS and cookies are untouched (empty diff, LRN-0023);
     - every task that touches a shared class runs those suites as part of its done-when.
3. **Performance of the API routes (R17).**
   - Building the Store API context and loading the cart add cost for placements. The 10-product cart with `ruleBased` and `priceRange` was the slowest storefront case (+79 ms). The API adds a session read for `recentlyViewed` and the `StructEncoder` cost of full product entities.
   - *Mitigation*:
     - T6 measures right after the routes exist and before the docs and verification waves (LRN-0013), with a logged-in customer, a full cart, the rule-heavy shop and an OPcache check (LRN-0009);
     - the session read is one primary-key lookup, and only for `recentlyViewed` setups;
     - a report costs one session upsert plus the existing writer.
4. **A flaky guide check (R20).**
   - The examples need data (setups, a placement, a customer, a cart) and must be stable between runs.
   - *Mitigation*:
     - the check runs in-kernel inside the integration suite and creates and deletes its own data in a throwaway headless channel (LRN-0003);
     - it compares field paths and JSON types, never values;
     - `product` objects only need the documented fields.
5. **Abuse and privacy of the session table.**
   - Reports and history can be forged by a script, and the rows are personal data tied to a token.
   - *Mitigation*:
     - the token is hashed, and the customer id is stored only with statistics consent;
     - the purge rules above;
     - the flood window per token;
     - unknown setups and placements are dropped;
     - counts inflated by rotating tokens are accepted, as in ADR-0015 (Open question 5).
6. **Today's Store API element output may already leak unfiltered product and setup fields** [inferred].
   - *Mitigation*:
     - T5 replaces the Store API branch with structs;
     - its R5 test asserts that the element items' products have exactly the Store API product fields (`ApiAware`) and that no setup entity fields appear.

## Test strategy
One test per AC and real risk, on one layer, and no tests of core behaviour (LRN-0027).
- **Data and scheduling**: integration suites use `StoreApiTestTrait` and a throwaway headless channel. They own their customers and data and clean up in `finally` (LRN-0003). They run one at a time in tier-app. The performance run, the administration check and the baselines get exclusive slots.
- **Ids**: every route test has a case with uppercase ids (LRN-0001).
- **Language**: one AC per route family runs in a non-default language, with a heading only in that language (LRN-0031, LRN-0018).
- **Prices**: a customer group with own prices and a full cart (LRN-0009).

### How each AC is verified (LRN-0029)
| AC | Layer and test (owner) | Needs |
|---|---|---|
| R1 | Integration `StoreApi/SetupRouteTest` (T2). A rule-based setup and product P, a logged-in customer of a group with own prices, P's sibling in the cart. The products and their order equal `RecommendationService::recommend()` built as the element builds it (parity, LRN-0007), with the group's prices, without the cart product and without P's variants. A `recentlyViewed` setup without `productId` answers 200 | a customer group with prices (created by the suite) |
| R2 | Integration `StoreApi/PlacementRouteTest` (T2). `cart` is on with S in headless channel A and off in B, 2 products in the cart: S's products plus box settings in A, empty in B. `ExamplePlacementStoreApiTest` checks the example placement is reachable; it skips without the example plugin, like `ExamplePlacementTrackingTest` | example plugin installed (CI does this) |
| R3 | Integration `StoreApi/AssignedRouteTest` (T5). X (no products) and Y through the category, a layout element `assigned` with tabs: only Y, in order, `presentation: tabs` | none |
| R4 | Integration `StoreApi/CmsElementTest` (T5). Store API product detail with a layout element `assigned` with tabs: items with products and `presentation: tabs`; a recently-viewed setup in the same element is `deferred` without products. One case for `fixed` on a category (CMS route) | none |
| R5 | Integration, in `SetupRouteTest` (T2). Each product's keys equal those of the same product from `/store-api/product` with the same `includes`, apiAlias `product`, and no HTML from the plugin. T5 asserts the same for element items | none |
| R6 | Integration, in `PlacementRouteTest` (T2). A setup with English and German headings, a compact placement without price, requested with the German `sw-language-id`: German heading, `size: compact`, parts without `price`, and `countingEnabled` matching the channel setting (on and off) | German language in the headless channel (the suite adds it) |
| R7 | Integration, one data provider per route (T2: setup and placement; T5: assigned). Unknown setup gives 200 and empty. Malformed id gives 400 with the code. An inactive product gives empty or 404 as in the error table. Unknown placement gives 404 with the code. Every status is below 500 | none |
| R8 | Integration `StoreApi/RecentlyViewedRouteTest` (T3). 22 views with a set clock, one product offline, one view 31 days old, read with `productId=Q`: at most 20, newest first, without the offline product, the old view and Q. After clear: empty. Parity with a storefront `recentlyViewed` setup for the same ids (LRN-0007) | clock injection in `ApiSessionStore` and `RecentlyViewedHistory` |
| R9 | Integration `StoreApi/RecentlyViewedLoginTest` (T3). A guest token with consent and 3 views; customer C with 2 views on token B; the guest logs in as C. C's list then holds all 5, merged by time, when read on the new token, on token B and in an in-kernel **storefront** request as C with the consent cookie | storefront session in the kernel (`StorefrontTestCase` pattern) |
| R10 | Integration `StoreApi/ConsentTest` (T3). Without a statement, recording stores nothing and reading is empty. With consent, views are recorded. After withdrawal, the guest list and the customer's list are gone in the same request. Recently-viewed consent only keeps attribution same-visit (case in T4's `ApiAttributionTest`) | none |
| R11 | Integration `StoreApi/EventsReportTest` (T4). Counting on in A, off in B; 3 impressions, 2 clicks and 1 add to cart for S in `cart`. `StatisticsReader`, the reader of the statistics view, shows them for A and nothing for B; 204 in both | none |
| R12 | The guide is reviewed against the wording of FEAT-0004 R1–R3 (T7, checked in T9). The counting flag is covered by the R4 and R6 tests | none |
| R13 | Integration `StoreApi/ApiAttributionTest` (T4). A click on P from S on token 1. Order of P's variant on token 1 at 23 h: S. New token without consent: none. Token 1 at 25 h without consent: none. With consent, a new token of the same customer at 6 days: S; at 8 days: none. S then T: T. Administration proxy order: none. Counting off: none. The order origin endpoint returns the line (`/api/_action/mn-recommendations/statistics/order/{id}`). Orders go through the Store API checkout route in the kernel, with a variant, not a parent (LRN-0034) | clock injection |
| R14 | Integration, in `EventsReportTest` (T4). Crawler user agent: nothing counted, 204. Malformed body, 51 events, more than 16 KB, a flood over the window: dropped, 204 | none |
| R15 | Administration check (T9, Playwright in tier-app). The placements tab shows the headless channel with setup select, active switch and box settings. The plugin configuration has the counting switch for the headless channel. In English and German, and as a viewer-only user (read only). The R2 and R11 integration tests already run in a headless channel | admin login (`~/.config/mn-tier-app-admin.env`); creating and deleting a viewer-only admin user in tier-app (Open question 7) |
| R16 | Integration `StoreApi/OpenApiSchemaTest` (T8). The in-kernel `/store-api/_info/openapi3.json` contains every route of `StoreApiConventions` with a description and its response schema. `docs/compatibility.md` names every route (text check) | none |
| R17 | Performance harness (T6), `tests/perf/measure.php pages`, new cases; prod mode, 10,000 products and 50,000 orders, N = 30 alternating rounds, OPcache checked. Baselines are compared as well (LRN-0009), and the results go into `docs/performance.md`. Cases: `api-cart-placement` (logged-in customer, 10 cart products, `ruleBased` with `priceRange`, placement off → on, at most +100 ms); `api-setup` and `api-assigned` (a product with assignments, at most +100 ms); `api-order` (Store API order with 10 session origins and consent, counting off → on, at most +10 ms); `api-events` (a report of 10 events, median server time at most 10 ms) | exclusive tier-app slot, `APP_ENV=prod`, HTTP cache off, the perf seed |
| R18 | Integration, in `PlacementRouteTest` (T2). Two shoppers with different customer groups, carts and histories request the same placement one after the other in one kernel; each gets their own result, and the responses are `no-store, private`. In T5, element items of shopper-specific setups are `deferred`, so they are never resolved into a cacheable response | none |
| R19 | T7 reviews `docs/store-api.md` for one section per capability. R20 runs its examples | none |
| R20 | Unit `tests/Unit/StoreApi/GuideComparatorTest.php` (T8): a field renamed in the response but not in the guide fails, agreement passes, product objects are lenient. Integration `StoreApi/GuideExamplesTest` (T8) runs every `mn-example` block of the guide in the kernel against its own fixtures and compares | none |
| R21 | T9. The existing suites pass unchanged in default and random order, with `BoxBaselineTest` and `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`. A raw-byte proof shows that `src/Resources/views`, `src/Resources/app/storefront` and the storefront controllers are untouched | exclusive slot |

## Requirement traceability
| Requirement | Components | Tasks |
|---|---|---|
| R1 | setup route, `ResultPresenter`, pipeline | T1, T2 |
| R2 | placement route, cart sources, `recommendForPlacement()` | T1, T2 |
| R3 | assigned route, `ProductLayoutElementLookup` | T1, T5 |
| R4 | Store API branch of the resolver, `ElementStruct`, `deferred` items | T1, T5 |
| R5 | structs with a `ProductCollection`, `StructEncoder` | T1, T2, T5 |
| R6 | `ResultPresenter` (heading, box settings, `countingEnabled`), presentation | T1, T2, T5 |
| R7 | `RecommendationsStoreApiException`, handling per route | T1, T2, T3, T5 |
| R8 | recently-viewed routes, `ApiRecentlyViewedHistory`, reuse of `ProductFilter` | T1, T3 |
| R9 | guest list in `ApiSessionStore`, customer store, `ApiLoginSubscriber`, merge method | T1, T3 |
| R10 | consent routes, consent in `ApiSessionStore`, deletion on withdrawal | T1, T3, T4 |
| R11 | events route, `ReportParser`, `StatisticsWriter` | T4 |
| R12 | `countingEnabled`, counting rules in the guide | T1, T2, T7 |
| R13 | session origins, `OrderAttribution::attributeEntries()`, Store API branch of the subscriber, login transfer | T1, T3, T4 |
| R14 | `BotFilter`, limits, flood window | T1, T4 |
| R15 | existing administration (checked), `config.xml` help text, headless channel in the tests | T1, T2, T4, T9 |
| R16 | OpenAPI fragment, `docs/compatibility.md` | T1, T7, T8 |
| R17 | performance cases | T6 |
| R18 | no-store routes, `deferred` element items | T2, T5 |
| R19 | `docs/store-api.md` | T7 |
| R20 | guide comparator, examples test | T8 |
| R21 | branches gated by scope, baselines, raw-byte proof | T3, T4, T5, T9 |

## Open questions
1. **Evidence** (PRD open question): there is still no headless merchant. This doesn't block planning. (owner)
2. **Same visit = same token and at most 24 h** (PRD default). With the default context lifetime of 1 day, a token rarely outlives that anyway. OK? (owner)
3. **Presentation for the separate assigned route (R3).**
   - The plan reads it from the first `assigned` element in the product's effective layout, and uses `stacked` and no box settings when there is none. The alternative is a request parameter, which the merchant couldn't control.
   - The plan also returns `tabs` as configured when only one setup remains (R3 AC). The storefront shows a plain slider in that case, and the guide states that rule.
   
   Accept both? (owner)
4. **Shopper-specific element items (R4).** The plan returns them as `deferred`: no products, loaded through the setup route, so CMS responses stay cacheable as in the storefront. R4's "contains its recommendations for every element mode" holds for both modes (`fixed` and `assigned`) with setups that aren't shopper-specific. Recently viewed and *exclude in cart* need a second call. Accept? (owner)
5. **Flood limit (R14).** At most 300 events per context token per 10 minutes; reports over it are dropped. Inflation by rotating tokens is accepted, as in ADR-0015. OK? (owner)
6. **PHP extension points for the routes.** The HTTP contract is public; the PHP route classes are `@internal` in 0.5, with no decoration contract. OK, or should the routes follow Shopware's public `Abstract…Route` pattern now? That would need example plugin coverage. (owner)
7. **Restricted role for R15 (LRN-0031).** May T9 create and delete a viewer-only admin user in tier-app through the Admin API, as FEAT-0004's browser check does? If not, the restricted-role part of R15 is reported as not checked. (owner)
8. **How consent works.**
   - A statement belongs to the context token, like a browser's consent cookie, and must be sent again after logout or with a new token.
   - Login carries it over to the new token.
   - Withdrawing statistics consent unlinks only the current token, like a revoke on one device in the storefront.
   
   OK? (owner)
9. **Changed compatibility wording.** "Orders placed through … the Store API are not attributed" becomes "Store API orders are attributed from Store API reports, when counting is on". This changes behaviour for shops that already place orders through the Store API with counting on. A changelog note only, or opt-in? The PRD reads as on. (owner)
10. **Corrections to docs/system**, for /build after this feature:
    - `core.md` says "the one migration" and "DAL entities … the one migration", but `src/Migration/` has seven migrations.
    - `storefront.md` and `overview.md` don't say that the CMS element's data is also serialized into Store API CMS responses, or that `RecommendationResult` isn't a `Struct` and is encoded without `ApiAware` filtering [inferred; T5 confirms].
    - `capabilities.md` lists "Store API (headless)" as not built, which is outdated after this feature.
    - `tests-ci.md` has old test counts (387/162/57; `capabilities.md` has 452/201/106).
    - `administration.md` doesn't say that the placements tab lists every type of sales channel, which matters for R15.

### Owner answers (2026-11-26)
All accepted as proposed:
1. Evidence: noted, does not block.
2. Same visit = same token and at most 24 h: kept.
3. R3 presentation: read from the first `assigned` element; `tabs` returned as configured even with one setup left; the guide tells frontends to show a single remaining setup as a plain slider.
4. R4 `deferred` items for shopper-specific setups: accepted.
5. Flood limit 300 events per token per 10 minutes: accepted.
6. Route PHP classes `@internal` in 0.5; only the HTTP contract is public.
7. T9 may create and delete a viewer-only admin user in tier-app (test shop only) for the R15 restricted-role check.
8. Consent per context token (resend after logout or new token, carried over on login, withdrawal unlinks the current token only): accepted; the guide explains it.
9. Store API order attribution when counting is on: changelog note only, no opt-in.
10. docs/system corrections: done in /build together with the docs update.

### Changes during build
- T1: `mn_recommendation_api_session` has an extra column `consent_stated TINYINT(1) NOT NULL DEFAULT 0` (set by every consent statement, also false/false). On login, consent is carried over to the new token only when the old token made a statement; then the old token's values win (a withdrawal right before login removes the target's consent). Without a statement the new token keeps its own consent. `customer_id` only with the resulting statistics consent. `originsForCustomer()` takes an optional sales channel filter. The store uses the global `clock` service.
- T4: malformed `application/json` reports get core's 400 (JsonRequestTransformerListener) before the route runs; "always 204" holds for well-formed JSON and other content types. The flood counter counts valid parsed events; a report without valid events writes nothing. T7 states this in the OpenAPI fragment (400 on the events path) and the guide. T6's `api-events` case uses clicks (two session transactions plus the writer).
- T5: every `RecommendationStruct` in element items and in the assigned route carries the box settings the storefront would render (element settings, else those set by a `RecommendationsLoadedEvent` listener). `ProductLayoutElementLookup` uses two small queries. The 0.4.0 Store API element item fields `productId`, `parentProductId`, `requiresCookie` are gone (they carried no products in 0.4.0: `RecommendationResult` was encoded as `[]`, no leak); T7 adds a CHANGELOG line. The assigned route applies core's closeout filter like the product detail route.
- T2: an empty cart on a cart placement returns `products: []`, `setupId: null` and the placement's box settings. An inactive setup is presented like an unknown one (setupId, type, heading null) on both routes. `sourceProductIds` variants are mapped to their parents (one id-only query) for placements of other extensions.
- T3: `ApiSessionStore::recordGuestView()` records a guest view inside the locked transaction; `transfer()` takes a nullable customer id (guest accounts are never linked). `ApiLoginSubscriber` keeps the incoming `sw-context-token` header from kernel.request, because the register route switches the token before the login event. The storefront half of the R9 check calls `RecommendationService` with the consent cookie instead of a full storefront request. A consent POST with neither key changes nothing; an empty `productId` gives 400.
- T6 (owner decision 2026-11-26): R17's statistics report limit is a delta (+10 ms over the same report with counting off), not 10 ms absolute; the Store API context alone costs 15–17 ms in the test shop.
