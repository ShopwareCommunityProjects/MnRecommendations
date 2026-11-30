---
id: FEAT-0010
status: approved
owner: m.naczenski
created: 2026-11-27
related: [FEAT-0001, FEAT-0002, FEAT-0004, FEAT-0007, FEAT-0008, FEAT-0009]
---
# Public open-source release 1.0.0

## Problem (WHY)
The extension (0.6.0, MIT) has six finished features, runs live in one shop and has a documented public API, but nobody outside can use it: the repository has no remote, CI has never run, the package isn't on Packagist, and the 0.x promise still allows breaking changes. The repository also contains references to the one live shop it was built for (names, domains, theme names, server and deploy details) and commits under a machine-generated email address, which must not become public.

Who is affected: extension developers, agencies and technical merchants who would install it with Composer; the owner, who wants to publish the work.

Evidence: owner decision to publish (2026-11-27). No external request.

If we do nothing: the extension stays private to one shop, the public API is never frozen, and the work can't be reused or contributed to.

## Target users and context
- **Extension developer / agency** (primary): installs with Composer, builds own types and placements or a headless frontend against the documented public API, and needs a stable promise.
- **Technical merchant**: installs and configures it from the README without help.
- **Contributor**: reports issues or sends pull requests following the contribution guide.
- **Owner/maintainer**: publishes, answers issues best effort, releases 1.x fixes.

