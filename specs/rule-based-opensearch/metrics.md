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
- Acceptance criteria met first time: 10/11 at the first acceptance (T8, 2026-11-26): R1–R5 and R7–R11 met (R8 from T7, R10/R11 with doc corrections). After the amendment, all 11 met at re-acceptance (T13, 2026-11-27), R6 "met as amended".
- Acceptance criteria needing rework: R6 (T8: a hanging OpenSearch blocked requests until the web server's 504 — the plan assumed "one timeout per request" without testing it; an outage-emptied element was HTTP-cached; owner amended R6: hang follows Shopware's default and is documented, emptied placements get no-store via T10). Found at review before acceptance: R3 (T4: group-level parity could hide variant-level filter bugs; price cases without a full cart), R11/R6 docs (T6: listener-error behaviour, an unpromised identifier recommended; T12: hang scope too narrow), R8/R9 write-up (T7: R9 over-claimed, outlier cause unproven), test tooling safety (T2 switch.sh could delete .env.local; T11 outage script left the shop changed on a process-group signal). Also at T8: the full suite was red with OpenSearch on (PriceRuleScopeTest + breaker leaking across classes), fixed by T11.
- Total escalations to user: 2 — T8 acceptance (owner: no plugin time limit, keep the cache fix; T9 withdrawn, T10–T13 added) and the follow-up choice of the time-limit design (owner rejected a plugin layer in front of every database search). Orchestrator decisions without escalation: owned-file exceptions T6 (comments) and T12 (store-api.md); criteria title promised as public API (T6 reviewer, reported to the owner).
- Review rounds: 6 of 12 reviewed tasks approved in round 1 (T1, T3, T5, T10, T13 with minor follow-ups applied after approval), 6 needed round 2 (T2, T4, T6, T7, T11, T12); none needed a third. T3b not needed (early gate passed); T9 withdrawn.
- Performance: 50,000 products with OpenSearch +65.7 to +79.1 ms on cart paths (R8 ≤ +100 met), MySQL +201.6 to +238.3 ms; 0 candidate queries on MySQL with OpenSearch on.
- agent-stack plugin version: 1.0.0
