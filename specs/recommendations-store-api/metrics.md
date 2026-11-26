# Run metrics: FEAT-0008
Written during the flow. Read by /retro and /evolve.

## Gate edits (how much the human changed agent drafts)
| Artifact | Lines changed | Sections changed | Main reason |
|---|---|---|---|
| prd.md | 1 (status line only) | none (frontmatter status) | Approved unchanged; scope was settled in the interview (owner accepted all PM proposals) |
| architecture.md | 15 (+14/−1) | frontmatter status; Open questions (owner answers appended) | Owner accepted all 10 open questions as proposed; design unchanged |
| tasks.md | 0 | none | Approved unchanged |

## Build
| Task | Review rounds | Escalated | Plan deviation | Owned-file violation |
|---|---|---|---|---|
| T1 | 2 | no | yes: purge handler argument wired from store-api.php (accepted); new column `consent_stated` (accepted); clock wired to global clock | no |
| T4 | 2 | no | yes: malformed application/json gets core's 400 (contract wording to T7); flood counter counts valid events; optional subscriber ctor args | no |
| T3 | 2 | no | yes: storefront half of R9 via RecommendationService instead of a storefront request (accepted); T1 store extended (recordGuestView, nullable transfer customer) under orchestrator exception | yes (approved exception: T1's ApiSessionStore.php and ApiSessionStoreTest.php) |
| T5 | 2 | no | yes: box settings on every recommendation; two lookup queries; 0.4.0 placeholder fields removed from Store API items; closeout filter | no |
| T2 | 2 | no | yes: empty cart keeps box settings; inactive setup presented as unknown; variant sources mapped to parents | no |
| T7 | 2 | no | no (example values edited for readability; order example values illustrative) | no |
| T6 | 2 | yes (owner: R17 report limit absolute → delta) | yes: inactive setup as 'without'; extra storefront baselines; verdict re-judged on existing runs | no |
| T8 | 2 | no | yes: test-only placement via reflection instead of the example plugin; desktop User-Agent on every request | yes (approved exception: one value in docs/store-api.md) |
| T9 | 2 | no | yes: examples/ synced; admin check keeps aside and restores invalid rows of other channels; snapshot before keep-aside | no |

## Outcome
- Acceptance criteria met first time: 21/21 met at acceptance (T9, 2026-11-26). 12 were met without rework at review: R4, R5, R8, R11, R12, R14, R15, R16, R21 and (after test-only fixes) R13, R3, R7.
- Acceptance criteria needing rework (found at review, before acceptance): R9/R10 (T3: register route switched the token before the login event, so the transfer was skipped; clear/withdrawal could be undone by a concurrent record; guest accounts linked), R6 (T5: listener box settings dropped), R1/R7 (T5: closeout filter missing; T2: inactive setup exposed its heading), R2 (T2: empty cart lost box settings), R18 (T2: histories uncovered), R19 (T7: no attribution example), R20 (T8: 204 examples vacuous), R17 (owner changed the report limit from absolute to delta after T6 measured the Store API floor).
- Total escalations to user: 1 (T6, R17 report limit; owner chose a delta limit). Orchestrator decisions without escalation: login consent carry-over rule (T1), owned-file exceptions for T3 (T1 store) and T8 (one guide value).
- Review rounds: every task needed 2 rounds (T1–T9); no task escalated after 2 failed rounds.
- agent-stack plugin version: 1.0.0
