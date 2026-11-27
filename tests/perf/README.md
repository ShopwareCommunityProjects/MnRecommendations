# Performance harness (R28, R29; FEAT-0004 R22; FEAT-0008 R17; FEAT-0009 R7, R8)

Checks that a page with one recommendation placement takes at most 100 ms longer (median server time) than the same page without it, on a catalogue of at least 10,000 products and 50,000 orders. FEAT-0004 adds three cases for recommendation statistics (R22: at most 10 ms with counting on) and a timing of the statistics read on about 2 million daily totals. Results and their interpretation: [`docs/performance.md`](../../docs/performance.md).

Only for a test shop: the seed writes 13,000 product rows and 50,000 orders and switches the sales channel's placement settings while measuring. Never run it in a live shop.

## Steps

Run everything in the shop's container as the web server user, from the plugin directory (`custom/plugins/MnRecommendations`). Nobody else should use the shop meanwhile: the measurement switches placement settings and a product's layout.

```bash
# 1. test data (idempotent; about 1.5 minutes in a 2-CPU dev container)
php tests/perf/seed-catalogue.php <shop root> seed            # --products=10000 --orders=50000 (no binary log, disk check: see below)
php tests/perf/seed-catalogue.php <shop root> status          # also binary log size, free disk, OpenSearch documents vs. rows

# 2. pages: N = --n × --rounds requests per state and case
php tests/perf/measure.php <shop root> pages --n=10 --rounds=3 --json=/tmp/mn-perf-pages.json
php tests/perf/measure.php <shop root> pages --only=cart-alsoBought,pdp-auto --n=2 --rounds=1 --profile   # query profile (APP_ENV=dev)

# 3. co-purchase indexer: duration and row locks (--control: the same indexer inside an open
#    transaction, which must show locks: proves the probe works)
php tests/perf/measure.php <shop root> indexer --runs=3
php tests/perf/measure.php <shop root> indexer --runs=1 --control

# 4. FEAT-0004: statistics volume (after step 1; about 2 M daily totals, origins for 10 % of the orders), then the reader timing
php tests/perf/seed-catalogue.php <shop root> seed-statistics      # --stat-setups=100 --stat-channels=5 --stat-days=395 --attributed=10
php tests/perf/measure.php <shop root> statistics --runs=5 --json=/tmp/mn-perf-statistics.json
php tests/perf/seed-catalogue.php <shop root> remove-statistics    # only the statistics data; `remove` includes it

# 5. remove all test data (one command; also restores placement settings and the tracking setting after an
#    interrupted run, deletes the statistics data and the orders placed by order-tracking, rebuilds the
#    co-purchase pairs and clears the cache)
php tests/perf/seed-catalogue.php <shop root> remove
```

The R22 cases are part of `pages`: `--only=pdp-tracking,order-tracking,track-beacon`. Run them in the same run as a few FEAT-0001 cases (for example `pdp-ruleBased-fixed`, `confirm-alsoBought`) to compare the baselines with `docs/performance.md`.

