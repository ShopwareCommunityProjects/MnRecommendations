# Tasks: Rule-based recommendations through OpenSearch (FEAT-0009)

Target version: 0.6.0. Test shop: dockware `tier-app` (Shopware 6.7.16, `APP_ENV=dev`), plugin in `custom/plugins/MnRecommendations`. Commands: CLAUDE.md. Design: [architecture.md](architecture.md).

**Before /build (owner).** These open questions in architecture.md must be answered first:
- Question 7, test environment. Until then, only T1 and the file-writing part of T2 can run.
- Question 1, R3 parity for ties. Blocks T4.
- Question 3, the meaning of "offline". Blocks T4.

**Before the amendment wave (T10 to T13, added 2026-11-27).** The owner answers or accepts Open questions 15 to 19 in architecture.md. T10 and T11 can start with the proposed answers; the log level (Q15) only changes T12's wording.

**Shop slot (LRN-0003).** Several tasks may write code at the same time. In `tier-app`, though, only one task at a time holds `/tmp/mn-shop-lock` for:
- integration runs;
- `tests/opensearch/switch.sh on|off`;
- seeding;
- perf runs;
- `es:index`.

Every slot with OpenSearch on ends with `switch.sh off` and `switch.sh status` showing "off". A lock is removed only by the task holding it.

After a service change, delete `var/cache/*/Shopware_Core_Kernel*Container.php*` (LRN-0016; the brace form doesn't expand in dockware's `sh`). The switch script does this too.

**Test rules.**
- One test per AC and real risk, on one layer (LRN-0027). Each AC noun gets its own case (LRN-0014).
- Every check can fail: positive controls, and break the input once before calling it done (LRN-0043).
- Parity expectations come from the reference path (`withCoreSearchOff()`), never from a copy (LRN-0007).
- Exclusion cases use a variant as the source (LRN-0004).
- Price cases use a logged-in customer with group prices and a full cart in the rule-heavy shop (LRN-0009).
- Suites own their data and clean up, including `reindex()`, in nested `finally`.

