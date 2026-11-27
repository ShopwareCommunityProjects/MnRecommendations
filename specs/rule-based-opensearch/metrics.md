# Run metrics: FEAT-0009
Written during the flow. Read by /retro and /evolve.

## Gate edits (how much the human changed agent drafts)
| Artifact | Lines changed | Sections changed | Main reason |
|---|---|---|---|
| prd.md | 7 (+4/−3) | frontmatter status; R1 requirement and AC; Decision log | Approved unchanged at the PRD gate; after planning, "above the footer" removed from R1 (architecture open question 5, owner accepted) |
| architecture.md | 8 (+7/−1) | frontmatter status; "Owner answers (2026-11-26)" appended | Owner accepted all 12 open questions as proposed; Q7 test environment done (binlogs purged, Colima VM resized to 64 GB / 8 GB, OpenSearch container approved); design unchanged |
| tasks.md | 0 | none | Approved unchanged |

## Build
| Task | Review rounds | Escalated | Plan deviation | Owned-file violation |
|---|---|---|---|---|
| T1 | 1 (APPROVED; 2 non-blocking findings applied after approval: warning log on no-fallback failure, result-state pin test) | no | minor: `OpenSearchUsage` takes `ProductDefinition`; extra unit case for narrowing on both paths; plugin now logs one warning per request (architecture changed) | no |
| T2 | 2 | no | yes: OpenSearch in tier-app's network namespace (127.0.0.1:9200) instead of a shared network; 1 shard/0 replicas; in-process co-purchase rebuild; `services_resetter` instead of direct breaker reset | no |
| T3 | 1 (APPROVED; 5 minor findings applied after approval: stricter census controls, proven cut-off ties, doc corrections, final --break reruns) | no | yes: census setups in memory (no DB writes); extra R8 run, price modes and guest context | no |
| T5 | 1 (APPROVED; follow-ups applied after approval: MeterProvider restore, cache docblock, per-tab assertions — not re-run live, T8 runs the suite) | no | yes: example placement via Store API route; extra second-kernel R2 test; stricter "on" count | no |
| T4 | 2 | no | yes: `product.sales` set via SQL on own rows (WriteProtected); current-product exclusion only through the element; rule ids set explicitly; no shared seed file | no |
| T7 | 2 | no | yes: R8 with OpenSearch run twice; informational cases in the same runs | no |
| T6 | 2 | no | yes: the criteria title `mn-recommendations::rule-based::candidates` is promised as public (only public addition in 0.6.0; reviewer decision, architecture said no public API) | yes (approved exception: comment-only fixes in T1's CandidateSearchUnavailable.php and RuleBasedType.php) |
| T8 | – (acceptance; escalated to the owner) | yes (2026-11-27: hang blocks until web server timeout, outage-emptied element HTTP-cached, suite red with OpenSearch on; owner: no time limit, keep cache fix; plan amended with T10–T13, T9 withdrawn) | – | – |
| T10 | 1 (APPROVED; 2 wording fixes in the test docblock/message applied after approval) | no | no | no |
| T12 | 2 | no | no | yes (approved exception: one caching bullet in docs/store-api.md) |
| T11 | 2 | no | yes: outage script extras (`--app-env=prod`, `recover`, before/after phases, query counts, layout snapshot) | no |
| T13 | 1 (APPROVED; 5 minor wording fixes applied after approval) | no | minor: extra OpenSearch off/on cycle for seeding; R2/R7 env change by hand with hash-checked restore | no |

## Outcome
- Acceptance criteria met first time:
- Acceptance criteria needing rework:
- Total escalations to user:
- agent-stack plugin version: 1.0.0
