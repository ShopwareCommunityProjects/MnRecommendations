# Module: types
_Path: plugin root (paths below relative to it): src/Type/{RuleBased,AlsoBought,RecentlyViewed}, src/Controller/Storefront/RecentlyViewedController.php, src/Resources/config/services/{rule-based,also-bought,recently-viewed}.php, src/Resources/snippet/mn-recommendations-cookie.*_

Marker legend: [verified] = read in code/docs, [inferred] = concluded, not directly confirmed. Note: the repo is not a git checkout at the shopware root; git was read inside MnRecommendations (23 commits, all dated 2026-11-23).

## Responsibility
The three built-in recommendation types of the MnRecommendations plugin. Each type only returns ordered candidate product ids; the core pipeline applies availability, exclusion and limit rules afterwards [verified: docs/extending.md l.25-35]. `ruleBased` finds products matching merchandiser-configured rules against a source product, `alsoBought` ranks products by co-purchase counts from a precomputed table (with a rule-based fallback), and `recentlyViewed` returns a shopper's consent-gated history (cookie for guests, table for customers) [verified: src/Type/*/*Type.php].

## Entry points and interfaces
All three types implement `Mn\Recommendations\Core\RecommendationTypeInterface` (getName, isShopperSpecific, requiresSourceProduct, isAvailable, getCandidates, validateConfig) and are tagged `Tags::TYPE` (`mn.recommendations.type`) [verified: src/Resources/config/services/*.php, docs/extending.md l.39-47]. The interface itself lives in Core (outside this module).

Types
- `ruleBased`: src/Type/RuleBased/RuleBasedType.php. Not shopper specific, needs a source. Cart sources: first MAX_SOURCES=10, each searched separately, results interleaved round-robin [verified]. Sort is `product.sales` desc then productNumber; one product per `displayGroup`; excludes source, its parent and variant family [verified: RuleBasedType::criteria].
- Config v1 (public JSON shape): src/Type/RuleBased/RuleConfig.php, parsed to RuleSet. Rules in src/Type/RuleBased/Rule/{SameCategory,SameManufacturer,SharedProperty,PriceRange,SameTag}Rule.php behind `RuleInterface`. Error keys are admin snippets `mn-recommendations.types.ruleBased.errors.*` [verified].
- `alsoBought`: src/Type/AlsoBought/AlsoBoughtType.php. Reads `CoPurchaseSource` (interface; DBAL impl src/Type/AlsoBought/DbalCoPurchaseSource.php, aliased in also-bought.php). Needs 3+ shared orders in 90 days [verified: CoPurchaseIndexer::DAYS/MIN_ORDER_COUNT]. Fills missing slots from the first active `ruleBased` setup among the source's assigned setups; takes `TypeRegistry` as `service_closure` because the registry contains this type [verified].
- `recentlyViewed`: src/Type/RecentlyViewed/RecentlyViewedType.php. Shopper specific, no source required, config empty or `{"v":1}`, other keys rejected [verified].

Indexing (alsoBought)
- Indexer: src/Type/AlsoBought/CoPurchaseIndexer.php (`rebuild(?array $salesChannelIds)`), public service for tests.
- Scheduled task `mn_recommendations.co_purchase_index`, daily, reschedule on failure: CoPurchaseIndexTask.php + CoPurchaseIndexTaskHandler.php [verified].
- Console command `mn:recommendations:index-co-purchase` with `--sales-channel-id/-s`: src/Type/AlsoBought/Command/IndexCoPurchaseCommand.php [verified].

Recently viewed plumbing
- HTTP: src/Controller/Storefront/RecentlyViewedController.php. `POST /mn-recommendations/recently-viewed` (route `frontend.mn-recommendations.recently-viewed.record`, body `productId`, 204/400) and `DELETE` (route `...clear`, 204, no consent needed). Storefront scope, HTTP cache off, `no-store, private` [verified].
- Facade: RecentlyViewedHistory.php (productIds, record, clear, mergeGuestHistory, purge). Guest accounts (`customer->getGuest()`) count as guests [verified].
- Storage: `RecentlyViewedStore` interface, `DbalRecentlyViewedStore` (TABLE const), value object `RecentlyViewedList` (MAX_ENTRIES 20, MAX_AGE_DAYS 30) [verified].
- Cookies: `GuestHistoryCookie` (`mn-recently-viewed-list`, HttpOnly, SameSite=Lax, format `<hex>.<ms>` joined by `_`, ids validated on read) and `ConsentCookie` (`mn-recently-viewed` = `1`, public API name) [verified].
- Consent UI: `CookieGroupSubscriber` listens to `CookieGroupCollectEvent`, adds an entry to `cookie.groupComfortFeatures`; snippets `mnRecommendations.cookie.recentlyViewed[Description]` in src/Resources/snippet/mn-recommendations-cookie.{de-DE,en-GB}.json [verified].
- Login merge: `LoginMergeSubscriber` on `CustomerLoginEvent` merges cookie into stored list, sets request attribute `_mn_recommendations_expire_guest_history`, and on `KernelEvents::RESPONSE` expires the cookie [verified].
- Purge: `PurgeRecentlyViewedTask` (`mn_recommendations.purge_recently_viewed`, daily) and `PurgeRecentlyViewedTaskHandler` [verified].
- The caller of the controller is the storefront JS in src/Resources/app/storefront/src/mn-recently-viewed/mn-recently-viewed.plugin.js (outside this module); the controller docblock names it "MnRecentlyViewed" [verified for file existence, [inferred] for call chain].

Wiring: src/Resources/config/services.php imports `services/*.php`, one file per area [verified]. `PriceRuleIds` is tagged `kernel.reset` [verified: rule-based.php].

- **Store API (FEAT-0008):** `RecentlyViewedType` has a Store API branch (`StoreApiScope`) that reads the token's or customer's consented history through `ApiRecentlyViewedHistory` instead of the cookie; `RecentlyViewedHistory::mergeListIntoCustomer()` is shared by the storefront login merge and the Store API login; both use the global `clock` service [verified].

## Data model
Both tables created in src/Migration/Migration1795420000RecommendationTables.php (single migration for the whole plugin) [verified].
- `mn_recommendation_recently_viewed`: PK (customer_id, product_id), `viewed_at DATETIME(3)` UTC, indexes on (customer_id, viewed_at) and viewed_at, FK to `customer` ON DELETE CASCADE. No FK on product_id [verified].
- `mn_recommendation_co_purchase`: PK (sales_channel_id, product_id, related_product_id), `order_count`, `updated_at`, ranking index (sales_channel_id, product_id, order_count), FK to `sales_channel` CASCADE. Pairs stored in both directions; variants normalised to parent [verified].
- Not DAL entities; accessed with DBAL only [inferred from DbalRecentlyViewedStore/DbalCoPurchaseSource].
- `ruleBased` has no table; it reads `mn_recommendation_setup.config` JSON (SetupEntity, Core) and `product_price` (PriceRuleIds) [verified].
- Cache tags: `RecommendationCacheInvalidator::CO_PURCHASE_TAG` (`mn-recommendation-co-purchase`) invalidated after every rebuild, also on partial failure [verified: CoPurchaseIndexer::rebuild].

## Dependencies
- Uses: Core (`RecommendationTypeInterface`, `Candidates`, `RecommendationRequest`, `TypeRegistry`, `SetupLoader`, `RecommendationCacheInvalidator`), Entity\Setup\SetupEntity, Assignment\AssignmentResolver (alsoBought fallback, `resolveMany`), Tags [verified: imports]. Shopware: sales_channel.product.repository, CategoryBreadcrumbBuilder, CacheInvalidator, ScheduledTask, CookieGroupCollectEvent, CustomerLoginEvent, DBAL Connection [verified].
- Used by: Core pipeline via the type tag (not by direct reference) [inferred]; the admin type labels/config components and the storefront JS widget [inferred, docs/extending.md l.67-89]. Direct class references outside src/Type: only the controller routing (routes.php) and tests [inferred; grep for namespace usage returned nothing outside Type besides tests].
- Plugin-external: docs/compatibility.md pins type names, config schemas, tables, cookie names and the command as public API [verified: l.53-55, 93].

## Patterns and conventions
- A new type = class + `$services->set(...)->tag(Tags::TYPE)` in a per-area file under src/Resources/config/services/, plus admin snippet `mn-recommendations.types.<name>.label` and optionally `mn-recommendations-type-config-<name>` component [verified: docs/extending.md].
- Config versioned `{"v":1}`, never reinterpreted (R24); validation returns snippet error keys [verified].
- Interface plus Dbal implementation plus in-memory test fake (`StaticRecentlyViewedStore`, `StaticCoPurchaseSource`) [verified: tests/Unit/Type].
- Lowercase ids before `Uuid::isValid` (flagged three times in learnings: T3, T4, T6) [verified: learnings-log l.60, 80].
- Row-wise writes for per-request history, then trim, so parallel tabs don't lose views [verified: DbalRecentlyViewedStore::record, learnings l.81].
- Bounded work per request: MAX_SOURCES=10 for cart (R28) [verified].
- Public vs `@internal`: all type classes here are `@internal`; only names/config/tables/cookies are contract [verified: docblocks, docs/compatibility.md].
- Typical change: edit type class, adjust unit test in tests/Unit/Type/<Area>, run integration test, update docs/extending.md and docs/compatibility.md for public changes (CLAUDE.md l.25) [verified].

## Tests
- Unit: tests/Unit/Type/{RuleBased,AlsoBought,RecentlyViewed}/ (about 17 files incl. fakes); integration: tests/Integration/Type/{RuleBased/RuleBasedTypeTest.php, RuleBased/PriceRuleScopeTest.php, AlsoBought/AlsoBoughtTest.php, RecentlyViewed/RecentlyViewedStorefrontTest.php}; JS: tests/js/recently-viewed.test.mjs [verified: file listing].
- Run (from CLAUDE.md l.10-13, not run by me): `SHOPWARE_DIR=<shop> <shop>/vendor/bin/phpunit --testsuite unit`; integration needs plugin active, `cache:clear`, `php tests/ci/seed.php`, exported env (else tests skip silently); `node --test tests/js/*.test.mjs`.
- Coverage impression: every class in the module has a matching test except small ones (`SourceProduct`, `ConsentCookie`, `PurgeRecentlyViewedTask`, `DbalCoPurchaseSource`, `IndexCoPurchaseCommand`, `PriceRuleIds` is covered) [inferred: no dedicated test file found; may be covered indirectly by integration tests]. Integration tests can skip silently without seed env [verified: CLAUDE.md l.12].
- Performance harness: tests/perf/ and docs/performance.md; R28 (<=100 ms) met after T15b, e.g. cart `ruleBased` with `priceRange` +78 ms, PDP +17 to +24 ms [verified: docs/performance.md l.9-20].

## Hotspots
Git history is tiny (23 commits, all 2026-11-23), so counts are weak signals [verified: git log]. Since-2026 change counts over these paths:
- src/Type/RuleBased/RuleBasedType.php (3 commits: T4, T15b x2)
- src/Type/RecentlyViewed/{RecentlyViewedType,RecentlyViewedHistory,RecentlyViewedStore,DbalRecentlyViewedStore}.php and Controller/RecentlyViewedController.php (2 each: T6 and its follow-up)
- src/Type/AlsoBought/AlsoBoughtType.php (2: T5, T15b)
- src/Resources/config/services/rule-based.php (2); core.php and assignment.php (2, neighbouring areas)
Most recently active: T15b (cart-path performance: `PriceRuleIds`, batched `resolveMany`), commit bd12086.

## Risks
- `PriceRuleIds` narrows the context's rule ids temporarily during search and restores in `finally`; subscribers seeing the search get reduced rule ids; locked rules fall back to un-narrowed [verified: RuleBasedType::searchIdsWithPriceRules]. Fragile if Shopware changes `CheapestPriceAccessorBuilder` or `FRAMEWORK__CONTEXT_RULES_LOCKED` [inferred]. It also depends on error-code string comparison [verified].
- `CoPurchaseIndexer` switches the session isolation level to READ COMMITTED and restores it; uses temporary table, MySQL/MariaDB specific `tx_isolation` fallback [verified]. Failed restore would leak isolation level [inferred, finally block mitigates].
- Co-purchase table is up to 24 h stale and fully rebuilt per channel (O(orders in 90 days) self-join); large shops may be slow [inferred]. Constants DAYS=90 and MIN_ORDER_COUNT=3 are not configurable [verified].
- `alsoBought` fallback uses only the first active ruleBased setup per source and per-source truncation before summing, so counts can differ from a global ranking [verified: class docblock].
- `alsoBought` and `ruleBased` each define `MAX_SOURCES = 10` separately (duplication) [verified].
- Guest cookie is untrusted input; parse capped at 40 entries and format-validated [verified]. Cookie value is ~940 bytes for 20 entries [verified docblock].
- Recently viewed is recorded by JS after page load (pages are HTTP cached); relies on separate storefront JS and the consent cookie name as an implicit contract [verified controller docblock].
- ruleBased `priceRange` compares group cheapestPrice; the representative variant may differ; sort is top seller not shop default sort (documented gap) [verified: learnings l.66].
- Docblock refers to storefront plugin "MnRecentlyViewed" while the JS file is named `mn-recently-viewed.plugin.js` inside this plugin; naming ambiguity [inferred].
- Dev-shop pitfalls: stale compiled test containers after changing service files (learnings l.69, 75) [verified].
- Dead code: none found; no TODO/FIXME in these paths [verified: grep].

## Open questions
- Does `DbalCoPurchaseSource`, `IndexCoPurchaseCommand` or `SourceProduct` have a direct test? Not found by file name.
- Product ids in `mn_recommendation_recently_viewed` have no FK; are rows for deleted products only removed by the 30-day purge? [inferred: yes]
- Is the daily purge/index interval ever changed in a production setup? Not checked.

## Learnings (from knowledge/)
- LRN-0008: the co-purchase build reads under READ COMMITTED (no locks on order/line item/product), which needs binlog ROW or MIXED; never call `rebuild()` inside an open transaction.
