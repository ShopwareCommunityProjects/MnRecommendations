# Verification: Rule-based recommendations through OpenSearch (FEAT-0009, T8)

Run on 2026-11-26, 18:15 to 18:50 CET, in one locked slot (`/tmp/mn-shop-lock`, taken and released by T8) of the dockware test shop `tier-app`: Shopware 6.7.16 (`shopware/elasticsearch` v6.7.16.0), PHP 8.2, Node 22, Colima VM with 2 CPUs and 8 GB. OpenSearch 2.19.4 (`mn-opensearch`, `tests/opensearch/compose.yml`). Plugin at HEAD `0af42d1` (T1 to T7 and T6). `src`, `tests`, `docs`, `examples`, `composer.json`, `phpstan.neon.dist` and `phpunit.xml.dist` were synced into `custom/plugins/MnRecommendations`. A file-list comparison found no files left over from earlier syncs. Then the compiled containers (`var/cache/*/Shopware_Core_Kernel*Container.php*`) and Twig were deleted, followed by `plugin:refresh` and `cache:clear`. The shop already listed 0.6.0.

**Verdict:** every AC is met except two:
- **R6 is partially met.** A *refusing* OpenSearch (container stopped) behaves as specified in both throw modes. A *hanging* OpenSearch (container paused) blocks the whole request until the web server gives up: 504 after 300 s. The docs' "at most one timeout per request" is refuted (see R6).
- **R10 is met, but T8's done-when "full integration suite green with OpenSearch on" is not.** `PriceRuleScopeTest` (2 tests) fails with OpenSearch on. In default order its open breaker then also fails 14 cases of `RuleBasedTypeTest`. These are test defects (the tests assume the database path), not plugin defects, but the CI job `integration-opensearch` would be red as committed (see "Open issues").

**Evidence files:** the raw logs and JSON of this run were written to `/tmp/mn-t8-*` in the shop container. They were lost when they were copied out (the copy pipe was corrupted and the clean-up in the same command had already run). Every number below was printed by the runs in this session and is quoted from that output.

## Active plugins and apps during the runs (Risk 7)

| Extension | Version | Active |
|---|---|---|
| MnRecommendations | 0.6.0 | yes |
| MnRecommendationsExample | 0.1.0 | installed and active for all suites; uninstalled and removed at the end |
| DockwareSamplePlugin | 1.0.0 | yes |
| MnMultiDelivery | 1.3.0 | yes |
| MnSalesChannelScope | 0.12.1 | yes |
| SwagPlatformDemoData | 2.1.0 | yes |
| App MnTieredPromotions | 0.4.0 | yes |

None of the other plugins or apps references `ElasticsearchEntitySearcherSearchEvent`, `ElasticsearchEntitySearcherSearchedEvent`, `STATE_ELASTICSEARCH_AWARE`, `sales_channel.product.process.criteria` or `ProductSearchCriteriaEvent` (grep over `custom/plugins` and `custom/apps`). So the parity and surface runs weren't influenced by another extension's OpenSearch listeners.

## Suites

### OpenSearch off (shop as found: `SHOPWARE_ES_ENABLED=0`), example plugin installed