| ID | Title | Depends on | Requirements | Status |
|---|---|---|---|---|
| T1 | Candidate search through core's OpenSearch switch, failure handling, version 0.6.0 | – | R1, R2, R6, R7, R9 (code) | done |
| T2 | OpenSearch test environment, binlog-free seeding, harness and test base, CI leg | – (live part: owner question 7) | R7, R8 (tooling); R1–R5 (test base) | done |
| T3 | Early 50,000-product run: rough R8, R7 profile, parity census (gate) | T1, T2 | R3, R7, R8 (early) | done |
| T3b | *Contingent:* batched `_msearch` candidate search | T3 (gate) | R8 | not needed (T3 gate passed) |
| T4 | Parity and stale-index integration tests | T1, T2, T3; owner questions 1 and 3 | R3, R4, R5 | done |
| T5 | Surfaces and core switch integration tests | T1, T2, T3 | R1, R2 | done |
| T7 | Final performance: R8 on 50,000 with OpenSearch, R9 on 10,000 without, R7 profile | T4, T5 (and T3b if run) | R7, R8, R9 | done |
| T6 | Docs, changelog, compatibility | T7 | R11 (and the doc parts of R1, R2, R5, R6, R8) | done |
| T8 | Acceptance: suites OpenSearch on/off, example plugin, outage check, env-level switch, verification | T6, T7 | all ACs, mainly R2, R6, R9, R10, R11 | escalated 2026-11-27 (draft `verification.md`, uncommitted); completed by T13 |
| T9 | *Withdrawn:* plugin-side time limit for OpenSearch searches | – | – | withdrawn (owner, 2026-11-27: follow Shopware's default, document) |
| T10 | Responses with an outage-emptied placement aren't stored in the HTTP cache | – | R6, R10 | done |
| T11 | Test isolation (`PriceRuleScopeTest`, per-test reset) and outage check script | – | R6, R9, R10 (tests and tooling) | todo |
| T12 | Doc corrections after acceptance | T10 | R6, R10, R11 (docs) | todo |
| T13 | Re-acceptance: suites with OpenSearch on and off, R6 stopped (both throw modes, cache check) and paused (recorded), verification | T10, T11, T12 | all ACs, mainly R6, R9, R10, R11 | todo |

**Graph (waves):**
- **Wave 1:** T1 and T2 write code in parallel. They own no files in common. T2's live checks need owner question 7 answered and the slot.
- **Wave 2:** T3 has the shop to itself, with the 50,000 seed and OpenSearch on. This is the early measurement LRN-0013 asks for.
  - **Gate:** if an R8 case is over +100 ms (rough), or the census finds an unexplained set difference (class c), T3 stops and reports. The orchestrator then adds T3b, or a fix task on T1's files, before Wave 3. Open question 12 proposes doing this without another planning round.
- **Wave 3:** T4 and T5 write tests in parallel (different files). Their shop runs take the slot one at a time. T4 also waits for owner questions 1 and 3.
  - Neither task owns `src/`. A defect they find becomes a fix task on T1's files (T1b), done before T7.
- **Wave 4:** T7 has the shop to itself.
- **Wave 5:** T6 (docs need T7's numbers).
- **Wave 6:** T8 has the shop to itself. It stopped with findings (2026-11-27), and the plan was amended with T10 to T13 (T9 withdrawn).
- **Wave 7 (amendment):** T10 and T11 write code in parallel; they own no file in common. Their shop runs take the slot one at a time (T10's `OutageCacheTest` needs the switch `on`). A defect one finds in the other's file goes back to that file's task.
- **Wave 8:** T12 writes the docs. They need T10's final behaviour (LRN-0044). T12 can run while T11 still uses the slot.
- **Wave 9:** T13 has the shop to itself.

**Cross-task conventions** (LRN-0012). Each has one owner and one verifier:

| Convention | Owner | Used by | Verified by |
|---|---|---|---|
| Criteria title `mn-recommendations::rule-based::candidates`: unchanged value, exposed as `RuleBasedType::CANDIDATES_TITLE` | T1 | T2 (recorder, harness profile), T3, T7 | T5 (asserts the recorder's filter equals the constant) |
| Env flag `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1` (fail instead of skip) | T2 | T4, T5, T8, CI leg | T8 (a run with OpenSearch off and the flag fails; without the flag it skips) |
| `tests/opensearch/switch.sh on [--throw=0\|1] [--no-refresh] \| off \| status` | T2 | T3, T4, T5, T7, T8 | T8 (`off` restores `.env.local` and the config file byte for byte) |
| Harness profile field `candidateQueries` (number of SQL queries with the criteria title) | T2 | T3, T7 | T7 (control: 10 with OpenSearch off) |
| `OpenSearchTestCase` helpers: `requireOpenSearch()`, `refreshIndex()`, `withCoreSearchOff()`, `withIndexFrozen()`, `reindex()`, the search recorder | T2 | T4, T5 | T4 and T5 (positive controls) |
| `_noStore` on outage-emptied responses (`ResponseCacheGuard`) | T10 | T12 (extending.md "HTTP cache", README) | T13 (live prod cache check) |
| Trait `tests/Integration/CoreOpenSearchSwitch.php` (core's search off for a callable) | T11 | `OpenSearchTestCase`, `PriceRuleScopeTest` | T11 (both suites green with OpenSearch on) |
| `tests/opensearch/outage-check.sh <healthy\|stopped\|paused\|database> --out <host dir>` and its JSON fields (`surface`, `status`, `seconds`, `timedOut`, `productIds`, `cacheControl`, `age`) | T11 | T13 | T13 |

## T1: Candidate search through core's OpenSearch switch, failure handling, version 0.6.0
- Goal: rule-based candidate searches run through core's OpenSearch searcher whenever core's `allowSearch()` allows it, and stay byte-identical on MySQL otherwise. OpenSearch failures follow core's fallback, or empty the placement, with at most one failed call per request.
- Owns files:
  - `src/Type/RuleBased/CandidateSearch.php` (new)
  - `src/Type/RuleBased/CandidateSearchUnavailable.php` (new)
  - `src/Type/RuleBased/OpenSearchUsage.php` (new; `?ElasticsearchHelper`, breaker state, `kernel.reset`)
  - `src/Type/RuleBased/RuleBasedType.php`
  - `src/Resources/config/services/rule-based.php`
  - `composer.json`: `require-dev` and `suggest` for `shopware/elasticsearch ~6.7.14`, version 0.6.0
  - `examples/MnRecommendationsExample/composer.json` (constraint `^0.5 || ^0.6`, LRN-0026)
  - `tests/Unit/Type/RuleBased/CandidateSearchTest.php` (new)
  - `tests/Unit/Type/RuleBased/RuleBasedTypeTest.php`
  - `tests/Unit/Type/RuleBased/RuleConfigTest.php` (constructor)
  - `tests/Integration/Type/RuleBased/PriceRuleScopeTest.php` (only if the moved narrowing needs it)
- Depends on: –
- Requirements: R1, R2, R6, R7, R9 (code)
- Done when:
  - `RuleBasedType::search()` delegates to `CandidateSearch`. `criteria()` is unchanged apart from using `CANDIDATES_TITLE`.
  - `PriceRuleIds` narrowing applies on both paths, restored in `finally`, with the locked-rules case unchanged.
  - The final load and `ProductFilter` are untouched (I1).
  - `CandidateSearchTest` covers each of these as its own case:
    - (a) OpenSearch allowed: the criteria passed to the repository carry `STATE_ELASTICSEARCH_AWARE`;
    - (b) not allowed: the criteria equal `RuleBasedType::criteria()` output, no state (I2);
    - (c) the repository throws in OpenSearch mode: `CandidateSearchUnavailable`, and a second search in the same request doesn't call the repository;
    - (d) the result has no `loaded-by-elastic` state in OpenSearch mode: the next search runs without the state (fallback);
    - (e) the repository throws on the MySQL path: the exception propagates;
    - (f) `OpenSearchUsage` with a `null` helper never allows;
    - (g) `reset()` closes the breaker.
  - `RuleBasedTypeTest` has a case where the second of three sources fails: `Candidates::empty()`.
  - Each new case was seen failing once, with its precondition removed (LRN-0043).
  - Unit suite and PHPStan level 8 are green.
  - With OpenSearch off (today's tier-app), in the slot: `RuleBasedTypeTest`, `PriceRuleScopeTest`, `AlsoBoughtTest`, `FirstReleaseSetupsTest` and `BoxBaselineTest` (baselines required) are green.
  - The example plugin's constraint includes 0.6.

## T2: OpenSearch test environment, binlog-free seeding, harness and test base, CI leg
- Goal: every later task can switch tier-app to OpenSearch and back safely, seed 50,000 products without filling the disk, count candidate SQL queries per page, and write OpenSearch integration tests that skip or fail loudly.
- Owns files:
  - `tests/opensearch/compose.yml` (new): `mn-opensearch`, OpenSearch 2.x single node, security off, heap 1 GB, network shared with tier-app, no published port
  - `tests/opensearch/switch.sh` (new)
  - `tests/opensearch/README.md` (new): owner prerequisites, disk and memory needs, lock usage, the `es:reindex` gotcha (no index cleanup before the alias exists)
  - `tests/perf/seed-catalogue.php`:
    - `--no-binlog` (`SET SESSION sql_log_bin = 0`, default on when permitted, a warning otherwise) for `seed`, `remove` and the co-purchase rebuild;
    - a free-disk check with an estimate per product count;
    - `status` reports OpenSearch document count vs. product rows when OpenSearch is on
  - `tests/perf/measure.php`: `--profile` adds `candidateQueries`; the JSON records `SHOPWARE_ES_ENABLED`, the throw mode, the OpenSearch version and CPU count
  - `tests/perf/README.md`
  - `tests/Integration/OpenSearch/OpenSearchTestCase.php` (new)
  - `tests/Integration/OpenSearch/CandidateSearchRecorder.php` (new; listener on `ElasticsearchEntitySearcherSearchedEvent` filtered by the criteria title)
  - `.github/workflows/tests.yml`: a new job `integration-opensearch`, 6.7.16 with an OpenSearch service, `SHOPWARE_ES_*` env, `es:index --no-queue` after the seed, `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`
  - `CLAUDE.md`: command rows "OpenSearch switch" and "Seeding without binlog"; the integration row mentions the flag
- Depends on: – for the files. The live checks need owner question 7: disk freed, Docker resources, container approved, lock clarified.
- Requirements: R7, R8 (tooling); R1–R5 (test base)
- Done when:
  - In the slot, `switch.sh on` brings up `mn-opensearch`, switches tier-app, `es:index --no-queue` finishes, and `status` shows the alias and a document count.
  - `switch.sh off` restores `.env.local` and removes the config file. A `diff` against the copies saved before `on` is empty. `status` shows "off". The storefront answers 200.
  - An interrupted `on` (killed after writing `.env.local`) is restored by the `trap`, or by `off`.
  - A 1,000-product `seed` and `remove` with `--no-binlog` add less than 50 MB of binary logs (`SHOW BINARY LOGS` before/after). The disk check refuses a 50,000 seed when the estimate exceeds free space (tested with a forced low threshold).
  - `measure.php pages --only=cart-ruleBased --n=2 --rounds=1 --profile` with OpenSearch off reports `candidateQueries` = 10 for "with" and 0 for "without".
  - `OpenSearchTestCase::requireOpenSearch()` skips without OpenSearch, and fails with the flag set. Both were seen once.
  - PHPStan is green with the new test files.
  - The CI job is syntactically valid (`actionlint`, if available; otherwise reviewed) and marked "written, not run" in CLAUDE.md.

## T3: Early 50,000-product run: rough R8, R7 profile, parity census (gate)
- Goal: before any further test is written, know whether the OpenSearch path meets R8 on 50,000 products, sends no candidate SQL, and how often (and why) its candidates differ from MySQL's.
- Owns files:
  - `tests/perf/parity-census.php` (new): in-process. For about 500 sources (perf products, variants among them) and the setups `MNPERF ruleBased` plus temporary configs (one per rule type and an AND config, created and deleted by the script), it compares `RuleBasedType::getCandidates()` with OpenSearch on and inside core's search switched off. Each difference is classified as (a) sales tie between groups, (b) variant-group representative, or (c) other. Output is JSON plus a summary.
  - `specs/rule-based-opensearch/perf-early.md` (new; results and the gate decision)
- Depends on: T1, T2 (and owner question 7)
- Requirements: R3, R7, R8 (early check, LRN-0013)
- Done when:
  - The 50,000 / 50,000 seed is in (with `--no-binlog`). Free disk and binlog size are recorded before and after.
  - `es:index` is complete (document count = visible product rows).
  - Rough R8, prod mode, HTTP cache off, OPcache not full, N = 10 × 1 round: `cart-ruleBased`, `offcanvas-ruleBased`, `confirm-ruleBased`, `pdp-ruleBased-fixed`, `api-cart-placement`, plus `cart-alsoBought-fallback`. Deltas and baselines are recorded, the same cases also with OpenSearch off on 50,000 (informational).
  - R7 profile (dev): `candidateQueries` = 0 with OpenSearch on and 10 with it off, for `cart-ruleBased`. On `pdp-ruleBased-fixed`: 0 and 1.
  - The census has run. The counts per class (a), (b), (c) and examples of each are in `perf-early.md`. Any (c) is investigated to a cause.
  - Gate decision written: go on to T4/T5, or T3b / a fix task, with the numbers. The owner is given the class counts for question 1.
  - `switch.sh off`. The 50,000 seed stays for T7 unless the owner needs the disk (state it).

## T3b: Contingent: batched `_msearch` candidate search
- Goal (only if T3's gate fails on R8): run all source searches of one `getCandidates()` call as one OpenSearch `_msearch` request, with the same results as core's searcher.
- Owns files:
  - `src/Type/RuleBased/CandidateSearch.php`
  - `src/Type/RuleBased/RuleBasedType.php`
  - `src/Type/RuleBased/OpenSearchBatchSearch.php` (new)
  - `src/Resources/config/services/rule-based.php`
  - `tests/Unit/Type/RuleBased/CandidateSearchTest.php`
  - `tests/Integration/OpenSearch/BatchParityTest.php` (new)
- Depends on: T3
- Requirements: R8 (R3, R6 kept)
- Done when:
  - One parity case per copied branch of `ElasticsearchEntitySearcher::createSearch()`/`convertSearch()` against core's searcher (filters, sorting, collapse, size, an empty result, failure with and without throw), expected values from core's searcher (LRN-0007).
  - T3's rough R8 cases are re-measured within +100 ms.
  - The changed event behaviour (core's searcher events not dispatched) is handed to T6.

## T4: Parity and stale-index integration tests
- Goal: prove R3 (same products and order as MySQL, per rule, combination, interleaving, exclusion and limit), R4 (never recommended with a stale index) and R5 (changes appear together with the listing).
- Owns files:
  - `tests/Integration/OpenSearch/RuleBasedParityTest.php` (new)
  - `tests/Integration/OpenSearch/StaleIndexTest.php` (new)
  - `tests/ci/seed/opensearch.php` (new, only if shared seed data is needed; prefixed variables, `isset()` + `assert()`)
- Depends on: T1, T2, T3; owner questions 1 and 3
- Requirements: R3, R4, R5
- Done when:
  - `RuleBasedParityTest` runs `RecommendationService::recommend()` (element) and `recommendForPlacement('cart', …)` once with OpenSearch on and once inside `withCoreSearchOff()`, with equal product id lists in order. Cases:
    - same category including a subcategory;
    - manufacturer;
    - shared property (property, and variant option);
    - price range ±% with a customer-group price on the source;
    - cheaper only;
    - more expensive only;
    - a candidate priced exactly at the bound;
    - more than 100 matching rules with the price rule behind position 100;
    - tag;
    - AND of all five;
    - a cart with 3 sources (interleaving);
    - each exclusion: source variant family, current product variant family, in cart, out of stock;
    - max products.
  - The tie classes of question 1 are their own named cases with the agreed expectation.
  - Every case has the recorder control: ≥ 1 OpenSearch-served search "on", 0 "off". Test data gives distinct `sales` except in tie cases.
  - `StaleIndexTest`, R4: one case each for deleted (or the meaning chosen in question 3), inactive, invisible in the sales channel, and out of stock with the exclusion. Each case shows that the frozen index still returns the product (recorder result contains the id), and that the recommendation doesn't.
  - `StaleIndexTest`, R5: one case each for a new product, price, category and property. Before `reindex()`, core's `ProductListingRoute` for the category and the recommendations both lack the change; afterwards, both show it.
  - Every case was seen failing once with its precondition broken (for example `withCoreSearchOff()` removed from the control, the freeze removed).
  - Both suites are green with the switch `on`, in default and random order. They skip with OpenSearch off and fail with the flag.
  - Cleanup leaves no products, no customers and no index documents (checked with `es` doc count before and after).

## T5: Surfaces and core switch integration tests
- Goal: prove every listed surface gets its rule-based candidates from OpenSearch (R1), and that core's switch alone decides (R2).
- Owns files:
  - `tests/Integration/OpenSearch/SurfacesTest.php` (new)
- Depends on: T1, T2, T3
- Requirements: R1, R2
- Done when:
  - One data-provider case per surface:
    - fixed setup (CMS element on a product page);
    - assigned setup;
    - assigned tabs;
    - cart;
    - off-canvas cart;
    - checkout confirm;
    - the example placement (skips without the example plugin);
    - also-bought fallback (product without co-purchase pairs);
    - Store API setup route;
    - Store API placement route (`cart`);
    - Store API assigned route.
  - Each case: products present, and the recorder counts ≥ 1 OpenSearch-served candidate search. Under `withCoreSearchOff()` the same case counts 0 and returns the same products (R2 at kernel level).
  - One assertion that the recorder's title filter equals `RuleBasedType::CANDIDATES_TITLE`.
  - The R1 noun "above the footer" is handled as decided in question 5 (expected: dropped; noted in the test docblock).
  - Green with the switch `on` and the example plugin installed. Skips without it.
  - Each case was seen failing once (the recorder control).

## T7: Final performance: R8 on 50,000 with OpenSearch, R9 on 10,000 without, R7 profile
- Goal: the measured verdicts for R7, R8 and R9, on the final code.
- Owns files:
  - `docs/performance.md` (new section "FEAT-0009", method, results, test-shop facts incl. CPUs, memory, OpenSearch version and heap)
  - `tests/perf/measure.php` and `tests/perf/README.md` (only fixes found while measuring; no parallel task owns them in Wave 4)
- Depends on: T4, T5 (and T3b if it ran)
- Requirements: R7, R8, R9
- Done when:
  - **R8**, 50,000 / 50,000 with OpenSearch on (`switch.sh on --no-refresh`), prod mode, HTTP cache off, OPcache checked and FPM restarted (LRN-0009), logged-in customer with 10 cart products in the rule-heavy shop. N = 30 per state in 3 alternating rounds for:
    - `cart-ruleBased`;
    - `offcanvas-ruleBased`;
    - `confirm-ruleBased`;
    - `pdp-ruleBased-fixed`;
    - `api-cart-placement`.
    Each median delta is ≤ +100 ms (`tol` per question 6). Baselines are compared: OpenSearch on vs. off "without" on 50,000 within 10 %, and cart baseline vs. the 10,000 run in `docs/performance.md`.
  - Informational on 50,000: `cart-alsoBought-fallback`, `cart-ruleBased-categoryOnly`, and the R8 cases with OpenSearch off.
  - **R7**: `--profile` (dev) `candidateQueries` = 0 for cart (10 products) and product page with OpenSearch on. Control: 10 and 1 with OpenSearch off.
  - **R9**: the 10,000 seed with OpenSearch off. The FEAT-0001 cases of `docs/performance.md` are re-run, every case ≤ +100 ms, and no case more than 10 ms worse than the documented run unless the baseline drift explains it (stated).
  - Raw JSON files are named in `docs/performance.md` with the harness version that produced them (LRN-0029).
  - The seed is removed with `--no-binlog`, `switch.sh off`, and free disk is recorded.

## T6: Docs, changelog, compatibility
- Goal: users and extension developers know when OpenSearch is used, how fresh the results are, what extensions see, and the measured results (R11).
- Owns files:
  - `README.md`: when OpenSearch is used (core's switch, no setting), freshness follows the shop's index, the out-of-stock/offline guarantee, the tie differences decided in question 1, the measured result in one sentence with a link
  - `docs/extending.md`: the rule-based search section, the state, core's searcher events and their listeners, reduced rule ids
  - `docs/compatibility.md`: behaviour notes, verified on 6.7.16 per question 11, `shopware/elasticsearch` optional
  - `CHANGELOG.md` (`## 0.6.0`, **Rule-based recommendations through OpenSearch**, no new public API, upgrade note: nothing to configure, `es:index` not needed beyond the shop's own)
- Depends on: T7 (and T3b's event note if it ran)
- Requirements: R11 (and the doc parts of R1, R2, R5, R6, R8)
- Done when:
  - Every statement is checked against the code and T7's results (LRN-0044): the event names exist in core 6.7.16, the state name matches `Criteria::STATE_ELASTICSEARCH_AWARE`, and the numbers match `docs/performance.md`.
  - No merchant shop is named (LRN-0028).
  - German texts aren't needed (no snippets change).
  - `ExamplePluginTest` is still green (nothing public changed).

## T8: Acceptance: suites OpenSearch on/off, example plugin, outage check, env-level switch, verification
- Goal: every AC verified and recorded. The shop is left with OpenSearch off.
- Owns files:
  - `specs/rule-based-opensearch/verification.md` (new)
- Depends on: T6, T7
- Requirements: all ACs, mainly R2, R6, R9, R10, R11
- Done when:
  - Example plugin installed. With OpenSearch **off**, the unit suite, the full integration suite (default and random order, `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`), JS, PHPStan and the guide check are green, and the OpenSearch suites skip. One run with `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1` fails as expected.
  - With OpenSearch **on** (`switch.sh on`), the full integration suite is green, including caching, box settings, statistics, Store API, the guide check and the example plugin's tests (R10, R11).
  - **R6**: `mn-opensearch` stopped, and in a second pass paused.
    - With `--throw=1`: cart, off-canvas, checkout pages and the Store API cart placement answer 200, without the placement marker or with `products: []`, and the log shows core's critical entry.
    - With `--throw=0`: the same pages and the product page answer 200 with products equal to the OpenSearch-off run.
    - With OpenSearch paused, the request time is recorded (one timeout at most).
  - **R2 env-level**: `SHOPWARE_ES_ENABLED=0` with `mn-opensearch` running. The cart profile shows `candidateQueries` = 10. No plugin config key exists (`config.xml` diff).
  - Each AC row of architecture.md has its result and evidence in `verification.md`, including the active third-party plugins during the parity run (Risk 7).
  - `switch.sh off`, `status` "off", the lock released, free disk recorded.

## T9: Withdrawn: plugin-side time limit
The owner withdrew it on 2026-11-27, before work started. The plugin's searches follow Shopware's default client behaviour: a hanging OpenSearch blocks them until the web server's or proxy's timeout. T12 documents this. See architecture.md, Q9 and ADR candidate F.

## T10: Responses with an outage-emptied placement aren't stored in the HTTP cache
- Goal: when an OpenSearch failure empties a rule-based placement, the page or Store API response is marked with core's `_noStore`. It isn't cached, and the next request after recovery shows products (architecture section 7, ADR candidate G).
- Owns files:
  - `src/Type/RuleBased/ResponseCacheGuard.php` (new; `request_stack`, sets `PlatformRequest::ATTRIBUTE_NO_STORE` on the main and the current request)
  - `src/Type/RuleBased/RuleBasedType.php` (calls the guard in the `CandidateSearchUnavailable` catch; constructor; docblock)
  - `src/Resources/config/services/rule-based.php`
  - `tests/Unit/Type/RuleBased/RuleBasedTypeTest.php`
  - `tests/Unit/Type/RuleBased/RuleConfigTest.php` (constructor only)
  - `tests/Integration/OpenSearch/OutageCacheTest.php` (new; extends `OpenSearchTestCase`)
- Depends on: –
- Requirements: R6, R10
- Done when:
  - `RuleBasedTypeTest`:
    - the existing "second of three sources fails" case also asserts `_noStore` on the main and the current request;
    - a successful search sets nothing;
    - without a request (empty `RequestStack`) the empty result comes back without an error;
    - on the MySQL path an exception still propagates and nothing is marked.
  - `OutageCacheTest` runs with OpenSearch on and throw = 1. With throw = 0 it fails with the reason when `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1` is set, and skips otherwise. A listener on `ElasticsearchEntitySearcherSearchEvent` throws only for the title `RuleBasedType::CANDIDATES_TITLE`, so core's own searches are untouched. Cases:
    - storefront product page with a fixed rule-based element: during the failure `Cache-Control` contains `no-store` and there are no rule-based items for the element's marker. Healthy control on the same page: products, no `no-store`;
    - Store API product response with the element (the CMS response that carries element items): `no-store` during the failure. Healthy control: no `no-store`.
  - If the in-process request doesn't reach core's cache headers in tier-app's kernel (architecture Risk 12), the test asserts the request attribute instead and says so in its docblock; T13's live check then proves the header. Record which one applied in the learnings log.
  - Each case was seen failing once with the guard call removed (LRN-0043).
  - The unit suite and PHPStan are green.
  - In the slot:
    - with OpenSearch on: `OutageCacheTest` and the other OpenSearch suites are green in default and random order;
    - with OpenSearch off: `OutageCacheTest` skips, and `RuleBasedTypeTest`, `AlsoBoughtTest` and `CachedPageTest` (integration) are green.
  - `switch.sh off`, and `status` shows "off".

## T11: Test isolation and outage check script
- Goal: the full integration suite passes with OpenSearch on without one test class's breaker leaking into the next, `PriceRuleScopeTest` pins the database path it is about, and T8's manual R6 pass becomes a repeatable script that keeps its raw output (architecture section 8).
- Owns files:
  - `tests/Integration/IntegrationTestCase.php` (`setUp()` resets `services_resetter` after the sales-channel check)
  - `tests/Integration/CoreOpenSearchSwitch.php` (new trait: runs a callable with `ElasticsearchHelper::setEnabled(false)`, restored in `finally`; without `shopware/elasticsearch` it runs the callable directly)
  - `tests/Integration/OpenSearch/OpenSearchTestCase.php` (uses the trait for `withCoreSearchOff()` and `withIndexFrozen()`; behaviour unchanged)
  - `tests/Integration/Type/RuleBased/PriceRuleScopeTest.php` (its searches run under the trait; docblock: pins the database path of ADR-0009)
  - `tests/opensearch/outage-check.sh` (new, on the Docker host) and `tests/opensearch/outage-check.php` (new, inside the container: perf customer login, 10 cart products, the requests). It may reuse `tests/perf/measure.php`'s helpers read-only. If `measure.php` has to change, T11 owns that change; no other amendment task touches it.
  - `tests/opensearch/README.md` (the script)
- Depends on: –
- Requirements: R9, R10 (suites), R6 (tooling)
- Done when:
  - With OpenSearch on (throw = 1):
    - `PriceRuleScopeTest` is green, 4 of 4;
    - `phpunit --testsuite integration --filter 'PriceRuleScopeTest|RuleBasedTypeTest'` in default order (`PriceRuleScopeTest` first) is green.
  - Each break was seen failing once:
    - without the reset in `IntegrationTestCase::setUp()`, `RuleBasedTypeTest` returns `[]` after `PriceRuleScopeTest` again;
    - without the trait in `PriceRuleScopeTest`, its two cases fail with OpenSearch on.
  - The full integration suite is green with OpenSearch off (default and random order, baselines required) and with OpenSearch on (default order), so the per-test reset breaks nothing (architecture Risk 13). The OpenSearch suites are still green with the trait.
  - `outage-check.sh`:
    - refuses to run unless the caller holds the shop lock, `switch.sh status` shows "on" and the 1,000-product perf seed exists;
    - has the modes `healthy`, `stopped`, `paused` and `database` (`SHOPWARE_ES_ENABLED=0` appended for the pass and removed afterwards);
    - requests the cart, off-canvas cart and confirm page (logged-in perf customer, 10 products), the product page with the fixed rule-based layout (guest), and the Store API cart placement;
    - caps each request with curl `--max-time 30` and records a hang as `timedOut: true`, instead of waiting for the web server;
    - writes one JSON per pass to `--out <host dir>`, never only into the container's `/tmp`;
    - restarts or unpauses `mn-opensearch` from a `trap`, checked once with SIGTERM during a paused pass.
  - Run once against the current code: `stopped` reproduces T8's results, and `paused` shows `timedOut: true` on the cart.
  - The README describes the script, its preconditions and its output.

## T12: Doc corrections after acceptance
- Goal: the docs state what the code does on an OpenSearch failure, a hang and an outage (LRN-0044).
- Owns files:
  - `README.md` ("If OpenSearch fails"; Limitations if needed)
  - `CHANGELOG.md` (the `## 0.6.0` entry, amended; no new version, Open question 17)
  - `docs/compatibility.md` (behaviour section; `PlatformRequest::ATTRIBUTE_NO_STORE` in "Known dependencies on Shopware internals"; the hang as Shopware's client behaviour)
  - `docs/extending.md` ("OpenSearch and what extensions see": failures; "HTTP cache": outage-emptied responses carry `no-store`)
- Depends on: T10
- Requirements: R6, R10, R11 (docs)
- Done when:
  - No doc says "at most one timeout per request" or "at most once per request" for an unresponsive OpenSearch any more. Instead:
    - a failing or refusing OpenSearch costs one call per request (the breaker), then fallback or an empty placement as before;
    - a hanging OpenSearch blocks the request until the web server's or proxy's timeout, because Shopware's OpenSearch client sets no request timeout (`elasticsearch.search.timeout` is a query timeout the node evaluates). This also applies to the cart, off-canvas cart, checkout and the Store API placement routes, which made no OpenSearch call before 0.6.0;
    - this is Shopware's own behaviour for its listings and search too, and the extension adds no timeout.
  - "delivered normally" is replaced: "delivered without an error caused by the plugin" for a failing OpenSearch, with a reference to the hang behaviour.
  - The plugin's warning is described as not written by Shopware's default prod logging (it discards warnings), and Shopware's own `critical` entry is named, as decided in Open question 15.
  - Cache: a response with an outage-emptied rule-based placement isn't stored in the HTTP cache, and fallback results are cached normally (Q18). No "cached empty element" limitation remains.
  - Every statement is checked against T10's code (which requests get `_noStore`, and when) and against T8's measured hang behaviour. No merchant shop is named (LRN-0028).
  - `ExamplePluginTest` is still green.

## T13: Re-acceptance: suites with OpenSearch on and off, R6 stopped (both throw modes, cache check) and paused (recorded), verification
- Goal: every AC is verified on the amended code, with the raw evidence kept, `verification.md` completed (it takes over T8's draft), CLAUDE.md current, and the shop left with OpenSearch off.
- Owns files:
  - `specs/rule-based-opensearch/verification.md` (completes T8's draft: keeps T8's findings as history, adds the T13 results, and updates the verdict, the R6, R10 and R11 rows and "Open issues")
  - `specs/rule-based-opensearch/evidence/` (new: the JSON of `outage-check.sh`, the phpunit summaries, relevant log excerpts)
  - `CLAUDE.md` (test counts and dates in the Commands table; the container glob `var/cache/*/Shopware_Core_Kernel*Container.php*` in the sync row and in Conventions; a row for `outage-check.sh`)
- Depends on: T10, T11, T12
- Requirements: all ACs, mainly R6, R9, R10, R11
- Done when:
  - Synced (`src tests docs examples composer.json phpstan.neon.dist phpunit.xml.dist`), with the file list compared for leftovers. The compiled containers deleted with `var/cache/*/Shopware_Core_Kernel*Container.php*`, Twig deleted, `plugin:refresh`, `cache:clear`. The example plugin is installed.
  - **OpenSearch off:**
    - unit suite, PHPStan, JS, the full integration suite in default and random order (`MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`) and the guide check are green;
    - the OpenSearch suites skip;
    - one run with `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1` fails as expected.
  - **OpenSearch on** (`switch.sh on`, throw = 1, `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`): the full integration suite in default and random order is green. That includes `PriceRuleScopeTest`, `RuleBasedTypeTest`, `OutageCacheTest`, caching, box settings, statistics, Store API, the guide check and the example plugin's tests. The index document count is the same before and after.
  - **R6 end to end** with `outage-check.sh`. Setup: the 1,000-product perf seed (`--no-binlog`), prod, HTTP cache on, FPM restarted, and `cart`/`offcanvasCart`/`checkout` set to the perf rule-based setup.
    - Passes: `healthy`, `stopped` and `paused` with `--throw=1`; the same with `--throw=0`; then `database`.
    - **Stopped**, both throw modes: every surface answers 200. Throw = 1: no rule-based items, Store API `products: []`. Throw = 0: the same ids in the same order as the `database` pass. One core `critical` entry per request, so the breaker still stops the remaining searches.
    - **Paused**, both throw modes: the blocking is recorded as documented Shopware default behaviour, not as a failure. The requests hit the cap (`timedOut: true`), and after `docker unpause` a request completes normally.
  - **Cache check** (prod, HTTP cache on, throw = 1, `stopped`, product page by SEO URL), T8's table repeated:
    - during the outage the response has `no-store`, and a second request is rendered again (no `Age`, no hit);
    - after OpenSearch is back, the first request shows the products without any cache clear;
    - informational: with throw = 0 the fallback page is cached (an `Age` on the second request).
  - **R2/R7 quick check** (dev): `measure.php pages --only=cart-ruleBased,pdp-ruleBased-fixed --n=2 --rounds=1 --profile` gives `candidateQueries` 0 / 0 with OpenSearch on, and 10 / 1 with `SHOPWARE_ES_ENABLED=0`.
  - R8: T7's numbers stand (Open question 16).
  - Every doc statement T12 changed is checked against the observed behaviour.
  - `verification.md` has a result and an evidence path for every AC row, and the active plugins are listed again (Risk 7). R6 reads "met as amended": stopped as specified; hanging is Shopware's default behaviour, documented. No open issue from T8 remains unless the owner accepted it.
  - CLAUDE.md is updated as listed.
  - Cleanup: `switch.sh off`, `status` shows "off", the perf seed and the example plugin are removed, the `.env.local` hash equals the one before, free disk is recorded, and the lock is released.
