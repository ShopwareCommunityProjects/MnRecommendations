# Early 50,000-product run (FEAT-0009 T3): rough R8, R7 profile, parity census

Measured on 2026-11-26, 16:13 to 16:47 (CET), in one locked slot of the test shop. This is the early check LRN-0013 asks for; the final R8/R7/R9 numbers come from T7 (N = 30 in 3 alternating rounds).

## Gate decision: go on to T4 and T5

- **R8 (rough): met.** With OpenSearch on, every case is within +100 ms. The deltas are +68.5 to +79.2 ms on the cart path and +17.2 / +18.8 ms on the product page, in two runs. No case is close enough to the limit to need T3b (`_msearch` batching). With OpenSearch off, the same catalogue misses R8 on every cart-path case (+207 to +242 ms): the move to OpenSearch is what keeps 50,000 products within the limit.
- **R7: met.** With OpenSearch on, `candidateQueries` = 0 for `cart-ruleBased` (10 products) and `pdp-ruleBased-fixed`. Control with OpenSearch off: 10 and 1.
- **Parity census: no difference at all.** 4,200 single-source comparisons and 20 carts. Class (a) 0, class (b) 0, class (c) 0. Ties were in 3,971 of the compared lists, and the cut-off fell inside a tie in 1,531 of them. Nothing to investigate for (c).
- **T3b is not needed. No fix task on T1's files is needed either.**

For owner question 1 (already accepted: exact parity where the sort keys differ, plus the three documented exceptions): on this catalogue none of the three exceptions occurred. The seed can't produce two of them, though (see "What the census couldn't show"), so the exceptions stay documented, and T4 pins them with its own data.

## Test shop

- dockware `tier-app`, Shopware 6.7.16, PHP 8.2 (PHP-FPM, OPcache 128 MB), MySQL 8.0 (`binlog_format=ROW`). Docker VM: Colima with 2 CPUs and 8 GB. The VM's memory went from 4 to 8 GB on 2026-11-26 (owner question 7); the CPU count stayed at 2.
- OpenSearch 2.19.4 (`mn-opensearch`, `tests/opensearch/compose.yml`): single node, 1 GB heap, 2 GB container limit, 1 shard and 0 replicas. It runs in tier-app's network namespace. Switched with `switch.sh on --no-refresh` (prod-like refresh) and `SHOPWARE_ES_THROW_EXCEPTION=1`.
- Plugin 0.6.0 with T1 (68198ce) and T2 (d045587), synced into the shop at the start of the slot. The shop's copy still had T1's pre-review state, without the logger argument.
- 584 rules. The logged-in perf customer with the 10 measurement cart products has 226 rule ids in their context, the guest 5 (the rule-heavy case of LRN-0009).

## Seed, disk and binary log

`seed-catalogue.php seed --products=50000 --orders=50000` with the binlog-free default (`sql_log_bin = 0`). OpenSearch was off during the seed. Afterwards `switch.sh on --no-refresh` ran `es:index --no-queue`.

| | Before seed | After seed | After `switch.sh on` (index built) | End of slot (OpenSearch off, seed kept) |
|---|---:|---:|---:|---:|
| Free disk (MySQL data directory) | 44,071 MB | 44,087 MB | 43,804 MB | 43,997 MB |
| Binary logs (`SHOW BINARY LOGS`) | 329,668,508 B | 329,741,932 B | 333,635,629 B | 343,886,184 B |