The FEAT-0008 (Store API) cases are part of `pages` too: `--only=api-cart-placement,api-setup,api-assigned,api-order,api-events`. They need no extra seed data (see [below](#feat-0008-the-store-api-cases-r17)).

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
- OpenSearch: seed with OpenSearch off, then `tests/opensearch/switch.sh on` (it runs `es:index --no-queue`). The seed writes `product.sales` and `remove` deletes products with plain SQL, so with `SHOPWARE_ES_ENABLED=1` run `bin/console es:index --no-queue` after the seed and after `remove`; `status` then shows `openSearch.complete: true` (see [`tests/opensearch/README.md`](../opensearch/README.md)).

## FEAT-0009: binary log and disk

Guard: `seed`, `remove`, `seed-statistics` and `remove-statistics` refuse to run (exit 1, with the reason) unless the shop lock directory exists as the script sees it (`MN_SHOP_LOCK`, default `/tmp/mn-shop-lock`; in a Docker-based shop it is taken with `docker exec <your shop container> mkdir /tmp/mn-shop-lock`) or `MN_PERF_TEST_SHOP=1` is set (a test shop without the lock convention, for example CI). `status` always runs. `--binlog` together with `--no-binlog` exits 2.

The test shop's MySQL writes a ROW binary log (`log_bin` on, `binlog_format=ROW`, 7 days). The indexers rewrite every product row several times, so the binary log of a seed is several times the data: it filled the test shop's 30 GB disk during a cancelled 100,000-product seed (13 GB of binary logs).

- `seed`, `remove`, `seed-statistics` and `remove-statistics` run with `SET SESSION sql_log_bin = 0` (`--no-binlog`, the default). The co-purchase rebuild runs in the same process (no `bin/console` child) so it is covered too. No global setting changes. Without the privilege (`SUPER` or `SYSTEM_VARIABLES_ADMIN`; the dockware shop's user has it) the script prints a warning and writes the binary log; `--binlog` keeps it on deliberately. Other processes (PHP-FPM, a message consumer) still log their writes.
- Measured on 2026-11-26 (1,000 products, 5,000 orders): `seed` + `remove` added 0 bytes of binary log; the same seed with `--binlog` added 57 MB.
- `seed` checks the free disk space of MySQL's data directory (as this process sees it; the shop root if it can't) against an estimate for the products and orders still missing: about 90 kB per base product, 12 kB per order, 12 kB per OpenSearch document when `SHOPWARE_ES_ENABLED` is on, times 3 when the binary log is written, plus 1 GB. 50,000 products and orders: 6.1 GB. It refuses to start when the estimate exceeds the free space. `--free-disk-mb=<n>` uses n MB as the free space (to test the check: `seed --products=50000 --free-disk-mb=5000` refuses), `--no-disk-check` skips it. The per-product figures are conservative planning values; FEAT-0009 T3 records the real ones for 50,000.
- InnoDB doesn't give the disk back after `remove`: the files keep their size and later seeds reuse the space.
- `status` prints `binaryLogBytes` (sum of `SHOW BINARY LOGS`, `null` if off or not readable) and `freeDisk`.

## FEAT-0009: OpenSearch in the measurement

- `--profile` adds `candidateQueries` per state: the SQL queries titled `RuleBasedType::CANDIDATES_TITLE` (`mn-recommendations::rule-based::candidates`; the DAL adds `::search-ids`). R7: 0 while OpenSearch serves the rule-based candidate searches, one per source product on MySQL (`cart-ruleBased`: 10 "with", 0 "without"; product page: 1). Measured on 2026-11-26 on a 1,000-product seed: OpenSearch off 0 → 10, on 0 → 0.
- The JSON's `searchEngine` and the first output line record `SHOPWARE_ES_ENABLED`, `SHOPWARE_ES_THROW_EXCEPTION`, the OpenSearch version (asked from the server when enabled) and the CPU count.
- Switch OpenSearch with `tests/opensearch/switch.sh on --no-refresh` for timing runs (prod-like refresh), inside the shop lock; end with `off`.

## How `measure.php pages` measures

- Each case is one request path in one session (guest; guest with 1 product in the cart; logged-in customer with 10 products in the cart, refilled per case with popular products or with products without co-purchase pairs). Product and category pages are measured at their SEO URL.
- "without" and "with" differ only in the placement setting (`cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed`) or in the product's layout (base copy vs. copy plus the element). Both are switched through the DAL.
- Per round: one state, 2 warm-up requests, `--n` measured requests, then the other state; the order of the states alternates per round.
- Server time: time to the first byte, measured with curl inside the container (no network in between; Shopware sends a page only after rendering it).
- Every response is checked: status (200, or 204 for widget baselines) and the placement's marker present "with" and absent "without". A failing response is written to the temp directory (`mn-perf-failed-<case>-<state>.html`).
- Widget requests are compared with the same request without the consent cookie (the route answers 204 after loading the setting and setup). That baseline is the fixed cost of any storefront request; the storefront JS wouldn't even send it.
- The HTTP cache must not hit. In `APP_ENV=dev` the cache pool is an in-memory array, so it never does. For `APP_ENV=prod` set `SHOPWARE_HTTP_CACHE_ENABLED=0` for the run. Checkout pages and widgets are never cached anyway.
- For a prod run in a dev shop: put `APP_ENV=prod` and `SHOPWARE_HTTP_CACHE_ENABLED=0` into `.env.local`, run `bin/console cache:clear`, measure, then restore `.env.local` and clear the cache again. If routes were added since the shop last ran in prod, delete `var/cache/prod_*` first: `cache:clear` on the command line left PHP-FPM's prod router cache (`url_matching_routes.php`, a day old) in place, and every new route answered 404. Then restart the PHP-FPM master (`kill -USR2 <master pid>`) and check from a PHP-FPM request that the OPcache isn't full (`opcache_get_status(false)['cache_full']`). Without the HTTP cache Shopware sets no `sw-states` cookie, so the customer login is checked through `/account`.
- At the start, the sales channel's placement settings are set aside (also in the state file) and restored at the end, even after an error.

## FEAT-0004: the R22 cases and the statistics read

- `pdp-tracking`: the product page with the element (fixed `ruleBased`), the setting *Count recommendation statistics* (`MnRecommendations.config.trackingEnabled`) off vs. on for the perf sales channel. Checked: the tracking mount (`data-mn-recommendation-tracking="true"`) present "with", absent "without". With the setting on, the page also renders the mount and collects the *Statistics* consent entry; the beacons themselves come from the browser later and are not part of the page request.
- `order-tracking`: `POST /checkout/order` of the logged-in perf customer with 10 products (the cart is refilled before every request, outside the timing), with the consent cookie and a 10-entry origin cookie naming exactly those 10 products (setup `MNPERF ruleBased`, placement `cart`). Checked per request: a redirect to the finish page, 10 product lines, and 10 origin rows "with", 0 "without". Each request places a real order (with addresses, deliveries and transactions, about 72 per run, and Shopware's order mail to `mn-perf@example.com`); `remove` deletes those orders.
- `track-beacon` (informational, no limit): one beacon (10 events for 2 setups and 3 placements, a desktop browser user agent: curl's would be dropped as a bot) to `POST /mn-recommendations/track`. Checked: 204, and 3 clicks added "with", none "without". With the setting off the route answers 204 right away, so the delta is the endpoint's own work (parse, setup check, one upsert).
- The setting is set on the sales channel (not "All sales channels"); its previous value is set aside in the state file and restored at the end, also by `remove` after an interrupted run.

`measure.php statistics` times `StatisticsReader` in-process, as the Admin API's controller calls it (`read()`, `currency()` and the JSON encoding of the response; no HTTP and no authentication): periods 7, 30 and 90 days and the full 13 months, all sales channels and the perf channel, all setups and one, series split none, setup and placement. Each filter: one first call (reported separately: the InnoDB buffer pool of a small test shop doesn't hold the 2 M rows), then `--runs` calls; median, maximum and peak memory (`memory_reset_peak_usage()` before each call). It also times the setup summary and an order's origins, and prints `EXPLAIN` and `EXPLAIN ANALYZE` of the reader's own SQL for "all sales channels, no setup filter, 13 months" (captured through a DBAL logging middleware on a second connection, so the explained statements are exactly what the reader runs).

What `seed-statistics` writes: 100 inactive setups `MNPERF stat setup nnn`; daily totals for 395 days × 5 sales channels (the existing ones first; missing ones are created as inactive headless channels `MNPERF Statistics channel n`) × 100 setups × 10 placements (the element with its five page types, `cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed`, `exampleCheckoutFinish`), with random counters; and order line origins for every 10th perf order (its first two product lines), spread over those setups and placements. It writes with `INSERT … SELECT` per day, so it reads the setup and sales channel tables with locks (LRN-0008): a test shop only.

## FEAT-0008: the Store API cases (R17)

The cases send Store API requests with the perf sales channel's access key and a context token (`sw-access-key`, `sw-context-token`; a storefront channel serves the Store API as well, so no headless channel is seeded) and check every JSON response.

- `api-cart-placement`: `GET /store-api/mn-recommendations/placement/cart` of the perf customer, logged in through `/store-api/account/login`, with the 10 cart products in the token's cart (filled through `/store-api/checkout/cart/line-item` before the case), `MNPERF ruleBased` (same category + `priceRange`). "without": placement `cart` off (the route answers with `products: []`); "with": on. Checked: products "with", none "without".
- `api-setup`: `GET /store-api/mn-recommendations/setup/<MNPERF ruleBased>?productId=<product>` as a guest. "without": the setup inactive, so the same request answers without recommendations; "with": active.
- `api-assigned`: `GET /store-api/mn-recommendations/product/<product>/assigned` as a guest, the product on the layout with the "assigned" element (category assignment → `MNPERF ruleBased`). "without" and "with" as for `api-setup`. Checked: recommendations with products "with", none "without".
- `api-order`: `POST /store-api/checkout/order` of the logged-in customer with statistics consent on the token (`POST /store-api/mn-recommendations/consent`, so the customer is linked and the cross-session lookup runs too), counting off/on. Before each request, outside the timing: the cart refilled with the 10 products and 10 origins written into the token's session (`ApiSessionStore::addOrigins()`, setup `MNPERF ruleBased`, placement `cart`). Checked per order: 10 product lines and 10 origin rows "with", 0 "without". Each request places a real order with Shopware's order mail; `remove` deletes those orders (they belong to the perf customer).
- `api-events`: `POST /store-api/mn-recommendations/events` with 10 clicks (2 setups, the element on a product page and the cart placement, one per cart product: two locked session transactions plus the writer), a desktop browser user agent, counting off/on. Before each request the token's flood counter is reset (the row stays), otherwise 300 events per 10 minutes would drop the reports. Checked: 204, and 10 clicks added "with", none "without". R17 (owner decision, 2026-11-26): a report adds at most 10 ms over the same report with counting off, which answers 204 right away; that baseline is the fixed cost of any Store API request (15 to 17 ms in the test shop).
- The 10 ms limits (`api-order`, `api-events`) have a stated tolerance of 5 ms: the summary shows `pass` within the limit, `tol` within limit + tolerance, `FAIL` beyond.
- At the end the setup is active again and the session rows of the measured tokens are deleted (the customer's are deleted with the customer by `remove` anyway).

## How `measure.php indexer` checks for row locks

While the command runs, a second connection (with `innodb_lock_wait_timeout=5`) updates one order, one line item and one product row of the perf data in a transaction that is rolled back, every 20 ms. It also reads `performance_schema.data_locks` for record locks on `order`, `order_line_item`, `product` and `state_machine_state` held by other connections. A build that locked the rows it reads would make the probe wait (or time out) and show up in `data_locks`.

## Consent: no widget request without consent

The automatic block and the recently-viewed element render a placeholder with `data-mn-requires-cookie="mn-recently-viewed"`. Without that cookie the storefront plugin removes it without a request (`tests/js/widget.test.mjs`). `docs/performance.md` records a browser check of this on the seeded category page.
