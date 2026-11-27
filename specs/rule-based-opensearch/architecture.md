---
status: approved
prd: ./prd.md
---
# Architecture: Rule-based recommendations through OpenSearch (FEAT-0009)

## Approach summary
The rule-based candidate search moves to OpenSearch with core's own machinery, not a plugin index or plugin-built queries. All rule-based searches already go through one method, `RuleBasedType::search()`: fixed and assigned setups, tabs, every placement, the also-bought fallback and the Store API. That method gets a small internal collaborator, `CandidateSearch`, which:

1. asks core whether OpenSearch may serve the search (`ElasticsearchHelper::allowSearch()`, the same check core's searcher makes; it follows `SHOPWARE_ES_ENABLED`, so there is no plugin setting, R2);
2. if so, adds `Criteria::STATE_ELASTICSEARCH_AWARE` to the unchanged candidate criteria, so `sales_channel.product.repository` runs it through core's `ElasticsearchEntitySearcher` (R1, R7);
3. keeps the price-rule narrowing of ADR-0009 on both paths. It is needed for parity, because core's OpenSearch price script uses every context rule, without core's 100-rule cut-off (see Current state);
4. handles failures like core does. Where core falls back to MySQL, the search does too. Where core throws, the placement shows nothing instead of breaking the page. A per-request breaker makes sure a broken OpenSearch costs at most one failed call per request (R6).

The final product load in the pipeline (`ProductFilter::createCriteria()`, ADR-0006) is not touched and always stays on MySQL. That keeps R4 true with a stale index: offline, inactive, invisible and out-of-stock products are dropped on current data. Without OpenSearch the criteria and the code path are exactly today's (R9).

The feature's real work is verification:
- OpenSearch parity tests (R3) against today's MySQL path, run in one kernel by switching core's searcher off and on;
- stale-index tests (R4, R5);
- an early 50,000-product performance and parity run (LRN-0013) before the remaining tests are written;
- a test environment with a running OpenSearch and enough disk, which tier-app doesn't have today.

Parity has a hard limit that comes from core's index: tie-breaks between equally selling products can't be reproduced exactly from it (see Risks and Open question 1). The early run measures how often that happens, before the owner decides how R3 is defined.

**Amendment after acceptance (2026-11-27, design sections 7 and 8).** T8 found three problems:
- a hanging OpenSearch blocks a request until the web server gives up (504 after 300 s);
- a page whose rule-based element was emptied by an outage is stored in the HTTP cache;
- `PriceRuleScopeTest` fails with OpenSearch on and leaks the per-request breaker into later test classes.

The owner decided (2026-11-27):
- **The hang is not fixed in the plugin.** The plugin's searches follow Shopware's default behaviour: core's OpenSearch client has no request timeout, so a hanging node blocks them, like core's own searches, until the web server's or proxy's timeout. This is documented. The cart, off-canvas cart, checkout and the Store API placement routes didn't depend on OpenSearch before 0.6.0, so the docs name them. A plugin-side time limit was planned and withdrawn (see Alternatives, ADR candidate F).
- **The cache problem is fixed.** A response in which an OpenSearch failure emptied a rule-based placement is marked with core's `_noStore` request attribute, so it is never stored in the HTTP cache (section 7).
- **The tests are fixed.** Integration tests start every test with fresh per-request services, and `PriceRuleScopeTest` runs on the database path it pins (section 8).

## Current state (relevant code with paths)
**Plugin**
- `src/Type/RuleBased/RuleBasedType.php`:
  - `getCandidates()` loads up to `MAX_SOURCES` = 10 sources (`SourceProductLoader`) and runs one `search()` per source, then `interleave()`.
  - `criteria()` (public static) builds:
    - `ProductAvailableFilter`;
    - the rules' `MultiFilter` AND;
    - the variant-family exclusion `NotFilter(OR, id IN, parentId IN)`;
    - grouping on `product.displayGroup` with `NotEqualsFilter(displayGroup, null)`;
    - sort `product.sales` DESC, then `product.productNumber` ASC;
    - the title `mn-recommendations::rule-based::candidates`.
  - `searchIdsWithPriceRules()` narrows the context's rule ids through `PriceRuleIds` for setups with `priceRange` (ADR-0009) and restores them in `finally`.
  - The candidate criteria never carry `STATE_ELASTICSEARCH_AWARE`, so they always run on MySQL [verified].
- `src/Type/RuleBased/Rule/*.php`: the filters on `product.categoriesRo.id`, `product.manufacturerId`, `product.optionIds`/`propertyIds` (OR), `product.cheapestPrice` (range), `product.tagIds` [verified].
- `src/Type/RuleBased/SourceProductLoader.php`: one by-id product search (`::rule-based::sources`), the breadcrumb builder for the main category, and two DBAL queries for property options. It loads source data, it isn't a candidate search [verified].
- `src/Type/AlsoBought/AlsoBoughtType.php::fillFromRuleBased()` calls `RuleBasedType::getCandidates()` through the registry, so the fallback follows automatically [verified].
- `src/Core/RecommendationService.php::load()` and `src/Core/ProductFilter.php`:
  - the final by-id load `::products` with `ProductAvailableFilter`, the exclusions, closeout and stock filters;
  - `::excluded-parents`;
  - `::parents-with-available-variant`.
  All of it runs on MySQL. This is the "display load" the PRD keeps unchanged [verified].
- `src/Placement/AutoRecentlyViewed/AutoRecentlyViewedPlacement.php::allowedTypes()` returns `[recentlyViewed]`, so the automatic block above the footer can never show rule-based recommendations [verified] (Open question 5).
- `src/Resources/config/services/rule-based.php`: wiring of `SourceProductLoader`, `PriceRuleIds` (`kernel.reset`), `RuleBasedType` [verified].
- `composer.json` requires `shopware/core|storefront|administration ~6.7.14`, not `shopware/elasticsearch` [verified].

**Core 6.7.16** (read in `tier-app`, `vendor/shopware/{core,elasticsearch}`)
- `Elasticsearch/Framework/ElasticsearchHelper::allowSearch()`: `searchEnabled` (the `elasticsearch.enabled` parameter, `SHOPWARE_ES_ENABLED`), `isSupported(product)`, and `$criteria->hasState(STATE_ELASTICSEARCH_AWARE)`. There is no per-sales-channel switch. Core's storefront product search (`ProductListingLoader`, `ProductSearchRoute`, `ProductStreamProcessor`, `ProductDetailRoute`) sets this state itself.
- `ElasticsearchEntitySearcher::search()`:
  - decorates the DAL searcher;
  - turns grouping into `collapse` on `displayGroup`;
  - sets `size` from the limit;
  - dispatches `ElasticsearchEntitySearcherSearchEvent` and `ElasticsearchEntitySearcherSearchedEvent`;
  - marks results with the state `loaded-by-elastic`.
  On any error it calls `logAndThrowException()`: it logs a critical error, then throws if `APP_ENV=test` or `SHOPWARE_ES_THROW_EXCEPTION` is true (tier-app: `1`). Otherwise it falls back to the MySQL searcher for that single search.
- Index mapping (`Elasticsearch/Product/ElasticsearchProductDefinition.php`): `categoriesRo` nested, `manufacturerId`, `optionIds`, `propertyIds`, `tagIds`, `parentId`, `displayGroup` (keywords), `sales` (own value, as in MySQL), `active` (inherited), `visibilities`, and `cheapest_price_rule<id>_currency<id>_<gross|net>` per rule. All filter fields exist.
  - `productNumber` is a lowercase-normalised keyword holding an array `[own number, parent number]`.
  - `_source` only holds `id` and `autoIncrement`.
  - MySQL's `product.product_number` uses `utf8mb4_unicode_ci`.
- MySQL grouping (`Dbal/CriteriaQueryBuilder`, `EntitySearcher`): `GROUP BY display_group` with `ORDER BY MAX(sales) DESC, MIN(product_number) ASC`. The selected `id` per group is whatever row MySQL takes, which SQL doesn't define.
  - OpenSearch `collapse` orders groups by their top hit's sort values and returns the top hit: the best seller, then the lowest of its `[own, parent]` numbers.
  - Both differ only in tie-breaks between equal `sales` and in which variant represents a variant group. With core's default variant listing ("one variant per product"), every variant product forms such a group.
- Cheapest price:
  - MySQL (`CheapestPriceAccessorBuilder`) takes the first `dal.max_rule_prices` (100) context rules, then `default`.
  - OpenSearch (`CriteriaParser::getCheapestPriceAccessors()`) takes all context rules, then `default`.
  - Both round the same way (decimals, then cash rounding).
  - The OpenSearch script returns `0` where MySQL's `COALESCE` gives `NULL`; this only matters for products without any price for the context.
- Indexing: `Elasticsearch/Product/ProductUpdater` updates documents synchronously on `ProductIndexerEvent` and `ProductStockAlteredEvent`. Documents become searchable after the index refresh (1 s). `elasticsearch.refresh_after_bulk` is `true` only in `APP_ENV=test` (tier-app's test kernel runs `dev`). `bin/console es:index --no-queue` indexes without the message queue.

**Core 6.7.16, read for the amendment (2026-11-27)**
- **OpenSearch client.** `OpenSearch\Client` is a lazy, public service built by `Elasticsearch/Framework/ClientFactory::createClient()`. Its Guzzle client (`createHttpClient()`) has **no `timeout` and no `connect_timeout`**. opensearch-php 2.7.1 sends through a PSR-18 transport that drops per-request client options, so no caller can set a timeout per search. `elasticsearch.search.timeout` (5s) is the query timeout sent to OpenSearch; a hanging node never evaluates it. PHP's `max_execution_time` doesn't count socket waits (T8). So a hanging node blocks every search on core's client until the web server's or proxy's timeout. A refusing or failing node raises at once: core's fallback or throw applies, and the plugin's breaker stops further calls in the request.
- **Where core itself searches OpenSearch** (criteria with `STATE_ELASTICSEARCH_AWARE`): `ProductListingLoader`, `ProductSearchRoute`, the suggest route, `ProductStreamProcessor` (product sliders and streams), and `ProductDetailRoute` only for `findBestVariantByTerm()`. A plain product page, the cart, off-canvas cart, confirm page and the plugin's Store API routes make no OpenSearch call of core's. On those, the plugin's rule-based search is the call that blocks.
- **HTTP cache.** `CacheResponseSubscriber::setResponseCache()` (kernel.response, -1500) reads the request attribute `PlatformRequest::ATTRIBUTE_NO_STORE` (`_noStore`):
  - default (`CACHE_REWORK` off, as in 6.7.16): a cacheable GET with `_noStore` gets `no-cache, no-store, must-revalidate, max-age=0` instead of `s-maxage`, so neither core's reverse proxy (`CacheStore`, called only for cacheable responses) nor an external proxy stores it. Store API responses aren't HTTP-cached without `CACHE_REWORK`, but `_noStore` still adds `no-store`;
  - `CACHE_REWORK` on: `_noStore` enforces the no-store policy for storefront and Store API;
  - core sets the attribute at runtime itself: `AffiliateTrackingListener::checkAffiliateTracking()` and `OrderRestorationListener`.
  - Not suitable: `HttpCacheCookieEvent::$isCacheable = false` switches the shopper's cache cookie to "uncacheable" for later requests too; `HttpCacheStoreEvent` can't veto the store. There are no `Cached*Route` object caches in 6.7.16.
- **Test base.** `tests/Integration/IntegrationTestCase.php` has no `tearDown()`. Six subclasses override `tearDown()` without calling a parent (among them `Type/RuleBased/RuleBasedTypeTest`); every subclass `setUp()` calls `parent::setUp()`. Only `OpenSearchTestCase` and a few storefront tests call `services_resetter`.

**Test environment** (observed 2026-11-26 15:10)
- `tier-app`'s disk is **100 % full (30 GB, 0 bytes free)**:
  - MySQL is 16 GB, 13 GB of it binary logs (`binlog_format=ROW`, `binlog_expire_logs_seconds=604800`);
  - 86,450 `MNPERF` product rows are left over from the cancelled 100,000-product seed.
- The Docker VM has 2 CPUs and 3.8 GiB memory in total, shared with three other containers.
- `/tmp/mn-shop-lock` exists, dated 13:34.
- No OpenSearch container is running. `.env` has `SHOPWARE_ES_ENABLED=0`, `SHOPWARE_ES_INDEXING_ENABLED=0`, `OPENSEARCH_URL=http://localhost:9200` and `SHOPWARE_ES_THROW_EXCEPTION=1`.

## Proposed design
### 1. `CandidateSearch` (new, `@internal`, `src/Type/RuleBased/CandidateSearch.php`)
```php
/** @return list<string> candidate ids; throws CandidateSearchUnavailable when OpenSearch failed without core fallback */
public function searchIds(Criteria $criteria, bool $filtersOnPrice, SalesChannelContext $context): array
```
Flow for each source search:
1. **Narrowing.** If `$filtersOnPrice`, narrow the context's rule ids through `PriceRuleIds` and restore them in `finally`. This is the logic of `RuleBasedType::searchIdsWithPriceRules()`, moved here unchanged, including the locked-rules case. It now applies on both paths: on OpenSearch it reproduces MySQL's effective accessor list (the 100-rule cut-off first, then rules with prices), which parity needs.
2. **Decision.** `OpenSearchUsage::allows($criteria, $context)`. It returns true when core's `ElasticsearchHelper` exists and `allowSearch(productDefinition, context, criteria + state)` is true. It checks a clone of the criteria with the state, so the original criteria stay as they are on the MySQL path.
3. **MySQL path** (not allowed): exactly today's call, `productRepository->searchIds($criteria, $context)`. No state is added and no exception is caught (R9).
4. **OpenSearch path**, with the per-request `breaker` (`OpenSearchUsage` memo, `kernel.reset`):
   - The breaker is **closed**: add the state and search.
     - The result carries `loaded-by-elastic`: return the ids.
     - No state and no exception: core fell back to MySQL. Open the breaker in mode `fallback` and return the ids, which are already MySQL's result.
     - Any `\Throwable`: open the breaker in mode `noFallback` and throw `CandidateSearchUnavailable`.
   - The breaker is **open, `fallback`**: search without the state, so MySQL is used directly, as core would after its own failed attempt, but without another timeout.
   - The breaker is **open, `noFallback`**: throw `CandidateSearchUnavailable` without calling OpenSearch.
   - `OpenSearchUsage` takes `?ElasticsearchHelper` (`nullOnInvalid`), because `shopware/elasticsearch` is an optional package. Without it, `allows()` is always false.

`CandidateSearchUnavailable` (internal exception) is caught in `RuleBasedType::getCandidates()`, which then returns `Candidates::empty()` for the whole request. One failed source empties the placement (R6: "the placement shows no recommendations"). Core logs errors inside its own searcher at `critical`; the plugin logs once per request at `warning` when the breaker opens without fallback (exception class and message), because the catch also covers criteria/result listeners and core's database fallback, which core doesn't log (changed during build, T1 review). Because of the breaker, later placements in the same request (also-bought fallback, a second element) are empty at once.

### 2. `RuleBasedType` changes
- The constructor takes `SourceProductLoader` and `CandidateSearch`, in place of the repository and `PriceRuleIds`. `search()` delegates to `CandidateSearch`.
- `criteria()` is unchanged (it is the MySQL reference for the parity tests).
- `getCandidates()` catches `CandidateSearchUnavailable`.
- Docblock: which engine serves the search and why.

### 3. Invariants (each pinned by a test)
- I1: The final load, `withParentIds()` and `removeParentsWithoutAvailableVariant()` never get `STATE_ELASTICSEARCH_AWARE`. R4 depends on this. Test: the R4 stale-index cases.
- I2: Without OpenSearch the candidate criteria are byte-identical to today's (no state, same filters and sorting). The MySQL path catches nothing. Tests: unit test in `CandidateSearchTest`, plus the existing suites unchanged.
- I3: The source load and `PriceRuleIds` stay on MySQL. They aren't candidate searches (Open question 2).

### 4. Test environment (owned by T2; Open question 7)
- **OpenSearch**: a sibling container `mn-opensearch` (OpenSearch 2.x single node, security plugin off, heap 1 GB, port not published), on a Docker network shared with `tier-app`. Definition in `tests/opensearch/compose.yml`.
- **Switch**: `tests/opensearch/switch.sh on|off|status`, run inside the shop slot (`/tmp/mn-shop-lock`).
  - `on` writes to `.env.local`: `SHOPWARE_ES_ENABLED=1`, `SHOPWARE_ES_INDEXING_ENABLED=1`, `OPENSEARCH_URL=http://mn-opensearch:9200` and the throw mode (`--throw=0|1`, default 1 as in tier-app today). It also writes `config/packages/zz_mn_opensearch_test.yaml` (`elasticsearch.refresh_after_bulk: true`, only for integration runs, so documents written by a test are searchable at once), then clears the cache, deletes the test kernel's compiled container (LRN-0016), runs `es:index --no-queue` and checks `es:status` and the alias.
  - `off` restores both files exactly, clears the cache and deletes the compiled container. It runs from a `trap`, so it also runs after errors.
  - The perf run uses `on --no-refresh` (prod-like refresh).
- **Disk**:
  - `seed-catalogue.php` gets a free-disk check: it refuses to start below an estimated need (about 6 GB for 50,000 products, measured in T3).
  - With `--no-binlog`, the default when the user has the privilege, the seed, `remove` and the co-purchase rebuild run with `SET SESSION sql_log_bin = 0`. The ROW binlog of the indexers' repeated product updates was what filled the disk.
  - LRN-0008 doesn't stand in the way: `READ COMMITTED` is only refused while the statement is logged in STATEMENT format.
- **Requirement flag**: OpenSearch integration tests skip without OpenSearch, and fail instead with `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`, as `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED` does (LRN-0043: no silent green).
- **CI** (Open question 8): a fourth integration leg on 6.7.16 with an `opensearchproject/opensearch` service, `SHOPWARE_ES_*` set, and `es:index` after the seed, with `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`. It is written but not run (there is no remote yet).

### 5. Test base (`tests/Integration/OpenSearch/OpenSearchTestCase.php`, T2)
Extends `IntegrationTestCase`. It provides:
- `requireOpenSearch()` (skip or fail per the flag);
- `refreshIndex()`;
- `withCoreSearchOff(callable)`: core's switch for the reference path. It calls `ElasticsearchHelper::setEnabled(false)`, the switch core offers for tests, and restores it in `finally`;
- `withIndexFrozen(callable)`: writes reach MySQL but not the index, to simulate an index that hasn't caught up. It calls `setEnabled(false)` around the write, then `setEnabled(true)`;
- `reindex(ids)` for cleanup;
- a recorder of `ElasticsearchEntitySearcherSearchedEvent` filtered on the criteria title `mn-recommendations::rule-based::candidates`. It gives the number of rule-based searches OpenSearch served.

### 6. Early run (T3, LRN-0013)
Right after T1 and T2, on the 50,000-product perf seed with OpenSearch on:
- a rough R8 run (`measure.php pages`, N = 10, 1 round) of the five R8 cases plus `cart-alsoBought-fallback`;
- the R7 profile check (`--profile`, dev mode);
- a **parity census** `tests/perf/parity-census.php`. For about 500 sources across the perf setups and additional rule configs, it compares the candidate lists with OpenSearch on and with core's search off, and classifies every difference:
  - (a) equal-`sales` tie between groups;
  - (b) a variant group's representative;
  - (c) a set difference that is neither, which is a bug.

Gate: if a case misses R8, or the census finds class (c), T3 stops and the plan adds T3b (msearch batching, see Alternatives) or a fix before T4.

### 7. No HTTP cache for responses with an outage-emptied placement (amendment, T10) [ADR candidate G]
- `RuleBasedType::getCandidates()` catches `CandidateSearchUnavailable` as today. Before returning `Candidates::empty()`, it calls a new `@internal` `ResponseCacheGuard::preventStore()`. That sets `PlatformRequest::ATTRIBUTE_NO_STORE` on the main request and, when it is a different one, on the current request of `request_stack`. Without a request (CLI, scheduled task) it does nothing.
- Effect: a storefront page (product, category or landing page with the element) and a cacheable Store API response (CMS element data in product, category and landing page responses with `CACHE_REWORK`) carry `no-store` and are never stored. The next request after OpenSearch recovers renders the products. The cart, off-canvas cart, confirm page and the plugin's Store API routes aren't HTTP-cached anyway; the attribute changes nothing there.
- Only placements *emptied* by a failure mark the response: breaker `noFallback`, including later placements of the same request and the `alsoBought` fallback. Core's fallback to the database (throw = 0) returns the database's results, so those pages stay cacheable (Open question 18).
- The rest of the page renders as before. During an outage with throw = 1, product pages with a rule-based element aren't cached at all, so they render on every request until OpenSearch is back (Risk 11).
- A hanging OpenSearch never reaches this code: the request blocks before any result (Q9, Risk 5).

### 8. Test isolation (amendment, T11)
- `IntegrationTestCase::setUp()` resets `services_resetter` after the sales-channel check, so every integration test starts with fresh per-request services, as the kernel does between requests.
  - `setUp()` rather than `tearDown()`: every subclass calls `parent::setUp()`, while six subclasses override `tearDown()` without calling a parent.
  - This removes the breaker leak from one test class to the next.
- `PriceRuleScopeTest` pins ADR-0009's database path: the locked-rules comparison, and an error propagating from the search. It runs its searches with core's OpenSearch search switched off, through the same `ElasticsearchHelper::setEnabled(false)` switch as `OpenSearchTestCase::withCoreSearchOff()`. The switch is shared as a trait, `tests/Integration/CoreOpenSearchSwitch.php`, used by both; without `shopware/elasticsearch` the trait runs the callable directly. The OpenSearch side of the narrowing is already covered by `RuleBasedParityTest` (more than 100 rules) and `CandidateSearchTest`.
- An outage check script, `tests/opensearch/outage-check.sh` (T11), makes T8's manual R6 pass repeatable and keeps its raw output:
  - it stops or pauses `mn-opensearch` for one pass;
  - it requests the cart, off-canvas cart, confirm page, product page and Store API cart placement, and records status, time, rule-based product ids and `Cache-Control`;
  - a curl time cap records a hang instead of waiting for the web server;
  - it always restarts or unpauses the container from a `trap`.

## Data model and migrations
None. No tables, no migrations, no plugin configuration (R2). Core's product index is used as it is: no mapping change, no reindex on install. `FoundationTest` and `TablesTest` don't change (LRN-0037 doesn't apply).

## APIs and interfaces
- No public class, route, event, config schema or Twig change. `RuleBasedType` and the new classes are `@internal`. The Store API responses are unchanged (R10).
- What extensions see while a rule-based candidate search runs with OpenSearch in use (R11, documented in `docs/extending.md` and `docs/compatibility.md`):
  - the candidate criteria carry the state `elasticsearchAware`;
  - core's `ElasticsearchEntitySearcherSearchEvent` and `ElasticsearchEntitySearcherSearchedEvent` fire for them;
  - listeners of those events, for example search-tuning plugins that add filters to every OpenSearch query, change rule-based candidates too;
  - for `priceRange` setups, the reduced rule ids during the search (ADR-0009) now also apply to the OpenSearch price script.
  - `RecommendationCriteriaEvent` and `RecommendationsLoadedEvent` are unchanged.
- Amendment (2026-11-27): a response with an outage-emptied rule-based placement carries `no-store` (core's `_noStore` attribute). No new public API, no parameter, no setting.
- Composer: `shopware/elasticsearch ~6.7.14` goes into `require-dev` (PHPStan and CI need the class) and into `suggest`. It isn't a runtime requirement.
- Version 0.6.0 (behaviour change without public API change; Open question 10). The example plugin's constraint becomes `^0.5 || ^0.6` (LRN-0026).

## Alternatives considered
- **Core's searcher with the ES-aware state, decided by core's `allowSearch()`** (chosen) [ADR candidate A: "Rule-based candidates follow core's OpenSearch switch through core's searcher"]. It is one switch, core's fallback and logging, no copied query logic, and the index freshness is core's.
- A plugin index or own mapping fields: rejected for now. It needs a reindex on install and mapping upkeep, and the PRD says core's index. It is the only way to exact tie-break parity (Open question 1, option B).
- **Plugin-built `_msearch`** (all ≤ 10 source searches in one OpenSearch request): the fallback if T3 misses R8 (T3b). It would copy `ElasticsearchEntitySearcher::createSearch()`/`convertSearch()` (filters, sorting, collapse, size), core's fallback rules and the hydrator. That needs one parity case per copied branch (LRN-0007) and documents that core's searcher events don't fire. Not chosen up front because it couples to core internals that aren't guaranteed stable.
- **Re-sorting OpenSearch results in PHP to imitate MySQL's tie-break**: rejected. The index has no separate own product number (`productNumber` = `[own, parent]`, `_source` = id only), and sales ties at the cut-off (24 candidates) can't be resolved without an unbounded fetch or a MySQL lookup (R7).
- **Plugin catch + per-request breaker only on the OpenSearch path** (chosen) [ADR candidate B: "OpenSearch failures empty the placement or follow core's fallback, at most one failed call per request"]. Rejected alternatives: catching on both paths (changes MySQL behaviour, R9), and no catch (a 500 caused by the plugin, R6).
- **R4 through the unchanged MySQL display load** (chosen, reaffirms ADR-0006) [ADR candidate C: "The display load never uses the search index"]. Rejected alternatives: hard filters in the OpenSearch query only (a stale index would leak products), and re-checking in the type (duplicates ADR-0006).
- **Keep `PriceRuleIds` narrowing on the OpenSearch path** (chosen; extends ADR-0009, no deviation). Without it, a shopper with more than 100 rules gets a different cheapest price on OpenSearch than on MySQL.
- **Test environment**: a sibling OpenSearch container toggled in locked slots of the shared tier-app (proposed) vs. a separate throwaway shop container with its own OpenSearch (isolated, but needs about 10 GB more disk and a second database) [ADR candidate D: "OpenSearch test environment and binlog-free seeding"].

- **A hanging OpenSearch (amendment) [ADR candidate F: "No plugin-side timeout; the plugin's searches follow core's OpenSearch client behaviour"]:**
  - **Chosen by the owner (2026-11-27): no plugin-side timeout, documented.** A hanging node blocks the plugin's searches like core's own until the web server's or proxy's timeout.
  - **Plugin-side time limit: rejected by the owner after planning.** It would have used a second, time-limited client in a second instance of core's `@internal` `ElasticsearchEntitySearcher`, chosen per search by a decorator. That decorator would put the plugin in front of every database search of the shop, through an internal core class.
  - Per-search options on core's client: not possible, because opensearch-php 2.7's PSR-18 transport drops them.
  - Decorating core's `OpenSearch\Client`: it changes core's client for the shop's own searches.
- **Outage-emptied placements and the HTTP cache (amendment) [ADR candidate G: "A response with an outage-emptied placement is marked `_noStore`"]:**
  - **Chosen: core's `_noStore` request attribute, set where the placement is emptied (section 7).** It is the attribute core's routes and listeners use. It is honoured with and without `CACHE_REWORK`, for the storefront and the Store API, and it only affects the response of that request.
  - Setting `Cache-Control` in a late kernel.response listener: it fights core's `CacheResponseSubscriber` (-1500), which rewrites the headers.
  - `HttpCacheCookieEvent::$isCacheable = false`: it also bypasses the cache for that shopper's later requests (cookie state).
  - A short TTL through `_httpCache`: the empty page would still be served until it expires.
  - Invalidating a plugin cache tag when OpenSearch recovers: nothing observes recovery.

No accepted ADR is deviated from. The amendment extends ADR-0005's caching model (an emptied rule-based result is never cached) without changing it.

## Risks and mitigations
| # | Risk | Mitigation |
|---|---|---|
| 1 | **Exact R3 parity is impossible for ties.** Among equally selling display groups, OpenSearch orders a variant group by min(its best seller's number, the parent's number), while MySQL uses the group's lowest own variant number. Numbers differing only in punctuation or non-ASCII letters compare as lowercase bytes in OpenSearch and as `unicode_ci` in MySQL. MySQL's representative variant is undefined. Sales ties are common (`sales = 0`), and the default variant listing makes every variant product a group. | T3's census measures the frequency per class on 50,000 products. Open question 1 asks the owner to define R3 parity (proposed: exact for distinct sort keys, documented differences for the three tie classes). Parity tests pin both: exact cases, and each known difference as its own named case so a change becomes visible. |
| 2 | **R8 misses because of sequential OpenSearch calls.** 10 sources = 10 HTTP round trips plus a painless price script over every category match. Volume estimate: the 50,000 seed has 25 leaf categories, about 2,000 base products (about 2,600 documents) each. A "same category" + price search scripts about 2,600 documents per source, about 26,000 per cart request. OpenSearch shares 2 CPUs with PHP and MySQL in the test VM. | T3 measures this before any test is written. The T3b `_msearch` contingency is pre-designed. Open question 6: seed density and CPUs are stated with the results. |
| 3 | **Test environment.** The disk is full now, the VM has 3.8 GiB in total (OpenSearch needs about 1.5 GB), and switching OpenSearch on in the shared shop affects every other user of tier-app. | Owner actions in Open question 7 before T2 can finish. Binlog-free seeding and a disk check (T2). The switch script only runs inside the shop lock and restores from a `trap`. `status` shows the state. The final `off` is checked in T8. |
| 4 | Existing integration tests fail with OpenSearch on because new documents aren't searchable for up to 1 s (R10). | `refresh_after_bulk: true` through the switch's config file for integration runs. `OpenSearchTestCase::refreshIndex()` in new tests. |
| 5 | A hanging (not refusing) OpenSearch blocks the request. **Corrected after T8:** core's client has no request timeout, so a hang blocks the plugin's searches until the web server's or proxy's timeout (T8: Apache's 504 after 300 s; a 20 s pause added 19.8 s). This now also affects the cart, off-canvas cart, checkout and the Store API placement routes, which made no OpenSearch call before 0.6.0. The breaker doesn't help, because nothing fails. | Owner decision (2026-11-27): Shopware's default behaviour, documented, not fixed (Q9, ADR candidate F). T12 documents it in README, extending.md, compatibility.md and CHANGELOG. T13 records the paused pass as documented behaviour. A refusing or failing node still costs one call per request (breaker; T8 and T13 stopped passes). |
| 6 | `shopware/elasticsearch` is missing in some installs, so a class reference would fatal. | `nullOnInvalid` service argument and no other class constant or `instanceof` on it at runtime. A unit test runs `OpenSearchUsage` with `null`. `require-dev` for PHPStan. |
| 7 | Other plugins' listeners on core's OpenSearch search events change rule-based candidates (parity in a real shop). | Documented in R11 docs. Parity tests run in tier-app with its installed plugins. Note in verification which plugins were active. |
| 8 | Behaviour verified only on 6.7.16; the 6.7.14 CI leg runs without OpenSearch. | The compatibility doc states it (Open question 11). |
| 9 | `setEnabled()` on `ElasticsearchHelper` is core's test-only switch; it could change. | Used only in tests and the census. The R2 env-level check in T8 uses the real `SHOPWARE_ES_ENABLED=0`. |
| 10 | Stale `/tmp/mn-shop-lock` from the cancelled run blocks every slot. | The owner confirms (Open question 7). The lock rules of LRN-0003 stay: only remove a lock you hold. |
| 11 | During an outage with throw = 1, product pages with a rule-based element **aren't cached at all**, so every request renders them (more load while OpenSearch is down). | Owner decision 2 accepts it: correctness after recovery comes first. Documented in the README. With throw = 0 the fallback results are cached normally. |
| 12 | The in-process integration check of `no-store` could be vacuous in tier-app's dev kernel, where in-process product pages may come back `no-cache, private` (T5 follow-up). | `no-store` is only added through `_noStore`. The healthy control asserts its absence on the same page, so both sides can fail. If the in-process request never reaches core's cache headers, the test asserts the request attribute instead and says so; T13's live prod check then proves the header. |
| 13 | `services_resetter` in every integration test's `setUp()` changes state between tests that relied on it unknowingly. | T11 runs the full integration suite with OpenSearch off and on, in default and random order. The reset is what the kernel does between requests. |

## Test strategy
One test per acceptance criterion and real risk, on one layer. Nothing tests core's own OpenSearch behaviour (LRN-0027). Every AC noun gets its own case (LRN-0014). Every check gets a positive control or a way to fail (LRN-0043). The OpenSearch suites run only inside the shop slot with the switch `on`, one at a time (LRN-0003). They own their data (own products in their own category, own customer and customer group, cleanup and `reindex()` in nested `finally`).

**Parity reference (LRN-0007).** The expected value comes from the reference path's own code: the same `RecommendationService::recommend()` / `recommendForPlacement()` call inside `withCoreSearchOff()`, which is today's MySQL path. It never comes from a copy. A positive control in every parity test asserts the search recorder saw at least one OpenSearch-served candidate search in the "on" run and none in the "off" run.

**Test data for parity** has distinct `sales` per display group, except in the tie cases. Every exclusion case uses a variant as the source (LRN-0004). The price cases use a logged-in customer of a group with own prices, a full cart, and more than 100 matching rules (LRN-0009, ADR-0009).

### How each AC is verified (LRN-0029)
| AC | Layer and test (owner) | Needs |
|---|---|---|
| R1 | Integration `OpenSearch/SurfacesTest` (T5), one data-provider case per surface:<br>• fixed setup (element)<br>• assigned setup<br>• assigned tabs<br>• cart<br>• off-canvas cart<br>• checkout<br>• example placement (skips without the example plugin, like `ExamplePlacement*Test`)<br>• also-bought fallback<br>• Store API setup route<br>• Store API placement route<br>• Store API assigned route<br>Each case: the recorder counts ≥ 1 OpenSearch-served rule-based search and the result has products. Control: the same case under `withCoreSearchOff()` counts 0. "Above the footer" is not possible (Open question 5). | OpenSearch on, example plugin installed |
| R2 | Integration, in `SurfacesTest` (T5): under `withCoreSearchOff()` the cart case is served by MySQL (recorder 0, products equal). Env-level check in T8: `SHOPWARE_ES_ENABLED=0` with OpenSearch running, then the cart profile shows 10 candidate SQL queries. `config.xml` has no new key (review). | OpenSearch container |
| R3 | Integration `OpenSearch/RuleBasedParityTest` (T4), one case each for:<br>• same category (incl. subcategory)<br>• manufacturer<br>• shared property (property and variant option)<br>• price range ±%, cheaper only, more expensive only (customer-group prices, >100 rules, price at the exact bound)<br>• tag<br>• AND of all five<br>• cart with 3 sources (interleaving)<br>• each exclusion: source variant family, current product variant family, in cart, out of stock<br>• max products<br>The tie classes of Open question 1 are pinned as named cases with the agreed expectation. | OpenSearch on, Open question 1 decided |
| R4 | Integration `OpenSearch/StaleIndexTest` (T4). A recommended product is changed inside `withIndexFrozen()`, one case each: offline/deleted, inactive, invisible in the sales channel, out of stock with the exclusion. Then it isn't recommended. Control: the index still returns it (the recorder's result contains the id). | OpenSearch on, Open question 3 |
| R5 | Integration, in `StaleIndexTest` (T4), one case each: new product, price, category, property. Each is frozen, then reindexed. Before the reindex, neither core's `ProductListingRoute` (OpenSearch) nor the recommendations show the change; after it, both do. Stock follows R4 (Open question 4). | OpenSearch on |
| R6 | Unit `tests/Unit/Type/RuleBased/CandidateSearchTest.php` (T1):<br>• throw: empty placement, breaker stops later calls<br>• core fallback detected: later searches go to MySQL directly<br>• MySQL path catches nothing<br>• helper missing<br>End-to-end in T8: OpenSearch container stopped, and paused, with `--throw=1`: cart, off-canvas, checkout and Store API placement answer 200, the placement marker is absent or `products: []`. With `--throw=0`: the same pages and the product page show products equal to the OpenSearch-off run.<br>**Amendment (2026-11-27):** T13 with `tests/opensearch/outage-check.sh` (T11):<br>• **stopped**, throw 1 and 0: the cart, off-canvas cart, confirm page, product page and Store API cart placement answer 200, empty with throw = 1 and equal to the database run with throw = 0, with one core critical entry per request;<br>• **paused**: recorded as documented Shopware default behaviour (requests block until the cap or the unpause, then complete), not as a failure. | Docker access to the OpenSearch container |
| R7 | Perf harness `measure.php --profile` (dev mode), cart with 10 products and product page, with OpenSearch on: 0 SQL queries titled `::rule-based::candidates`. Control: OpenSearch off gives 10 (cart) and 1 (product page). Early in T3, final in T7. | perf seed, slot |
| R8 | Perf harness (T7), prod mode, HTTP cache off, OPcache checked (LRN-0009), 50,000 products / 50,000 orders, OpenSearch on. Cases: `cart-ruleBased`, `offcanvas-ruleBased`, `confirm-ruleBased` (10 products, logged-in customer), `pdp-ruleBased-fixed`, `api-cart-placement`. N = 30 per state in 3 alternating rounds. Median delta ≤ 100 ms within the tolerance of Open question 6. Baselines are compared (OpenSearch on vs. off "without" on 50,000, and the 10,000 numbers of `docs/performance.md`). Informational: `cart-alsoBought-fallback` and `cart-ruleBased-categoryOnly`, and the same cases with OpenSearch off on 50,000. Early rough run in T3. | 50,000 seed, ≥ 6 GB free disk, OpenSearch container, exclusive slot |
| R9 | T7: the FEAT-0001 cases on the 10,000 seed with OpenSearch off, R28 met, baselines within 10 % of `docs/performance.md`. T8: the full unit and integration suites with OpenSearch off, unchanged and passing, including `RuleBasedTypeTest`, `PriceRuleScopeTest`, `FirstReleaseSetupsTest` and `BoxBaselineTest` with baselines required. `CandidateSearchTest` pins I2. | slot |
| R10 | T8: the existing integration suite (caching, box settings, statistics, Store API, guide check) with OpenSearch on (switch `on`, refresh on), unchanged and passing.<br>**Amendment:**<br>• Integration `OpenSearch/OutageCacheTest` (T10), throw = 1, a failure forced through a listener on core's `ElasticsearchEntitySearcherSearchEvent` (candidates title only). The product page with a fixed rule-based element has `no-store` and no rule-based items; the Store API product response with the element has `no-store`. Control: the same requests while healthy have products and no `no-store`.<br>• T13 live in prod with the HTTP cache on: T8's cache table again with a stopped OpenSearch. During the outage the page isn't stored (the second request is rendered again), and after recovery the first request shows products.<br>• The full suite with OpenSearch on, including `PriceRuleScopeTest` (T11, T13). | OpenSearch on |
| R11 | T8: the example plugin installed, the full integration suite with OpenSearch on and off. T6 docs reviewed against the code (LRN-0044): the events and state named in "APIs and interfaces", when OpenSearch is used, freshness, and the measured results. Amendment: T12's corrections reviewed against the code and T13's results (hang behaviour, cache, log level, "delivered" wording). | example plugin |

## Requirement traceability
| Requirement | Components | Tasks |
|---|---|---|
| R1 | `CandidateSearch`, `OpenSearchUsage`, `RuleBasedType` | T1, T5 |
| R2 | `OpenSearchUsage` (core's `allowSearch`), no config | T1, T5, T8 |
| R3 | `CandidateSearch` (narrowing on both paths), unchanged `criteria()` | T1, T3 (census), T4 |
| R4 | Unchanged `RecommendationService::load()` / `ProductFilter` (I1) | T4 |
| R5 | Core's index updates (no plugin code) | T4 |
| R6 | `CandidateSearch` breaker, `CandidateSearchUnavailable`, catch in `RuleBasedType`; `ResponseCacheGuard`; outage check script. **Met as amended:** a stopped or failing OpenSearch behaves as specified; a hanging one blocks as in Shopware's default behaviour, documented (owner decision 2026-11-27) | T1, T8, T10, T11, T12, T13 |
| R7 | `CandidateSearch` OpenSearch path; harness profile count | T1, T2, T3, T7 |
| R8 | Whole path; harness, seed, OpenSearch environment | T2, T3, (T3b), T7 |
| R9 | MySQL path identical (I2) | T1, T7, T8, T13 |
| R10 | No change to caching, box settings, statistics, Store API; outage-emptied responses not stored (`ResponseCacheGuard`); test isolation | T8, T10, T11, T13 |
| R11 | Docs, example plugin run; doc corrections after T8 | T6, T8, T12, T13 |

## Open questions
Each question has a proposed answer. Questions 1, 3 and 7 block tasks (see tasks.md).

1. **Definition of R3 parity for ties (blocks T4; T3 gives the numbers).** Core's index can't reproduce MySQL's tie-break between equally selling products (see Risk 1).
   - Proposed: R3 means exactly the same products in the same order whenever the sort keys differ: different `sales`, or single products with plain letter/digit numbers. Three differences are accepted and documented in the README and `docs/performance.md`:
     - (a) equally selling variant products are ordered by the lower of the best seller's and the parent's number;
     - (b) numbers differing only in punctuation or non-ASCII letters may swap;
     - (c) the variant representing a product with variants is its best seller on OpenSearch, while MySQL's choice is undefined.
   - Alternative B, exact parity: a follow-up feature that adds plugin fields to core's product index (own number collation key, group minimum), with a reindex on install.
   - [ADR candidate E: "R3 parity definition".]
2. **R7 boundary.**
   - Proposed: "product candidate search" means the per-source searches (`mn-recommendations::rule-based::candidates`). These stay on MySQL:
     - the source load (`::rule-based::sources`, 2 option queries);
     - the price-rule lookup (`PriceRuleIds`, one query per request);
     - the display load (`::products`, `::excluded-parents`, `::parents-with-available-variant`, a PRD non-goal).
3. **R4 "offline" (blocks T4's case list).**
   - Proposed: "offline" means deleted from the shop while the index still has it. It is tested separately from "inactive".
4. **R5 and stock.** The out-of-stock exclusion and the closeout filter are decided on current MySQL data, so a product back in stock can appear in recommendations before the listing shows it (today's behaviour).
   - Proposed: accept. R5's "not before the index" covers new products, prices, categories and properties.
5. **R1 "above the footer".** The automatic block only allows `recentlyViewed`, so it never shows rule-based recommendations.
   - Proposed: drop the noun from R1 (PRD correction at /build start).
6. **R8 tolerance, baselines and seed density.**
   - Tolerance: pass ≤ +100 ms, `tol` ≤ +110 ms (10 ms, as in FEAT-0001), with an owner decision on `tol`.
   - Baselines: "without" with OpenSearch on vs. off on 50,000 within 10 %, and the cart baseline vs. the 10,000 run documented.
   - Seed density: keep the harness's 25 leaf categories (2,000 base products per leaf, the conservative case) and record the CPU count.
7. **Test environment (blocks T2's live part, T3–T5, T7, T8).** Proposed owner actions on 2026-11-27, before /build:
   - (a) free tier-app's disk: `PURGE BINARY LOGS BEFORE NOW()` (about 13 GB) and `seed-catalogue.php remove` of the 86,450 leftover rows (with the new `--no-binlog`, so the delete doesn't refill the disk);
   - (b) confirm that `/tmp/mn-shop-lock` (13:34) is stale;
   - (c) Docker Desktop: disk ≥ 64 GB, memory ≥ 8 GB, 4 CPUs if possible;
   - (d) approve the sibling container `mn-opensearch` and switching tier-app to OpenSearch inside locked slots. The alternative is a separate throwaway shop.
8. **CI leg with OpenSearch.**
   - Proposed: add it (T2), marked "written, not run" until a GitHub remote exists.
9. **A hanging OpenSearch** costs one timeout per request, like core's listings.
   - Proposed: accept and document. No plugin timeout setting (R2: no plugin setting).
   - **Corrected fact (T8):** core's client has no request timeout, so a hang doesn't cost "one timeout". It blocks the request until the web server's or proxy's timeout (504 after 300 s in tier-app), also on the cart, off-canvas cart, checkout and Store API placement routes.
   - **Owner-accepted (2026-11-27), with the corrected fact:** follow Shopware's default behaviour, document it, no plugin-side timeout. A time limit proposed in the amendment was rejected (ADR candidate F).
10. **Version.**
    - Proposed: 0.6.0. Deployment to production isn't part of this plan.
11. **Supported range.**
    - Proposed: `docs/compatibility.md` states that OpenSearch use was verified on 6.7.16. 6.7.14 and 6.7.15 run the same core code path, but that wasn't tested.
12. **Contingency.** If T3 misses R8, T3b (`_msearch` batching) is added before T4 without another planning round.
    - Proposed: yes. The owner is informed with T3's numbers.

13. *(Withdrawn 2026-11-27: the time-limit value; no plugin time limit.)*
14. *(Withdrawn 2026-11-27: the time limit with several hosts.)*
15. **Log level of the plugin's failure entry.** Shopware's default prod logging (`fingers_crossed`, `action_level: error`) discards the plugin's `warning`. Core's own `critical` entry covers OpenSearch errors, but not listener errors.
    - Proposed: keep `warning` and correct the docs: "visible where warnings are logged; Shopware logs the OpenSearch error itself at critical".
    - Alternative: `error`, so that listener errors which empty a placement show up in default prod logs.
16. **R8 after the amendment.** Likely moot: the amendment doesn't change the search path, only the catch (T10) and tests.
    - Proposed: no R8 re-run. T13 notes that T7's numbers stand.
17. **Version.** 0.6.0 isn't released.
    - Proposed: the amendment stays in 0.6.0; T12 amends its CHANGELOG entry (no new version).
18. **Fallback pages and the cache.** With throw = 0, core's fallback renders the database's results.
    - Proposed: those responses stay cacheable (same results as the database; R3, R9). Only emptied placements mark the response `no-store`.
19. **PRD wording.** R6 says "delivered normally"; a hanging OpenSearch blocks the response until the web server's timeout.
    - Proposed: the owner adds the 2026-11-27 decisions to the PRD's decision log: "a failing OpenSearch: delivered without a plugin-caused error, not stored in the HTTP cache; a hanging OpenSearch: Shopware's default behaviour, documented". R6's text stays.

**Doc corrections noted** (for /build or /tidy):
- PRD R1 lists "above the footer" (see question 5).
- `docs/performance.md` "Test shop" says 4 GB RAM. The Docker VM has 3.8 GiB in total, shared with three other containers (observed 2026-11-26).
- `docs/system/modules/types.md` says the sort is "`product.sales` desc then productNumber". With grouping, the DAL sorts groups by `MAX(sales)`, `MIN(product_number)` and returns an arbitrary group member. This matters for parity.
- `docs/system/modules/tests-ci.md` and `tests/perf/README.md` don't mention that seeding with ROW binlogs needs about twice the data size in free disk.
- The memory note "tier-app has OpenSearch off" stays true until T2.
- After T8 (assigned to T12 unless noted):
  - README, extending.md, compatibility.md and CHANGELOG say "at most one timeout per request" or "at most once per request" for an unresponsive OpenSearch, which T8 refuted for a hang. Replace it:
    - a failing or refusing OpenSearch costs one call per request;
    - a hanging one blocks the request until the web server's or proxy's timeout, because Shopware's client has no request timeout. This also applies to the cart, off-canvas cart, checkout and Store API placement routes, which didn't use OpenSearch before 0.6.0.
  - "delivered normally": say "delivered without an error caused by the plugin" for a failing OpenSearch, and refer to the hang behaviour.
  - "logs one warning per request": add that Shopware's default prod logging doesn't write warnings (Open question 15).
  - Cache: say that a response with an outage-emptied placement isn't stored (extending.md "HTTP cache" too). The cached-empty-element problem T8 found doesn't remain after T10, so it isn't documented as a limitation.
  - CLAUDE.md (T13):
    - the test counts (unit 487 and integration 266 become T13's numbers);
    - the compiled-container glob becomes `var/cache/*/Shopware_Core_Kernel*Container.php*` (brace expansion doesn't work in dockware's `sh`).
  - `docs/system/modules/types.md` and `tests-ci.md` don't know the cache guard or `outage-check.sh` (for /tidy).

## Owner answers (2026-11-26)
- Q1 (R3 parity for ties): accepted as proposed (exact parity where sort keys differ, plus the three documented exceptions; T3 census numbers recorded).
- Q3 (R4 "offline"): accepted as proposed.
- Q7 (test environment): a) binlogs purged by the owner; leftover perf rows removed by the cancelled measurement's cleanup; b) VM resized by the orchestrator on the owner's request (the Docker VM is Colima, not Docker Desktop: disk 30 → 64 GB, memory 4 → 8 GB, CPUs kept at 2 so measurements stay comparable with docs/performance.md); c) OpenSearch container `mn-opensearch` approved, switched on only inside locked slots.
- Q2, Q4, Q5, Q6, Q8, Q9, Q10, Q11, Q12: accepted as proposed ("accept all"). Q5 applied to the PRD (R1 no longer lists "above the footer").

## Changes during build
- T1: the plugin logs one warning per request when the breaker opens without fallback (review finding: the `\Throwable` catch also covers listener and fallback errors). Locked-rule contexts with more than 100 rules are a documented R3 non-parity case (core never locks rules); T4 treats it as known, T6 documents it. `OpenSearchTestCase` (T2) resets `OpenSearchUsage` between tests.
- T2: `mn-opensearch` joins tier-app's network namespace (`network_mode: container:tier-app`, `http://127.0.0.1:9200`) instead of a shared Docker network, because tier-app sits on the default bridge without name lookup and attaching a network would change tier-app; after a tier-app restart run `switch.sh off` then `on`. The switch config sets 1 shard and 0 replicas. The perf seed's co-purchase rebuild runs in-process so `sql_log_bin = 0` covers it. `resetRequestState()` uses `services_resetter` (OpenSearchUsage is private).
- T5: the example placement is tested through the Store API placement route (same candidate search; storefront checkout-finish would need an order). An additional R2 test boots a second kernel with `SHOPWARE_ES_ENABLED=0` (kernel level, Store API cart placement); T8's env-level check of the whole cart page stays.
- T4: `product.sales` is written with SQL on the suites' own rows (the field is WriteProtected for every scope), then reindexed. The R4 out-of-stock case proves the display load (I1), not the stale index: the candidate search never filters stock on either engine.
- T6: the criteria title `mn-recommendations::rule-based::candidates` is promised in docs/compatibility.md (the docs ask listeners to filter on it); it is the only public addition in 0.6.0. Errors of core's OpenSearch searcher event listeners are handled inside core's try (fallback or throw); only criteria/id-result listener errors always empty the placement.
- T8 (acceptance, escalated 2026-11-27): a hanging OpenSearch blocks requests until the web server's 504 (core's client has no request timeout), and an outage-emptied element is HTTP-cached. Owner decisions: (1) fix before release with a plugin-side time limit on its OpenSearch searches, then fall back or empty like any other failure (revises Q9); (2) a placement emptied by an OpenSearch failure must not be stored in the HTTP cache. Also open: PriceRuleScopeTest fails with OpenSearch on and leaks the breaker across classes; doc corrections from T8.
- Plan amendment (2026-11-27, after T8), revised the same day by the owner:
  - **no plugin time limit**: the planned T9 and its design section were withdrawn, Q9 is restored as owner-accepted with the corrected fact, and ADR candidate F records "no plugin-side timeout";
  - **kept**: T10 (`_noStore` for outage-emptied responses, section 7), T11 (test isolation and outage check script, section 8), T12 (doc corrections), T13 (re-acceptance; takes over `verification.md` from T8);
  - Risk 5 rewritten and Risks 11 to 13 added; Open questions 15 to 19 added as proposals (13 and 14 withdrawn); ADR candidate G added.

## Owner answers (2026-11-27)
- Plan amendment accepted (T9 withdrawn; T10–T13). Q15–Q18 accepted as proposed. Q19 replaced: R6 and its AC amended in prd.md (hang follows Shopware's default, documented; outage-emptied placements not HTTP-cached), decision logged.