- The seed took 270 s. It wrote 65,000 product rows (50,000 base products; 5,000 of them are parents with 3 variants each), 50,000 orders, 185,075 line items and 26,132 co-purchase pairs.
- **The binary log grew by 73 kB during the seed.** That's other processes; the seed itself wrote none. Free disk didn't drop: InnoDB reused the pages freed by the cancelled 100,000-product seed (`/var/lib/mysql` was 3.2 GB before and after). So the real per-product disk need on a fresh shop couldn't be measured here. The seed's planning estimate (6.1 GB for 50,000/50,000) stays unverified, but it is conservative.
- During the slot the binary log grew by about 14 MB. Those were the measurement's own writes (sessions, carts, placement switches through the DAL), which `measure.php` doesn't keep out of the binary log.
- **The index:** `es:index --no-queue` took 12.8 s, and the whole `switch.sh on` 22.5 s. The result was 60,181 documents (= the indexable product rows; `seed-catalogue.php status`: `openSearch.complete: true`, 60,000 perf documents for 60,000 rows). The store size was 68.1 MB (571,028 Lucene documents with the nested ones). `mn-opensearch` used 1.34 GB of its 2 GB. `switch.sh off` removes the index along with the container.
- **The 50,000 seed stays in the shop for T7.** 41 to 44 GB of disk are free, so no disk is needed back.

## R8, rough (prod mode)

`APP_ENV=prod` and `SHOPWARE_HTTP_CACHE_ENABLED=0` were appended to `.env.local` and removed again before `switch.sh off`. After each switch: `var/cache/prod_*` deleted, `cache:clear`, and the PHP-FPM master restarted (`kill -USR2`). The OPcache was checked from a PHP-FPM request before and after every run: never full, no out-of-memory restarts, at most 93.6 MB used of 128 MB. N = 10 × 1 round per state, after 2 warm-up requests. Median time to the first byte in ms. The logged-in customer has 10 products in the cart; the setup is `MNPERF ruleBased` (same category + price ±50 %).

### OpenSearch on

| Case | Run 1: without | with | delta | Run 2: without | with | delta | R8 (≤ +100) |
|---|---:|---:|---:|---:|---:|---:|---|
| `cart-ruleBased` | 149.4 | 226.7 | **+77.3** | 146.4 | 217.4 | **+71.0** | pass |
| `offcanvas-ruleBased` | 124.3 | 199.8 | **+75.4** | 121.2 | 191.4 | **+70.3** | pass |
| `confirm-ruleBased` | 213.9 | 288.0 | **+74.1** | 210.7 | 281.7 | **+70.9** | pass |
| `pdp-ruleBased-fixed` | 69.7 | 86.8 | +17.2 | 59.3 | 78.1 | +18.8 | pass |
| `api-cart-placement` | 92.0 | 164.5 | **+72.5** | 92.5 | 161.0 | **+68.5** | pass |
| `cart-alsoBought-fallback` (informational) | 144.8 | 224.0 | +79.2 | 144.4 | 219.7 | +75.3 | (pass) |

Every response was checked by the harness: the marker present "with" and absent "without", and 8 products rendered.

### OpenSearch off, same 50,000 catalogue (informational)

| Case | Without | With | Delta | R8 |
|---|---:|---:|---:|---|
| `cart-ruleBased` | 149.3 | 366.7 | +217.4 | fail |
| `offcanvas-ruleBased` | 122.7 | 329.9 | +207.2 | fail |
| `confirm-ruleBased` | 213.2 | 423.6 | +210.4 | fail |
| `pdp-ruleBased-fixed` | 65.0 | 92.0 | +27.0 | pass |
| `api-cart-placement` | 92.9 | 300.3 | +207.4 | fail |
| `cart-alsoBought-fallback` | 144.8 | 387.2 | +242.4 | fail |

### Baselines ("without")

| Request | OpenSearch on, run 1 / run 2 | OpenSearch off (50,000) | 10,000, MySQL (`docs/performance.md`) |
|---|---:|---:|---:|
| product page (`pdp-ruleBased-fixed`) | 69.7 / 59.3 | 65.0 | 62.0 (FEAT-0008 run 1), 79.0 (T15b) |
| cart, 10 products (`cart-ruleBased`) | 149.4 / 146.4 | 149.3 | 146.5 (FEAT-0008 run 1), 161.1 (T15b) |
| off-canvas, 10 products | 124.3 / 121.2 | 122.7 | 133.3 (T15b) |
| confirm, 10 products | 213.9 / 210.7 | 213.2 | 225.0 (T15b) |
| Store API cart placement | 92.0 / 92.5 | 92.9 | 93.1 (FEAT-0008 run 1) |