| Suite | Command (CLAUDE.md) | Result |
|---|---|---|
| Unit | `phpunit --testsuite unit` | **498 OK** (1,902 assertions) |
| JS | `node --test tests/js/*.test.mjs` | **106 pass** |
| PHPStan level 8 | wrapper config including `phpstan.neon.dist`, own `tmpDir` | **no errors** |
| Integration, default order | `cache:clear`, `tests/ci/seed.php`, `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` | **OK: 308 tests, 4,370 assertions, 43 skipped**: the 42 tests of `tests/Integration/OpenSearch` (`RuleBasedParityTest`, `StaleIndexTest`, `SurfacesTest`) and the opt-in timing case of `BoxSettingsQueryCountTest`. 1 deprecation (core's `LandingPageTranslationEntity::$landingPageVersionId`). `ExamplePlacement*Test` and `BoxBaselineTest` ran (not skipped). |
| Integration, random order | same, `--order-by=random` (seed 1795713571) | **OK: 308 tests, 4,370 assertions, 43 skipped** (as above) |
| Guide check | `GuideExamplesTest` in the runs above | **20 examples, 20 `mn-example` markers**, OK |
| Required flag (fails as expected) | `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`, `tests/Integration/OpenSearch/SurfacesTest.php` | **13 tests, 13 failures**: "OpenSearch is required (MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1) but unavailable: core doesn't search products in OpenSearch (SHOPWARE_ES_ENABLED is off)". Without the flag, the same tests skip (runs above). |

### OpenSearch on (`switch.sh on`, throw = 1, `refresh_after_bulk`), example plugin installed, `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`

`switch.sh on` indexed 181 documents. The index still had 181 after all suites ran (`sw_product/_count`): the suites left no documents behind.

| Suite | Result |
|---|---|
| Integration, default order | **FAILED: 308 tests, 5,500 assertions, 16 failures, 1 skipped** (timing case). Failures:<br>• `Type/RuleBased/PriceRuleScopeTest::testAPriceRuleBehindCoresCutOffStaysIgnored`: "un-narrowed" expected `[OUT_ADV, PLAIN]`, got `[IN_ADV, PLAIN]`.<br>• `PriceRuleScopeTest::testTheRuleIdsAreRestoredWhenTheSearchThrows`: expected the listener's `RuntimeException` to propagate; it doesn't ("the search error is passed on").<br>• 14 cases of `Type/RuleBased/RuleBasedTypeTest` (all rule cases with candidates, `testPriceRangeAlone`, `testACustomerGroupPriceOfTheSourceMovesThePriceRange`, `testSeveralSourcesInterleaveRoundRobin`): empty result `[]`. |
| `RuleBasedTypeTest` alone | **OK: 16 tests, 41 assertions.** Its failures above are caused by state leaking from the earlier test (see below). |
| `PriceRuleScopeTest` alone | **4 tests, 2 failures** (the two above) |
| Integration, default order, without `PriceRuleScopeTest` (`--filter '/^(?!.*PriceRuleScopeTest).*$/'`) | **OK: 304 tests, 5,495 assertions, 1 skipped** (timing case). Caching, box settings (incl. `BoxBaselineTest`, baselines required), statistics, Store API, the guide check (20/20), `ExamplePlacement*Test`, `RuleBasedParityTest`, `StaleIndexTest` and `SurfacesTest` all green. |
| Integration, random order (seed 1795713968) | **308 tests, 5,523 assertions, 2 failures** (only the two `PriceRuleScopeTest` cases), 1 skipped |
| `SurfacesTest` alone (`--testdox`) | **OK: 13 tests, 483 assertions.** All 11 surfaces, the second-kernel R2 test and the title test. The post-review changes (MeterProvider restore after the second kernel, per-tab assertions "both tabs show their rule-based products, in assignment order" and "tab of setup …: its rule-based candidates") ran live. The full suites that ran after it in the same process were green, so the restore holds. |

**Cause of the 16 failures** (test defects; the plugin behaves as documented):
- `testAPriceRuleBehindCoresCutOffStaysIgnored` compares the narrowed search with an un-narrowed one in a locked-rules context with more than 100 rules. That's exactly the documented non-parity case: OpenSearch uses every context rule, the database only the first 100 (architecture "Changes during build" T1; README Limitations).
- `testTheRuleIdsAreRestoredWhenTheSearchThrows` throws from a `sales_channel.product.process.criteria` listener and expects the exception to propagate. On the OpenSearch path the plugin catches it and empties the placement (documented in CHANGELOG/compatibility). The catch opens the per-request breaker in mode `noFallback`. `IntegrationTestCase` doesn't reset services after a test, so the next test classes that don't call `services_resetter->reset()` see an open breaker and get empty candidates. In default order that's `RuleBasedTypeTest` (14 failures). `OpenSearchTestCase` resets it, and `PriceRuleScopeTest` resets only in `setUp()`.

## Acceptance criteria

| AC | Result | Evidence |
|---|---|---|
| R1 surfaces use OpenSearch | **met** | `SurfacesTest` green with OpenSearch on (13/13, 483 assertions; also in the full on-runs). Each of the 11 surfaces had products, the recorder counted ≥ 1 OpenSearch-served search titled `mn-recommendations::rule-based::candidates`, and under `withCoreSearchOff()` it counted 0 with the same products. Covered: fixed setup, assigned setup, assigned tabs (per-tab assertions), cart, off-canvas cart, checkout confirm, example placement (Store API placement route, example plugin installed, not skipped), also-bought fallback, Store API setup, placement and assigned routes. |
| R2 core's switch, no plugin setting | **met** | **Kernel level:** `SurfacesTest::testCoresConfigurationSwitchAloneSendsTheSearchesToTheDatabase` (second kernel with `SHOPWARE_ES_ENABLED=0`) green. **Env level:** `SHOPWARE_ES_ENABLED=0` appended to `.env.local` while the switch was on and `mn-opensearch` running (green), then `cache:clear` and FPM restart, `APP_ENV=dev`. `measure.php pages --only=cart-ruleBased,pdp-ruleBased-fixed --n=2 --rounds=1 --profile` (1,000-product perf seed, logged-in customer with 10 products): `candidateQueries` **cart 10 with / 0 without, product page 1 / 0**, harness line `SHOPWARE_ES_ENABLED=0`. Control after removing the line (same container): **cart 0 / 0, product page 0 / 0**, `OpenSearch 2.19.4`. In prod mode with `SHOPWARE_ES_ENABLED=0` the cart, off-canvas, confirm, product page and Store API cart placement showed the same 8 products in the same order as with OpenSearch on, and no OpenSearch log line was written. **`config.xml`:** no FEAT-0009 commit (`63a9207`…`0af42d1`) touches `src/Resources/config/config.xml` or `src/Migration` (`git diff --stat 63a9207~1 HEAD`: empty). The only key is `trackingEnabled` (FEAT-0004), and the code under `src/Type/RuleBased` reads no system config. |
| R3 parity | **met** | `RuleBasedParityTest` green with OpenSearch on in the full runs (default order, random order, and the run without `PriceRuleScopeTest`): every rule type, AND of all five, interleaving, each exclusion, max products, the three tie exceptions as named cases. Recorder control in every case. T3 census: 4,200 comparisons, 0 differences (`perf-early.md`). Live in prod (1,000-product seed): OpenSearch on and database (`SHOPWARE_ES_ENABLED=0`) gave identical id lists on all 5 surfaces. |
| R4 stale index never shows excluded products | **met** | `StaleIndexTest` R4 cases (deleted, inactive, invisible, out of stock with the exclusion) green with OpenSearch on in all full runs. |
| R5 changes appear with the listing | **met** | `StaleIndexTest` R5 cases (new product, price, category, property) green with OpenSearch on. |
| R6 failures | **partially met**: refusing OpenSearch met; hanging OpenSearch not met | See [R6 details](#r6-details). **Stopped, throw = 1:** cart, off-canvas, confirm, product page and Store API cart placement all **200**. The placement marker was absent (0 items) and Store API `products: []`. 5 `elasticsearch.CRITICAL` "cURL error 7 … Couldn't connect" for 5 requests: one failed call per request. **Stopped, throw = 0:** all 5 **200** with the **same 8 products in the same order** as with OpenSearch healthy and as with `SHOPWARE_ES_ENABLED=0`; again 5 critical entries for 5 requests. **Paused, both throw modes:** cart, product page and Store API placement **504 after 300.1 s** (Apache `Timeout 300`); a 20 s pause made the cart take 19.8 s and then answer 200 with 8 products. |
| R7 no candidate SQL with OpenSearch | **met** | T7 (`docs/performance.md`): 0 on cart and product page, control 10 / 1. Again here on 1,000 products: 0 / 0 on, 10 / 1 off (R2 row). |
| R8 performance | **met** (T7) | `docs/performance.md` FEAT-0009: +65.7 to +79.1 ms on 50,000 products. Not re-measured in T8. One informational run here (dev, profiler, N = 2): `cart-ruleBased` +77.2 ms with OpenSearch on. |
| R9 nothing changes without OpenSearch | **met** | Full unit (498) and integration suites (308; default and random order, baselines required) green with OpenSearch off, incl. `RuleBasedTypeTest`, `PriceRuleScopeTest`, `FirstReleaseSetupsTest`, `AlsoBoughtTest`, `BoxBaselineTest`. R28 part: T7, all 18 FEAT-0001 cases pass on 10,000 products (`docs/performance.md`). |
| R10 caching, box settings, statistics, Store API unchanged | **met** (with OpenSearch on) | All caching, box-settings, statistics and Store API suites, the guide check (20/20) and `BoxBaselineTest` (baselines required) green with OpenSearch on (default order without `PriceRuleScopeTest`; random order with only `PriceRuleScopeTest` failing). Live in prod with the HTTP cache on and OpenSearch healthy: the product page with the fixed element is served from the HTTP cache (12 to 15 ms vs 80 to 200 ms rendered). After a setup change it was still a hit until core's delayed invalidation ran (`cache:clear:delayed`, `shopware.cache.invalidation.delay_enabled: true`, core's default), then re-rendered (82 ms). That's core's behaviour, unchanged. **Not as today:** an OpenSearch outage with throw = 1 puts an empty element into the HTTP cache (R6 details, item a). The suite-level gap (`PriceRuleScopeTest`) is under "Open issues". |
| R11 extensions and docs | **met**, with doc corrections | Example plugin installed: `ExamplePlacement*Test` and the example surface of `SurfacesTest` green with OpenSearch on and off; `ExamplePluginTest` (unit) green. The docs name the changed event behaviour (`docs/extending.md`, `docs/compatibility.md`, CHANGELOG 0.6.0) and the measured results (README, `docs/performance.md`). Statements that this run refutes are listed under "Doc corrections needed". |

## R6 details

Setup:
- `tests/perf/seed-catalogue.php seed --products=1000 --orders=5000` (binlog-free): 1,300 product rows, 5,000 orders, 4,830 pairs; `es:index --no-queue` gave 1,381 documents, `openSearch.complete: true`.
- Placements `cart`, `offcanvasCart`, `checkout` set to `MNPERF ruleBased` (same category + price ±50 %); the perf product's layout set to the fixed rule-based layout.
- `APP_ENV=prod`, HTTP cache **on** (`SHOPWARE_HTTP_CACHE_ENABLED=1` from `.env`), FPM restarted.
- Requests (curl from inside the container): the logged-in perf customer with 10 cart products for cart, off-canvas and confirm; a guest for the product page; a Store API login with the same 10 products for `GET /store-api/mn-recommendations/placement/cart`.
- Product ids were read from the rule-based items of the placement (`data-mn-recommendation-setup/-placement/-type/-product`, as `SurfacesTest::items()`).

| Pass | cart | off-canvas | confirm | product page | Store API placement |
|---|---|---|---|---|---|
| Healthy, throw = 1 | 200, 8 | 200, 8 | 200, 8 | 200, 8 | 200, 8 |
| Stopped, throw = 1 | 200, no marker, 0.20 s | 200, no marker, 0.17 s | 200, no marker, 0.26 s | 200, no marker | 200, `products: []`, 0.14 s |
| Restarted (no invalidation) | 200, 8 | – | – | **cached, still empty** (see a) | 200, 8 |
| Paused (300 s), throw = 1 | **504 after 300.1 s** | – | – | **504 after 300.1 s** | **504 after 300.1 s** |
| Paused 20 s during the request, throw = 1 | 200, 8, 19.8 s | – | – | – | 200, 8, 0.18 s (after the pause) |
| Healthy, throw = 0 | 200, 8 | 200, 8 | 200, 8 | 200, 8 | 200, 8 |
| Stopped, throw = 0 | 200, 8 (= healthy) | 200, 8 (=) | 200, 8 (=) | 200, 8 (=) | 200, 8 (=) |
| Paused 20 s, throw = 0 | 200, 8, 19.8 s | – | – | – | 200, 8 |
| Paused (300 s), throw = 0 | **504 after 300.1 s** | – | – | – | – |
| `SHOPWARE_ES_ENABLED=0` (database) | 200, 8 (=) | 200, 8 (=) | 200, 8 (=) | 200, 8 (=) | 200, 8 (=) |

"(=)": the same ids in the same order as the healthy OpenSearch run (compared programmatically; all 5 surfaces equal in all three comparisons).

**Logs.** For each stopped pass, `var/log/elasticsearch_prod-2026-11-26.log` has exactly one `elasticsearch.CRITICAL` "cURL error 7: Failed to connect to 127.0.0.1 port 9200" per request (5 for 5 requests). The plugin's "Rule-based recommendations: the candidate search through OpenSearch failed …" warning appears in `var/log/dev.log` (integration runs, dev). It **never appears in prod**: Shopware's default prod monolog config (`main`: `fingers_crossed`, `action_level: error` → `nested`: `rotating_file`, `level: error`) discards warnings.

**(a) HTTP cache during an outage (T6 review item): the empty element is cached.** Checked on the product's SEO URL directly (the `Age` header of `/detail/<id>` belongs to the cached 301, not the page), throw = 1, prod, HTTP cache on:

| Step | Status, time to first byte | `Age` | rule-based items |
|---|---|---|---|
| healthy, 1st / 2nd request | 200, 7 ms / 8 ms | 8 / 10 | 8 / 8 |
| OpenSearch stopped, `cache:clear:http`, 1st request (rendered) | 200, 113 ms | 0 | **0** |
| 2nd request | 200, 9 ms | 2 | 0 |
| OpenSearch started again (cluster green), 1st / 2nd request | 200, 7 ms / 9 ms | 7 / 10 | **0 / 0** |
| after `cache:clear:delayed` | 200, 5 ms | 11 | **0** |
| after `cache:clear:http` | 200, 197 ms | 0 | 8 |

A page rendered during an OpenSearch outage keeps the empty rule-based element after OpenSearch is back, until its cache entry is invalidated (a change to the product, setup, assignment or placement, then core's delayed invalidation, or a cache clear) or expires (`shopware.http.cache.default_ttl`, 7,200 s by default). Nothing invalidates it when OpenSearch recovers, because no data changed. Cart, off-canvas, confirm and the Store API placement aren't HTTP-cached; they recovered with the next request. With throw = 0 the fallback renders the products, so nothing empty is cached.

**(b) Paused OpenSearch: "at most one failed OpenSearch call / one timeout per request" is refuted for a hang.**
- Core builds its OpenSearch client (`Shopware\Elasticsearch\Framework\ClientFactory::createHttpClient()`) without a Guzzle `timeout` or `connect_timeout`. `elasticsearch.search.timeout: 5s` is the query timeout sent to OpenSearch, which a frozen node never evaluates.
- A paused container accepts the TCP connection (the socket is in tier-app's network namespace) and never answers. The first candidate search waits indefinitely, no exception is thrown, so neither core's fallback nor the plugin's breaker runs.
- The request ended only when Apache's `Timeout 300` answered **504 after 300.1 s**, in both throw modes. The FPM workers kept waiting until OpenSearch was unpaused.
- PHP's `max_execution_time` (300 in FPM) doesn't cut this short on Linux: time spent waiting on a socket isn't counted.
- A 20 s pause added 19.8 s to the cart request, which then completed normally with 8 products. So the request waits for the hang to end, then continues.
- **The "one failed call per request" part holds for a refusing or failing OpenSearch:** 5 critical entries for 5 requests in both throw modes, so the breaker stops the remaining up to 9 searches.
- For a hanging OpenSearch the bound is the web server's or proxy's timeout, not a single OpenSearch timeout. On the cart, checkout and Store API placement pages the plugin's search is the only OpenSearch call core makes, so the 504 comes from the rule-based search. The plugin can't set the timeout: the client is core's service and `ClientFactory` offers no timeout option. Core's own listings and search would hang the same way.

## Not verified

- R8 wasn't re-measured (T7's numbers stand; T8 only ran a dev-mode N = 2 profile).
- The CI job `integration-opensearch` wasn't run (no remote). As committed it runs the full integration suite with OpenSearch and would fail on `PriceRuleScopeTest` (see "Open issues").
- Whether `tests/Integration/Storefront/CachedPageTest` proves HTTP caching in tier-app's dev kernel (T5 follow-up) wasn't examined. Instead, HTTP caching with OpenSearch on was checked live in prod (R10 row).
- The paused-OpenSearch pass didn't cover off-canvas and confirm (same code path as cart).
- Raw evidence files weren't kept (see the top).

## Open issues

1. **`PriceRuleScopeTest` fails with OpenSearch on (2 tests), and its open breaker fails 14 `RuleBasedTypeTest` cases in default order.** The fix is test-only. Options:
   - run `PriceRuleScopeTest`'s searches on the database path (core's search switched off, as `OpenSearchTestCase::withCoreSearchOff()` does), since it pins the database path of ADR-0009;
   - reset services (`services_resetter`) in its `tearDown()`;
   - preferably also in `IntegrationTestCase::tearDown()`, so a breaker can never leak between test classes.
   This needs a fix task on T1's test files. Until then the CI job `integration-opensearch` would be red.
2. **Hanging OpenSearch → 504** (R6 details, b). This is a product decision: either accept and document it (core's client has no timeout; a hang blocks the page until the web server's timeout), or a follow-up (for example a plugin-side wall-clock guard, which architecture question 9 ruled out as a setting).
3. **Cached empty element after an outage** (R6 details, a): document it (see below). Optionally a follow-up: don't let a page with an emptied rule-based element be cached (for example by marking the response uncacheable when the breaker opened without fallback).

## Shop state at the end

- `switch.sh off` → `status` "state: off" (saved originals, switch block, config file and container all absent).
- `.env.local` SHA-256 `e3b0c442…b855` (empty file), the same as before the slot; `switch.sh off` restored it byte for byte three times.
- `APP_ENV=dev` and `SHOPWARE_HTTP_CACHE_ENABLED=1` (both from the unchanged `.env`, SHA-256 `cca89525…6e24`). `var/cache/prod_*` and the compiled containers deleted, `cache:clear`, FPM restarted, storefront 200.
- Example plugin uninstalled, directory removed, `plugin:refresh`. MnRecommendations 0.6.0 active.
- Test data:
  - perf seed removed (`seed-catalogue.php remove`: 0 products, 0 orders, state file gone);
  - placement settings back to the one original row (`autoRecentlyViewed`);
  - no products, layouts or customers from the suites or the outage checks left;
  - the remaining `MN-REC-CI-*` products and the CI customer (created 2026-11-23) are the reusable fixtures of `tests/ci/seed.php`, which has no remove mode.
  - Scratch files in the container's `/tmp` deleted.
- Free disk (container root): **41,236 MB** (41,813 MB at the start; `var/log/dev.log` alone is 620 MB). Binary logs: 908,382,308 → 925,879,136 bytes (+17 MB: suites, measurement and request writes; the seed and remove wrote none).
- Lock `/tmp/mn-shop-lock` released.
