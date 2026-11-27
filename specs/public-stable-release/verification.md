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