- The "without" baselines with OpenSearch on and off are within 10 % of each other. The product page varies most (59 to 70 ms over three runs of N = 10).
- They also match the 10,000-product runs. The pages without the placement don't get slower with the catalogue size or with OpenSearch. One exception: core's own listing and search would differ with OpenSearch, but none of these pages runs them.
- **The deltas with OpenSearch on 50,000 products (+68.5 to +79.2 ms) are about the same as on 10,000 products with MySQL** (+77.7 to +80.4 ms; `docs/performance.md`). The remaining cost is the 10 sequential candidate searches, loading the source products, the display load and rendering 8 boxes. How much of it is OpenSearch time per search wasn't measured separately. The census's 9.0 ms median (below) is a whole single-source `getCandidates()` call in a CLI process, including the source load, so it can't be multiplied by 10 to give the page's delta.
- The margin is about 20 ms. T7's N = 30 run decides; T3b stays on hold.

## R7 profile (`APP_ENV=dev`, `--profile`, N = 2 × 1 round)

| Case | OpenSearch | Queries without → with | Plugin queries (SQL ms) | `candidateQueries` without → with |
|---|---|---|---|---|
| `cart-ruleBased` | on | 114 → 185 | 10 (2.9 ms) | 0 → **0** |
| `pdp-ruleBased-fixed` | on | 105 → 121 | 10 (2.6 ms) | 0 → **0** |
| `cart-ruleBased` | off (control) | 114 → 195 | 20 (258.6 ms) | 0 → **10** |
| `pdp-ruleBased-fixed` | off (control) | 105 → 122 | 11 (15.1 ms) | 0 → **1** |

With OpenSearch on, the plugin's remaining 10 queries in the cart case are what question 2 keeps on MySQL: the source load, the option queries, `PriceRuleIds` and the display load. Their SQL time dropped from 258.6 ms to 2.9 ms.

## Parity census

`tests/perf/parity-census.php`, in-process, after the R8 runs with OpenSearch still on (`--sources=500 --carts=20`; 607.8 s). After the review, the final script (with the controls below) ran again in a second slot (16:55 to 17:10, OpenSearch switched on again, same seed; 616.9 s). It gave exactly the same counts in every column of the table, with 0 control failures.

**How it compares:** for every source and every config, `RuleBasedType::getCandidates()` runs twice with the same request, setup and shopper context:
- once as the shop runs it;
- once inside core's switch turned off (`ElasticsearchHelper::setEnabled(false)`, restored exactly). This is today's MySQL path, the reference (LRN-0007).

`services_resetter->reset()` runs before every call (a fresh request), and the limit is the pipeline's (24).

**Sources:** 500 perf products spread over the catalogue, 100 of them variants.

**Configs:** setup entities built in memory, never written. Nothing in the shop's data changed.
- `perf` (the seeded setup);
- one per rule type: `sameCategory`, `sameManufacturer`, `sharedProperty` (the size group), `priceRange` ±20 %, `cheaperOnly`, `moreExpensiveOnly`, `sameTag`;
- `and` (category + manufacturer + price ±50 %);
- `andAll` (the same + `sharedProperty`).

**Contexts:** the logged-in customer with 10 cart products (226 rule ids) for every config, and a guest for `perf`.

**Carts:** 20 carts of 10 sources (customer, `perf`), interleaved.

### Results

