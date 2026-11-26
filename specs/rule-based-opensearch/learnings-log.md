# Learning candidates: FEAT-0009
Raw log written during /build. Reviewed by /retro. Not read by other features.

| When | Task | Source | Observation |
|---|---|---|---|
| 2026-11-26 | T1 | implementer surprise | Core's `ElasticsearchEntitySearcher` returns results without `loaded-by-elastic` for `limit === 0` and `EmptyQueryException` (term searches) without failing; "no state = core fell back" is only safe for criteria with limit ≥ 1 and no term. |
| 2026-11-26 | T1 | implementer surprise | `ElasticsearchHelper::setEnabled()` is `@internal` and flips search and indexing together. |
| 2026-11-26 | T1 | implementer surprise | Unit tests can run from a private copy in the container (`/tmp/<dir>`, `SHOPWARE_DIR`) without the shop lock: the shop's autoload doesn't map the plugin namespace. zsh doesn't word-split a command held in `$VAR`; use a function. |
| 2026-11-26 | T1 | implementer note | Any `\Throwable` on the OpenSearch path (also a throwing criteria listener) is treated as an OpenSearch failure and empties the placement; on MySQL it propagates. A failure in one source empties the whole result. Breaker is per request (`kernel.reset`): tests must reset services between requests. |
| 2026-11-26 | T1 | reviewer [LEARNING] | A catch that wraps a core repository call also catches listener and fallback errors outside the subsystem it is meant for; log at the catch or narrow it, so nothing is swallowed without a trace. |
| 2026-11-26 | T1 | reviewer [LEARNING] | When the plugin copies a core constant to avoid a hard dependency on an optional package, pin it to the original in a dev-only test. |
| 2026-11-26 | T1 | cross-task | Breaker resets only on `kernel.reset`; in the integration kernel it can leak between tests. T2's `OpenSearchTestCase` must reset `OpenSearchUsage` in setUp/tearDown. Locked-rule contexts (>100 rules) are a known R3 non-parity case for T4/T6 (core never locks rules). |
| 2026-11-26 | T2 | implementer surprise | Core doesn't index parent products that have variants (unless displayed); compare document counts with core's own condition (`ElasticsearchProductDefinition`), not with product rows; `es:status` counts differently again. |
| 2026-11-26 | T2 | implementer surprise | The DAL appends `::search-ids` to the criteria title in SQL; match the title plus any `::` suffix when counting queries. |
| 2026-11-26 | T2 | implementer surprise | tier-app sits on Docker's default bridge (no name lookup); the OpenSearch container joins its network namespace (`network_mode: container:tier-app`, `127.0.0.1:9200`); after a tier-app restart run `switch.sh off` then `on`. |
| 2026-11-26 | T2 | implementer surprise | `SET SESSION sql_log_bin = 0` works for the dockware user: a 1,000/5,000 seed + remove wrote 0 bytes of binlog vs 57 MB with binlog. `es:index --no-refresh` shows 0 documents until a refresh. |
| 2026-11-26 | T2 | implementer surprise | Host has `docker-compose` (Homebrew), no `docker compose` plugin; files copied with `docker cp` are root-owned and need `docker exec -u root` to delete. |
| 2026-11-26 | T2 | reviewer [LEARNING] | A restore script must decide from a complete, atomically written manifest, and its checksum check must fail when the expected value is empty; otherwise the safety check passes exactly when the backup is missing (LRN-0043). |
| 2026-11-26 | T2 | reviewer [LEARNING] | A test-data script that turns off binlogging or writes in bulk needs a guard inside the script (lock dir or explicit env), not only a comment or a packaging exclude. |
| 2026-11-26 | T2 | second review round | Round 2 after switch.sh could delete .env.local after a failed save (empty-manifest check passed), second Ctrl-C could kill the restore, no in-script guard in the perf seed, CI install step differed, conflicting binlog flags accepted. |
| 2026-11-26 | T2 | implementer surprise | Passing host-side variables into `docker exec … sh -c` made restore logic error-prone; pipe the script with `docker exec -i … sh -s -- args` and a quoted heredoc. |
