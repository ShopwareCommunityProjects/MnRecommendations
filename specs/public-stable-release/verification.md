# Verification: Public open-source release 1.0.0 (FEAT-0010), local gate (T7)

Date 2026-11-27. Content checked: HEAD `ead6bef` (T1–T6 committed) plus T7's uncommitted corrections listed at the end. Everything that can be proven before the owner's first push; R1–R3 belong to T8, the CI parts of R6 and R8 to T9. Like every file of this feature, this one names the live shop's references only by category.

Evidence: `evidence/gate-local.md` (test runs), `evidence/readme-install.md` (throwaway install and uninstall), `evidence/consistency.md` (cross-file check), `evidence/term-inventory.txt` (scanner inventory for T8), `evidence/t7-scripts/` (the scripts used), `evidence/t7-admin/` (screenshots). T3–T4's files: `evidence/r4-*.md|json`, `evidence/ci-local.md`, `evidence/tooling.md`.

## Per requirement

| Req | Status before the push | What was checked | Evidence |
|---|---|---|---|
| R4 | **holds locally** | Full integration suite incl. `SetupDeletionPlacementTest` and the repair migration case green four times (OpenSearch off/on, default/random order); JS 107 pass incl. the R4 tab cases. Browser check and the live leftover row: T3 | `gate-local.md`; `r4-tests.md`, `r4-browser.json`, `r4-live-row.md` |
| R5 | **holds** | README *Limitations* names all three: no time limit for a hanging OpenSearch, not measured above 50,000 products, verified only where CI runs (6.7.14 and the newest 6.7) | `consistency.md` (R5 rows, break run) |
| R6 | **partly (stays partly until T7b); two blockers for the first CI run** | Dev shop 6.7.16.0: unit 504, PHPStan 0 errors, JS 107, admin override check 0 problems, integration 315 with OpenSearch off and on, default and random order, example plugin installed, baselines required, guide check 20/20, skip check with the CI allow lists exit 0. Throwaway static checks: lowest installs `shopware/*` 6.7.14.0, newest 6.7.16.2. **Blocker 1:** the lowest leg's `--prefer-lowest` installs PHPStan 2.1.0 → 21 errors (needs `phpstan/phpstan` `^2.3.2` in `composer.json`). **Risk 2:** 31 unit tests fail with `zend.assertions=1` (stub search results violate core's assertion); passes with `-1`. **T7's own done-when "PHPStan and unit pass on both throwaway legs" is not met** (lowest: PHPStan 21 errors; unit only with `zend.assertions=-1`); moved to T7b. Not possible before the push: everything on GitHub Actions, integration on 6.7.14.0 (no 6.7.14 image locally) | `gate-local.md` |
| R7 | **holds** | `api-review.md` names all 29 classes with the public docblock and covers every section of compatibility.md's *What is public API*; CHANGELOG 1.0.0 names the review and changes; the promise is in compatibility.md; `ExamplePluginTest` green | `consistency.md` |
| R8 | **written, not verifiable** | Tag `1.0.0` (no `v`) in RELEASING.md = workflow trigger `[0-9]+.[0-9]+.[0-9]+` = `composer.json` version = `## 1.0.0`; gate command in RELEASING.md section 4 step 8 | `consistency.md`; T9 |
| R9 | **holds on 6.7.16.0** | Fresh throwaway shop, README only (Packagist replaced by a local VCS copy tagged 1.0.0): `composer require`, install and activate, asset builds, co-purchase command all succeed; a setup appears in the element on the product page and in the cart placement; the administration module lists it, the placements tab shows it active for the cart, the layout editor renders the element. Configuration written through the Admin API, not clicked. 6.7.14: no image, not installed | `readme-install.md`, `t7-admin/` |
| R10 | **holds after one correction** | Uninstall observed after deactivate, after uninstall with `--keep-user-data`, after reinstalling, after uninstall without keeping data and after `composer remove`: tables, config keys (global and per channel), migration rows, scheduled tasks, role privileges, `cms_slot` rows and storefront output. Matches the data page except leftover elements render an empty block wrapper (page corrected); leftover built files added. `DataPageTest` green | `readme-install.md` |
| R11 | **holds** | SECURITY.md: private vulnerability reporting with link, what to include, what happens next (acknowledgement, assessment, fix, disclosure), supported versions. CONTRIBUTING.md: setup, running the tests, test-shop rules (one run at a time, own data and `finally`, compiled container and Twig, extension-only admin build, no built assets), conventions, submitting | `consistency.md` |
| R12 | **holds** | "1.x receives bug and security fixes for 12 months after 2.0.0 is released" in README, compatibility.md and CHANGELOG 1.0.0; SECURITY.md table says the same | `consistency.md` |

