# Performance harness (R28, R29)

Checks that a page with one recommendation placement takes at most 100 ms longer (median server time) than the same page without it, on a catalogue of at least 10,000 products and 50,000 orders. Results and their interpretation: [`docs/performance.md`](../../docs/performance.md).

Only for a test shop: the seed writes 13,000 product rows and 50,000 orders and switches the sales channel's placement settings while measuring. Never run it in a live shop.

## Steps

Run everything in the shop's container as the web server user, from the plugin directory (`custom/plugins/MnRecommendations`). Nobody else should use the shop meanwhile: the measurement switches placement settings and a product's layout.

```bash
# 1. test data (idempotent; about 1.5 minutes in a 2-CPU dev container)
php tests/perf/seed-catalogue.php <shop root> seed            # --products=10000 --orders=50000
php tests/perf/seed-catalogue.php <shop root> status

# 2. pages: N = --n × --rounds requests per state and case
php tests/perf/measure.php <shop root> pages --n=10 --rounds=3 --json=/tmp/mn-perf-pages.json
php tests/perf/measure.php <shop root> pages --only=cart-alsoBought,pdp-auto --n=2 --rounds=1 --profile   # query profile (APP_ENV=dev)

# 3. co-purchase indexer: duration and row locks (--control: the same indexer inside an open
#    transaction, which must show locks: proves the probe works)
php tests/perf/measure.php <shop root> indexer --runs=3
php tests/perf/measure.php <shop root> indexer --runs=1 --control

# 4. remove all test data (one command; also restores placement settings after an interrupted run,
#    rebuilds the co-purchase pairs and clears the cache)
php tests/perf/seed-catalogue.php <shop root> remove
```

## What the seed creates

All rows are tagged: deterministic ids (`Uuid::fromStringToHex('mn-perf:…')`), product numbers `MNPERF-P-…`, order numbers `MNPERF-O-…`, names starting with `MNPERF`, the customer `mn-perf@example.com`. State for `measure.php` (ids, the customer's random password) is kept in `<shop root>/var/mn-recommendations-perf.json` (mode 0600) and deleted by `remove`.

- Categories `MNPERF Catalogue` › 5 groups › 25 leaves below the first storefront's navigation category.
- 10,000 base products; every 10th is a parent with 3 size variants (13,000 product rows). Clusters of 20 consecutive products share a leaf category and are bought together.
- 50,000 orders with 2 to 5 products of one cluster (sometimes one more from anywhere); cluster popularity is Zipf-like; 85 % within the last 90 days, 3 % cancelled. 185,073 line items in the measured run (deterministic for the default sizes).
- `product.sales` from these orders (the top-seller sort of `ruleBased`).
- Setups `MNPERF ruleBased` (same category, price ±50 %), `MNPERF alsoBought`, `MNPERF recentlyViewed`, 8 products each; the category `MNPERF Catalogue` is assigned `MNPERF ruleBased` (the `alsoBought` fallback and the "assigned" element).
- Product layouts: `MNPERF PDP base` (a copy of the shop's default product layout) and copies with the element appended: fixed `ruleBased`, fixed `alsoBought`, `assigned`, fixed `recentlyViewed`.
- A customer for the checkout pages. Creating it sends Shopware's registration mail to `mn-perf@example.com`. Shopware's business event log (`log_entry`) records the registration, logins and deletion. `remove` deletes the entries that name the customer; the registration, before-login and deletion entries carry no customer data and stay (a few rows per run).

How it is written, and why:

- Products go through the DAL with indexing disabled; then the product indexer runs for them, without the search keyword updater (no search is measured, and it would leave dictionary rows behind that `remove` can't attribute).
- Orders are plain DBAL multi-row inserts of `order` and `order_line_item` only: no addresses, deliveries, transactions or customers. The co-purchase indexer reads only those two tables (plus `product` and the order state), and the DAL would need minutes for 50,000 orders. Don't open these orders in the administration.
- The co-purchase indexer runs as `mn:recommendations:index-co-purchase` at the end of the seed.
- OpenSearch: not covered. If the shop has `SHOPWARE_ES_ENABLED=1`, run `bin/console es:index` after the seed and after `remove`.

## How `measure.php pages` measures

- Each case is one request path in one session (guest; guest with 1 product in the cart; logged-in customer with 10 products in the cart, refilled per case with popular products or with products without co-purchase pairs). Product and category pages are measured at their SEO URL.
- "without" and "with" differ only in the placement setting (`cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed`) or in the product's layout (base copy vs. copy plus the element). Both are switched through the DAL.
- Per round: one state, 2 warm-up requests, `--n` measured requests, then the other state; the order of the states alternates per round.
- Server time: time to the first byte, measured with curl inside the container (no network in between; Shopware sends a page only after rendering it).
- Every response is checked: status (200, or 204 for widget baselines) and the placement's marker present "with" and absent "without". A failing response is written to the temp directory (`mn-perf-failed-<case>-<state>.html`).
- Widget requests are compared with the same request without the consent cookie (the route answers 204 after loading the setting and setup). That baseline is the fixed cost of any storefront request; the storefront JS wouldn't even send it.
- The HTTP cache must not hit. In `APP_ENV=dev` the cache pool is an in-memory array, so it never does. For `APP_ENV=prod` set `SHOPWARE_HTTP_CACHE_ENABLED=0` for the run. Checkout pages and widgets are never cached anyway.
- For a prod run in a dev shop: put `APP_ENV=prod` and `SHOPWARE_HTTP_CACHE_ENABLED=0` into `.env.local`, run `bin/console cache:clear`, measure, then restore `.env.local` and clear the cache again. Without the HTTP cache Shopware sets no `sw-states` cookie, so the customer login is checked through `/account`.
- At the start, the sales channel's placement settings are set aside (also in the state file) and restored at the end, even after an error.

## How `measure.php indexer` checks for row locks

While the command runs, a second connection (with `innodb_lock_wait_timeout=5`) updates one order, one line item and one product row of the perf data in a transaction that is rolled back, every 20 ms. It also reads `performance_schema.data_locks` for record locks on `order`, `order_line_item`, `product` and `state_machine_state` held by other connections. A build that locked the rows it reads would make the probe wait (or time out) and show up in `data_locks`.

## Consent: no widget request without consent

The automatic block and the recently-viewed element render a placeholder with `data-mn-requires-cookie="mn-recently-viewed"`. Without that cookie the storefront plugin removes it without a request (`tests/js/widget.test.mjs`). `docs/performance.md` records a browser check of this on the seeded category page.
