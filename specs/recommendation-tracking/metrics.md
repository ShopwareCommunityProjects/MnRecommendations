# Run metrics: FEAT-0004
Written during the flow. Read by /retro and /evolve.

## Gate edits (how much the human changed agent drafts)
| Artifact | Lines changed | Sections changed | Main reason |
|---|---|---|---|
| prd.md | 1 (status only) | front matter | none; owner approved the draft unchanged (status set by the agent on owner request); after approval at architecture review: R24 added (+ AC, R11 sentence, decision log), owner request "tracking on/off per sales channel, default off" |
| architecture.md | +12 / −8 | 7 Consent entry, 8 switch → setting, APIs, conventions, risk 4, verification, traceability, Q3/Q5 resolved | owner added R24 (tracking on/off per sales channel, default off) at review; edits made by the agent on owner request |
| tasks.md | +13 / −11 | T1, T4, T11, T12 (+ table rows) | same: R24 |

## Build
| Task | Review rounds | Escalated | Plan deviation | Owned-file violation |
|---|---|---|---|---|
| T1 (with T2, one run) | 2 (round 2 checked by the orchestrator: small fixes) | no | page-type rule in parser; test helper trait; cookie placement encoding added to the T1 fixture | none (FoundationTest left to the orchestrator) |
| T2 | 2 (same run) | no | example placement check moved to T11 (example not installed in the shop) | none |
| T4 (with T5, one run) | 2 (round 2 checked by the orchestrator) | no | visit rule without visit-start field (30 min idle / 24 h); setConsent upgrades to 7 days | none (orchestrator fixed BeaconParser /D, T3/T11 done-when extended) |
| T5 | 2 (same run) | no | storefront-only attribution (admin/Store API orders skipped), clock-skew rule, one multi-row insert per order | none |
| T6 | 2 (round 2 checked by the orchestrator) | no | extra StatisticsFixturesTrait; distinct orders aggregated in PHP instead of COUNT(DISTINCT) (T10 measures); period clamped; top-10/others server-side | none (helper trait outside owned list, accepted) |
| T3 | 1 (approved; 3 small follow-ups applied before commit) | no | thresholds 0..1 in 0.01 steps (tall roots); page type from activeRoute; stub extended | none |
| T7 (with T8, T9, one run) | 0 (no reviewer by sizing rule; orchestrator checked screenshots EN/DE) | no | statistics as a view of the list page; card checks the privilege itself; order origin in block sw_order_line_items_grid_column_payload_options | none |
| T8 | 0 (same run) | no | isLoading prop | none |
| T9 | 0 (same run) | no | see T7 | none |
| T10 | 0 (measurement task, no reviewer) | yes: statistics read > 1 s from 90 days → owner chose to speed it up (T10b) | 5th sales channel created by the seed; in-process timing | none |
| T10b (added task) | 1 (approved; follow-ups applied) | no | rollup marker as its own table; monthly series > 92 days; STRAIGHT_JOIN | 3 test files outside owned list (consequences of the change) |
| T11 | 0 (acceptance task, no reviewer) | no | extra bot-UA and tall-root/92-120-day checks | none |
| T12 | 0 (done by the orchestrator, sizing rule) | no | – | none |

## Outcome
- Acceptance criteria met first time: all 24 met at acceptance (T11, verification.md); none failed in the browser/admin check
- Acceptance criteria needing rework: R13 (month overflow in the purge, T1/T2 review), R4/R5 (admin and Store API orders were attributed; clock skew; deleted-setup order, T4/T5 review), R1 (thresholds for tall roots, removed roots, T3 review); the statistics-read volume target (constraint, not an AC) failed in T10 and needed the added task T10b; R24 was added after PRD approval
- Total escalations to user: 1 (T10: statistics read > 1 s → owner chose to speed it up first); 1 scope addition by the owner at architecture review (R24)
- Agents: 9 implementer runs (incl. review follow-ups as continuations), 5 reviewers (T1+T2, T4+T5, T6, T3, T10b), 0 escalations from 2-round limits; T12 and the docs/system update done by the orchestrator
- agent-stack plugin version: 1.0.0 (5d5c15c)