## Checklists

**R5 (README *Limitations*):** [x] no plugin time limit for a hanging OpenSearch · [x] not measured above 50,000 products · [x] verified on the supported versions only.

**R9 (README):** [x] installation with Composer · [x] activation · [x] asset builds · [x] update · [x] configuration · [x] supported range · [x] support promise "best effort, no guaranteed response time" · [x] versioning promise · [x] known limitations · [x] uninstalling · [x] links to SECURITY, CONTRIBUTING, data page.

**R11:** SECURITY.md [x] private channel · [x] what to include · [x] what happens next · [x] supported versions. CONTRIBUTING.md [x] set up · [x] test · [x] test-shop rules · [x] submit.

**Cross-task conventions (LRN-0012):** [x] package `mnaczenski/recommendations` and URL `https://github.com/mnaczenski/MnRecommendations` everywhere outside `docs/system/` and `knowledge/` (CHANGELOG names the old name once on purpose) · [x] example package `mnaczenski/recommendations-example` · [x] tag name · [x] range and CI wording in README, compatibility.md, CHANGELOG, CONTRIBUTING, `tests.yml` · [x] 12-month period.

## Term scan (R1, pre-rewrite)

`python3 -I tests/release/check-terms.py files`: exit 1, 52 hits in three categories (shop-name, ssh-alias, workspace-dir), all in 8 files of older features: `specs/INDEX.md`, `knowledge/decisions/ADR-0008.md` and six files of `specs/recommendations-foundation/` (incl. `.drafts/`), each at HEAD and in the working tree. They are the known pre-rewrite content that T8's rewrite replaces (RELEASING.md section 3). No hit in any file T1–T7 created or changed: `check-terms.py files` on this feature's directory, every changed and untracked file: 0 hits; on `CLAUDE.md README.md docs CONTRIBUTING.md SECURITY.md tests examples .gitignore`: 0 hits in 218 files. No compressed content flagged. `inventory` (files, history, objects; categories and locations only) saved as `evidence/term-inventory.txt` for T8.

## T7's corrections (uncommitted)

- `docs/data-and-privacy.md`: leftover elements render an empty block wrapper; leftover built files after `composer remove`; note that the section was observed on 6.7.16.0.
- `README.md`: *Sales Channel Scope* subsection removed (owner decision).
- `docs/extending.md`: *Sales Channel Scope* section and its contents entry removed (owner decision; code unchanged).
- `examples/MnRecommendationsExample/composer.json`: package `mnaczenski/recommendations-example` (owner decision).
- `.gitignore`: comment no longer implies a release zip.
- `tests/opensearch/switch.sh`: `MN_SHOP_CONTAINER` is required (exit 2 without it), no maintainer container default; `tests/opensearch/README.md`, `tests/perf/README.md`: generic container wording, `export MN_SHOP_CONTAINER=<your shop container>`.
- `CLAUDE.md`: package name, counts (504/315/107), CI and OpenSearch job text, package-build row instead of the release-zip row, static-check, CI and release-tool rows, `MN_SHOP_CONTAINER=tier-app` in the switch row, the never-write-references convention.
- No change needed: `docs/compatibility.md`, `CONTRIBUTING.md`, `SECURITY.md`.

## Open for the owner and later tasks

