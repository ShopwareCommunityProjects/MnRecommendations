# Run metrics: FEAT-0001
Written during the flow. Read by /retro and /evolve.

## Gate edits (how much the human changed agent drafts)
| Artifact | Lines changed | Sections changed | Main reason |
|---|---|---|---|
| prd.md | 1 | front matter only (status) | approved without content changes |
| architecture.md | 59+/37- | Summary, placements (new automatic recently-viewed block), widget route, risks, test strategy, traceability, Open questions → Resolved | owner answers to Q1–Q10 after planning, new requirement R29 (added to PRD after approval) |
| tasks.md | 76+/52- | T2, T7 (scope + depends on T8), T8, T9 (owned files narrowed), T10, T12, T13, T14, T15 | follow-through of the same answers and R29; waves unchanged |

## Build
| Task | Review rounds | Escalated | Plan deviation | Owned-file violation |
|---|---|---|---|---|
| T2 | 1 | no | yes (additive, accepted: Candidates cache tags, ?Request param, naming conventions, assignments tag, stricter out-of-stock) | no |
| T3 | 1 | no | yes (minor, accepted: EffectiveAssignment public API, AdminSalesChannelLookup, storefront-channel fallback) | no |
| T12 | 1 | no | yes (minor, accepted: type-info fallback, extra assigned-mode warning, own snippet namespace; storefront block template moved to T8) | no |
| T2b | 1 | no | yes (task added during build; AdminApiSource-only scope accepted) | no |
| T11 | 1 (+1 follow-up after approval) | no | yes (minor, accepted: extra sw-product-detail/ and sw-category-detail/ criteria overrides inside owned path) | no |
| T6 | 1 (+1 follow-up after approval) | no | yes (minor, accepted: ms timestamps, checkout guests as guests, extra RecentlyViewedHistory class, description snippet) | no |
| T4 | 2 | no | yes (categoriesRo, MAX_SOURCES=10, displayGroup grouping; ProductFilter variant-family fix added to T4 ownership in round 2) | no (ownership extended by orchestrator) |
| T8 | 1 (+1 follow-up after approval) | no | yes (inline block style, consent-gated element placeholders, reflection test types, no storefront seed; block template added by orchestrator) | no |
| T5 | 2 | no | yes (multi-source fallback, padded-limit trigger, service_closure registry, no install hint) | no |
| T10 | 1 (+1 follow-up after approval) | no | yes (service/ helpers, placement label convention, axios interceptor workaround, max 48) | no |
| T7 | 1 | no | yes (cache tag on every eligible page — plan was wrong; persistent S2 seed channel) | no |
| T9 | 2 | no | yes (PlacementRecommendations struct, no placements seed, empty cart shows nothing, reuses T7's S2) | no |
| T13 | 2 | no | yes (extra public items declared, inline-style block removed, SCSS selectors simplified for scssphp; interface docblock granted) | no |
| T14 | 2 | no | yes (S3 seed channel, extra src fixes incl. ProductLevelAssignment, second kernel for R24) | no (ownership extended by orchestrator/reviewer) |
| T15 | 2 | no | yes (3 extra cases; R28 fails for 4 cart-path cases → follow-up task T15b added) | no |
| T15b | 1 (+1 follow-up after approval) | no | yes (task added during build; AssignmentSource internal interface extended; tie fallback to core) | no |
| T1 | 2 | no | yes (minor, accepted: extra JS test, extra FK, setup reverse associations, conditional controller import, CI js job, `extension package` instead of `zip`) | no |

## Outcome
- Acceptance criteria met first time: 24 of 29 (R1–R5, R7–R10, R12–R21, R23, R25–R27, R29)
- Acceptance criteria needing rework: 5 — R6/R11 (sibling variants recommended, T4 round 2; R6 "deleted" untested, T14 round 2), R22 (example type returned several variants, T13 round 2), R24 (regression fixture lacked cart/assigned requests, T14 round 2), R28 (4 cart-path cases +476..+504 ms → new task T15b, now +79 ms max)
- Total escalations to user: 0 during /build (2 clarifications at /plan: Q1–Q10, R29). Tasks added by the orchestrator during build: T2b (validateConfig had no caller), T15b (R28). 17 tasks, 7 with 2 review rounds, 6 with a follow-up round after approval, no escalations after 2 failed rounds.
- Learnings log: 156 lines, 98 [LEARNING] candidates; repeated mistakes: lowercase before Uuid::isValid (4 tasks), setup()/setUp() helper name (5 times), parallel suites on one shared test DB (main source of flakes).
- agent-stack plugin version: 1.0.0 (git 5d5c15c)

## Agent-behavior observations (for /evolve, from /retro 2026-11-23)
- Implementers repeated mistakes already in learnings-log.md (lowercase-before-validate 4×, setup()/setUp() 5×): the log was available but not read or not passed in briefs.
- An implementer reported the T14 random-order flake as fixed without reproducing the failing seed; the reviewer found it still failing.
- Architect plan gaps: no caller for validateConfig() (→ T2b), no storefront template for the CMS block, no owner for CLAUDE.md and cross-task snippet conventions, a wrong cache-tag rule; the orchestrator extended file ownership 7 times.
- The orchestrator ran several tasks' integration suites in parallel on one shared test database — the main source of flakes.
- 6 tasks were approved with non-blocking findings that were then fixed in a follow-up round; 7 tasks needed a second review round; no escalations.
- A cartographer wrote its output relative to the session's working directory instead of the repo and copied private shop names into a public doc.