## Goals and success metrics
- 1.0.0 is published on GitHub (owner's personal account) and Packagist (`mn/recommendations`).
- Three months after publishing: the package installs from Packagist on a fresh Shopware 6.7 shop using only the README's instructions, and CI on the public repository is green. No install or star targets.

## Non-goals
- Shopware Store listing.
- Support for Shopware 6.6 or 6.8.
- New features or new types (FEAT-0003, 0005, 0006 stay parked); changes after 1.0.0.
- A guaranteed support response time.
- Attaching a release zip to GitHub releases (not yet; owner, 2026-11-27).
- Hiding the internal working material: specs/, knowledge/ and CLAUDE.md are published (cleaned of shop references).

## Requirements (WHAT)
**Cleanup before publishing**
- R1: No file in the repository and no commit in its history (contents, messages, author and committer data) contains a reference to the live shop it was built for: its name, domains, theme names, server name and paths, IP addresses, or deploy and backup details. The terms checked are listed in a term list kept in the repository's release checklist; the list covers at least: the shop name in any case, its storefront domains, its theme names, the server host name, the shop's server paths and backup paths, the client IP addresses in the specs, and the machine host name in the current commit email.
- R2: Every commit's author and committer email is `m.naczenski@shopware.com`; no commit carries the machine-generated address.
- R3: The cleaned history keeps every commit's content apart from the removed references (same files and changes, new commit IDs), and the code, tests and docs of the cleaned 1.0.0 are identical to the uncleaned state apart from those references.

**Release gate**
- R4: The known bug "deleting a setup used in a placement leaves the placement active without a setup and blocks saving the placements tab in every sales channel" is fixed for new deletions, and existing broken rows are repaired on update.
- R5: Every other known gap is listed as a known limitation in the README (at least: no plugin time limit for a hanging OpenSearch, not measured above 50,000 products, verified on the supported versions only).
- R6: Supported range: Shopware 6.7.x from 6.7.14. The full test suite (unit, integration with OpenSearch on and off, JS, static analysis, guide check, example plugin) passes on 6.7.14 and on the newest released 6.7 version, in CI on the public repository.
- R7: Before 1.0.0, the public API (everything listed as public in docs/compatibility.md) is reviewed once; every change from that review is named in the changelog as the last breaking change before 1.0.0. From 1.0.0 on, the public API only breaks in a major version.
- R8: The 1.0.0 tag is only created after R1–R7 hold and CI on the public repository is green for the tagged commit.

**Docs for outsiders**
- R9: The README covers installation with Composer, activation, update, configuration, the supported range, the support promise ("best effort, no guaranteed response time"), the versioning promise and the known limitations.
- R10: A page lists every piece of data the extension stores (tables, cookies, browser storage, order data), its purpose, retention and consent, and what uninstalling deletes with and without keeping user data.
- R11: `SECURITY.md` names how to report a vulnerability privately and what happens next; `CONTRIBUTING.md` names how to set up, test and submit changes, including the test-shop rules a contributor needs.
- R12: The support period is stated: 1.x receives bug and security fixes for 12 months after 2.0.0 is released.
- R13: The publish steps (create the repository, push the cleaned history, register on Packagist, tag 1.0.0) are written down so the owner can publish without further help.

## Acceptance criteria
- R1: Given the cleaned repository, when the files and every commit (`git log --all -p` including messages and author/committer data) are searched case-insensitively for every term in the term list, then nothing is found; the term list itself names terms only in a form that doesn't reproduce them (or is excluded from the search by a stated rule).
- R2: Given the cleaned history, when author and committer emails of all commits are listed, then each is `m.naczenski@shopware.com`.
- R3: Given the uncleaned and cleaned repositories, when their trees at the last commit are compared, then the only differences are the removed references (listed), and the commit count is unchanged.
- R4: Given a setup used in a placement, when the setup is deleted, then the placement row is no longer active without a setup and the placements tab saves changes in every sales channel; given an existing broken row, when the plugin is updated, then it is repaired.
- R5: Given the README, when it is read, then each listed known limitation is present.
- R6: Given CI on the public repository, when it runs for the release commit, then every job passes on Shopware 6.7.14 and on the newest 6.7 version.
- R7: Given docs/compatibility.md and the changelog, when the 1.0.0 entry is read, then it states the API review and lists every change it made; the 1.0.0 promise is in compatibility.md.
- R8: Given the tag 1.0.0, when its commit's CI run is checked, then it is green.
- R9: Given a fresh Shopware 6.7 shop, when a person follows only the README to install, activate and configure the extension, then it works without other information.
- R10: Given the data page, when compared with the extension's tables, cookies, browser storage and order data, then every item is listed with purpose, retention and consent, and the uninstall behaviour matches what uninstalling actually does (checked once with and once without keeping data).
- R11: Given SECURITY.md and CONTRIBUTING.md, when read, then each contains the listed content.
- R12: Given the README or docs/compatibility.md, when read, then the 12-month 1.x support period is stated.
- R13: Given the written publish steps, when the owner follows them, then the repository, the Packagist package and the 1.0.0 tag exist.

## Constraints and dependencies
- Publishing (creating the GitHub repository, pushing, registering on Packagist) is done by the owner; agents prepare everything and never push.
- Rewriting history changes every commit ID; the live shop's deploy notes and backups refer to old commit IDs only locally.
- Docs stay generic (LRN-0028, ADR-0014); theme-specific fixes stay out of the repository.
- The public API promise of ADR-0007 becomes binding at 1.0.0.
- CI depends on a public repository; R6 and R8 can only be verified after the owner pushes.

## Open questions
None.

## Decision log
- 2026-11-27: Open source on GitHub (owner's personal account) and Packagist as `mn/recommendations`; no Shopware Store listing. (owner)
- 2026-11-27: First public release is 1.0.0 (stable, SemVer for the public API). Supported: Shopware 6.7.x from 6.7.14. 1.x fixes for 12 months after 2.0.0. Support best effort. (owner)
- 2026-11-27: Everything is published (code, tests, docs, specs/, knowledge/, CLAUDE.md, full history), cleaned of shop references and the machine email first; history is rewritten. (owner)
- 2026-11-27: The deleted-setup bug is fixed before 1.0.0; other gaps are listed as limitations. (owner)
- 2026-11-27: Commit email for the published history: m.naczenski@shopware.com. No release zip attached to GitHub releases yet. (owner)
- 2026-11-27: Packagist vendor `mn` belongs to another maintainer; the package is published as `mnaczenski/recommendations` from `github.com/mnaczenski/MnRecommendations` (namespace, plugin name and public identifiers unchanged). No client IP addresses were found in the repository; R1's term list keeps the IP category anyway. (owner, at planning)
- 2026-11-30: The repository moved to the ShopwareCommunityProjects organisation: `https://github.com/ShopwareCommunityProjects/MnRecommendations` replaces `github.com/mnaczenski/MnRecommendations` in every current-facing file (composer.json, README, SECURITY, CONTRIBUTING, RELEASING). The move is intended. (owner)
- 2026-11-30: Visibility: the repository is public (made public by the owner on 2026-11-30, after the transfer had left it private); Packagist registration and T9 continue only with a public repository. (owner)
- 2026-11-30: Package name stays `mnaczenski/recommendations` (the vendor is the maintainer, not the GitHub owner). Proposal, pending the owner's confirmation. (T9b)
- 2026-11-30: Organisation rules: the read-only checks are in `evidence/move.md` (Actions allowed, read-only token, no branch protection, private vulnerability reporting disabled). Pending the owner: security channel (GitHub private reporting as in SECURITY.md vs. Shopware's security reporting form named by the organisation's guidance), licence/CLA and commit-title rules, who may push and tag. The owner updates the local `origin` with `git remote set-url`. (T9b, open owner actions)
- 2026-11-30: Contribution rules: the repository adopts the ShopwareCommunityProjects organisation's contribution rules (shopware/shopware's CONTRIBUTING applies: MIT licence stated in the pull request, conventional commit titles, tests that fail without the change, release notes as CHANGELOG entries; RFC issue first for large changes; named maintainer); CONTRIBUTING.md updated. Security channel, package name and branch/tag protection stay pending. (owner)
- 2026-11-30: Security channel: vulnerabilities are reported through Shopware's security reporting form (`https://www.shopware.com/en/contact/security-reporting/`), as the organisation's guidance says; GitHub private vulnerability reporting is not used. SECURITY.md and RELEASING.md updated. (owner)
- 2026-11-30: Package name `mnaczenski/recommendations` confirmed (no organisation vendor). (owner)
- 2026-11-30: Protection: after the release is published and CI is green in the organisation, the owner creates two rulesets: `main` (restrict deletions, block force pushes, no required reviews: single maintainer; required `tests.yml` status checks optional later) and release tags `[0-9]*.[0-9]*.[0-9]*` (restrict deletions and updates). RELEASING.md section 4 step 12, with read-only `gh api` checks. (owner)
- 2026-11-30: SECURITY.md as a foundation, no guarantee: "as it is a foundation, rather than a project-ready solution. They can report, but not guaranteed." SECURITY.md says the extension is a foundation to build on, not a production-ready supported product; reports go privately to Shopware's security reporting form, with no guarantee of assessment, answer, fix or timeline (fixes best effort by the maintainer). The 1.x support period (12 months after 2.0.0) stays, worded as best effort in README, docs/compatibility.md, CHANGELOG 1.0.0 and SECURITY.md; the public API promise is unchanged. (owner)