1. **Before the push (R6):** raise `phpstan/phpstan` in `composer.json` `require-dev` to `^2.3.2`, or CI's lowest `static` leg fails (T1's file; not changed by T7).
2. **Before or at the first CI run:** the 31 unit tests that fail with `zend.assertions=1` (test stubs, not product code); fix the stubs or pin `zend.assertions=-1` in CI.
3. `tests/opensearch/outage-check.sh` and `tests/opensearch/compose.yml` still default to the maintainer's container name (not in T7's approved files; T7b removes the defaults). Without the exported `MN_SHOP_CONTAINER`, `outage-check.sh` refuses to run, because its nested `switch.sh status` exits 2; with it exported (README, CLAUDE.md) it works.
7. **T7 done-when not met, moved to T7b:** PHPStan and unit passing on both throwaway legs (items 1 and 2).
4. `CHANGELOG.md` 0.4.0's upgrade note still says "or use the release zip" (historical entry, not T7's file).
5. Orchestrator: `docs/system/` (old package name, 0.x, old CI jobs, release upload) and `knowledge/` ADR-0007, ADR-0008, LRN-0026.
6. R9 on 6.7.14 and from Packagist: T9.

## T9 part 1: first public CI run (2026-11-30)

Run `46391334499` for `0f2c4e7` (`gh run view`, read-only). Resolved versions: 6.7.14.0 (lowest) and 6.7.16.2 (newest; also the box-baseline leg). Green: `versions`, `static` (6.7.14.0 lowest PHP 8.2; 6.7.16.2 PHP 8.3 and 8.4), `js`, `package`; `tag-check` skipped (no tag). Red: `integration` on 6.7.14.0 (4 failures), on 6.7.16.2 with baselines required (13 failures), `trunk` (all tests passed, skip check failed), `integration-opensearch` on 6.7.14.0 (15 failures) and on 6.7.16.2 (2 failures).

| Failure | Jobs | Cause | Class | Fix |
|---|---|---|---|---|
| `BoxSettingsQueryCountTest` cart/off-canvas/widget "stable count" (41≠26, 18≠20, 31≠20) | both integration jobs, all legs | CI's kernel runs `APP_ENV=test`: cache invalidation is immediate (`delay_enabled: false`), and Symfony's `TagAwareAdapter` trusts known tag versions for 0.15 s, so a request right after a write reloads invalidated caches (system config, sales channel context) or not depending on timing. Locally (`dev`, delayed invalidation) never seen. Reproduced in tier-app with `APP_ENV=test` (3 of 3 runs red; the MySQL general log showed the reloads in the counted requests) | test brittle against the CI kernel | `0f8ebb8`: 200 ms pause before the warm-up and before the counted request; exact equality unchanged. `APP_ENV=test`: 3 of 3 runs green; `dev`: green |
| `RecentlyViewedLoginTest::testAGuestAccount…` 400 `NO_SUCH_CHOICE_ERROR` on `/storefrontUrl` | both, 6.7.14.0 | 6.7.14's register route checks `storefrontUrl` against the channel's domains on every registration (6.7.16: only with double opt-in); the throwaway headless channel had no domain | test setup | `1631f40`: the test registers its frontend URL as a domain of the headless channel before the first request. Break run on 6.7.16 with guest double opt-in on (same check as 6.7.14): the old test fails with the CI's exact 400; the new test passes the validation |
| `FirstReleaseSetupsTest` same-category-and-colour `[]` instead of `[A, E]`; `SurfacesTest` 12 cases `{"ids":[],"openSearch":0,"all":0}` | 6.7.14.0 (both / OpenSearch) | the test categories were hidden in the navigation; core's `CategoryBreadcrumbBuilder` on 6.7.14 never picks a hidden category as SEO category (6.7.16 does, preferring visible ones), so the sources had no main category and the same-category rule searched nothing | test data vs core version difference (behaviour note below) | `f3a8699`: the two test categories are visible |
| `BoxBaselineTest` and `BoxSettingsPlacementTest` "recorded in another environment … theme=none" | integration 6.7.16.2 (flag set) | `setup-extension` installs with `--no-assign-theme` unless `install-storefront` is set: the CI channel had no theme | CI environment | `4554b90`: `install-storefront: true` on both integration jobs (storefront build, `theme:change --sync --all Storefront`) |
| skip check: 4 `BoxSettingsPlacementTest` skips not allowed | trunk (would hit 6.7.14.0 and OpenSearch too) | the test compares with the box-baseline fixtures and skips with them where the flag isn't set; the allow list only named `BoxBaselineTest` | CI allow list gap | `4554b90`: allowed on legs without the flag and in the OpenSearch job (same condition as `BoxBaselineTest`) |

