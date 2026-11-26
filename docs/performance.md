# Performance (R28, R29; FEAT-0004 R22; FEAT-0008 R17; FEAT-0009 R7, R8, R9)

R28: a page with one recommendation placement may take at most 100 ms longer (median server time) than the same page without it, on a catalogue of at least 10,000 products and 50,000 orders. R29 adds the automatic recently-viewed block, which appears on most pages.

Measured on 2026-11-23 with `tests/perf/` (how to run it: [`tests/perf/README.md`](../tests/perf/README.md)): first in T15, then again after the cart-path fixes of T15b. FEAT-0002 (product box settings) was checked with a query count instead of a new full run: see [FEAT-0002](#feat-0002-product-box-settings) at the end. FEAT-0004 (recommendation statistics) was measured on 2026-11-24, the statistics read again on 2026-11-25 after the monthly totals (T10b): see [FEAT-0004](#feat-0004-recommendation-statistics-r22-and-the-statistics-read). FEAT-0008 (Store API) was measured on 2026-11-26: see [FEAT-0008](#feat-0008-store-api-r17). FEAT-0009 (rule-based candidate search through OpenSearch) was measured on 2026-11-26 on 50,000 products with OpenSearch and again on 10,000 products without it: see [FEAT-0009](#feat-0009-rule-based-recommendations-through-opensearch-r7-r8-r9).

## Result

All 18 cases meet R28 (`APP_ENV=prod`, after T15b):

| Area | R28 (≤ 100 ms) |
|---|---|
| Product page: element with `ruleBased`, `alsoBought` (with its `ruleBased` fallback), "assigned", variant page | **met**: +17 to +24 ms |
| Automatic recently-viewed block: page render (category and product page) | **met**: ±1 ms |
| Widget requests (`recentlyViewed`, 20 viewed products) | **met**: 42 ms per request, +22 ms over an empty widget request |
| Shopper without consent | **0 widget requests** (browser check) |
| Cart, off-canvas cart, confirm page with `alsoBought`, enough co-purchase data | **met**: +10 to +11 ms |
| Off-canvas cart with 1 product, `alsoBought` (with fallback) | **met**: +22 ms |
| Cart, off-canvas cart, confirm page with `ruleBased` and a `priceRange` rule, 10 products | **met**: +78 to +79 ms (T15: +476 to +486 ms, not met) |
| Cart with 10 products without co-purchase data, `alsoBought` (fallback for all 10) | **met**: +79 ms (T15: +504 ms, not met) |

T15 found two causes for the cart-path failures (profile below, under "Before T15b"). T15b fixed both without changing which products are recommended:

1. **`priceRange` with many active rules.** The `ruleBased` candidate search filters on `cheapestPrice`. The DAL expands that into a `COALESCE` over every rule id in the shopper's context (at most the first `dal.max_rule_prices` = 100). In the test shop, a logged-in customer with a filled cart matches more than 100 rules, so each search cost about 45 ms instead of 4 ms, once per cart product (up to 10). **Fix:** around the candidate search only, `RuleBasedType` narrows the context's rule ids to those core would use (the first `dal.max_rule_prices`, in the context's order) that also have product prices (`product_price`, loaded once per request), and restores them afterwards. The dropped ids only added terms that are always NULL, so the result is the same (integration test `PriceRuleScopeTest`). With locked context rules the search runs un-narrowed. Listeners of the product search events during that search see the reduced rule ids.
2. **10 × `AssignmentResolver::resolve()` in the `alsoBought` fallback.** Each call cost about 14 queries, most of them in Shopware's `CategoryBreadcrumbBuilder`. **Fix:** an internal `AssignmentResolver::resolveMany()`: the product assignments in one query, the categories of the products without own or parent assignments in one product search (with their main and all categories), Shopware's SEO-category choice made in PHP, and the category assignments in one query. Where that choice can't be made like core's (a product only in a product stream's category; a tie between categories of the same level and visibility), core's `getProductSeoCategory()` decides for that product. A parity test (`ResolveManyParityTest`) compares the choice with core's for ten product shapes (main category; several categories without one; a hidden category; a category outside the navigation; only outside; stream-only; inheriting variant; a tie; an inactive main category; an inactive deeper category) and `resolveMany()` with `resolve()`.

## Test shop

- dockware container, Shopware 6.7.16, PHP 8.2 (PHP-FPM, OPcache), MySQL 8.0.46 (InnoDB buffer pool 128 MB, `binlog_format=ROW`), 2 CPUs, 4 GB RAM. OpenSearch off (`SHOPWARE_ES_ENABLED=0`).
- The shop has 584 rules. 576 of them are "Tiered promotion …" rules left over from another extension's tests in this shared dev shop. That is far more than usual, and it drives cause 1: with fewer rules matching the shopper, the `ruleBased` cart cases cost less. One rule carries product prices.
- Test data from `tests/perf/seed-catalogue.php`:
  - 10,000 base products, every 10th with 3 variants (13,000 product rows), in 25 leaf categories;
  - 50,000 orders (42,517 of them in the last 90 days) with 185,073 line items;
  - 40,916 co-purchase pairs;
  - setups with 8 products each; `ruleBased` = same category + price ±50 %.
- Seeding took 93 s. Running it again creates nothing new (3 s, only the indexer).

## Method

- Per case, the same request without and with one placement. The only difference is the placement setting (`cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed`) or the product's layout (a copy of the default product layout vs. that copy plus the element).
- N = 30 measured requests per state, in 3 rounds of 10 with alternating order, each after 2 warm-up requests. Median of the time to the first byte, measured with curl inside the container.
- HTTP cache bypassed: `SHOPWARE_HTTP_CACHE_ENABLED=0` for the prod run; in dev the cache pool can't hit.
- Each response was checked: the placement's marker present "with" and absent "without". "Products" is the number of recommended products rendered.
- Sessions:
  - guest: product, category and widget requests;
  - logged-in customer with 10 products from 10 different categories in the cart: cart, off-canvas and confirm;
  - guest with 1 product in the cart: off-canvas, 1 product.
- Widget requests are compared with the same request without the consent cookie. The route then answers 204 after loading the placement setting and the setup. That baseline is the fixed cost of any storefront request; the storefront JS wouldn't send it at all.
- `alsoBought`: every seeded product has fewer than 24 co-purchase partners (at most 19, by construction: clusters of 20). With 1 source, the `ruleBased` fallback always runs, which is the slower path. With 10 popular cart products, the summed partners are enough and the fallback doesn't run (`cart-alsoBought`). `cart-alsoBought-fallback` uses 10 products without any pairs.

## Results: `APP_ENV=prod` (representative, after T15b)

Median server time in ms, N = 30 per state. "T15" is the delta measured before the T15b fixes.

| Case | What | Without | With | Delta | T15 | Products | R28 |
|---|---|---:|---:|---:|---:|---:|---|
| `pdp-ruleBased-fixed` | product page, element, fixed `ruleBased` | 79.0 | 96.2 | +17.2 | +22.0 | 8 | pass |
| `pdp-alsoBought-fixed` | product page, element, fixed `alsoBought` (co-purchase + `ruleBased` fallback) | 77.7 | 99.2 | +21.5 | +25.2 | 8 | pass |
| `pdp-assigned` | product page, element "assigned to this product" (category → `ruleBased`) | 77.6 | 101.1 | +23.5 | +24.4 | 8 | pass |
| `pdp-variant-alsoBought` | variant page, fixed `alsoBought` (parent as source; parent candidates) | 81.6 | 102.1 | +20.6 | +24.0 | 8 | pass |
| `pdp-recentlyViewed-element` | product page, element with `recentlyViewed` (placeholder only) | 78.1 | 78.9 | +0.8 | −0.4 | – | pass |
| `widget-pdp-recentlyViewed` | its widget request, consent, 20 viewed products | 20.2 ¹ | 42.2 | +21.9 | +15.0 | 8 | pass |
| `cart-alsoBought` | cart, 10 products, `alsoBought` | 161.3 | 172.2 | +10.9 | +8.6 | 8 | pass |
| `cart-alsoBought-fallback` | cart, 10 products without co-purchase pairs, `alsoBought` → fallback for all | 161.2 | 240.6 | **+79.4** | +503.5 | 8 | pass |
| `cart-ruleBased` | cart, 10 products, `ruleBased` (10 searches) | 161.1 | 239.8 | **+78.6** | +475.8 | 8 | pass |
| `cart-ruleBased-categoryOnly` | diagnostic: cart, 10 products, `ruleBased` without `priceRange` | 161.0 | 232.7 | +71.7 | +73.0 | 8 | pass |
| `offcanvas-alsoBought` | off-canvas cart, 10 products, `alsoBought` | 133.2 | 144.0 | +10.7 | +10.5 | 8 | pass |
| `offcanvas-ruleBased` | off-canvas cart, 10 products, `ruleBased` | 133.3 | 212.0 | **+78.7** | +478.1 | 8 | pass |
| `offcanvas-alsoBought-1` | off-canvas cart, 1 product (guest), `alsoBought` with fallback | 103.8 | 126.1 | +22.3 | +38.1 | 8 | pass |
| `confirm-alsoBought` | confirm page, 10 products, `alsoBought` | 225.0 | 235.4 | +10.4 | +9.4 | 8 | pass |
| `confirm-ruleBased` | confirm page, 10 products, `ruleBased` | 225.0 | 302.7 | **+77.7** | +485.5 | 8 | pass |
| `category-auto` | category page, automatic block off → on | 94.5 | 94.7 | +0.2 | −0.1 | – | pass |
| `pdp-auto` | product page without element, automatic block off → on | 78.5 | 77.3 | −1.2 | −0.5 | – | pass |
| `widget-auto` | widget request of the automatic block, consent, 20 viewed products | 20.1 ¹ | 42.0 | +21.9 | +15.8 | 8 | pass |

¹ Baseline: the same request without consent (204), which the storefront never sends. The added cost for a shopper with consent is the whole request, 42 ms. It is asynchronous, after the page.

- The four cart-path cases now cost about as much as the diagnostic case without `priceRange` (+72 ms): what remains is the 10 candidate searches, loading the source products and rendering 8 product boxes.
- Every request was slower in this run than in T15, with and without the placement (product page baseline 78 ms instead of 62 ms, cart 161 ms instead of 146 ms, widget "with" 42 ms instead of 32 ms), on the same data and the same 584 rules. The cause wasn't investigated; other containers were running on the same host. The widget deltas (+6 to +7 ms over T15) follow that drift: the widget requests run no code T15b changed. No case is more than 10 ms worse than in T15.

The automatic block adds nothing measurable to the page render: one placement-settings query, memoized per request and shared with the other placements, plus a placeholder `<div>`.

### Queries after T15b (`APP_ENV=dev`, profiler, N = 2)

| Case | Queries without → with (T15) | Plugin SQL ms (T15) |
|---|---|---:|
| `pdp-assigned` | 105 → 132 (105 → 131) | 5.3 (8.0) |
| `cart-ruleBased` | 114 → 195 (114 → 194) | 30.7 (418.2) |
| `offcanvas-ruleBased` | 79 → 160 (79 → 159) | 30.5 (414.4) |
| `confirm-ruleBased` | 113 → 194 (113 → 193) | 30.5 (414.5) |
| `cart-alsoBought-fallback` | 114 → 202 (114 → 296) | 29.0 (396.6) |
| `offcanvas-alsoBought-1` | 67 → 93 (67 → 97) | 5.7 (18.5) |

The `ruleBased` cases run the same queries as before plus one (the price rule ids, once per request); each candidate search is cheap again. The fallback case runs 94 fewer queries and now needs 7 more than `cart-ruleBased` (the batched assignment lookup). The rest is the same as in the `ruleBased` cases: 10 candidate searches, loading the 10 source products (for a same-category rule, `SourceProductLoader` still asks Shopware's `CategoryBreadcrumbBuilder` once per source, unchanged in T15b), and loading and rendering the recommended products. Batching that category lookup too would be the next step if this path ever needs to be faster.

## Results: `APP_ENV=prod` before T15b (T15)

Median server time in ms, N = 30 per state.

| Case | What | Without | With | Delta | Products | R28 |
|---|---|---:|---:|---:|---:|---|
| `pdp-ruleBased-fixed` | product page, element, fixed `ruleBased` | 62.7 | 84.7 | +22.0 | 8 | pass |
| `pdp-alsoBought-fixed` | product page, element, fixed `alsoBought` (co-purchase + `ruleBased` fallback) | 59.4 | 84.6 | +25.2 | 8 | pass |
| `pdp-assigned` | product page, element "assigned to this product" (category → `ruleBased`) | 59.2 | 83.6 | +24.4 | 8 | pass |
| `pdp-variant-alsoBought` | variant page, fixed `alsoBought` (parent as source; parent candidates) | 63.4 | 87.3 | +24.0 | 8 | pass |
| `pdp-recentlyViewed-element` | product page, element with `recentlyViewed` (placeholder only) | 60.4 | 59.9 | −0.4 | – | pass |
| `widget-pdp-recentlyViewed` | its widget request, consent, 20 viewed products | 17.3 ¹ | 32.3 | +15.0 | 8 | pass |
| `cart-alsoBought` | cart, 10 products, `alsoBought` | 146.2 | 154.8 | +8.6 | 8 | pass |
| `cart-alsoBought-fallback` | cart, 10 products without co-purchase pairs, `alsoBought` → fallback for all | 145.8 | 649.3 | **+503.5** | 8 | **FAIL** |
| `cart-ruleBased` | cart, 10 products, `ruleBased` (10 searches) | 145.3 | 621.1 | **+475.8** | 8 | **FAIL** |
| `cart-ruleBased-categoryOnly` | diagnostic: cart, 10 products, `ruleBased` without `priceRange` | 147.0 | 220.0 | +73.0 | 8 | pass |
| `offcanvas-alsoBought` | off-canvas cart, 10 products, `alsoBought` | 121.4 | 131.9 | +10.5 | 8 | pass |
| `offcanvas-ruleBased` | off-canvas cart, 10 products, `ruleBased` | 121.0 | 599.1 | **+478.1** | 8 | **FAIL** |
| `offcanvas-alsoBought-1` | off-canvas cart, 1 product (guest), `alsoBought` with fallback | 91.4 | 129.6 | +38.1 | 8 | pass |
| `confirm-alsoBought` | confirm page, 10 products, `alsoBought` | 215.6 | 225.0 | +9.4 | 8 | pass |
| `confirm-ruleBased` | confirm page, 10 products, `ruleBased` | 215.8 | 701.3 | **+485.5** | 8 | **FAIL** |
| `category-auto` | category page, automatic block off → on | 82.9 | 82.8 | −0.1 | – | pass |
| `pdp-auto` | product page without element, automatic block off → on | 61.8 | 61.2 | −0.5 | – | pass |
| `widget-auto` | widget request of the automatic block, consent, 20 viewed products | 18.6 ¹ | 34.4 | +15.8 | 8 | pass |

¹ Baseline: the same request without consent (204), which the storefront never sends. The added cost for a shopper with consent is the whole request, 32 to 34 ms. It is asynchronous, after the page.

## Results: `APP_ENV=dev` (debug, profiler; T15, before T15b)

Same cases, N = 30. Absolute times are about 1.4× to 5× higher (the debug container, the profiler collecting every request, and Twig debug). Deltas made of Twig and PHP work are inflated. Deltas made of SQL are not: `cart-ruleBased` is +476 ms in both modes. Use the dev numbers for queries, the prod numbers for time.

| Case | Without | With | Delta | Queries without → with | SQL ms without → with | Plugin SQL ms ² |
|---|---:|---:|---:|---|---|---:|
| `pdp-ruleBased-fixed` | 119.5 | 142.8 | +23.3 | 105 → 121 | 14.4 → 21.4 | 6.5 |
| `pdp-alsoBought-fixed` | 119.7 | 148.1 | +28.4 | 105 → 134 | 13.8 → 23.1 | 7.4 |
| `pdp-assigned` | 120.9 | 147.5 | +26.6 | 105 → 131 | 13.7 → 32.9 | 8.0 |
| `pdp-variant-alsoBought` | 124.7 | 151.7 | +27.0 | 113 → 142 | 14.8 → 23.7 | 7.4 |
| `pdp-recentlyViewed-element` | 121.1 | 121.7 | +0.6 | 105 → 105 | 13.5 → 12.9 | 0.1 |
| `widget-pdp-recentlyViewed` | 83.5 | 76.7 | −6.8 ³ | 35 → 59 | 6.3 → 8.3 | 1.5 |
| `cart-alsoBought` | 259.2 | 269.2 | +10.0 | 114 → 122 | 24.1 → 25.6 | 2.0 |
| `cart-alsoBought-fallback` | 261.7 | 777.9 | +516.2 | 114 → 296 | 23.4 → 436.9 | 396.6 |
| `cart-ruleBased` | 259.3 | 740.9 | +481.6 | 114 → 194 | 24.0 → 449.9 | 418.2 |
| `cart-ruleBased-categoryOnly` | 258.1 | 334.3 | +76.1 | 114 → 194 | 24.0 → 56.9 | 24.2 |
| `offcanvas-alsoBought` | 207.9 | 218.7 | +10.8 | 79 → 87 | 17.8 → 20.0 | 2.0 |
| `offcanvas-ruleBased` | 207.3 | 688.0 | +480.7 | 79 → 159 | 17.8 → 441.6 | 414.4 |
| `offcanvas-alsoBought-1` | 170.9 | 210.5 | +39.5 | 67 → 97 | 13.6 → 33.9 | 18.5 |
| `confirm-alsoBought` | 300.0 | 310.3 | +10.3 | 113 → 121 | 26.6 → 29.5 | 2.0 |
| `confirm-ruleBased` | 300.4 | 781.7 | +481.3 | 113 → 193 | 27.1 → 449.1 | 414.5 |
| `category-auto` | 144.2 | 142.8 | −1.4 | 108 → 108 | 26.7 → 26.5 | 0.1 |
| `pdp-auto` | 119.5 | 119.6 | +0.1 | 105 → 105 | 13.5 → 13.2 | 0.1 |
| `widget-auto` | 84.2 | 78.1 | −6.2 ³ | 36 → 60 | 5.5 → 8.5 | 1.5 |

² Queries on the plugin's tables or with a `mn-recommendations::` criteria title. Shopware queries the plugin causes (breadcrumb builder, product loading) aren't included. The total query difference shows them.

³ In dev the 204 baseline is slower than the full widget response. This is a dev-mode artefact: the profiler and debug toolbar handle the empty response differently. In prod the baseline is 15 ms faster, as expected.

### Profile of the failing cases (T15, before T15b)

**`ruleBased` in the cart (`cart-ruleBased`, same for off-canvas and confirm).** +80 queries. Ten of them are the per-source candidate searches (`mn-recommendations::rule-based::candidates`), 37 to 79 ms each, 418 ms in total. The same search costs 4.4 ms for a guest on the product page.

The context holds more than 100 rule ids; the SQL contains the cheapest-price accessor for the first 100 (`dal.max_rule_prices`; Shopware logs a warning about the rest), each evaluated 4 times per row (`COALESCE(... JSON_EXTRACT(cheapest_price_accessor, '$.rule<id>.currency<id>.gross') ...)` for the lower and the upper bound). Only 1 of the shop's 584 rules carries product prices. The product listing's price filter pays the same cost. The plugin multiplied it by the number of cart sources.

Without `priceRange` (`cart-ruleBased-categoryOnly`), the 10 searches take 24 ms of SQL and the case passes (+73 ms prod). The remaining time goes to the extra product data and rendering 8 product boxes.

**`alsoBought` fallback with 10 sources (`cart-alsoBought-fallback`).** +182 queries:

| Queries | What |
|---|---|
| 10 × 1 | `AssignmentResolver::resolve()`: product assignments (SQL) |
| 10 × 2 | `mn-recommendations::assignment::product-category` (product + main categories) |
| 10 × 10 | `CategoryBreadcrumbBuilder::getProductSeoCategory()`: `breadcrumb-builder::main-category` (search, read, prices) twice, and `breadcrumb-builder` (search, read) twice |
| 10 × 1 | category assignments (SQL) |
| 10 + 4 | the `ruleBased` fallback: 10 candidate searches (cause 1), the source products |
| rest | product loading |

On the product page the same path costs one `resolve()` (about 14 queries).

**Experiment: product-area rule ids for the candidate search.** (T15; T15b then implemented the narrowing with core's cut-off and the rules that have product prices.) In the test shop's copy only, `RuleBasedType::search()` temporarily set the context's rule ids to `SalesChannelContext::getRuleIdsByAreas([RuleAreas::PRODUCT_AREA])`. Reverted afterwards; not in the plugin. Prod, N = 20:

| Case | Without | With | Delta |
|---|---:|---:|---:|
| `cart-ruleBased` | 146.0 | 225.6 | +79.7 |
| `offcanvas-ruleBased` | 121.7 | 201.0 | +79.3 |
| `confirm-ruleBased` | 214.7 | 293.3 | +78.6 |
| `cart-alsoBought-fallback` | 148.7 | 279.3 | +130.5 (still fails: 10 × `resolve()`) |

The product page's `ruleBased` delta was unchanged (dev: +21.5 ms).

## Co-purchase indexer

`mn:recommendations:index-co-purchase --sales-channel-id=<storefront>` on 50,000 orders (42,517 counted, 185,073 line items) builds 40,916 pairs:

| Mode | Runs | Median | Each run |
|---|---|---:|---|
| prod | 3 | 3.57 s | 3.79 / 3.53 / 3.57 s |
| dev | 3 | 3.69 s | 3.83 / 3.54 / 3.69 s |

The times include booting the console (about 0.1 s, measured with `bin/console about`). The indexer runs daily as a scheduled task, never during a page request. Reading the pairs is one indexed query per page (`cart-alsoBought`: +8 queries, 2 ms SQL).

**No row locks.** During each run, a second connection updated an order, a line item and a product row every 20 ms (about 160 probes per run). It also read `performance_schema.data_locks`:

- `mn:recommendations:index-co-purchase`: slowest probe 2.7 to 5.3 ms, no record locks of the indexer's connection on `order`, `order_line_item`, `product` or `state_machine_state`, no errors.
- Control run (`measure.php indexer --control`): the same indexer started inside an already open transaction (REPEATABLE READ, so the switch to READ COMMITTED doesn't apply). About 100,000 shared record locks on `order`, 360,000 on `order_line_item` and 13,000 on `product`; the probe waited up to 2.2 s and hit a deadlock. So the probe detects locks, and the indexer must not run inside an open transaction (see `docs/extending.md`).

## Consent

Checked with a headless Chromium on the seeded category page and a product page, automatic block on, the guest list cookie holding 20 viewed products:

| Page | Consent cookie | Widget requests | Placeholder left | Products shown |
|---|---|---:|---:|---:|
| category | no | **0** | 0 | 0 |
| category | yes | 1 | 0 | 8 |
| product | no | **0** | 0 | 0 |
| product | yes | 1 | 0 | 8 |

Without consent the placeholder (`data-mn-requires-cookie="mn-recently-viewed"`) removes itself without a request (also covered by `tests/js/widget.test.mjs`).

## How representative this is

- **Prod numbers are the reference.** `APP_ENV=prod`, no debug, HTTP cache off, OPcache on. A production server with more CPUs, a larger InnoDB buffer pool and a faster disk will show smaller absolute times. SQL-bound deltas (the failing cases) shrink less than render-bound ones.
- **The rule count matters less since T15b.** Before T15b, the `ruleBased` cart cases scaled with the number of rules matching the shopper (here more than 100, of which the DAL uses the first 100 and logs a warning; most are "Tiered promotion …" leftovers from another extension's tests in this shared dev shop). Now the candidate search only carries the rules that have product prices. A shop where many matching rules carry product prices still pays for each of them, in the listing's price filter as well.
- **The HTTP cache was bypassed.** In production, product and category pages with the element are usually served from the HTTP cache. The measured deltas apply to cache misses. Cart, off-canvas, confirm and widget requests are never cached.
- **The data shape is synthetic.** Clusters of 20 products bought together and a Zipf-like popularity give realistic pair counts (about 6 partners per product). They also force the `alsoBought` fallback on every product page, the slower path. Real shops have products with more partners, where the fallback doesn't run.
- **Single shopper, sequential requests.** No concurrency; contention under load isn't measured.
- **The co-purchase build** (about 3.5 s for 42,500 orders) grows with the number of orders in 90 days and their basket size. It takes no row locks, so it doesn't block checkouts while it runs.

## FEAT-0002: product box settings

Checked on 2026-11-24 (Shopware 6.7.16, same test shop, normal integration test data, not the 10,000/50,000 catalogue).

**No full `tests/perf` run.** Box settings add no query and load no extra data: the placement's settings come from the placement-settings query every page already runs (one query per request, memoized), the element's settings from its slot config, and parts that are switched off are simply not rendered. So the FEAT-0001 numbers above still apply. This was proven with a query count instead.

**Query count** (`tests/Integration/CrossCutting/BoxSettingsQueryCountTest.php`, part of the integration suite). Each place is requested with its setting not customised (box settings `null`, the state after an update from 0.1.0) and with compact image, name and price, twice each, after a warm-up request; MySQL's session counter `Questions` counts every statement of the request. Product pages use a new product per request, so they never come from the HTTP cache.

| Place | Queries, not customised | Queries, compact | `APP_ENV` |
|---|---:|---:|---|
| Product page with the element (rendered into the page) | 85 | 85 | dev |
| Cart (`cart`) | 88 | 88 | dev |
| Off-canvas cart (`offcanvasCart`) | 57 | 57 | dev |
| Confirm page (`checkout`) | 92 | 92 | dev |
| Widget of the automatic block (`autoRecentlyViewed`) | 44 | 44 | dev |
| the same five in prod | 34 / 41 / 34 / 67 / 20 | 34 / 41 / 34 / 67 / 20 | prod |

**Timing** (informational; `MN_RECOMMENDATIONS_TIMING=1 APP_ENV=prod`, after `cache:clear`, no profiler; median of 20 requests per state, 4 recommended products, in-process requests). Three runs; the deltas are within the noise of the test shop (LRN-0009: 10 ms tolerance), with one cart outlier in the first run:

| Place | Not customised (ms) | Compact (ms) | Delta, runs 1 / 2 / 3 (ms) |
|---|---:|---:|---|
| Product page with the element | 28.4 | 28.1 | −4.6 / −0.3 / −0.9 |
| Widget of the automatic block | 16.5 | 16.0 | −0.8 / −0.5 / −0.0 |
| Cart | 117.1 | 121.4 | +12.5 / +4.3 / +2.6 |
| Off-canvas cart | 99.2 | 99.1 | +0.5 / −0.1 / +1.3 |
| Confirm page | 187.8 | 188.9 | −3.0 / +1.1 / +0.1 |

Times: run 2.

**R7 (compact geometry) was not measured with the final stylesheet** (owner decision: no visual measurement run). As an indication, the browser prototype of the compact constants measured before the storefront work (110 px minimum width, 12 px gutter; FEAT-0002 T3, German and English, every price shape of its test catalogue) gave:

| Theme | 1280 px: per row (automatic block, boxed element / full-width element / cart and confirm) | Highest box | 390 px: per row |
|---|---|---:|---:|
| Default theme | 9 / 10 / 6 | 238 px | 2 |
| Custom theme B | 9 / 10 / 6 | 236 px | 2 |
| Custom theme A (dark) | 9 / 10 / 6 (first prototype) | 276 px with a reference price (its own price typography) | 2 |

A theme whose own typography makes compact boxes taller is adjusted in that theme, not in this plugin. Both custom themes compile with the final stylesheet (`theme:compile` on a throwaway sales channel, 2026-11-24).

**When a full run is due again:** as soon as a change loads extra data per product box (another association, media, reviews, prices), adds a query per placement or per product, or changes the candidate searches, run `tests/perf` again and compare each case with the table above (same run, LRN-0009).

## FEAT-0004: recommendation statistics (R22) and the statistics read

R22: with *Count recommendation statistics* on, a page request takes at most 10 ms longer (median server time), under the R28 conditions above. Measured on 2026-11-24 (FEAT-0004 T10) in the same test shop, `APP_ENV=prod`, `SHOPWARE_HTTP_CACHE_ENABLED=0`, the perf seed (13,000 product rows, 50,000 orders), N = 30 per state in 3 alternating rounds of 10. The only difference between the states is the setting `MnRecommendations.config.trackingEnabled` of the perf sales channel (off → on); how the cases work: [`tests/perf/README.md`](../tests/perf/README.md#feat-0004-the-r22-cases-and-the-statistics-read).

### R22: met

| Case | What | Without | With | Delta | Runs 1 / 2 / 3 | R22 (≤ 10 ms) |
|---|---|---:|---:|---:|---|---|
| `pdp-tracking` | product page with the element (fixed `ruleBased`, 8 products): tracking mount and consent entry | 76.8 | 76.5 | −0.2 | −0.4 / −0.6 / −0.2 | pass |
| `order-tracking` | order placement, logged-in customer with 10 products, consent and a 10-entry origin cookie: 10 origin rows written per order | 324.4 | 327.9 | +3.5 | +5.8 / −5.8 / +3.5 | pass |
| `track-beacon` | informational: one beacon with 10 events (2 setups, 3 placements) | 15.6 ¹ | 17.0 | +1.3 | +1.9 / +2.1 / +1.3 | – |

Times: run 3 (representative, see "Baselines"). Every response was checked: the mount present "with" and absent "without"; every order redirected to the finish page with 10 product lines and 10 origin rows "with", 0 "without"; every beacon answered 204 and added its 3 clicks "with", none "without".

¹ With the setting off the route answers 204 without reading the body: the baseline is the fixed cost of a storefront request. The beacon is sent by the browser in the background (`sendBeacon`), after the page and never on the path of a click, so its 17 ms are no page time.

- The page pays nothing measurable: the mount is one hidden element, and the consent entry is one more entry in the cookie group.
- The order pays the attribution: one query to normalise the products to their families, one for the setups, one multi-row insert. Its delta is inside the noise of an order placement (run 2 was 5.8 ms faster *with*).

### Baselines

| Request (without) | Run 1 | Run 2 | Run 3 | T15b (2026-11-23) | T15 |
|---|---:|---:|---:|---:|---:|
| product page with the element (`pdp-ruleBased-fixed` "with" / `pdp-tracking` "without") | 125.0 / 127.6 | 125.1 / 128.8 | 76.2 / 76.8 | 96.2 | 84.7 |
| product page, base layout (`pdp-ruleBased-fixed`) | 107.1 | 105.9 | 59.5 | 79.0 | 62.7 |
| cart, 10 products (`cart-alsoBought`) | 196.2 | 196.9 | 144.9 | 161.3 | 146.2 |
| confirm page, 10 products (`confirm-alsoBought`) | 268.5 | 263.2 | 209.5 | 225.0 | 215.6 |
| widget request without consent (`widget-auto`, 204) | 47.5 | 47.5 | 16.5 | 20.1 | 18.6 |

All 18 FEAT-0001 cases ran in each run, before the FEAT-0004 cases; their deltas match the table above (run 3: +17 to +22 ms on product pages, +10 to +11 ms for `alsoBought` on cart, off-canvas and confirm, +76 to +83 ms for the `ruleBased` and fallback cart paths; all pass R28).

**Runs 1 and 2 were 30–37 % slower, with every request about 26 ms or more slower, including the 204 widget request. The cause: PHP-FPM's OPcache was full** (`opcache.memory_consumption` 128 MB, `cache_full: true`, 36 out-of-memory restarts since the container started). After `cache:clear` the new prod cache's files (compiled container, Twig templates) didn't fit and were compiled again on every request. `service php8.2-fpm reload` did *not* reset it in this container (the workers kept running); a graceful restart of the master (`kill -USR2 <php-fpm master pid>`) did. Run 3 ran with an empty OPcache (93 MB used afterwards, 3,638 scripts) and its baselines are within the drift band of T15 and faster than T15b. The unexplained drift of T15b ("every request was slower than in T15") was probably the same. The R22 deltas were within limits in all three runs: the full OPcache slowed both states alike.

**Before measuring, check that the OPcache isn't full** (`opcache_get_status(false)['cache_full']` from a PHP-FPM request), and restart the PHP-FPM master after switching `APP_ENV`.

### Statistics read after T10b: met (every filter ≤ 1 s)

Measured on 2026-11-25 (FEAT-0004 T10b), same shop, same seed (`seed-statistics`: 1,975,000 daily total rows, 100 setups × 10 placements × 5 sales channels × 395 days; 10,000 origins of 5,000 orders), `APP_ENV=prod`, `measure.php statistics --runs=5`: median of 5 calls after a first call, in-process, as in T10 below.

What changed (T10b):

- **Monthly totals.** The nightly task (`mn_recommendations.purge_statistics`) now also sums up the daily totals of every finished month of the retention window into `mn_recommendation_monthly_stat`, per month and sales channel, and writes a marker with the fingerprint of the daily rows used (row count and counter sums) into `mn_recommendation_monthly_rollup`. Every run compares all fingerprints and rebuilds only missing or changed months (idempotent). A month is rolled up from the second day after it ended on; the daily writer stamps events with the day they arrive, so after that no beacon can still add to it. Monthly rows and markers of months that aren't kept completely are purged with the daily totals.
- **The reader** reads both tables from one grouped read per month, setup, placement and page type: complete months from the monthly totals where a marker exists for the sales channel, everything else (the partial first and last month, the partially kept oldest month, months or sales channels not rolled up yet) from the daily totals. Periods of up to 92 days keep a series per day (one more read of the daily totals, grouped in primary-key order where possible); longer periods get a series per month (`series.granularity`, additive). The daily reads are one `UNION ALL` statement of small groupings per month (or, for the series split by placement, per day): MySQL groups many small parts much faster than one large grouping with the day or month in the key (0.22 s instead of 0.74 s for 90 days × 5,000 rows).
- **Orders and revenue** still come from the origins at read time (cancellations, R5). The query now starts from the origins in the period (new index `idx_ordered`, `STRAIGHT_JOIN`) instead of from every order of the shop (MySQL underestimated the orders per state): 7 days 1.3 ms instead of 25 ms, and its cost no longer grows with the shop's order count.
- New indexes: `idx_channel_day` on the daily totals (the rollup per sales channel), `idx_ordered` on the origins. `plugin:update` with the seed (2 M daily rows) took 11 s.

| Period | Sales channels | Setups | Split none | Split setup | Split placement | T10 (none / setup / placement) | Peak memory |
|---|---|---|---:|---:|---:|---|---:|
| 7 days | all | all | 32 | 37 | 43 | 73 / 87 / 85 | 0.6 MB |
| 7 days | one | all | 18 | 19 | 16 | 45 / 49 / 48 | 0.6 MB |
| 7 days | all / one | one | 1 / 1 | 1 / 1 | 2 / 1 | 2 / 1 … 2 / 1 | 0.1 MB |
| 30 days | all | all | 131 | 154 | 182 | 218 / 342 / 349 | 1.9 MB |
| 30 days | one | all | 75 | 81 | 69 | 107 / 124 / 120 | 1.9 MB |
| 30 days | all / one | one | 4 / 2 | 4 / 2 | 6 / 4 | 30 / 2 … 31 / 3 | 0.2 MB |
| 90 days | all | all | 215 | 284 | 362 | 597 / **1,174** / **1,232** | 5.7 MB |
| 90 days | one | all | 142 | 161 | 123 | 276 / 326 / 313 | 5.7 MB |
| 90 days | all / one | one | 9 / 5 | 10 / 4 | 17 / 10 | 39 / 6 … 42 / 8 | 0.6 MB |
| 13 months | all | all | 197 | 203 | 207 | **2,591** / **5,517** / **5,865** | 5.4 MB |
| 13 months | one | all | 95 | 99 | 96 | **1,420** / **1,951** / **1,989** | 5.4 MB |
| 13 months | all / one | one | 6 / 4 | 6 / 4 | 6 / 4 | 94 / 19 … 98 / 25 | 0.6 MB |

Times in ms (median). Slowest filter: 362 ms (90 days, all sales channels, split by placement). Setup summary (R18): 1.9 ms (T10: 31 ms). An order's origins: 0.1 ms.

- **Same figures:** `measure.php` compares every filter's response with the response from the daily totals only (the markers deleted in a rolled-back transaction): all 48 identical. The integration test `MonthlyStatisticsTest` proves the same for periods crossing month boundaries and the partially kept oldest month, and that a late beacon for a finished month is read from the daily totals until the month is rolled up, and is part of its monthly totals afterwards.
- **Rollup:** the first run built 60 month/sales-channel combinations (12 complete months × 5 sales channels, 60,000 monthly rows) in 5.4 s; a second run rebuilt nothing in 2.3 s (the fingerprint read over 13 months of daily totals). It reads the daily totals with plain consistent reads (no locks) and replaces each month and sales channel in its own short transaction.
- **Before the nightly run** (informational, all sales channels, all setups): without any monthly totals (right after `plugin:update`, until the first nightly run) 13 months take 1.25–1.28 s and 90 days 384–536 ms; on the first day of a month (the finished month not rolled up yet) 13 months take 272–284 ms and 90 days 301–451 ms.
- `EXPLAIN` (13 months, all sales channels): two daily parts (the partial first and last month, 52,568 and 236,892 estimated rows, `range` on the primary key, small temporary tables) and one read of the monthly totals (60,000 rows); the origins are read first (10,000 rows, a full scan because the period covers all of them; `idx_ordered` for shorter periods) with `eq_ref` lookups of their orders and states.

### Statistics read before T10b (T10, 2026-11-24): not met for large unfiltered periods

`measure.php statistics` on the volume of the PRD (100 setups × 10 placements × 5 sales channels × 395 days = 1,975,004 daily total rows, dense: every combination has a row every day) and order line origins for 10 % of the 50,000 orders (11,160 rows, 5,116 orders). Times of `StatisticsReader::read()` + `currency()` + JSON encoding, in-process (the Admin API adds HTTP and authentication); median of 5 calls after a first call (the first calls were at most 86 ms slower than the median, in the 2.6 s case: the InnoDB buffer pool of 128 MB was warm enough).

| Period | Sales channels | Setups | Split none | Split setup | Split placement | Peak memory |
|---|---|---|---:|---:|---:|---:|
| 7 days | all | all | 73 | 87 | 85 | 1.1 MB |
| 7 days | one | all | 45 | 49 | 48 | 1.1 MB |
| 7 days | all / one | one | 2 / 1 | 2 / 1 | 2 / 1 | 0.1 MB |
| 30 days | all | all | 218 | 342 | 349 | 3.5 MB |
| 30 days | one | all | 107 | 124 | 120 | 3.5 MB |
| 30 days | all / one | one | 30 / 2 | 31 / 3 | 31 / 3 | 0.4 MB |
| 90 days | all | all | 597 | **1,174** | **1,232** | 10.1 MB |
| 90 days | one | all | 276 | 326 | 313 | 10.1 MB |
| 90 days | all / one | one | 39 / 6 | 41 / 6 | 42 / 8 | 1.0 MB |
| 13 months | all | all | **2,591** | **5,517** | **5,865** | 33.8 MB |
| 13 months | one | all | **1,420** | **1,951** | **1,989** | 33.8 MB |
| 13 months | all / one | one | 94 / 19 | 97 / 20 | 98 / 25 | 3.5 MB |

Times in ms; peak memory is the highest of the row. Setup summary (R18, 30 days, all sales channels): 31 ms. An order's origins (R19): 0.1 ms.

- **Target (≤ 1 s for every filter up to 90 days): not met** for 90 days, all sales channels, all setups with the chart split by setup (1.17 s) or by placement (1.23 s). Every filter with one sales channel or one setup, and every 7- and 30-day filter, is well below.
- **13 months, all sales channels, split by setup (the T6 review case): 5.5 s, peak memory 33.8 MB.** Memory is no problem; the time is.
- **Where the time goes: the daily totals, not the orders.** `read()` runs three aggregations over `mn_recommendation_daily_stat` (per setup, per placement, and the daily series). Each reads every row of the period through the primary key range on `day` and groups in a temporary table (`EXPLAIN`: `type=range`, `key=PRIMARY`, `Using temporary`). For 13 months and all sales channels: 1.19 s per setup, 1.18 s per placement, and 3.46 s for the series per day and setup (39,502 groups); about 0.35 s of each is reading the 1.98 M rows, the rest is grouping. The sales channel is not part of the key prefix, so one sales channel still reads every row of the period and keeps a fifth.
- **The origin query is not a full scan of the origin table** (`EXPLAIN ANALYZE`, all sales channels, no setup, 13 months): MySQL starts from the order states (26 not `cancelled`), reads every order in those states through `order`'s `idx.state_index` (48,681 index lookups, covering) and looks up each order's origins by `idx_order`; 52 ms in total. `idx_channel_ordered` and `idx_setup_ordered` are not used. Its cost depends on the number of orders in the shop, not on the period or the number of attributed orders, so it grows linearly with the order count (about 1 ms per 1,000 orders here).
- PHP's share (distinct orders per group, the series arrays, JSON) is small: the sum of the SQL times above is the measured time within a few percent.

Not fixed in T10 (it only measures); fixed in T10b, see above. Starting points T10 named for the follow-up: one aggregation per request instead of three (or the series derived from the table query), an index or table shape that serves "period, all sales channels" without the temporary table, and an `ordered_at` index for the origins (which would also make their cost independent of the shop's order count).

### Cleanup

T10b: after its measurement the same `remove` deleted the seed; the monthly totals the rollup had built for the perf setups in the shop's own sales channels (48,000 rows, 48 markers; those of the removed perf sales channels went with them) were deleted by hand, because `remove` didn't know the monthly tables then; since T10b's review, `remove` (and `remove-statistics`) also delete the monthly totals of the perf setups and all rollup markers (the next nightly run rebuilds the markers). Afterwards all four statistics tables were empty and `.env.local` was back to its previous (empty) content.

T10: `seed-catalogue.php remove` deleted all statistics data (daily totals and origins of every perf setup, the 100 stat setups, the extra headless sales channel), the 232 orders the `order-tracking` runs placed for the perf customer, and the rest of the perf seed. Afterwards `mn_recommendation_daily_stat` and `mn_recommendation_order_line_origin` were empty, the setting was back to "not set" for the sales channel and `false` for all sales channels, and the shop back in `APP_ENV=dev`.

## FEAT-0008: Store API (R17)

R17: a recommendation request through the Store API (setup, placement, assigned setups) takes at most 100 ms more server time than the same Store API request returning no recommendations; a Store API order takes at most 10 ms more with attribution than without; a statistics report takes at most 10 ms more than the same report with counting off (owner decision, 2026-11-26; first planned as at most 10 ms server time in total, see below). The 10 ms limits have a stated tolerance of 5 ms (noise, LRN-0009).

Measured on 2026-11-26 (FEAT-0008 T6) in the same test shop (Shopware 6.7.16, 2 CPUs, 4 GB), `APP_ENV=prod`, `SHOPWARE_HTTP_CACHE_ENABLED=0`, the perf seed (13,000 product rows, 50,000 orders), OPcache checked from a PHP-FPM request before and after each run (not full: 62 MB used before run 1, 91 MB after run 2 of 128 MB, no out-of-memory restarts; PHP-FPM master restarted after switching to prod). N = 30 per state in 3 alternating rounds of 10, after 2 warm-up requests per round and state. Server time is the time to the first byte, measured with curl inside the container. How the cases work: [`tests/perf/README.md`](../tests/perf/README.md#feat-0008-the-store-api-cases-r17).

### Result: all R17 limits are met

| Case | What | Without | With | Delta | Run 2 (without / with / delta) | Products | R17 |
|---|---|---:|---:|---:|---|---:|---|
| `api-cart-placement` | placement `cart`, logged-in customer, 10 products in the cart, `ruleBased` with `priceRange`; placement off → on | 93.1 | 171.7 | +78.7 | 93.3 / 174.4 / +81.1 | 8 | pass (≤ +100) |
| `api-setup` | setup route, `ruleBased`, `productId`, guest; setup inactive → active | 18.2 | 36.9 | +18.7 | 17.9 / 37.9 / +20.0 | 8 | pass (≤ +100) |
| `api-assigned` | assigned route, category assignment → `ruleBased`, layout with the "assigned" element, guest; setup inactive → active | 27.9 | 44.9 | +17.0 | 27.2 / 45.0 / +17.8 | 8 | pass (≤ +100) |
| `api-order` | Store API order, logged-in customer, 10 products, statistics consent, 10 session origins; counting off → on (10 origin rows per order) | 327.1 | 331.0 | +3.9 | 323.6 / 324.8 / +1.2 | – | pass (≤ +10) |
| `api-events` | report of 10 clicks (2 setups, element and cart); counting off → on | 17.0 | 20.5 | +3.5 | 15.2 / 18.9 / +3.7 | – | pass (≤ +10) |

Times in ms, median of 30. Run 1 is the table, run 2 the same cases again right after it (same shop state). Every response was checked: JSON with the expected apiAlias and products "with", none "without"; every order with 10 product lines and 10 origin rows "with", 0 "without"; every report answered 204 and added its 10 clicks "with", none "without". Both prod runs ran before the owner's decision below, with the harness then judging `api-events` by its own "with" median: the raw result files record `"pass": false` for it. Afterwards only the verdict logic changed (every case judged by its delta); the measured times are the same, and the report's delta of +3.5 / +3.7 ms is within the 10 ms limit.

- **Recommendation routes.** The cart placement is the slowest case, as in the storefront (`cart-ruleBased`: +80.4 ms in the same run): the 10 `priceRange` candidate searches dominate, not the Store API. The setup and assigned routes cost +17 to +20 ms, like the product page element (`pdp-ruleBased-fixed`: +20.1 ms).
- **Order.** Attribution from the session (4 queries, 1.0 ms SQL in dev: the session read, the customer's other sessions, the setup check, one multi-row insert) is within the noise of an order placement, as `order-tracking` (+1.1 ms in the same run).
- **Report.** The report costs +3.5 ms (run 2: +3.7 ms) over the same request with counting off, which answers 204 right away. Profile (`--profile`, `APP_ENV=dev`): 33 → 43 queries; the plugin's 6 queries take 1.2 ms (flood counter: one locked session read and an upsert; the daily totals: setup check and one multi-row insert of 0.7 ms; the origins: one locked session read and an upsert).
- **The floor, and why R17 judges the report as a delta.** The plan first set an absolute limit (a report answered in at most 10 ms server time). No Store API request can meet that in this shop: the baseline of 15 to 17 ms is Shopware's fixed cost of a Store API request, the sales channel context with its rule loading (33 queries, 5 ms SQL in dev), before the route runs. A plain `GET /store-api/context` takes 16.6 ms and `GET /store-api/mn-recommendations/consent` 15.4 ms (an ad-hoc curl probe on 2026-11-26 right after run 2, `APP_ENV=prod`, HTTP cache off, the perf channel's access key and one guest context token: 32 requests per path inside the container, the first 2 dropped, median time to the first byte of the remaining 30; not part of `measure.php`); the storefront's beacon has the same floor (`track-beacon`: 15.9 → 17.8 ms). Measured that way, the report took 20.5 ms (run 2: 18.9 ms). After this finding the owner changed R17 on 2026-11-26 to a delta, as FEAT-0004 R22 measures the beacon: the report's own cost, at most 10 ms more than the same report with counting off. The code is unchanged.

### Baselines (same run 1)

| Request (without) | FEAT-0008 run 1 | FEAT-0004 run 3 (2026-11-24) | T15b (2026-11-23) |
|---|---:|---:|---:|
| product page, base layout (`pdp-ruleBased-fixed`) | 62.0 | 59.5 | 79.0 |
| cart, 10 products (`cart-ruleBased`) | 146.5 | – | – |
| confirm page, 10 products (`confirm-alsoBought`) | 211.4 | 209.5 | 225.0 |
| widget request without consent (`widget-auto`, 204) | 17.2 | 16.5 | 20.1 |
| storefront order (`order-tracking`) | 325.3 | 324.4 | – |
| beacon, counting off (`track-beacon`) | 15.9 | 15.6 | – |

The baselines match FEAT-0004's run 3 within 3 ms, and the storefront deltas of this run match the tables above (`pdp-ruleBased-fixed` +20.1, `cart-ruleBased` +80.4, `confirm-alsoBought` +20.1, `widget-auto` +14.3, `order-tracking` +1.1, `track-beacon` +1.9 ms), so the shop was in its usual state.

**Prod router cache.** The first prod attempt answered 404 for every new Store API route: after `bin/console cache:clear` PHP-FPM still used a router cache (`url_matching_routes.php`) from the day before. Deleting `var/cache/prod_*` and restarting the PHP-FPM master fixed it (see [`tests/perf/README.md`](../tests/perf/README.md)).

### Cleanup

`seed-catalogue.php remove` deleted the seed, the orders placed by `order-tracking` and `api-order`, and the perf customer; the measurement deleted the session rows of its tokens. Afterwards `mn_recommendation_api_session`, `mn_recommendation_daily_stat` and `mn_recommendation_order_line_origin` were empty, no `MNPERF` product or setup was left, `.env.local` was back to its previous (empty) content, and the shop back in `APP_ENV=dev` (cache cleared, PHP-FPM master restarted).

## FEAT-0009: rule-based recommendations through OpenSearch (R7, R8, R9)

- **R7:** while OpenSearch is in use, rule-based recommendations send no product candidate search to the database.
- **R8:** on 50,000 products and 50,000 orders with OpenSearch on, a page with one rule-based placement (with a price-range rule) takes at most 100 ms more median server time than the same page without it: cart, off-canvas cart and confirm page (10 products, logged-in customer), product page, Store API cart placement. Tolerance (owner decision): `pass` ≤ +100 ms, `tol` ≤ +110 ms. The harness judged the R8 cases with `toleranceMs` 0 (strictly ≤ +100 ms), so its `pass` is the stricter verdict; the 10 ms tolerance was never needed.
- **R9:** without OpenSearch nothing changes; R28 is still met on 10,000 products, and no case is more than 10 ms worse than the documented run unless baseline drift explains it.

Measured on 2026-11-26 between 17:44 and 18:00 (CET; the harness logs UTC), in one exclusive slot of the test shop. The harness is `tests/perf/measure.php` as of commit `81a4028` (the file was last changed in `d045587`; the working tree was clean, and the plugin copy in the shop had the same file contents as the repository). Plugin 0.6.0.

### Result: R7 and R8 met; R9's R28 part met

| Requirement | Result |
|---|---|
| R7 (no candidate SQL with OpenSearch on) | **met**: `candidateQueries` 0 on the cart (10 products) and the product page; control with OpenSearch off: 10 and 1 |
| R8 (≤ +100 ms on 50,000 with OpenSearch) | **met**: +65.7 to +79.1 ms on the cart paths and the Store API cart placement, +18.3 / +22.2 ms on the product page, in two runs; every case `pass`, none needed the tolerance |
| R9 (10,000 without OpenSearch) | **R28 part met**: all 18 FEAT-0001 cases `pass`; no case more than 3.8 ms worse than the documented run. "Same results": verified in T8 (`specs/rule-based-opensearch/verification.md`) |

Without OpenSearch the same 50,000-product catalogue misses R8 on every cart-path case (+201.6 to +238.3 ms, informational below): on catalogues of that size, rule-based recommendations stay within R8 because core's OpenSearch searcher serves the candidate searches.

### Test shop and method

- dockware test shop, Shopware 6.7.16, PHP 8.2 (PHP-FPM, OPcache 128 MB), MySQL 8.0 (`binlog_format=ROW`). Docker VM with **2 CPUs and 8 GB** memory (the VM grew from 4 to 8 GB on 2026-11-26; the CPU count stayed at 2 so the numbers compare with the sections above). 584 rules; the logged-in customer with the 10 cart products matches 226 of them.
- **OpenSearch 2.19.4**, single node, **1 GB heap** (2 GB container limit), 1 shard, 0 replicas, on the same 2 CPUs as PHP and MySQL. Switched with `tests/opensearch/switch.sh on --no-refresh` (prod-like refresh) and `SHOPWARE_ES_THROW_EXCEPTION=1`. `es:index --no-queue` took 12.9 s (the whole `on` 22.5 s) and gave 60,181 documents, the complete product index (`seed-catalogue.php status`: `openSearch.complete: true`).
- R8 data: `seed-catalogue.php seed --products=50000 --orders=50000` (65,000 product rows: 50,000 base products, 5,000 of them parents with 3 variants; 50,000 orders, 185,075 line items, 26,132 co-purchase pairs), in the harness's 25 leaf categories: about 2,000 base products per category, the dense case for a same-category search. Setup `MNPERF ruleBased`: same category + price ±50 %, 8 products.
- R9 data: the default seed (10,000 base products, 13,000 rows, 50,000 orders, 185,073 line items, 40,916 co-purchase pairs: the same shape as the FEAT-0001 runs), OpenSearch off.
- Method as in [Method](#method): N = 30 per state in 3 rounds of 10 with alternating order, 2 warm-up requests per round and state, median time to the first byte (curl inside the container), every response checked (marker present "with", absent "without"; 8 products rendered in every R8 case and every R9 case that renders products). `APP_ENV=prod` and `SHOPWARE_HTTP_CACHE_ENABLED=0` in `.env.local`; after each switch `var/cache/prod_*` deleted, `cache:clear`, PHP-FPM master restarted. The OPcache was checked from a PHP-FPM request before and after every timing run: never full, no out-of-memory restarts, at most 89.3 MB of 128 MB used.
- R7: `--profile` (`APP_ENV=dev`, profiler), N = 2 × 1 round. `candidateQueries` counts the SQL queries titled `mn-recommendations::rule-based::candidates` (the rule-based candidate searches).

### R8: 50,000 products, OpenSearch on

Median server time in ms, N = 30 per state. Run 2 is the same cases again right after run 1.

| Case | What | Without | With | Delta | Run 2 (without / with / delta) | R8 |
|---|---|---:|---:|---:|---|---|
| `cart-ruleBased` | cart, 10 products, `ruleBased` with `priceRange` | 145.6 | 224.7 | **+79.1** | 144.6 / 211.6 / **+67.0** | pass |
| `offcanvas-ruleBased` | off-canvas cart, 10 products | 121.5 | 195.8 | **+74.2** | 120.3 / 187.1 / **+66.8** | pass |
| `confirm-ruleBased` | confirm page, 10 products | 209.0 | 279.5 | **+70.5** | 209.5 / 277.0 / **+67.5** | pass |
| `pdp-ruleBased-fixed` | product page, element with fixed `ruleBased` | 72.5 | 94.6 | +22.2 | 60.1 / 78.5 / +18.3 | pass |
| `api-cart-placement` | Store API cart placement, 10 products | 91.6 | 160.4 | **+68.8** | 91.8 / 157.5 / **+65.7** | pass |
| `cart-alsoBought-fallback` | informational: `alsoBought` falling back to `ruleBased` for 10 products | 144.4 | 218.5 | +74.1 | 144.3 / 214.2 / +69.9 | (pass) |
| `cart-ruleBased-categoryOnly` | informational: `ruleBased` without `priceRange` | 144.1 | 207.5 | +63.4 | 144.3 / 205.3 / +61.1 | (pass) |

- The largest delta is +79.1 ms, 20.9 ms below the limit. The early rough run on the same data (N = 10, two runs) gave +68.5 to +77.3 ms on the cart paths, so the margin held with N = 30.
- The deltas are about the same as on 10,000 products with MySQL (+78.6 to +80.4 ms in the R9 run below). What a cart-path placement costs is still the 10 sequential candidate searches (now OpenSearch requests), loading the source products and the display load, and rendering 8 boxes. The price filter adds 6 to 16 ms over the category-only search (`cart-ruleBased-categoryOnly`, same runs).

### R8 cases with OpenSearch off, same 50,000 catalogue (informational)

| Case | Without | With | Delta | R28/R8 limit |
|---|---:|---:|---:|---|
| `cart-ruleBased` | 145.2 | 363.7 | +218.5 | over |
| `offcanvas-ruleBased` | 121.0 | 330.1 | +209.1 | over |
| `confirm-ruleBased` | 210.3 | 434.9 | +224.5 | over |
| `pdp-ruleBased-fixed` | 60.0 | 86.3 | +26.4 | within |
| `api-cart-placement` | 91.8 | 312.1 | +220.2 | over |
| `cart-alsoBought-fallback` | 145.1 | 383.4 | +238.3 | over |
| `cart-ruleBased-categoryOnly` | 145.0 | 346.6 | +201.6 | over |

On MySQL each candidate search scans a category of about 2,000 base products; the profile below shows 178.9 ms of plugin SQL for the 10 searches of the cart. FEAT-0001's R28 is defined on 10,000 products, where MySQL meets it (R9).

### Baselines

| Request ("without") | OpenSearch on, run 1 / run 2 (50,000) | OpenSearch off (50,000) | 10,000, MySQL: R9 run | FEAT-0008 run 1 | T15b |
|---|---:|---:|---:|---:|---:|
| product page (`pdp-ruleBased-fixed`) | 72.5 / 60.1 | 60.0 | 59.4 | 62.0 | 79.0 |
| cart, 10 products (`cart-ruleBased`) | 145.6 / 144.6 | 145.2 | 144.8 | 146.5 | 161.1 |
| off-canvas, 10 products (`offcanvas-ruleBased`) | 121.5 / 120.3 | 121.0 | 120.8 | – | 133.3 |
| confirm, 10 products (`confirm-ruleBased`) | 209.0 / 209.5 | 210.3 | 210.1 | – | 225.0 |
| Store API cart placement (`api-cart-placement`) | 91.6 / 91.8 | 91.8 | – | 93.1 | – |

- **OpenSearch on vs. off, 50,000:** within 1 % for every request except the product page. Run 1 misses the planned 10 % baseline check (72.5 vs. 60.0 ms, +21 %); run 2 meets it (60.1 ms, +0.2 %). The cause wasn't established: run 2 followed run 1 without a PHP-FPM restart, and the off run and the R9 run were also first after a restart without such an outlier (60.0 and 59.4 ms). The harness keeps no per-round data, so the run can't be broken down after the fact. The early run saw a similar spread (59 to 70 ms over three runs of N = 10). The R8 verdict doesn't depend on it: the delta was +22.2 ms in run 1 and +18.3 ms in run 2.
- **Cart vs. 10,000:** 144.6 to 145.6 ms on 50,000 (both engines) vs. 144.8 ms on 10,000 in the same slot and 146.5 ms in FEAT-0008 run 1. The pages without a placement don't get slower with the catalogue or with OpenSearch (none of them runs core's listing or search).

### R7: candidate queries (`APP_ENV=dev`, `--profile`, 50,000 products)

| Case | OpenSearch | Queries without → with | Plugin queries (SQL ms) | `candidateQueries` without → with |
|---|---|---|---|---|
| `cart-ruleBased` | on | 114 → 185 | 10 (2.9 ms) | 0 → **0** |
| `pdp-ruleBased-fixed` | on | 105 → 121 | 10 (2.4 ms) | 0 → **0** |
| `cart-ruleBased` | off (control) | 114 → 195 | 20 (178.9 ms) | 0 → **10** |
| `pdp-ruleBased-fixed` | off (control) | 105 → 122 | 11 (14.7 ms) | 0 → **1** |

With OpenSearch on, the plugin's remaining 10 queries on the cart are the setup and placement-setting reads, the source load (4), the excluded-parents aggregation and the display load (3). The price rule ids query (1) also stays on MySQL but isn't counted as a plugin query. All of them stay on MySQL by design; this setup runs no option queries.

### R9: 10,000 products, OpenSearch off

The 18 FEAT-0001 cases, `APP_ENV=prod`, N = 30 per state. "T15b" is the documented run ([Results](#results-app_envprod-representative-after-t15b)); "Change" is this delta minus that one (positive = worse).

| Case | Without | With | Delta | T15b delta | Change | R28 |
|---|---:|---:|---:|---:|---:|---|
| `pdp-ruleBased-fixed` | 59.4 | 77.3 | +17.9 | +17.2 | +0.7 | pass |
| `pdp-alsoBought-fixed` | 58.8 | 79.6 | +20.8 | +21.5 | −0.7 | pass |
| `pdp-assigned` | 59.3 | 81.7 | +22.4 | +23.5 | −1.1 | pass |
| `pdp-variant-alsoBought` | 62.8 | 82.9 | +20.1 | +20.6 | −0.5 | pass |
| `pdp-recentlyViewed-element` | 58.6 | 59.5 | +0.8 | +0.8 | 0.0 | pass |
| `widget-pdp-recentlyViewed` | 16.0 ¹ | 31.0 | +15.0 | +21.9 | −6.9 | pass |
| `cart-alsoBought` | 145.0 | 154.8 | +9.8 | +10.9 | −1.1 | pass |
| `cart-alsoBought-fallback` | 145.0 | 228.2 | +83.2 | +79.4 | **+3.8** | pass |
| `cart-ruleBased` | 144.8 | 223.4 | +78.6 | +78.6 | 0.0 | pass |
| `cart-ruleBased-categoryOnly` | 145.2 | 216.4 | +71.3 | +71.7 | −0.4 | pass |
| `offcanvas-alsoBought` | 121.1 | 131.6 | +10.5 | +10.7 | −0.2 | pass |
| `offcanvas-ruleBased` | 120.8 | 200.5 | +79.7 | +78.7 | +1.0 | pass |
| `offcanvas-alsoBought-1` | 91.1 | 112.9 | +21.8 | +22.3 | −0.5 | pass |
| `confirm-alsoBought` | 210.1 | 221.0 | +10.9 | +10.4 | +0.5 | pass |
| `confirm-ruleBased` | 210.1 | 290.5 | +80.4 | +77.7 | **+2.7** | pass |
| `category-auto` | 78.5 | 78.5 | 0.0 | +0.2 | −0.2 | pass |
| `pdp-auto` | 59.3 | 59.1 | −0.2 | −1.2 | +1.0 | pass |
| `widget-auto` | 16.1 ¹ | 30.2 | +14.1 | +21.9 | −7.8 | pass |

¹ Baseline: the same widget request without consent (204), as above.

- Every case meets R28. The worst change is +3.8 ms (`cart-alsoBought-fallback`), within the 10 ms tolerance; the widget deltas are back at FEAT-0008's level (+14.3 ms there).
- The baselines are 7 to 25 % faster than T15b's (product page 59.4 vs. 79.0 ms, cart 144.8 vs. 161.1 ms, confirm page 210.1 vs. 225.0 ms), which was the slow run noted under [Results](#results-app_envprod-representative-after-t15b), and within 5 % of FEAT-0008 run 1 (62.0, 146.5, 211.4 ms for the product page, cart and confirm page). So the shop was in its usual state; nothing in the deltas needed the drift as an explanation.
- That the candidate lists themselves are unchanged without OpenSearch (R9's "same results") is checked by the integration suites with OpenSearch off (T8), not by this measurement.

### Binary log and disk

| | Start of slot (50,000 seed) | After the 50,000 measurements | After `remove` of the 50,000 seed | After the 10,000 seed | End (seed removed) |
|---|---:|---:|---:|---:|---:|
| Free disk (MySQL data directory) | 43,826 MB | 43,843 MB | 43,848 MB | 43,848 MB | **43,845 MB** |
| Binary logs | 520,415,798 B | 531,550,887 B | 531,550,887 B | 531,550,887 B | 534,291,393 B |

- `remove` of the 50,000 seed took 170 s, the 10,000 seed 66 s (co-purchase indexer 2.46 s, 40,916 pairs), both with `sql_log_bin = 0`: 0 bytes of binary log. The 14 MB the binary log grew during the slot are the measurements' own writes (sessions, carts, placement switches), which `measure.php` doesn't keep out of the binary log.

### Raw results

Produced by the harness version above. They live only in the test shop container's `/tmp` and in the measuring session's scratch directory, and aren't kept beyond that:
- R8, OpenSearch on: `mn-t7-r8-on.json` (run 1), `mn-t7-r8-on-2.json` (run 2);
- R8 cases, OpenSearch off (informational): `mn-t7-r8-off.json`;
- R7: `mn-t7-r7-on.json`, `mn-t7-r7-off.json` (control);
- R9: `mn-t7-r9-off.json`.

Each file records `searchEngine` (`SHOPWARE_ES_ENABLED`, the throw mode, the OpenSearch version, the CPU count), the product row and order counts, and N.

### Cleanup

`seed-catalogue.php remove` (binlog-free) deleted the 10,000 seed after the R9 run: no `MNPERF` product, order, category, setup or layout left, and the state file gone. `switch.sh off` had already removed OpenSearch and its index after the 50,000 runs; `status` shows `state: off`. `.env.local` is back to its previous (empty) content, the shop in `APP_ENV=dev` (cache cleared, PHP-FPM master restarted), the storefront answers 200.

## Reproduce

See [`tests/perf/README.md`](../tests/perf/README.md). Seed, `measure.php pages`, `measure.php indexer`, then `seed-catalogue.php remove`. In both runs (T15 and T15b) all test data was removed afterwards. T15b re-ran the seed (85 s; co-purchase indexer 3.41 s, 40,916 pairs) and `measure.php pages --n=10 --rounds=3` in `APP_ENV=prod`; the indexer, the consent check and the dev table above weren't repeated (T15b didn't change them).