| Case (context/config) | Compared | Equal | (a) | (b) | (c) | Not searched ¹ | Lists with a tie ² | Cut-off inside a tie ³ | Lists with a variant group ⁴ |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| customer/perf | 500 | 500 | 0 | 0 | 0 | 0 | 498 | 265 | 0 |
| customer/sameCategory | 500 | 500 | 0 | 0 | 0 | 0 | 500 | 128 | 0 |
| customer/sameManufacturer | 500 | 500 | 0 | 0 | 0 | 0 | 456 | 145 | 100 |
| customer/sharedProperty | 100 | 100 | 0 | 0 | 0 | 400 | 100 | 100 | 100 |
| customer/priceRange (±20 %) | 500 | 500 | 0 | 0 | 0 | 0 | 364 | 54 | 0 |
| customer/cheaperOnly | 500 | 500 ⁵ | 0 | 0 | 0 | 0 | 497 | 88 | 0 |
| customer/moreExpensiveOnly | 500 | 500 | 0 | 0 | 0 | 0 | 470 | 35 | 0 |
| customer/sameTag | 0 | – | – | – | – | 500 | – | – | – |
| customer/and | 500 | 500 | 0 | 0 | 0 | 0 | 488 | 367 | 100 |
| customer/andAll | 100 | 100 | 0 | 0 | 0 | 400 | 100 | 84 | 100 |
| guest/perf | 500 | 500 | 0 | 0 | 0 | 0 | 498 | 265 | 0 |
| **Total** | **4,200** | **4,200** | **0** | **0** | **0** | 1,300 | 3,971 | 1,531 | 400 |
| customer/perf, carts of 10 | 20 | 20 | – | – | – | – | – | – | – |