**Behaviour note (not a plugin bug, follows core):** on Shopware before 6.7.16, a product whose only categories are hidden in the navigation has no SEO category, so "same category" finds nothing for it as the source. The plugin uses core's choice on purpose (LRN-0007); not documented in README/compatibility.md yet (owner decision whether to list it as a known limitation).

**Local results (tier-app 6.7.16.0, shop lock held, example plugin installed for the runs and removed afterwards):** integration, OpenSearch off, `dev`, baselines required: 315 tests, 45 skipped (44 OpenSearch, timing), `check-skips.php` with the CI allow list exit 0. OpenSearch on (`switch.sh on --throw=1`, `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`): 315 tests, 1 skipped (timing), `check-skips.php` with the new OpenSearch allow list exit 0; `switch.sh off`, `status` `state: off`. `APP_ENV=test` full run: the four changed suites pass; 51 Admin API and order-placement cases answer 500 in tier-app's test environment only (they pass in CI on every leg), not pursued. PHPStan level 8: no errors. actionlint: 0 errors. Not reproducible locally: 6.7.14.0 (no image) and the CI shop with the theme assigned; the next CI run confirms both.

**RELEASING.md (T8 follow-up, `3a03c6c`):** step 4a describes the control token by its property (only allowed paths, at least one message, picked at run time, checked across the history); step 3 says rules and mailmap are deleted after the evidence commit and regenerated from the term list for a second rewrite.

Still open in T9: green CI for the pushed fixes, gate checklist ticked for R1–R7, tag and tag-check, Packagist 1.0.0, Packagist install in a throwaway shop, R1–R13 summary.

## T9b: repository moved to ShopwareCommunityProjects (2026-11-30)

The owner transferred the repository to `https://github.com/ShopwareCommunityProjects/MnRecommendations` and made it public the same day. Read-only checks (owner, visibility, default branch, `main` = `bfdcb94` = local `origin/main`, Actions, vulnerability reporting, branch protection, organisation settings readable with the token): `evidence/move.md`.

- **URL convention (LRN-0012), re-checked:** the new URL is in `composer.json` (`homepage`, `support.issues`, `support.source`, `support.security`), README *Support*, SECURITY.md, CONTRIBUTING.md and RELEASING.md section 4; `git grep` finds the old URL only in RELEASING.md's one sentence on where the repository was first created, and in this feature's specs (historical answers and evidence incl. T7's `consistency.py`, the 2026-11-27 gate line above, T9b's task text, `.drafts/`). CHANGELOG 1.0.0 and `.github/workflows/tests.yml` name no repository URL (no change). The cross-task conventions line of the 2026-11-27 gate above stays as written.
- `composer validate --strict --no-check-version` (throwaway `composer:2`, read-only mount): valid. The four new URLs answer HTTP 200 (repository public).
- `check-terms.py files`, `history`, `objects`, `idents --expect m.naczenski@shopware.com`: exit 0 after T9b's commits.
- **Open (owner):** package name confirmation; security channel (private vulnerability reporting is disabled, SECURITY.md relies on it; the organisation's guidance names Shopware's form); licence/CLA, commit-title and tag rules; `git remote set-url origin git@github.com:ShopwareCommunityProjects/MnRecommendations.git`; then the next push, whose CI run must start in the new place with the integration jobs running to completion (results handled by T9).

## T9: tag 1.0.0 (2026-11-30, orchestrator)
- R8: tag `1.0.0` (annotated, object 2817472) on `3700e73`; CI run 46391334499's successor for that commit (46423981381) green before tagging (`gh run list --commit … ` gate printed `true`); `check-terms.py history` 0 hits, `idents` 0 wrong (126 commits/tags) before the push.
- Tag run 46429878054: every job green, including "Tag matches composer.json and CHANGELOG.md" and trunk.
- Open: Packagist registration (owner: "not for now") → R9 final (install from Packagist) and R13 (package exists) open; protection rulesets (RELEASING.md §4 step 12) after Packagist.

