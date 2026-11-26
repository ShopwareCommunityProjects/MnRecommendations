# OpenSearch in the test shop (FEAT-0009)

Switches the shared dockware test shop (`tier-app`) to OpenSearch for rule-based candidate searches, and back. Used by the OpenSearch integration tests (`tests/Integration/OpenSearch`), the performance harness (`tests/perf`) and the acceptance checks. Never run it next to a live shop.

## Prerequisites (owner)

- Docker on the host with `docker compose` or `docker-compose` (the test host has only `docker-compose`, from Homebrew), the Docker context of the shop (`colima`).
- Memory: OpenSearch runs with a 1 GB heap and a 2 GB container limit. The Docker VM has 8 GB (Colima, 2 CPUs; the CPU count is kept at 2 so measurements stay comparable with `docs/performance.md`).
- Disk: the image is 2 GB (pulled once; free disk dropped by about 2 GB on 2026-11-26). The index lives in the container layer and is removed by `off`; its size for 50,000 products is recorded by FEAT-0009 T3. The 50,000-product seed itself needs about 6 GB in MySQL (see `tests/perf/README.md`, disk check).
- Approval to switch the shared shop to OpenSearch inside locked slots (given on 2026-11-26).

## Usage

Everything runs on the Docker host from the plugin repository; the script talks to the shop through `docker exec`.

```bash
docker exec tier-app mkdir /tmp/mn-shop-lock      # take the shop lock (fails if someone holds it)
tests/opensearch/switch.sh on                     # [--throw=0|1] [--no-refresh]
tests/opensearch/switch.sh status                 # "state: on"
# ... integration runs, measurements ...
tests/opensearch/switch.sh off                    # always, also after a failure
tests/opensearch/switch.sh status                 # must say "state: off"
docker exec tier-app rmdir /tmp/mn-shop-lock      # release only a lock you took
```

- `on` and `off` refuse to run without the lock (`/tmp/mn-shop-lock` in the shop container). The script never takes or releases it: the slot (lock → on → work → off → release) belongs to the caller (LRN-0003).
- Every slot that switched OpenSearch on ends with `off` and a `status` showing `state: off`.
- `--throw=0|1` sets `SHOPWARE_ES_THROW_EXCEPTION` (default `1`, as tier-app's `.env`). With `1` core throws on an OpenSearch error (the placement is emptied, R6); with `0` core falls back to MySQL.
- `--no-refresh` leaves out `refresh_after_bulk` (prod-like refresh, for performance runs). Integration runs need the default: documents a test writes are searchable at once.
- Run `seed-catalogue.php seed` while OpenSearch is off, then `on` (it indexes everything). The seed writes `product.sales` with SQL, so documents written during a seed with OpenSearch on are stale until `es:index`.

Environment overrides: `MN_SHOP_CONTAINER` (`tier-app`), `MN_SHOP_ROOT` (`/var/www/html`), `MN_OPENSEARCH_CONTAINER` (`mn-opensearch`), `MN_OPENSEARCH_VERSION` (`2.19.4`), `MN_SHOP_LOCK` (`/tmp/mn-shop-lock`), `MN_STOREFRONT_URL` (`http://localhost/`, as seen from the shop container).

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

## Gotchas

- **`es:reindex` / `es:index:cleanup`:** never clean up indices before the new index has its alias. `es:index --no-queue` creates the alias at the end; a cleanup that runs earlier deletes the index being built (it isn't referenced by an alias yet). `switch.sh on` only runs `es:index --no-queue` and checks the alias afterwards.
- The shop container must be running when OpenSearch starts, and if the shop container restarts, OpenSearch loses its network: run `off` and `on` again.
- `SHOPWARE_ES_INDEXING_ENABLED=1` makes every product write in the shop update the index while the switch is on (other users of the shop included): another reason for the lock.
- The integration test kernel reads the shop's `.env` and `.env.local`, so the switch applies to it as well; it runs `APP_ENV=dev` in tier-app, so core's `refresh_after_bulk` default for `APP_ENV=test` doesn't apply, hence the config file.
