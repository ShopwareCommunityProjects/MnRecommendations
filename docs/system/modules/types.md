# Module: types
_Path: plugin root (paths below relative to it): src/Type/{RuleBased,AlsoBought,RecentlyViewed}, src/Controller/Storefront/RecentlyViewedController.php, src/Resources/config/services/{rule-based,also-bought,recently-viewed}.php, src/Resources/snippet/mn-recommendations-cookie.*_

Marker legend: [verified] = read in code/docs, [inferred] = concluded, not directly confirmed. Note: the repo is not a git checkout at the shopware root; git was read inside MnRecommendations (23 commits, all dated 2026-11-23). Updated 2026-11-27 for FEAT-0009 (rule-based search through OpenSearch, 0.6.0): section "Rule-based search path".

## Responsibility
The three built-in recommendation types of the MnRecommendations plugin. Each type only returns ordered candidate product ids; the core pipeline applies availability, exclusion and limit rules afterwards [verified: docs/extending.md l.25-35]. `ruleBased` finds products matching merchandiser-configured rules against a source product, `alsoBought` ranks products by co-purchase counts from a precomputed table (with a rule-based fallback), and `recentlyViewed` returns a shopper's consent-gated history (cookie for guests, table for customers) [verified: src/Type/*/*Type.php].

