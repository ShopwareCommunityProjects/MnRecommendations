# Run metrics: FEAT-0002
Written during the flow. Read by /retro and /evolve.

## Gate edits (how much the human changed agent drafts)
| Artifact | Lines changed | Sections changed | Main reason |
|---|---|---|---|
| prd.md | 1 | front matter only (status) | approved without content changes |
| architecture.md | 12+/1- | status, new "Resolved" section | owner accepted all six open-question proposals (R7 full width only) |
| tasks.md | 0 | — | unchanged |

## Build
| Task | Review rounds | Escalated | Plan deviation | Owned-file violation |
|---|---|---|---|---|
| T1 | 1 (+1 follow-up after approval) | no | yes (minor: empty() 3rd arg, own migration column check) | no |
| T14 | 1 (+1 follow-up after approval) | no | yes (task added during build; own services file) | no (ownership extended at review) |
| T8 | 1 (+1 follow-up after approval) | no | yes (canvas demo boxes, extra help text, sidebar preview unchanged) | no |
| T9 | 1 (+1 follow-up after approval) | no | yes (sync save, mt-modal, intro card, channel-name labels) | no |
| T11 | 2 | no | yes (search filter fix for FEAT-0001 bug, #grid slot, ACL bindings fixed) | no |
| T3 | 2 | no | yes (perf baseline deferred to T6; theme-specific fixes kept outside the repo by owner decision; owner decisions 10, 13) | no |
| T4 | 2 | no | yes (whole-card class on wrapper, extra box class, compact add-to-cart styles; measurement dropped by owner) | no |
| T5 | 1 (+ small test fix by orchestrator) | no | yes (LayoutOptions::fromQuery/jsonSerialize; element Store API data gains layout.boxSettings) | no |
| T12 | 0 (orchestrator, no reviewer, owner 2026-11-24) | no | yes (R9 integration proof moved to T13) | no |
| T2 | 2 | no | yes (own throwaway channel, environment fingerprint, CI leg enforcement granted) | no (workflow granted by orchestrator) |
| T10 | 1 (+1 follow-up after approval) | no | yes (leave prompt via core pattern, extra view prop, internal block names changed) | no |
| T7 | 1 (+1 follow-up after approval) | no | yes (minor: extra pure exports, validate semantics chosen = T1's) | no |
| T13 (with T6) | 0 (no reviewer, owner 2026-11-24) | no | yes (query count via MySQL `Questions` instead of a DBAL logger; timing test opt-in; restore-fix test dropped after the owner's test-sizing note; example plugin's composer constraint widened only in the test shop's copy to install it) | no |

## Outcome
- Acceptance criteria met first time: R1, R2, R3, R5, R8, R9 (backend and rendering), R10, R13.
- Acceptance criteria needing rework: R6 (T4 round 2: the whole-card link covered the tax/shipping link in compact boxes without image), R11/R12 (T11 round 2: ACL props let viewers edit and delete; list search fixed), R7 (constants reworked in T3 round 2 for German texts and all price shapes; final stylesheet not measured, owner decision).
- Not met / open at T13: R7 not measured with the final stylesheet (indication only); the example plugin's `composer.json` constraint excludes 0.2.0 (CI's example install step fails until fixed).
- Total escalations to user: 6 owner decisions during the build (architecture "Resolved" 9, 10, 13, 15, 16, 17), plus the admin-user request of T4 that led to 16.
- agent-stack plugin version: 1.0.0 (git 5d5c15c)

## Agent-behavior observations (for /evolve)
- Owner, 2026-11-24: the agent split is too fine for a plugin of this size (~45 subagent runs, ~6M tokens for 13 requirements). Decide the number of agents before /build: 3–5 vertical-slice tasks for small features, reviewers only for risky parts (logic, permissions, legal price info, migrations, performance), no implementer/reviewer cycles for one-line follow-ups or doc tasks, sequential runs in a shared test shop.
- Applied for the rest of FEAT-0002: T6 merged into T13 (one agent), T12 done by the orchestrator without a separate reviewer; T5 keeps implementer + reviewer.
- (retro) Orchestrator mistakes: a `git commit -a` swept in files of a running task; a scripted edit put task notes into the wrong section of tasks.md; the version bump missed the example plugin's constraint.
- (retro) Missing verification prerequisites (admin login) surfaced only during build; T4 correctly reported "not met" instead of working around it, but the plan should have settled it (LRN-0029).
- (retro) Positive: T11 and T14 implementers found three live 0.1.0 bugs on their own.
