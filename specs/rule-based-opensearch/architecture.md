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

No accepted ADR is deviated from.

## Risks and mitigations
| # | Risk | Mitigation |
|---|---|---|
| 1 | **Exact R3 parity is impossible for ties.** Among equally selling display groups, OpenSearch orders a variant group by min(its best seller's number, the parent's number), while MySQL uses the group's lowest own variant number. Numbers differing only in punctuation or non-ASCII letters compare as lowercase bytes in OpenSearch and as `unicode_ci` in MySQL. MySQL's representative variant is undefined. Sales ties are common (`sales = 0`), and the default variant listing makes every variant product a group. | T3's census measures the frequency per class on 50,000 products. Open question 1 asks the owner to define R3 parity (proposed: exact for distinct sort keys, documented differences for the three tie classes). Parity tests pin both: exact cases, and each known difference as its own named case so a change becomes visible. |
| 2 | **R8 misses because of sequential OpenSearch calls.** 10 sources = 10 HTTP round trips plus a painless price script over every category match. Volume estimate: the 50,000 seed has 25 leaf categories, about 2,000 base products (about 2,600 documents) each. A "same category" + price search scripts about 2,600 documents per source, about 26,000 per cart request. OpenSearch shares 2 CPUs with PHP and MySQL in the test VM. | T3 measures this before any test is written. The T3b `_msearch` contingency is pre-designed. Open question 6: seed density and CPUs are stated with the results. |
| 3 | **Test environment.** The disk is full now, the VM has 3.8 GiB in total (OpenSearch needs about 1.5 GB), and switching OpenSearch on in the shared shop affects every other user of tier-app. | Owner actions in Open question 7 before T2 can finish. Binlog-free seeding and a disk check (T2). The switch script only runs inside the shop lock and restores from a `trap`. `status` shows the state. The final `off` is checked in T8. |
| 4 | Existing integration tests fail with OpenSearch on because new documents aren't searchable for up to 1 s (R10). | `refresh_after_bulk: true` through the switch's config file for integration runs. `OpenSearchTestCase::refreshIndex()` in new tests. |
| 5 | A hanging (not refusing) OpenSearch blocks the request until the client times out. | The breaker limits this to one call per request. Documented as identical to core's listings (Open question 9). R6 is checked with a stopped container (refused connection) and with a paused one (`docker pause`, hang) in T8. |
| 6 | `shopware/elasticsearch` is missing in some installs, so a class reference would fatal. | `nullOnInvalid` service argument and no other class constant or `instanceof` on it at runtime. A unit test runs `OpenSearchUsage` with `null`. `require-dev` for PHPStan. |
| 7 | Other plugins' listeners on core's OpenSearch search events change rule-based candidates (parity in a real shop). | Documented in R11 docs. Parity tests run in tier-app with its installed plugins. Note in verification which plugins were active. |
| 8 | Behaviour verified only on 6.7.16; the 6.7.14 CI leg runs without OpenSearch. | The compatibility doc states it (Open question 11). |
| 9 | `setEnabled()` on `ElasticsearchHelper` is core's test-only switch; it could change. | Used only in tests and the census. The R2 env-level check in T8 uses the real `SHOPWARE_ES_ENABLED=0`. |
| 10 | Stale `/tmp/mn-shop-lock` from the cancelled run blocks every slot. | The owner confirms (Open question 7). The lock rules of LRN-0003 stay: only remove a lock you hold. |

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
| R6 | Unit `tests/Unit/Type/RuleBased/CandidateSearchTest.php` (T1):<br>• throw: empty placement, breaker stops later calls<br>• core fallback detected: later searches go to MySQL directly<br>• MySQL path catches nothing<br>• helper missing<br>End-to-end in T8: OpenSearch container stopped, and paused, with `--throw=1`: cart, off-canvas, checkout and Store API placement answer 200, the placement marker is absent or `products: []`. With `--throw=0`: the same pages and the product page show products equal to the OpenSearch-off run. | Docker access to the OpenSearch container |
| R7 | Perf harness `measure.php --profile` (dev mode), cart with 10 products and product page, with OpenSearch on: 0 SQL queries titled `::rule-based::candidates`. Control: OpenSearch off gives 10 (cart) and 1 (product page). Early in T3, final in T7. | perf seed, slot |
| R8 | Perf harness (T7), prod mode, HTTP cache off, OPcache checked (LRN-0009), 50,000 products / 50,000 orders, OpenSearch on. Cases: `cart-ruleBased`, `offcanvas-ruleBased`, `confirm-ruleBased` (10 products, logged-in customer), `pdp-ruleBased-fixed`, `api-cart-placement`. N = 30 per state in 3 alternating rounds. Median delta ≤ 100 ms within the tolerance of Open question 6. Baselines are compared (OpenSearch on vs. off "without" on 50,000, and the 10,000 numbers of `docs/performance.md`). Informational: `cart-alsoBought-fallback` and `cart-ruleBased-categoryOnly`, and the same cases with OpenSearch off on 50,000. Early rough run in T3. | 50,000 seed, ≥ 6 GB free disk, OpenSearch container, exclusive slot |
| R9 | T7: the FEAT-0001 cases on the 10,000 seed with OpenSearch off, R28 met, baselines within 10 % of `docs/performance.md`. T8: the full unit and integration suites with OpenSearch off, unchanged and passing, including `RuleBasedTypeTest`, `PriceRuleScopeTest`, `FirstReleaseSetupsTest` and `BoxBaselineTest` with baselines required. `CandidateSearchTest` pins I2. | slot |
| R10 | T8: the existing integration suite (caching, box settings, statistics, Store API, guide check) with OpenSearch on (switch `on`, refresh on), unchanged and passing. | OpenSearch on |
| R11 | T8: the example plugin installed, the full integration suite with OpenSearch on and off. T6 docs reviewed against the code (LRN-0044): the events and state named in "APIs and interfaces", when OpenSearch is used, freshness, and the measured results. | example plugin |