## Closing (R1–R13) (2026-12-03)

Status counts: **met 11** (R1–R8, R10–R12), **partially met 2** (R9, R13), **not met 0**. Goals: G1 partially met, G2 not yet measurable.

| Req | Status | Evidence |
|---|---|---|
| R1 no shop references in files or history | met | `evidence/rewrite.md`: before 52 file / 602 history / 1030 object hits, after 0 / 0 / 0 (105 commits, 2768 objects). Re-checked before the tag (verification.md T9 section) and again 2026-12-03: `files`, `history` exit 0 incl. `b1ea980` |
| R2 every author/committer email | met | `rewrite.md`: `idents` 210 wrong → 0. Before the tag: 0 wrong over 126 commits/tags. 2026-12-03: `idents` exit 0 |
| R3 content preserved, commit count unchanged | met | `rewrite.md`: 105 → 105 commits, `verify-rewrite.py` pass against real filter-repo output, changed paths listed by category, `git fsck --full` clean; verified backup + bundle in `~/Backups/...` |
| R4 deleted-setup bug fixed, repair on update | met | T3: `evidence/r4-tests.md`, `r4-browser.json` (+ break runs), `r4-live-row.md` (leftover row repaired by `plugin:update`); integration green in CI on every leg (`46423981381`, `46429878054`) |
| R5 known limitations in README | met | verification.md R5 checklist; `evidence/consistency.md`. Note: the behaviour on Shopware < 6.7.16 (same-category empty for products only in hidden categories) is **not** listed. The owner still has to decide whether it becomes a limitation (verification.md T9 part 1) |
| R6 full suite green in CI on 6.7.14 and newest 6.7 | met (after rework: T7b + 6 CI-fix commits) | Run `46423981381` on `3700e73`: all jobs green on v6.7.14.0 and v6.7.16.2 (static, JS, integration off/on, guide check and example inside integration, skip check, package) |
| R7 API review, changelog, 1.0.0 promise | met (2 review rounds) | `api-review.md` (29 classes, every compatibility.md section), CHANGELOG `## 1.0.0`, compatibility.md promise; `consistency.md` |
| R8 tag only after R1–R7 and green CI | met | Tag `1.0.0` → `3700e73`; `46423981381` green **before** tagging (gate printed `true`); tag run `46429878054` all green incl. tag check |
| R9 README-only install on a fresh 6.7 shop | **partially met** | Met on a throwaway 6.7.16.0 shop from a local VCS copy (`readme-install.md`, `t7-admin/`). **Not done:** from Packagist (package missing, 404) and on 6.7.14. The README's primary command `composer require mnaczenski/recommendations` (README.md:44) **fails for outsiders today** |
| R10 data page matches stored data and uninstall | met (one correction at T7) | `readme-install.md`: uninstall observed with and without `--keep-user-data`, page corrected (empty block wrapper, leftover built files); `DataPageTest` green |
| R11 SECURITY.md, CONTRIBUTING.md content | met (reworked after the org move) | SECURITY.md: private channel = Shopware's security reporting form, what to include, "What may happen next" (no guarantee, owner decision 2026-11-30), supported versions. CONTRIBUTING.md follows the organisation's rules (decision log 2026-11-30) |
| R12 12-month 1.x support period stated | met (wording amended by the owner: best effort) | README.md:232, docs/compatibility.md:11 and :166, SECURITY.md table, CHANGELOG 1.0.0 |
| R13 publish steps, repo, package and tag exist | **partially met** | RELEASING.md §4 (organisation version, T9b): the repository exists and is public, and tag `1.0.0` exists. **The Packagist package doesn't exist** (404, owner deferred). Protection rulesets (§4 step 12) not created (`rulesets` = `[]`) |
| G1 1.0.0 on GitHub and Packagist | partially met | GitHub yes (organisation instead of personal account, owner decision 2026-11-30); Packagist no |
| G2 3 months later: Packagist install from README works, CI green | not yet measurable | Due about 2027-03-01, and it needs Packagist first. CI is green today |

Follow-ups that stay open (owner): Packagist registration and hook, then the Packagist install check (R9 final, R13); the two rulesets; the decision on the < 6.7.16 same-category limitation.
