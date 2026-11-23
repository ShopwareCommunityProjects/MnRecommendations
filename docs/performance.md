# Performance (R28, R29)

R28: a page with one recommendation placement may take at most 100 ms longer (median server time) than the same page without it, on a catalogue of at least 10,000 products and 50,000 orders. R29 adds the automatic recently-viewed block, which appears on most pages.

Measured on 2026-11-23 with `tests/perf/` (how to run it: [`tests/perf/README.md`](../tests/perf/README.md)).

## Result

| Area | R28 (≤ 100 ms) |
|---|---|
| Product page: element with `ruleBased`, `alsoBought` (with its `ruleBased` fallback), "assigned", variant page | **met**: +22 to +25 ms |
| Automatic recently-viewed block: page render (category and product page) | **met**: ±1 ms |
| Widget requests (`recentlyViewed`, 20 viewed products) | **met**: 32 to 34 ms per request, +15 ms over an empty widget request |
| Shopper without consent | **0 widget requests** (browser check) |
| Cart, off-canvas cart, confirm page with `alsoBought`, enough co-purchase data | **met**: +9 to +11 ms |
| Off-canvas cart with 1 product, `alsoBought` (with fallback) | **met**: +38 ms |
| Cart, off-canvas cart, confirm page with `ruleBased` and a `priceRange` rule, 10 products | **not met**: +476 to +486 ms |
| Cart with 10 products without co-purchase data, `alsoBought` (fallback for all 10) | **not met**: +504 ms |

The failures come from two causes, both profiled below:

1. **`priceRange` with many active rules.** The `ruleBased` candidate search filters on `cheapestPrice`. The DAL expands that into a `COALESCE` over every rule id in the shopper's context (at most the first `dal.max_rule_prices` = 100). In the test shop, a logged-in customer with a filled cart matches more than 100 rules (the first 100 are used, and a warning is logged), so each search costs about 45 ms instead of 4 ms. A cart runs one search per product, up to 10. Guests on the product page match few rules and aren't affected. Restricting the search to the rule ids that can carry product prices (rule area `product`) brings these cases to +79 to +80 ms (experiment below).
2. **10 × `AssignmentResolver::resolve()` in the `alsoBought` fallback.** Each call costs about 14 queries: the product's category, then Shopware's `CategoryBreadcrumbBuilder`, which loads the product and its main categories again, twice. With the rule fix, the fallback case still takes +131 ms. A batched `resolveMany()` is needed.

Follow-up: task T15b in `specs/recommendations-foundation/tasks.md`.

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

## Results: `APP_ENV=prod` (representative)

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

The automatic block adds nothing measurable to the page render: one placement-settings query, memoized per request and shared with the other placements, plus a placeholder `<div>`.

## Results: `APP_ENV=dev` (debug, profiler)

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

### Profile of the failing cases

**`ruleBased` in the cart (`cart-ruleBased`, same for off-canvas and confirm).** +80 queries. Ten of them are the per-source candidate searches (`mn-recommendations::rule-based::candidates`), 37 to 79 ms each, 418 ms in total. The same search costs 4.4 ms for a guest on the product page.

The context holds more than 100 rule ids; the SQL contains the cheapest-price accessor for the first 100 (`dal.max_rule_prices`; Shopware logs a warning about the rest), each evaluated 4 times per row (`COALESCE(... JSON_EXTRACT(cheapest_price_accessor, '$.rule<id>.currency<id>.gross') ...)` for the lower and the upper bound). Only 1 of the shop's 584 rules carries product prices. The product listing's price filter pays the same cost. The plugin multiplies it by the number of cart sources.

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

**Experiment: product-area rule ids for the candidate search.** In the test shop's copy only, `RuleBasedType::search()` temporarily set the context's rule ids to `SalesChannelContext::getRuleIdsByAreas([RuleAreas::PRODUCT_AREA])`. Reverted afterwards; not in the plugin. Prod, N = 20:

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
- **The rule count matters.** The `ruleBased` cart failures scale with the number of rules matching the shopper (here more than 100, of which the DAL uses the first 100 and logs a warning; most are "Tiered promotion …" leftovers from another extension's tests in this shared dev shop). A shop with a dozen rules would see far less, but the plugin shouldn't depend on that.
- **The HTTP cache was bypassed.** In production, product and category pages with the element are usually served from the HTTP cache. The measured deltas apply to cache misses. Cart, off-canvas, confirm and widget requests are never cached.
- **The data shape is synthetic.** Clusters of 20 products bought together and a Zipf-like popularity give realistic pair counts (about 6 partners per product). They also force the `alsoBought` fallback on every product page, the slower path. Real shops have products with more partners, where the fallback doesn't run.
- **Single shopper, sequential requests.** No concurrency; contention under load isn't measured.
- **The co-purchase build** (about 3.5 s for 42,500 orders) grows with the number of orders in 90 days and their basket size. It takes no row locks, so it doesn't block checkouts while it runs.

## Reproduce

See [`tests/perf/README.md`](../tests/perf/README.md). Seed, `measure.php pages`, `measure.php indexer`, then `seed-catalogue.php remove`. In this run all test data was removed afterwards.