## Entry points and interfaces
All three types implement `Mn\Recommendations\Core\RecommendationTypeInterface` (getName, isShopperSpecific, requiresSourceProduct, isAvailable, getCandidates, validateConfig) and are tagged `Tags::TYPE` (`mn.recommendations.type`) [verified: src/Resources/config/services/*.php, docs/extending.md l.39-47]. The interface itself lives in Core (outside this module).

Types
- `ruleBased`: src/Type/RuleBased/RuleBasedType.php. Not shopper specific, needs a source. Cart sources: first MAX_SOURCES=10, each searched separately, results interleaved round-robin [verified]. Sort is `product.sales` desc then productNumber; one product per `displayGroup`; excludes source, its parent and variant family [verified: RuleBasedType::criteria]. Constructor (0.6.0): `SourceProductLoader`, `CandidateSearch`, `ResponseCacheGuard`; every candidate search goes through `CandidateSearch` (see below) [verified: rule-based.php].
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

Wiring: src/Resources/config/services.php imports `services/*.php`, one file per area [verified]. `PriceRuleIds` and `OpenSearchUsage` are tagged `kernel.reset` [verified: rule-based.php].

Rule-based search path (FEAT-0009, 0.6.0)
- `CandidateSearch::searchIds(criteria, filtersOnPrice, context)` runs every rule-based candidate search (fixed and assigned setups, tabs, all placements, the `alsoBought` fallback, Store API). Criteria title `RuleBasedType::CANDIDATES_TITLE` = `mn-recommendations::rule-based::candidates`, promised in docs/compatibility.md as a string (the class and constant stay `@internal`) [verified].
- Decision: `OpenSearchUsage::allows()` asks core's `ElasticsearchHelper::allowSearch()` for a clone of the criteria with `Criteria::STATE_ELASTICSEARCH_AWARE`, i.e. core's storefront product search switch (`SHOPWARE_ES_ENABLED`); no plugin setting. The helper is injected `nullOnInvalid` because `shopware/elasticsearch` is optional (`require-dev` + `suggest`); null → always the database [verified].
- Database path: exactly the pre-0.6.0 call, no state, nothing caught (byte-identical criteria, I2) [verified].
- OpenSearch path: the state is added and core's `ElasticsearchEntitySearcher` serves the search. Per-request breaker in `OpenSearchUsage` (closed at each request through `kernel.reset`): result without `loaded-by-elastic` (`CandidateSearch::OPENSEARCH_RESULT_STATE`) = core fell back → breaker `fallback`, later searches go straight to the database; any `\Throwable` → breaker `noFallback`, one `warning` log (exception class and message), `CandidateSearchUnavailable` thrown now and for every later search of the request without calling OpenSearch [verified: CandidateSearch, OpenSearchUsage].
- `PriceRuleIds` narrowing (ADR-0009) moved from `RuleBasedType` into `CandidateSearch` and applies on both paths; on OpenSearch it is what keeps the cheapest-price script equal to MySQL's 100-rule cut-off [verified].
- `RuleBasedType::getCandidates()` catches `CandidateSearchUnavailable` → `Candidates::empty()` for the whole placement (one failed source empties it; `alsoBought` keeps its pairs without the fill) and calls `ResponseCacheGuard::preventStore()`, which sets `PlatformRequest::ATTRIBUTE_NO_STORE` (`_noStore`) on the main and the current request (nothing without a request: CLI, scheduled tasks), so core's `CacheResponseSubscriber` answers `no-store` [verified]. Core's fallback results stay cacheable [verified: architecture section 7].
- Source load (`SourceProductLoader`), `PriceRuleIds` and the pipeline's display load (`ProductFilter`, Core) stay on MySQL (I1, I3), so a stale index never shows deleted, inactive, invisible or excluded out-of-stock products [verified: architecture invariants, StaleIndexTest].
- Behaviour: same products and order as MySQL except three tie cases on equal sales (variant-group order by min(best seller's, parent's number) vs lowest own number; numbers differing only in punctuation/non-ASCII compare as lowercase bytes vs `utf8mb4_unicode_ci`; representative variant best seller vs any) and contexts with locked rules and > 100 rule ids (not narrowed; core never locks rules) [verified: docs/extending.md, RuleBasedParityTest]. Freshness = the shop's index. Measured on 50,000 products: +65.7 to +79.1 ms on the cart paths, 0 candidate SQL queries; MySQL on the same catalogue > +200 ms [verified: docs/performance.md].
- Failures: refusing/failing OpenSearch costs one failed call per request (fallback or empty placement per `SHOPWARE_ES_THROW_EXCEPTION`); the plugin's warning isn't written by Shopware's default prod logging, core's `critical` is. A hanging OpenSearch blocks the request until the web server's or proxy's timeout (core's client has no request timeout); Shopware's default behaviour, documented, no plugin time limit (owner 2026-11-27) [verified: verification.md T13, T8 504 after 300 s].

- **Store API (FEAT-0008):** `RecentlyViewedType` has a Store API branch (`StoreApiScope`) that reads the token's or customer's consented history through `ApiRecentlyViewedHistory` instead of the cookie; `RecentlyViewedHistory::mergeListIntoCustomer()` is shared by the storefront login merge and the Store API login; both use the global `clock` service [verified].

## Data model
Both tables created in src/Migration/Migration1795420000RecommendationTables.php (single migration for the whole plugin) [verified].
- `mn_recommendation_recently_viewed`: PK (customer_id, product_id), `viewed_at DATETIME(3)` UTC, indexes on (customer_id, viewed_at) and viewed_at, FK to `customer` ON DELETE CASCADE. No FK on product_id [verified].
- `mn_recommendation_co_purchase`: PK (sales_channel_id, product_id, related_product_id), `order_count`, `updated_at`, ranking index (sales_channel_id, product_id, order_count), FK to `sales_channel` CASCADE. Pairs stored in both directions; variants normalised to parent [verified].
- Not DAL entities; accessed with DBAL only [inferred from DbalRecentlyViewedStore/DbalCoPurchaseSource].
- `ruleBased` has no table; it reads `mn_recommendation_setup.config` JSON (SetupEntity, Core) and `product_price` (PriceRuleIds) [verified]. With OpenSearch it reads core's product index as it is (no mapping change, no own index) [verified: architecture FEAT-0009].
- Cache tags: `RecommendationCacheInvalidator::CO_PURCHASE_TAG` (`mn-recommendation-co-purchase`) invalidated after every rebuild, also on partial failure [verified: CoPurchaseIndexer::rebuild].

## Dependencies
- Uses: Core (`RecommendationTypeInterface`, `Candidates`, `RecommendationRequest`, `TypeRegistry`, `SetupLoader`, `RecommendationCacheInvalidator`), Entity\Setup\SetupEntity, Assignment\AssignmentResolver (alsoBought fallback, `resolveMany`), Tags [verified: imports]. Shopware: sales_channel.product.repository, CategoryBreadcrumbBuilder, CacheInvalidator, ScheduledTask, CookieGroupCollectEvent, CustomerLoginEvent, DBAL Connection, `request_stack`, `logger`; optional `shopware/elasticsearch` (`ElasticsearchHelper`) [verified].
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
- Unit: tests/Unit/Type/{RuleBased,AlsoBought,RecentlyViewed}/ (about 18 files incl. fakes; `CandidateSearchTest` covers both paths, breaker, null helper and reset; `RuleBasedTypeTest` the empty result and `_noStore` marking); OpenSearch integration: tests/Integration/OpenSearch/{RuleBasedParityTest,StaleIndexTest,SurfacesTest,OutageCacheTest} (see tests-ci.md); integration: tests/Integration/Type/{RuleBased/RuleBasedTypeTest.php, RuleBased/PriceRuleScopeTest.php, AlsoBought/AlsoBoughtTest.php, RecentlyViewed/RecentlyViewedStorefrontTest.php}; JS: tests/js/recently-viewed.test.mjs [verified: file listing].
- Run (from CLAUDE.md l.10-13, not run by me): `SHOPWARE_DIR=<shop> <shop>/vendor/bin/phpunit --testsuite unit`; integration needs plugin active, `cache:clear`, `php tests/ci/seed.php`, exported env (else tests skip silently); `node --test tests/js/*.test.mjs`.
- Coverage impression: every class in the module has a matching test except small ones (`SourceProduct`, `ConsentCookie`, `PurgeRecentlyViewedTask`, `DbalCoPurchaseSource`, `IndexCoPurchaseCommand`, `PriceRuleIds` is covered) [inferred: no dedicated test file found; may be covered indirectly by integration tests]. Integration tests can skip silently without seed env [verified: CLAUDE.md l.12].
- Performance harness: tests/perf/ and docs/performance.md; R28 (<=100 ms) met after T15b, e.g. cart `ruleBased` with `priceRange` +78 ms, PDP +17 to +24 ms [verified: docs/performance.md l.9-20].

## Hotspots
Git history is tiny (23 commits, all 2026-11-23), so counts are weak signals [verified: git log]. Since-2026 change counts over these paths:
- src/Type/RuleBased/RuleBasedType.php (3 commits: T4, T15b x2)
- src/Type/RecentlyViewed/{RecentlyViewedType,RecentlyViewedHistory,RecentlyViewedStore,DbalRecentlyViewedStore}.php and Controller/RecentlyViewedController.php (2 each: T6 and its follow-up)
- src/Type/AlsoBought/AlsoBoughtType.php (2: T5, T15b)
- src/Resources/config/services/rule-based.php (2); core.php and assignment.php (2, neighbouring areas)
Most recently active: FEAT-0009 (T1 `CandidateSearch`/`OpenSearchUsage`, T10 `ResponseCacheGuard`) in `src/Type/RuleBased/` and rule-based.php; before that T15b (cart-path performance: `PriceRuleIds`, batched `resolveMany`), commit bd12086.

## Risks
- `PriceRuleIds` narrows the context's rule ids temporarily during search and restores in `finally`; subscribers seeing the search get reduced rule ids; locked rules fall back to un-narrowed [verified: RuleBasedType::searchIdsWithPriceRules]. Fragile if Shopware changes `CheapestPriceAccessorBuilder` or `FRAMEWORK__CONTEXT_RULES_LOCKED` [inferred]. It also depends on error-code string comparison [verified].
- **Internal core dependencies of the OpenSearch path** (listed in docs/compatibility.md, verified on 6.7.16 only): `ElasticsearchHelper::allowSearch()`, `Criteria::STATE_ELASTICSEARCH_AWARE`, the result state `loaded-by-elastic` (copied as a string, a unit test pins it; if core drops it every OpenSearch search looks like a fallback and the request goes to MySQL, results stay correct), core's fallback/throw behaviour, and `_noStore` → `CacheResponseSubscriber` (`no-store`; with `CACHE_REWORK` only for routes on the default cache policy) [verified].
- With OpenSearch, listeners of core's `ElasticsearchEntitySearcherSearchEvent`/`SearchedEvent` (e.g. search tuning) change rule-based candidates; errors of those listeners are handled as OpenSearch errors, errors of `sales_channel.product.process.criteria` / `id.search.result.loaded` listeners always empty the placement [verified: docs/extending.md].
- A hanging OpenSearch now also blocks cart, off-canvas, checkout and the Store API placement routes, which made no OpenSearch call before 0.6.0 [verified]. During an outage with throw = 1, pages with a rule-based element aren't cached, so they render on every request (architecture Risk 11) [verified].
- The breaker is per request (`kernel.reset`); tests must reset `services_resetter` or it leaks between test classes (fixed in IntegrationTestCase::setUp, T11) [verified].
- `CandidateSearch` relies on criteria with limit ≥ 1 and no term: core answers those without `loaded-by-elastic`, which would be read as a fallback [verified: docblock].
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
- LRN-0047: Shopware 6.7 OpenSearch quirks — no client request timeout, throw mode defaults to 1, listener errors inside core's try count as OpenSearch errors, `loaded-by-elastic` semantics, `setEnabled()` switches indexing too, prod log drops warnings, route policies override `_noStore`.
