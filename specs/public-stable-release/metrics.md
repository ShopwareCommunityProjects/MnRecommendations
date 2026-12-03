# Run metrics: FEAT-0010
Written during the flow. Read by /retro and /evolve.

## Gate edits (how much the human changed agent drafts)
| Artifact | Lines changed | Sections changed | Main reason |
|---|---|---|---|
| prd.md | 7 (+6/−5 incl. status) | frontmatter status; Non-goals; R2 and its AC; Open questions; Decision log | Owner answered the two open questions after the draft (commit email m.naczenski@shopware.com; no GitHub release zip yet); otherwise approved unchanged |
| architecture.md | owner answers appended | frontmatter status; "Owner answers (2026-11-27)" | Owner approved; Q1/Q2 confirmed as proposed (package `mnaczenski/recommendations`, repo `github.com/mnaczenski/MnRecommendations`); Q3–Q18 accepted as proposed |
| tasks.md | 0 | none | Approved unchanged (repository URL replaced only in prd/architecture/metrics) |

## Build
| Task | Review rounds | Escalated | Plan deviation | Owned-file violation |
|---|---|---|---|---|
| T1 | 0 (no reviewer by sizing rule: metadata only; orchestrator checked the diff) | no | minor: `composer validate --strict` needs `--no-check-version` (plugins need the `version` field) | no |
| T6 | 1 (APPROVED; 4 small fixes applied after approval, not re-reviewed) | no | minor: four storefront plugins scanned (plan said three); stricter stale-row checks | no |
| T4 | 1 (APPROVED; 3 small fixes applied after approval, not re-reviewed) | no | yes: js job not per version; German storefront domain added by SQL in CI; version check and min-test floors added | no |
| T3 | 1 (APPROVED; 7 follow-ups applied after approval and re-checked by the reviewer) | no | minor: browser check deletes via the Admin API; live repair run before integration runs | no |
| T2 | 2 (plus one small fix after approval: history mode flags compressed blobs) | no | yes: filter-repo not run (install blocked by the permission check); verifier proven against plumbing and fast-export replays, real positive control moved to T8 step 4a; extra `table` mode | no |
| T5 | 2 (plus one changelog line after approval) | no | yes: verdict "widen" added (docs-only public additions: event constructors, EffectiveAssignment factories, entity getters/setters, translation fields, JS selectors) | no |
| T7 | 2 | no | yes: found two CI blockers → orchestrator added T7b; 6.7.14 install not possible locally (no image); whole-tree term scan left to T8 (52 known hits in older files) | yes (approved exceptions: example composer.json rename, extending.md section removal, .gitignore, test script defaults — owner decisions) |
| T7b (added) | 0 (no reviewer by sizing rule: small, both legs verified with break runs; orchestrator checked the diff) | no | added task | no (CLAUDE.md rows applied by the orchestrator after the agent declined) |
| T8 | 1 (APPROVED; 3 non-blocking findings: stale control rule and rules-retention wording in RELEASING.md → T9, one ungrammatical replacement in old history only) | no | minor: the positive-control neutral rule `FEAT-0010` now matches RELEASING.md and tests/release (allowed-paths fail), so an allowed-path token was used; filter-repo from a system install, not a venv; rule files deleted from scratch instead of kept in the backup; `user.name` set locally as well | no |
| T9 part 1 (CI fixes) | 0 (no reviewer: test and CI fixes, each reproduced or break-run locally where possible; owner pushes, CI confirms) | no | minor: first public CI run red in 5 jobs: 1 CI-kernel timing race (query counts), 2 core differences 6.7.14 vs 6.7.16 in test data (storefrontUrl check, hidden SEO categories), 1 CI shop without theme, 1 allow-list gap; no plugin bug; RELEASING.md follow-up from T8 done | no |
| T9b (added) | 0 (no reviewer by sizing rule: URL and docs changes, read-only GitHub checks; orchestrator checks the diff) | no (4 owner follow-ups relayed by the orchestrator, all answered 2026-11-30: visibility public, contribution rules adopted, security channel Shopware's form, package name confirmed, rulesets after the release) | minor: owner answers arrived mid-task in four rounds; organisation guidance changed SECURITY.md's channel and CONTRIBUTING.md; T9b stays `todo` only for its last done-when (CI run in the organisation after the owner's `git remote set-url` and push) | no |
| T9 part 2 (tag gate) | 0 (orchestrator; gate commands only) | no (owner deferred Packagist) | yes: Packagist registration and Packagist install check deferred by the owner; R9/R13 partially met | no |

## Outcome
- Acceptance criteria met first time: 6 of 13 (R1, R2, R3, R4, R5, R8)
- Acceptance criteria needing rework: 6 (R6: T7b plus 6 CI-fix commits after the first public run; R7: second review round for the upgrade note and the "widen" verdict; R10: data page corrected after the observed uninstall; R11: security channel and contribution rules changed after the move to ShopwareCommunityProjects; R12: wording amended to best effort by the owner; R13: RELEASING.md corrected after T8 and rewritten for the organisation in T9b)
- Partially met at closing: R9 (README-only install verified on 6.7.16.0 from a local VCS copy; not from Packagist, not on 6.7.14), R13 (repository and tag exist; Packagist package not registered, owner deferred)
- Total escalations to user: 7 (T2/T8 filter-repo install, T7 owner decisions on removed sections and the example package name, T9b four question rounds, T9 Packagist deferral)
- Added tasks: T7b (CI blockers found at the local gate), T9b (repository moved to the organisation)
- CI: first public run red in 5 jobs (no plugin bug); release commit and tag green on 6.7.14.0 and 6.7.16.2
- agent-stack plugin version: 1.0.0
