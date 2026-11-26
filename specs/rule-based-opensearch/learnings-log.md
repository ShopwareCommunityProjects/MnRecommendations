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
