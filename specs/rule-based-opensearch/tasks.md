# Tasks: Rule-based recommendations through OpenSearch (FEAT-0009)

Target version: 0.6.0. Test shop: dockware `tier-app` (Shopware 6.7.16, `APP_ENV=dev`), plugin in `custom/plugins/MnRecommendations`. Commands: CLAUDE.md. Design: [architecture.md](architecture.md).

**Before /build (owner).** These open questions in architecture.md must be answered first:
- Question 7, test environment. Until then, only T1 and the file-writing part of T2 can run.
- Question 1, R3 parity for ties. Blocks T4.
- Question 3, the meaning of "offline". Blocks T4.

**Shop slot (LRN-0003).** Several tasks may write code at the same time. In `tier-app`, though, only one task at a time holds `/tmp/mn-shop-lock` for:
- integration runs;
- `tests/opensearch/switch.sh on|off`;
- seeding;
- perf runs;
- `es:index`.

Every slot with OpenSearch on ends with `switch.sh off` and `switch.sh status` showing "off". A lock is removed only by the task holding it.

After a service change, delete `var/cache/{dev,prod}_*/Shopware_Core_Kernel{Dev,Prod}Container.php*` (LRN-0016). The switch script does this too.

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
| T2 | OpenSearch test environment, binlog-free seeding, harness and test base, CI leg | – (live part: owner question 7) | R7, R8 (tooling); R1–R5 (test base) | todo |
| T3 | Early 50,000-product run: rough R8, R7 profile, parity census (gate) | T1, T2 | R3, R7, R8 (early) | todo |
| T3b | *Contingent:* batched `_msearch` candidate search | T3 (gate) | R8 | not planned unless T3 gate fails |
| T4 | Parity and stale-index integration tests | T1, T2, T3; owner questions 1 and 3 | R3, R4, R5 | todo |
| T5 | Surfaces and core switch integration tests | T1, T2, T3 | R1, R2 | todo |
| T7 | Final performance: R8 on 50,000 with OpenSearch, R9 on 10,000 without, R7 profile | T4, T5 (and T3b if run) | R7, R8, R9 | todo |
| T6 | Docs, changelog, compatibility | T7 | R11 (and the doc parts of R1, R2, R5, R6, R8) | todo |
| T8 | Acceptance: suites OpenSearch on/off, example plugin, outage check, env-level switch, verification | T6, T7 | all ACs, mainly R2, R6, R9, R10, R11 | todo |

**Graph (waves):**
- **Wave 1:** T1 and T2 write code in parallel. They own no files in common. T2's live checks need owner question 7 answered and the slot.
- **Wave 2:** T3 has the shop to itself, with the 50,000 seed and OpenSearch on. This is the early measurement LRN-0013 asks for.
  - **Gate:** if an R8 case is over +100 ms (rough), or the census finds an unexplained set difference (class c), T3 stops and reports. The orchestrator then adds T3b, or a fix task on T1's files, before Wave 3. Open question 12 proposes doing this without another planning round.
- **Wave 3:** T4 and T5 write tests in parallel (different files). Their shop runs take the slot one at a time. T4 also waits for owner questions 1 and 3.
  - Neither task owns `src/`. A defect they find becomes a fix task on T1's files (T1b), done before T7.
- **Wave 4:** T7 has the shop to itself.
- **Wave 5:** T6 (docs need T7's numbers).
- **Wave 6:** T8 has the shop to itself.

**Cross-task conventions** (LRN-0012). Each has one owner and one verifier:

| Convention | Owner | Used by | Verified by |
|---|---|---|---|
| Criteria title `mn-recommendations::rule-based::candidates`: unchanged value, exposed as `RuleBasedType::CANDIDATES_TITLE` | T1 | T2 (recorder, harness profile), T3, T7 | T5 (asserts the recorder's filter equals the constant) |
| Env flag `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1` (fail instead of skip) | T2 | T4, T5, T8, CI leg | T8 (a run with OpenSearch off and the flag fails; without the flag it skips) |
| `tests/opensearch/switch.sh on [--throw=0\|1] [--no-refresh] \| off \| status` | T2 | T3, T4, T5, T7, T8 | T8 (`off` restores `.env.local` and the config file byte for byte) |
| Harness profile field `candidateQueries` (number of SQL queries with the criteria title) | T2 | T3, T7 | T7 (control: 10 with OpenSearch off) |
| `OpenSearchTestCase` helpers: `requireOpenSearch()`, `refreshIndex()`, `withCoreSearchOff()`, `withIndexFrozen()`, `reindex()`, the search recorder | T2 | T4, T5 | T4 and T5 (positive controls) |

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
