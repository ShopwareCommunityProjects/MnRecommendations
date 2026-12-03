# Tasks: Public open-source release 1.0.0

> Published with the repository: name the live shop's references **only by category**, never the terms, in this file, in commit messages, evidence and handoffs. Agents never push, never add a remote, never create the public tag.

Shared rules for every task that touches tier-app: take the shop lock (`docker exec tier-app mkdir /tmp/mn-shop-lock`; release with `rmdir` only if you took it), run integration suites one at a time, sync as in CLAUDE.md (*Sync into the dev shop*), delete compiled containers/Twig after service or template changes (LRN-0016), build the administration only with `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1` (LRN-0010), keep raw evidence on the host in `specs/public-stable-release/evidence/` and copy-then-verify-then-clean (LRN-0029, LRN-0045). Throwaway containers (Open question 12): one at a time, no published ports, removed by the task that started them.

Owner answers needed before start: Open questions 1, 2, 18 (T1); 5, 9 (T2); 4, 5, 16 (T4); 3, 17 (T6); 12 (T7); 7, 8, 10, 14 (T8); 15 is a checkpoint inside T5.

| ID | Title | Depends on | Requirements | Status |
|---|---|---|---|---|
| T1 | Foundation: package metadata, version 1.0.0, example constraint, zip excludes, changelog stub | owner OQ 1, 2, 18 | R9, R13 (support) | done |
| T2 | Release tooling: term list, scanner, rewrite verifier, RELEASING.md | owner OQ 5, 9 | R1, R2, R3, R8, R13 | done |
| T3 | R4: deleted setup switches its placements off, repair on update, tab unblocked | T1 | R4 | done |
| T4 | CI for the public repository | owner OQ 4, 5, 16 | R6, R8 | done |
| T5 | Public API review and the 1.0.0 promise | T1, T3, T4 | R7, R12, R4 (docs) | done |
| T6 | Docs for outsiders: README, data page, SECURITY, CONTRIBUTING | T1, owner OQ 3, 17 | R5, R9, R10, R11, R12 | done |
| T7 | Local release gate and consistency check | T1–T6, owner OQ 12 | R4–R12 (local part) | done (PHPStan/unit on both throwaway legs moved to T7b) |
| T7b | CI blockers from the local gate: lowest PHPStan constraint, unit stubs under zend.assertions=1, outage-check defaults | T7 | R6 | done |
| T8 | History rewrite, verification, swap | T7, owner OQ 7, 8, 10, 14 | R1, R2, R3 | done |
| T9 | After the owner's push: public CI, tag gate, install from Packagist | T8 + owner push, T9b | R1 (re-check), R6, R8, R9, R13 | done (tag 1.0.0 verified; Packagist and protection rules deferred by the owner) |
| T9b | Repository moved to the ShopwareCommunityProjects organisation: check and adapt | owner (added during build) | R6, R8, R9, R11, R13 | done (CI run in the organisation moved to T9) |

Waves: **W1** T1, T2, T4 · **W2** T3, T6 (T3 holds the shop lock for its live parts; T6 needs no shop slot except unit runs) · **W3** T5 · **W4** T7 (exclusive shop slot) · **W5** T8 (exclusive repository: no other agent working) · **W6** T9 (owner pushes first).

Cross-task conventions (LRN-0012): the **package name and repository URL** are owned by T1 (from Open questions 1, 2) and verified by T7 (no stale name anywhere in README, docs, example, CI, RELEASING.md). The **tag name** is owned by T2 (`RELEASING.md`) and used by T4 (trigger, tag check), verified by T7. The **supported-range and CI wording** ("6.7.14 and the newest 6.7") is owned by T4 (what CI runs) and written into compatibility.md by T5 and README by T6; T7 verifies they agree. The **1.x support period** sentence is owned by T5 (compatibility.md) and repeated by T6 (README); T7 verifies identical meaning. The **R4 deletion behaviour** text is handed from T3 to T5 (compatibility.md, CHANGELOG).

