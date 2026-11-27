# OpenSearch in the test shop (FEAT-0009)

Switches a Docker-based test shop (for example a dockware container; its name in `MN_SHOP_CONTAINER`) to OpenSearch for rule-based candidate searches, and back. Used by the OpenSearch integration tests (`tests/Integration/OpenSearch`), the performance harness (`tests/perf`) and the acceptance checks. Never run it next to a live shop.

## Prerequisites (owner)

- Docker on the host with `docker compose` or `docker-compose` (the test host has only `docker-compose`, from Homebrew), the Docker context of the shop (`colima`).
- Memory: OpenSearch runs with a 1 GB heap and a 2 GB container limit. The Docker VM has 8 GB (Colima, 2 CPUs; the CPU count is kept at 2 so measurements stay comparable with `docs/performance.md`).
- Disk: the image is 2 GB (pulled once; free disk dropped by about 2 GB on 2026-11-26). The index lives in the container layer and is removed by `off`; its size for 50,000 products is recorded by FEAT-0009 T3. The 50,000-product seed itself needs about 6 GB in MySQL (see `tests/perf/README.md`, disk check).
- Approval to switch the shared shop to OpenSearch inside locked slots (given on 2026-11-26).

## Usage

Everything runs on the Docker host from the plugin repository; the script talks to the shop through `docker exec`.

```bash
export MN_SHOP_CONTAINER=<your shop container>    # required, no default
docker exec "$MN_SHOP_CONTAINER" mkdir /tmp/mn-shop-lock   # take the shop lock (fails if someone holds it)
tests/opensearch/switch.sh on                     # [--throw=0|1] [--no-refresh]
tests/opensearch/switch.sh status                 # "state: on"
# ... integration runs, measurements ...
tests/opensearch/switch.sh off                    # always, also after a failure
tests/opensearch/switch.sh status                 # must say "state: off"
docker exec "$MN_SHOP_CONTAINER" rmdir /tmp/mn-shop-lock   # release only a lock you took
```

- `on` and `off` refuse to run without the lock (`/tmp/mn-shop-lock` in the shop container). The script never takes or releases it: the slot (lock → on → work → off → release) belongs to the caller (LRN-0003).
- Every slot that switched OpenSearch on ends with `off` and a `status` showing `state: off`.
- `--throw=0|1` sets `SHOPWARE_ES_THROW_EXCEPTION` (default `1`, the throwing mode). With `1` core throws on an OpenSearch error (the placement is emptied, R6); with `0` core falls back to MySQL.
- `--no-refresh` leaves out `refresh_after_bulk` (prod-like refresh, for performance runs). Integration runs need the default: documents a test writes are searchable at once.
- Run `seed-catalogue.php seed` while OpenSearch is off, then `on` (it indexes everything). The seed writes `product.sales` with SQL, so documents written during a seed with OpenSearch on are stale until `es:index`.