## Requirement traceability
| Requirement | Components | Tasks |
|---|---|---|
| R1 | `CandidateSearch`, `OpenSearchUsage`, `RuleBasedType` | T1, T5 |
| R2 | `OpenSearchUsage` (core's `allowSearch`), no config | T1, T5, T8 |
| R3 | `CandidateSearch` (narrowing on both paths), unchanged `criteria()` | T1, T3 (census), T4 |
| R4 | Unchanged `RecommendationService::load()` / `ProductFilter` (I1) | T4 |
| R5 | Core's index updates (no plugin code) | T4 |
| R6 | `CandidateSearch` breaker, `CandidateSearchUnavailable`, catch in `RuleBasedType` | T1, T8 |
| R7 | `CandidateSearch` OpenSearch path; harness profile count | T1, T2, T3, T7 |
| R8 | Whole path; harness, seed, OpenSearch environment | T2, T3, (T3b), T7 |
| R9 | MySQL path identical (I2) | T1, T7, T8 |
| R10 | No change to caching, box settings, statistics, Store API | T8 |
| R11 | Docs, example plugin run | T6, T8 |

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
10. **Version.**
    - Proposed: 0.6.0. Deployment to production isn't part of this plan.
11. **Supported range.**
    - Proposed: `docs/compatibility.md` states that OpenSearch use was verified on 6.7.16. 6.7.14 and 6.7.15 run the same core code path, but that wasn't tested.
12. **Contingency.** If T3 misses R8, T3b (`_msearch` batching) is added before T4 without another planning round.
    - Proposed: yes. The owner is informed with T3's numbers.

**Doc corrections noted** (for /build or /tidy):
- PRD R1 lists "above the footer" (see question 5).
- `docs/performance.md` "Test shop" says 4 GB RAM. The Docker VM has 3.8 GiB in total, shared with three other containers (observed 2026-11-26).
- `docs/system/modules/types.md` says the sort is "`product.sales` desc then productNumber". With grouping, the DAL sorts groups by `MAX(sales)`, `MIN(product_number)` and returns an arbitrary group member. This matters for parity.
- `docs/system/modules/tests-ci.md` and `tests/perf/README.md` don't mention that seeding with ROW binlogs needs about twice the data size in free disk.
- The memory note "tier-app has OpenSearch off" stays true until T2.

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