1. The rule has no value for the source, so the type runs no search: the perf products have no tags, and only variants have size options.
2. Two adjacent display groups with equal sales, in the reference list.
3. A full list (24) whose last two groups have equal sales.
4. A group with more than one product row (a parent's 3 variants), where the representative is a choice.
5. Includes 3 sources with no cheaper product (both lists empty).

**Class counts for owner question 1:** (a) sales tie between groups: **0**; (b) variant-group representative: **0**; (c) other: **0**. There are no examples, because there was no difference. Nothing needed investigating for (c).

**Why the ties came out equal:** both engines break sales ties by product number.
- The perf numbers (`MNPERF-P-nnnnn`, variants `MNPERF-P-nnnnn.v`) sort the same as lowercase bytes in OpenSearch and in MySQL's `utf8mb4_unicode_ci`.
- For a variant group, OpenSearch's key is min(own, parent number) = the parent number. MySQL's key is MIN(variant number) = parent number + `.0`. Both give the same order against the other groups.
- In all 400 lists with a variant group, MySQL's (formally undefined) choice of the representative was the same variant as OpenSearch's top hit.

**Controls (LRN-0043), final script.** They apply to every pair: single sources, carts, and the per-source lists that explain a cart.
- **Engine.** Served searches are counted through core's `ElasticsearchEntitySearcherSearchedEvent` for the candidate title. Candidate SQL is counted through a wrapper around the DBAL driver connection: statements starting with `-- mn-recommendations::rule-based::candidates::`, the title comment the DAL writes. A searched source must give exactly 1 served search and 0 candidate SQL "on", and 0 served and exactly 1 candidate SQL "off" (carts: 10 each). A source without a search ("not searched") must give 0 of both on both sides, and no products.
- **Cut-off proof.** A class (a) whose cut-off falls inside a tie only counts as (a) if every group just one engine has at the cut-off appears in the other engine's result with the limit raised to 48. Otherwise it is (c).

**Each check was broken once** (final script, `--sources=20 --carts=2` unless stated, second slot):

| Run | Expected | Result |
|---|---|---|
| no break | everything equal, no control failure | 168 equal, 52 not searched, 2 carts equal, 0 control failures |
| `--break` (the last id of every "on" list replaced by the best-selling perf product not in it) | (c) | 168 of 168 pairs (c), both carts (c), 0 control failures |
| `--break-engine` ("on" side also on the database) | engine controls fail | 340 control failures ("on served 0, expected 1", "on SQL 1, expected 0"), exit 1 |
| `--break --break-engine --sources=1` (makes the carts differ, so the per-source explain path runs) | per-source controls fail | 60 control failures, 40 of them in the cart's per-source lists, exit 1 |
| `--break-cutoff=in` (last id of a full list ending in a tie replaced by a same-sales group from the database's limit-48 result) | (a), proven | 34 of 34 broken pairs (a) "proven with limit 48" |
| `--break-cutoff=out` (replaced by a same-sales perf product outside that result) | (c) | 65 of 65 broken pairs (c) |

The `--break` file of the first slot (`mn-t3-census-break.json`) came from the fixed script before the coverage columns and these controls existed, so it has no coverage fields. The runs above replace it.

The first version of the classifier had a bug: arrow functions captured the caches by value, so every product counted as its own group with an unknown sales value. The first `--break` run exposed it. The bug only affected how differences are classified, not the equality check, which compares the id lists directly. A first full run with that version also came out 4,200 equal. The table above comes from the fixed script, and the second slot confirmed it with the final one.

**Timing (in-process, informational):** the median of one whole `getCandidates()` call with one source was 9.0 ms on OpenSearch vs. 27.2 ms on MySQL, over 5,520 calls each. That includes the source load (`SourceProductLoader`, on MySQL in both cases); the OpenSearch request alone wasn't timed.

### What the census couldn't show (seed limits)

- **Variant sales.** In the perf seed the sales are on the parent row. Every variant has `sales = 0`, and the parent has no display group. So variant groups always tie at 0 and sit at the end of a list. The following can't happen on this data:
  - Q1 exception (a): equally selling variant products ordered by the best seller's number vs. the parent's number;
  - Q1 exception (c) with a best seller among the variants: OpenSearch's top hit vs. MySQL's choice.

  T4's named tie cases need their own data with variant sales.
- **Q1 exception (b), punctuation and non-ASCII numbers:** the perf numbers are uniform, so it can't occur.
- **`sameTag`:** the perf products have no tags, so no search ran. The rule builds the same `EqualsAny` filter type as `sameManufacturer` (on `tagIds`, a keyword field in the index). T4 covers it with tagged test products.
- **The price rule with more than 100 rules:** covered. The customer context has 226 rule ids, and the `PriceRuleIds` narrowing ran on both paths. The locked-rules case (no narrowing) wasn't run; T1 documents it as known non-parity.

## End of slot

- `switch.sh off`, then `status`: `state: off`. `.env.local` is back to its previous empty content (SHA-256 `e3b0c442…b855`, as before the slot), and `config/packages/zz_mn_opensearch_test.yaml` and `mn-opensearch` are gone.
- `APP_ENV=dev` (`bin/console about`), PHP-FPM master restarted, storefront 200, OPcache not full.
- The 50,000 seed stays for T7, and the lock was released.
- Second slot (16:55 to 17:10, the census re-runs after the review): `switch.sh on --no-refresh` (60,181 documents, complete), then `switch.sh off` and `status` `state: off`. `.env.local` has the same SHA-256 as before, `APP_ENV=dev`, PHP-FPM master restarted, storefront 200, lock released.
- The census leaves nothing behind: in-memory setups, unpersisted contexts, and its carts deleted by token.

## Raw results

These are in the shop container's `/tmp` (not part of the repository; T7 produces the files for `docs/performance.md`):
- `mn-t3-prod-off.json`, `mn-t3-prod-on.json`, `mn-t3-prod-on-2.json` (R8);
- `mn-t3-r7-off.json`, `mn-t3-r7-on.json` (R7);
- census, first slot: `mn-t3-census.json` (fixed script with coverage, before the review controls) and `mn-t3-census-break.json` (fixed script before coverage and the review controls; superseded);
- census, second slot (final script): `mn-t3-census-final.json` (500 sources, 20 carts), `mn-t3-censusx.json` (no break), `mn-t3-censusx--break.json`, `mn-t3-censusx--break-engine.json`, `mn-t3-census-break-engine-cart.json`, `mn-t3-censusx--break-cutoff-in.json`, `mn-t3-censusx--break-cutoff-out.json`.

They were produced by `measure.php` and `parity-census.php` in the state of this task.