Environment: `MN_SHOP_CONTAINER` (required, the shop container's name; `switch.sh` exits 2 without it), overrides: `MN_SHOP_ROOT` (`/var/www/html`), `MN_OPENSEARCH_CONTAINER` (`mn-opensearch`), `MN_OPENSEARCH_VERSION` (`2.19.4`), `MN_SHOP_LOCK` (`/tmp/mn-shop-lock`), `MN_STOREFRONT_URL` (`http://localhost/`, as seen from the shop container).

## What `on` and `off` change

`on`:
1. saves `.env.local` and `config/packages/zz_mn_opensearch_test.yaml` (or notes they are absent) with their SHA-256 in `var/mn-opensearch-switch/` inside the shop;
2. starts `mn-opensearch` (`compose.yml`: OpenSearch 2.19.4, single node, security plugin off, heap 1 GB) in the shop container's network namespace: the shop reaches it at `http://127.0.0.1:9200`, no port is published, the shop container's own configuration is not changed;
3. appends a marked block to `.env.local`: `SHOPWARE_ES_ENABLED=1`, `SHOPWARE_ES_INDEXING_ENABLED=1`, `OPENSEARCH_URL=http://127.0.0.1:9200`, `SHOPWARE_ES_THROW_EXCEPTION=<throw>`;
4. writes `config/packages/zz_mn_opensearch_test.yaml` (`elasticsearch.refresh_after_bulk: true` unless `--no-refresh`; 1 shard, 0 replicas, so the single node is green);
5. deletes the compiled containers of all kernels (`var/cache/*/Shopware_Core_Kernel*Container.php*`, LRN-0016) and runs `cache:clear`;
6. runs `bin/console es:index --no-queue`, refreshes, checks the product alias and its document count, and that the storefront answers 200;
7. writes the marker `var/mn-opensearch-switch/complete`.

Any error, and `INT`, `TERM` or `HUP`, after step 1 runs `off` from a trap. `kill -9` can't be trapped: then `status` says `state: inconsistent`, and `off` restores from the saved originals.

`off` stops a running `es:index` of an interrupted `on`, restores both files byte for byte (checked against the saved SHA-256; a file that was absent is deleted), deletes the compiled containers, clears the cache, removes the OpenSearch container (and with it the index), deletes the saved originals and checks that the storefront answers 200. If restoring fails, the originals stay in `var/mn-opensearch-switch/` and `off` exits 1.

`status` needs no lock. `state: on` means a finished `on`, OpenSearch answering and the product alias present; `state: off` means no switch block, no config file, no saved originals and no container; anything else is `state: inconsistent` (exit 1): run `off`.

## Checks

- Index complete: `php tests/perf/seed-catalogue.php <shop root> status` (in the shop container) prints, with OpenSearch on, the product index's document count against the product rows core indexes, for all products and the perf products (`openSearch.complete`). Core leaves out parents of variants (unless the parent is displayed) and products without a sales channel visibility; `bin/console es:status` counts differently.
- Tests: `tests/Integration/OpenSearch/*Test.php` skip without OpenSearch and fail with `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`.

## Outage check (R6)

`tests/opensearch/outage-check.sh` makes the R6 pass repeatable: it requests the rule-based surfaces while OpenSearch is healthy, stopped, paused or switched off for core, and keeps the raw output on the Docker host. It runs on the host from the plugin repository; the shop side is `tests/opensearch/outage-check.php` (run by the script inside the container).

```bash
docker exec "$MN_SHOP_CONTAINER" mkdir /tmp/mn-shop-lock     # the slot
docker exec -u www-data -w /var/www/html "$MN_SHOP_CONTAINER" php custom/plugins/MnRecommendations/tests/perf/seed-catalogue.php /var/www/html seed --products=1000 --orders=5000
tests/opensearch/switch.sh on                                # [--throw=0|1]
tests/opensearch/outage-check.sh healthy  --out ~/mn-evidence/r6
tests/opensearch/outage-check.sh stopped  --out ~/mn-evidence/r6   # --app-env=prod for the HTTP cache check
tests/opensearch/outage-check.sh paused   --out ~/mn-evidence/r6   # [--max-time=30]
tests/opensearch/outage-check.sh database --out ~/mn-evidence/r6
tests/opensearch/switch.sh off && tests/opensearch/switch.sh status
# remove the perf seed (seed-catalogue.php ... remove), release the lock
```

**Preconditions** (it refuses otherwise): the shop lock exists, `switch.sh status` says `state: on`, the 1,000-product perf seed exists (at least 1,000 `MNPERF-P-*` rows and its state file), no earlier outage check was left unfinished and no interrupted `measure.php` run left placement settings set aside (`placementSnapshot`; checked before anything changes), and the shop's copy of `outage-check.php` is identical to the repository's (sync the plugin first). It doesn't change the throw mode: run `switch.sh on --throw=0` for core's fallback. `--app-env=prod` runs the whole pass in prod (core's HTTP cache as in a live shop; a dockware shop's `.env` has `APP_ENV=dev`, where in-process caching differs): it appends `APP_ENV=prod` to `.env.local` (saved with its SHA-256 first), deletes the compiled containers, clears the cache and reloads PHP-FPM, and restores `.env.local` byte for byte at the end. The pass's JSON records what PHP-FPM sees (`APP_ENV`, `SHOPWARE_HTTP_CACHE_ENABLED`, `SHOPWARE_ES_ENABLED`, `SHOPWARE_ES_THROW_EXCEPTION`).

**One pass:**
1. `prepare`: sets the perf sales channel's placement settings aside (key `placementSnapshot` of `var/mn-recommendations-perf.json`, as `measure.php` does, so `seed-catalogue.php remove` restores them after a crash), points `cart`, `offcanvasCart` and `checkout` to "MNPERF ruleBased", sets the layouts of the perf product and its parent aside (`outageLayoutSnapshot`, also "none") and gives both the fixed rule-based layout (through the DAL, while OpenSearch is healthy);
2. `sessions`: logs the perf customer in to the storefront and the Store API, puts the 10 cart products into both carts, resolves the product's SEO URL (cookie jar and context token stay in `var/mn-outage-check`, mode 0700, never printed);
3. phase `before` (healthy), then `cache:clear:http`;
4. the mode's change: `healthy` nothing (a control), `stopped` `docker stop mn-opensearch` (connection refused), `paused` `docker pause mn-opensearch` (a hang: the socket accepts, nothing answers), `database` appends `SHOPWARE_ES_ENABLED=0` to `.env.local` (saved with its SHA-256 first), deletes the compiled containers, `cache:clear`, reloads PHP-FPM;
5. phase `during`;
6. the change undone (`docker start` / `docker unpause` and wait for the cluster and the product alias; `.env.local` restored and checked byte for byte, cache cleared, PHP-FPM reloaded);
7. phase `after`, **without** clearing the HTTP cache: a product page stored during the outage shows up here as a cache hit without products;
8. restore (placements, the layouts as they were, the customer's carts, `var/mn-outage-check`), `cache:clear:http`, `switch.sh status`.

Each phase requests, in this order: `cart`, `offcanvasCart`, `confirm` (logged-in customer, 10 products), `product` and `productRepeat` (the product page with the fixed rule-based element, a guest without cookies; the repeat shows whether the first response was stored in the HTTP cache) and `storeApiCart` (`GET /store-api/mn-recommendations/placement/cart` with the customer's context token). Every request is capped with curl's `--max-time` (default 30 s): a hang is recorded as `timedOut: true` instead of waiting for the web server's 300 s. Each timed-out request keeps one PHP-FPM worker waiting until OpenSearch answers again; dockware's pool has 5 (`pm.max_children`), so in `paused` the `during` phase leaves out `productRepeat`.

A trap (`EXIT`, `INT`, `TERM`, `HUP`, also when the signal goes to the whole process group, e.g. Ctrl-C in a terminal: the log's `tee` ignores the signals and `SIGPIPE` is ignored) always undoes the change; while the main path undoes it (step 6) the signals are ignored, as in `switch.sh off`. Log times carry their UTC offset (the container's PHP and the host can use different time zones). Undoing the change means starting or unpausing `mn-opensearch` and restoring `.env.local`; then the trap restores placements and layout. It does not restore them while OpenSearch or `.env.local` isn't back (the product write would need the index): it says so and exits 1. After `kill -9`, or when the cleanup reports a problem, run `tests/opensearch/outage-check.sh recover` (lock needed).

**Output** in `--out` on the host (never only in the container), per pass `outage-<yyyymmdd-hhmmss>-<mode>`:
- `.ndjson`: the raw lines as the container wrote them, one per request, plus one environment line and one log line per phase. Kept even when the pass is interrupted.
- `.json`: the pass: `mode`, `date`, `interrupted` (a phase is missing), `environment` (of the first phase) and `environmentByPhase` (`APP_ENV`, `SHOPWARE_HTTP_CACHE_ENABLED`, `SHOPWARE_ES_ENABLED`, `SHOPWARE_ES_THROW_EXCEPTION` as PHP-FPM sees them when the phase starts; `database` shows `SHOPWARE_ES_ENABLED: "0"` in `during`), `results`, `logs`, `summary` (one line per request). Each entry of `results`: `phase` (`before`, `during`, `after`), `surface`, `path`, `status` (0: no response), `seconds` (total), `ttfbSeconds`, `timedOut`, `curlError`, `markerPresent` (the placement's or element's marker; Store API: a recommendation response), `productIds` (the rule-based items of "MNPERF ruleBased" in page order; Store API `products[].id`), `cacheControl`, `age` (null: no header), `symfonyCache`, `bytes`, `at`. Each entry of `logs`: `phase`, `openSearchQueries` (OpenSearch's own `query_total` over all indices, after minus before the phase; `null` when it doesn't answer within 3 s, as in `stopped` and `paused`; `0` in `database`'s `during` proves the database served every search), `elasticsearchCritical` (Shopware's `elasticsearch.CRITICAL` entries written to `var/log/elasticsearch_*.log` during the phase: one per failed OpenSearch call), `pluginWarnings` (the plugin's "candidate search through OpenSearch failed" warning; not written by Shopware's default prod logging) and `byFile` (both counts per log file; the same entry is in several files, e.g. `elasticsearch_prod-<date>.log` and `prod-<date>.log`).
- `.log`: everything the script printed.

**`age` is no cache-hit marker:** a freshly rendered product page (0.3 s) can carry `Age: 4`, and a page rendered after the outage `Age: 10`. Probably Shopware merges the age of cached ESI fragments (header, footer) into the page's `Age` (an inference, not checked in core). Judge a hit by `seconds` (a hit takes about 0.01 s in prod) and by `productRepeat`, and judge storage by `cacheControl` (`no-store` on outage-emptied pages since T10) and by the `after` phase's products.

Reading it: `stopped` with throw = 1 shows `during` with status 200, `markerPresent: false` and no products on the storefront surfaces, `products: []` from the Store API, and one critical entry per request; with throw = 0 the `during` ids equal `before`. `paused` shows `timedOut: true`. `database` shows the same ids as `before` (the database search). `after` shows whether every surface has its products back.

## Gotchas

- **`es:reindex` / `es:index:cleanup`:** never clean up indices before the new index has its alias. `es:index --no-queue` creates the alias at the end; a cleanup that runs earlier deletes the index being built (it isn't referenced by an alias yet). `switch.sh on` only runs `es:index --no-queue` and checks the alias afterwards.
- The shop container must be running when OpenSearch starts, and if the shop container restarts, OpenSearch loses its network: run `off` and `on` again.
- `SHOPWARE_ES_INDEXING_ENABLED=1` makes every product write in the shop update the index while the switch is on (other users of the shop included): another reason for the lock.
- The integration test kernel reads the shop's `.env` and `.env.local`, so the switch applies to it as well; it runs `APP_ENV=dev` in a dockware shop, so core's `refresh_after_bulk` default for `APP_ENV=test` doesn't apply, hence the config file.