## T1: Foundation: package metadata, version 1.0.0, example constraint, zip excludes, changelog stub
- Goal: Make every shared hotspot change once, before the parallel tasks: the version, the package identity, the example's constraint, the release-zip excludes and the changelog section the later tasks fill.
- Owns files: `composer.json`; `examples/MnRecommendationsExample/composer.json`; `.shopware-extension.yml`; `CHANGELOG.md` (only the new `## 1.0.0` heading with a placeholder line; T5 fills it).
- Depends on: owner answers to Open questions 1 (package name), 2 (repository URL), 18 (authors).
- Requirements: R9 (installable package metadata), R13 (Packagist reads it).
- Done when:
  - `composer.json`: `version` `1.0.0`; `name` as decided; `authors` as decided; `homepage`, `support.issues`, `support.source`, `support.security` point at the decided repository; nothing else changed (diff reviewed).
  - Example: `require` of the decided package name with `^1.0` only (LRN-0026); version of the example unchanged unless the name changes.
  - `.shopware-extension.yml` additionally excludes `CONTRIBUTING.md`, `RELEASING.md` and `tests/release` (already covered by `tests`; state it in a comment), and still excludes everything it did.
  - `composer validate --strict` passes for both `composer.json` files (in a throwaway `composer:2` container, files mounted read-only).
  - If the package name changed: a list of every remaining occurrence of the old name outside `CHANGELOG.md`'s old entries and `specs/` history files is handed to T5 (compatibility.md, extending.md), T6 (README) and T4 (CI) in the handoff.

