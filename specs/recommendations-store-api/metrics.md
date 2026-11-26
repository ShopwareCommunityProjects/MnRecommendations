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
- Acceptance criteria met first time:
- Acceptance criteria needing rework:
- Total escalations to user:
- agent-stack plugin version: 1.0.0