## T2: Release tooling: term list, scanner, rewrite verifier, RELEASING.md
- Goal: Tools and the written procedure that make R1–R3 checkable without ever writing a term into the repository, and the owner's publish steps (R13) with the tag gate (R8).
- Owns files: `RELEASING.md`; `tests/release/check-terms.py`; `tests/release/verify-rewrite.py`; outside the repository: the plaintext term list and HMAC key in the agreed location (Open question 9, mode 0600).
- Depends on: owner answers to Open questions 5 (tag name) and 9 (term list storage).
- Requirements: R1, R2, R3, R8, R13.
- Done when:
  - The plaintext list covers every category of R1 (shop name in any case incl. compounds and the workspace directory name; storefront domains; theme names; server host name and SSH alias; shop root and server paths; backup paths; server IP; client IPs; machine host name and router domain of the commit address), built from the repository history and the owner's own notes; the IPv4 rule with its allow list is implemented.
  - `RELEASING.md` lists every term as category, length and HMAC-SHA256 (no plaintext, no partial plaintext); contains the release gate checklist R1–R8 (how each is checked), the rewrite procedure from architecture.md (backup, rules, filter-repo on a clone, verification, in-place swap, rollback), and the owner's publish steps (create the public repository without generated files, enable Actions and private vulnerability reporting, add the remote and push `main`, wait for CI, register on Packagist with the GitHub hook, check CI for the release commit with `gh run list --commit <sha>`, create and push the tag (decided name), check Packagist shows 1.0.0, hand over to T9 for the Packagist install check).
  - `check-terms.py` (`python3 -I`, stdlib only): modes `files`, `history`, `objects`, `idents --expect m.naczenski@shopware.com`, `inventory`; refuses to run with the term file inside the repository, with a hash/term mismatch against `RELEASING.md` or with an empty list; prints category, path/commit and line only.
  - `verify-rewrite.py`: checks commit count and order, per-commit names/dates/emails, messages and every blob against the rules (commit ids through filter-repo's commit map), the path sets, and lists the HEAD differences by category; fails when a changed path lies outside `specs/`, `knowledge/`, `docs/system/`, `CLAUDE.md`, `README.md`, `docs/` (any other changed path is reported as "re-run the suite").
  - Evidence in `specs/public-stable-release/evidence/tooling.md`: `inventory` on the current repository finds the known categories (8 files at HEAD, the history-only theme names and workspace path, 96 commit addresses) and nothing unexpected; break runs: a planted term in a scratch clone makes `files`, `history`, `objects` fail, a planted wrong email makes `idents` fail, a tampered blob makes `verify-rewrite.py` fail, a term file inside the repo and a missing hash are refused (LRN-0043).
  - `check-terms.py files` run over `RELEASING.md`, this feature's `specs/public-stable-release/**` and the evidence reports 0 hits.

## T3: R4: deleted setup switches its placements off, repair on update, tab unblocked
- Goal: Deleting a setup never leaves an active placement row without a setup; existing broken rows are repaired by `plugin:update`; an untouched broken row never blocks the placements tab again; tests can't write the broken state back.
- Owns files: `src/Entity/Setup/SetupDeletionSubscriber.php` (new); `src/Resources/config/services/entities.php`; `src/Migration/Migration1795490000PlacementWithoutSetupInactive.php` (new); `src/Resources/app/administration/src/module/mn-recommendations/service/placement-matrix.js`; `tests/js/admin-helpers.test.mjs`; `tests/Integration/Core/SetupDeletionPlacementTest.php` (new); `tests/Integration/CrossCutting/CrossCuttingTestCase.php`; `tests/Integration/Placement/AutoRecentlyViewed/AutoRecentlyViewedPageTest.php`; `tests/browser/deleted-setup-check.mjs` (new); `tests/browser/README.md`; `specs/public-stable-release/evidence/r4-*`.
- Depends on: T1 (version 1.0.0, so the live check is a real `plugin:update`).
- Requirements: R4.
- Done when:
  - Subscriber on `EntityDeleteEvent` for `mn_recommendation_setup`: before the delete it reads the active placement rows of the deleted setups; on success it sets them `active = false` through the placement setting repository in system scope (ACL-safe, cache invalidation through the existing invalidator). `@internal`.
  - Migration: `UPDATE … SET active = 0, updated_at = … WHERE active = 1 AND setup_id IS NULL`; runs again without changes; `@internal`.
  - `validateMatrix()` reports `missingSetup` only for changed cells (`isCellChanged`); docblock updated.
  - Test helpers restore a kept row whose setup no longer exists with `active = false`.
  - `SetupDeletionPlacementTest` (one test per AC noun, LRN-0014): a setup in placements of two sales channels plus another setup's active row; delete via the Admin API as admin, as a deleter-only user whose role lacks `mn_recommendation_placement_setting:update` (LRN-0019, LRN-0031), and via the Sync API → both rows inactive with `setupId` null, the other row unchanged; migration case: own broken row repaired, own active-with-setup and inactive-without-setup rows unchanged, second run changes nothing. Break run: with the subscriber unregistered the delete cases fail (LRN-0043). Data owned and removed in `finally` (LRN-0003).
  - JS: unchanged active-without-setup cell in channel A + a change in channel B → no problem; a changed cell active without setup → `missingSetup` (positive control). All JS tests pass.
  - Browser check (tier-app, lock, extension-only admin build, admin login via `--env-file`): create a setup, assign it to a placement in channel A, delete it, change channel B, save → saved (read back via the Admin API), row A inactive; the script restores every row it changed and reports a failed restore as a failed check; result in `evidence/r4-browser.json`.
  - Live repair: tier-app's leftover row `01a21745839b7371a1540c96df3bedb0` recorded before (active, setup null), sync 1.0.0, `plugin:refresh`, `plugin:update MnRecommendations`, row recorded after (`active = 0`) → `evidence/r4-live-row.md`.
  - Unit, PHPStan, JS and the integration suites `Core`, `CrossCutting`, `Placement` pass in tier-app; handoff to T5: the new deletion-behaviour sentence and the changelog lines (fix, repair, upgrade note per LRN-0017).

## T4: CI for the public repository
- Goal: A workflow that, on the public repository, runs every job of R6 on Shopware 6.7.14.0 and the newest released 6.7, can't be green without having tested, attaches no zip, and checks tags.
- Owns files: `.github/workflows/tests.yml`; `tests/ci/resolve-shopware-versions.py` (new); `tests/ci/check-skips.php` (new); `specs/public-stable-release/evidence/ci-local.md`.
- Depends on: owner answers to Open questions 4 (package job), 5 (tag name), 16 (pinning).
- Requirements: R6, R8.
- Done when:
  - `versions` job resolves the newest stable `v6.7.*` from Packagist and fails on any error or empty result; `static` (lowest asserts `6.7.14.*`, highest asserts the resolved newest), `js`, `integration` (resolved versions + `trunk` continue-on-error) and `integration-opensearch` (both resolved versions) use it; job names show the resolved version.
  - Box baselines required on the leg matching the fixtures' recorded `major.minor.patch`, or on an extra pinned `v6.7.16.2` leg when no resolved leg matches.
  - Every PHPUnit run writes JUnit XML and `check-skips.php` fails on any skip outside the allow list (timing case; OpenSearch suites only in the OpenSearch-off job; baselines on legs without the flag); PHPStan level 8 passes on the new PHP file.
  - Tag check job: tag = `composer.json` version and `CHANGELOG.md` has the section. The zip is built in a `package` job and uploaded as a workflow artifact only; nothing calls `gh release`.
  - Third-party actions pinned as decided.
  - Local evidence: `actionlint` (container) clean; the resolver run on the host prints `v6.7.14.0` and the current newest (`v6.7.16.2` on 2026-11-27) and fails with an unreachable URL; `check-skips.php` fails on a JUnit file with an unexpected skip and passes on one with only allowed skips (fixture files in the task's scratch area, not committed).

## T5: Public API review and the 1.0.0 promise
- Goal: One documented review of the whole public API before the freeze, the binding 1.x promise and support period, and the 1.0.0 changelog naming every change.
- Owns files: `specs/public-stable-release/api-review.md` (new); `docs/compatibility.md`; `docs/extending.md`; `docs/store-api.md` (only if the review requires); `CHANGELOG.md` (the `## 1.0.0` content); public-docblock classes under `src/` that the review changes (not T3's files); `examples/MnRecommendationsExample/**` (not its `composer.json`); `tests/Unit/Example/ExamplePluginTest.php`.
- Depends on: T1 (name), T3 (deletion behaviour), T4 (CI wording).
- Requirements: R7, R12; R4 (docs part).
- Done when:
  - `api-review.md` has one row per item of every compatibility.md section and per class with the public docblock (cross-checked against `grep -rl "Public API: stable" src`), each with verdict (keep / clarify / narrow / change code) and reason; review questions as in architecture.md.
  - Checkpoint (Open question 15): any code-breaking change is listed with a proposal and applied only after owner approval; doc-only changes applied directly.
  - compatibility.md: binding promise from 1.0.0 (breaks only in a major; deprecation at least one minor before), 1.x bug and security fixes for 12 months after 2.0.0, best effort only for support response times, deletion behaviour after R4, supported range and CI legs as T4 runs them, OpenSearch "verified" line matching T4's legs, package name from T1.
  - CHANGELOG `## 1.0.0`: the API review and every change it made named as the last breaking changes before 1.0.0 (or an explicit "no public API changed"), the R4 fix and repair with upgrade note, the promise and support period; earlier entries untouched.
  - Unit tests (incl. `ExamplePluginTest`) and PHPStan pass; if the example changed, the example's integration tests pass in tier-app (lock).

## T6: Docs for outsiders: README, data page, SECURITY, CONTRIBUTING
- Goal: Someone outside can install, configure, contribute and report vulnerabilities from the repository alone, and knows exactly what data the extension keeps.
- Owns files: `README.md`; `docs/data-and-privacy.md` (new); `SECURITY.md` (new); `CONTRIBUTING.md` (new); `tests/Unit/Docs/DataPageTest.php` (new).
- Depends on: T1 (package name, URL); owner answers to Open questions 3 (assets) and 17 (security contact).
- Requirements: R5, R9, R10, R11, R12.
- Done when:
  - README: Composer installation (require, refresh, install/activate, asset build commands as decided, `theme:compile`, `cache:clear`, co-purchase fill), activation, update, configuration, supported range ("6.7.14 and newer 6.7; tested in CI on 6.7.14 and the newest 6.7"), support promise ("best effort, no guaranteed response time", GitHub issues), versioning promise with link, 12-month 1.x support period, known limitations incl. the three R5 items, links to data page, SECURITY, CONTRIBUTING; no release-zip install path; Development table without the release-zip row or with the CI artifact note; generic shop only (LRN-0028).
  - Data page: tables (all of `MnRecommendations::TABLES`), cookies, browser storage keys, order data, other stored items (config, ACL privileges, CMS slots, scheduled tasks) with purpose, retention and consent each; uninstall with and without keeping user data as derived from `src/MnRecommendations.php` and Shopware's plugin lifecycle (T7 confirms by observation).
  - `DataPageTest`: one case each for tables, cookies, storage keys (found in the three storefront plugin sources) and order data; break run: removing one table row from the page fails it.
  - SECURITY.md: private reporting channel as decided, what to include, what happens next, supported versions. CONTRIBUTING.md: setup, test commands, the test-shop rules (sequential integration runs, own data and `finally` cleanup, compiled container/Twig deletion, extension-only admin build, no built assets, `MN_SHOP_CONTAINER` for the OpenSearch scripts), conventions, how to submit; nothing about the owner's machine or live shop.
  - Unit tests and PHPStan pass; `check-terms.py files` (from T2, if done) reports no hit in the four files.

## T7: Local release gate and consistency check
- Goal: Everything that can be proven before the push is proven, on the final content, with evidence; CLAUDE.md reflects the release state.
- Owns files: `specs/public-stable-release/verification.md` (new); `specs/public-stable-release/evidence/**` (except T2–T4 files); `CLAUDE.md`; after T5/T6 are done, corrections to `README.md`, `docs/data-and-privacy.md`, `docs/compatibility.md`, `CONTRIBUTING.md`, `SECURITY.md` that the checks require.
- Depends on: T1–T6; owner answer to Open question 12. Exclusive tier-app slot (lock held for the whole shop part).
- Requirements: local part of R4–R12.
- Done when:
  - tier-app (6.7.16.0, 1.0.0 synced, example plugin installed): unit, PHPStan, JS, admin override check, integration with OpenSearch off and on (`switch.sh on`, throw = 1, `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`, baselines required), default and random order, guide check 20/20; `status` ends `state: off`; counts and skips recorded.
  - Throwaway `php:8.2-cli` + `composer:2`: `composer update --prefer-lowest` installs `shopware/core 6.7.14.*`, highest installs the newest 6.7; PHPStan and unit pass on both.
  - Throwaway `dockware/shopware:6.7.16.0` shop: following only the README (package from a local VCS copy of the release commit, aliased to 1.0.0), install, activate, build, configure a setup, see it in the element and the cart placement and in the admin module (R9); then uninstall without and with keeping user data, observed tables, config keys, ACL privileges, CMS slots and scheduled tasks compared with the data page (R10); container removed; evidence recorded.
  - Consistency: package name and URL identical everywhere (T1 convention); tag name in RELEASING.md and the workflow agree; supported range and CI wording agree in README, compatibility.md, CHANGELOG and `tests.yml`; 12-month period stated in README and compatibility.md; each R5 limitation, each R9 topic and each R11 item present (checklist in verification.md); `api-review.md` covers every public item.
  - `check-terms.py files` finds only the known pre-rewrite categories (no new file, nothing in this feature's files); `inventory` saved for T8.
  - CLAUDE.md: Commands table updated (release tools, CI matrix, release zip row), Conventions gain "never write the live shop's references; check with `tests/release/check-terms.py`"; no term in it.

## T8: History rewrite, verification, swap
- Goal: The repository's whole history is free of the live shop's references and the machine address, identical otherwise, with a restorable backup.
- Owns files: the repository's `.git` (exclusively; no other agent may work in the repository during T8); outside the repository: backup folder, rule files, mailmap, filter-repo environment in the scratch area; after the swap `specs/public-stable-release/evidence/rewrite.md` (new commit).
- Depends on: T7; owner answers to Open questions 7, 8, 10, 14. Working tree clean, every task committed.
- Requirements: R1, R2, R3.
- Done when:
  - Backup: verified bundle (`git bundle verify`) and full directory copy in the agreed location, HEAD id, commit count and tracked-file checksums recorded there; checked before anything else happens (copy, verify, then continue; LRN-0045).
  - Rules (outside the repository) cover every `inventory` hit with context-appropriate generic wording (ADR-0014 names for themes); mailmap maps the machine address to `m.naczenski@shopware.com`, names unchanged.
  - On a fresh `--no-local` clone: `git filter-repo` with the rules; `check-terms.py files history objects` 0 hits; `idents` all `m.naczenski@shopware.com`; `verify-rewrite.py` passes (same commit count, every commit's content equal apart from the listed replacements, no changed path outside the allowed set); `git fsck --full` clean.
  - Swap in place (original `.git` moved to the backup, clone's `.git` copied in, `git reset --hard`, `git status` clean, no remotes, no `refs/original`); the same four scanner modes repeated on the swapped repository with the same result; repository-local `user.email` set.
  - Rollback tested on paper in `RELEASING.md` steps and the backup's restorability shown (`git clone` from the bundle lists the original HEAD).
  - `evidence/rewrite.md` (by category only): counts, old and new HEAD ids, scanner/verifier summaries, changed paths with line counts per category; committed as a new commit with the correct email, after which `check-terms.py files history objects idents` still pass.

## T9: After the owner's push: public CI, tag gate, install from Packagist
- Goal: Close R6, R8, R9 and R13 on the public repository; agents only read CI and prepare fix commits locally.
- Owns files: `specs/public-stable-release/verification.md` (append); any file a CI fix requires (each fix a normal local commit, scoped to the failing job, handed to the owner for pushing); `RELEASING.md` corrections if a publish step was wrong.
- Depends on: T8 and the owner's push of `main` (repository created, Actions enabled).
- Requirements: R1 (re-check before the tag), R6, R8, R9, R13.
- Done when:
  - CI run for the release commit: every job green on 6.7.14.0 and the resolved newest 6.7 (static, JS, integration off and on, guide check and example plugin inside the integration suites, skip check, package job); resolved versions and job list recorded (`gh run view`, read-only).
  - Before the owner tags: `check-terms.py files history objects idents` pass on the local repository that equals the pushed `main`; gate checklist in `RELEASING.md` ticked for R1–R7.
  - After the owner tags (decided name) and Packagist updates: the tag's commit = the green commit (R8), tag-check job green; Packagist shows the package at 1.0.0 (R13).
  - Throwaway `dockware/shopware` shop: install from Packagist following only the README works (R9 final); container removed.
  - verification.md lists each AC R1–R13 with result and evidence.
  - `RELEASING.md` corrected after T8 (added by the orchestrator from the T8 review): step 4a describes the control token by its property (occurs only under allowed paths and in at least one message, picked at run time) instead of the stale literal `FEAT-0010` rule; step 3 says the rules and mailmap are deleted after the evidence commit and regenerated from the term list if a second rewrite is needed.

## T7b: CI blockers from the local gate (added during build)
- Goal: the first public CI run can pass: the lowest static leg and unit tests with PHP's default assertions on.
- Owns files: `composer.json` (require-dev `phpstan/phpstan` only); the unit tests whose stub search results trip core's assertion (`tests/Unit/Core/RecommendationServiceTest.php`, `tests/Unit/Placement/**/PlacementPageSubscriberTest.php`, `tests/Unit/Example/ExamplePluginTest.php`, shared stub helpers they use); `tests/opensearch/outage-check.sh`, `tests/opensearch/compose.yml` (generic container default); `specs/public-stable-release/evidence/t7b.md`.
- Depends on: T7.
- Requirements: R6.
- Done when: `phpstan/phpstan` raised to the first version with 0 errors on the lowest leg; the unit suite passes with `zend.assertions=1` on 6.7.14.0 (lowest) and 6.7.16.2 (highest) in throwaway php:8.2-cli containers, PHPStan 0 errors on both; tests fixed at the stubs (no CI ini pin); outage-check/compose require `MN_SHOP_CONTAINER` like switch.sh; each fix broken once; evidence written.

## T9b: Repository moved to the ShopwareCommunityProjects organisation (added during build)
- Goal: Make sure the move of the repository from `github.com/mnaczenski/MnRecommendations` to `github.com/ShopwareCommunityProjects/MnRecommendations` (done by the owner on 2026-11-30; the repository is now **private** there) is fine for the release, and adapt what has to follow it.
- Context: CI run 46415348948 for `bfdcb94` was cancelled by GitHub with "repository transferred"; its static, unit, JS and package jobs were green, the integration jobs never ran. Pushes to the old URL are redirected by GitHub. Files naming the old repository: `composer.json` (homepage, support), `README.md`, `RELEASING.md`, `SECURITY.md`, `CONTRIBUTING.md`, and spec/evidence files under `specs/public-stable-release/` (historical evidence stays as written).
- Owns files: `composer.json` (homepage/support URLs only), `README.md`, `RELEASING.md`, `SECURITY.md`, `CONTRIBUTING.md`, `CHANGELOG.md` (1.0.0 entry URLs only), `.github/workflows/tests.yml` (only if the organisation needs a change), `specs/public-stable-release/{prd.md decision log, architecture.md owner answers, verification.md, evidence/move.md}`.
- Depends on: owner answers below.
- Requirements: R6, R8 (CI in the new place), R9/R11 (docs point to the right repository), R13 (publish steps match the new place).
- Owner questions to settle first (each with a proposal):
  1. Visibility: the release needs a public repository (Packagist and outsiders can't read a private one). *Proposed:* the owner makes it public before T9 continues; until then nothing is registered on Packagist.
  2. Package name: keep `mnaczenski/recommendations`, or a vendor matching the organisation? *Proposed:* keep `mnaczenski/recommendations` (the vendor is the maintainer, not the GitHub owner), unless the organisation has its own Packagist vendor it wants used.
  3. Organisation rules: Actions allowed and which actions (third-party, SHA-pinned), private vulnerability reporting, who may push/tag, branch protection, licence or CLA requirements of ShopwareCommunityProjects. *Proposed:* the owner confirms; the task checks what it can read with `gh api` (read-only).
  4. Local remote: the owner updates `origin` to the new URL (agents never change remotes).
- Done when:
  - Each owner question answered and recorded in the PRD decision log and architecture.md.
  - Every current-facing file names the new repository URL (old URL only in historical evidence); `check-terms.py files/history/objects/idents` still 0.
  - `RELEASING.md` section 4 describes publishing from the organisation (visibility, settings, Packagist submit URL, hook).
  - Read-only checks recorded in `evidence/move.md`: repository owner and visibility, Actions permissions, vulnerability reporting, default branch, that `main` equals the local HEAD.
  - After the owner's next push: a CI run in the new place starts and its integration jobs run to completion (results handled by T9).

