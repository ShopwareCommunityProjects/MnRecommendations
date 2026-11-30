# T9b: repository moved to ShopwareCommunityProjects

Date 2026-11-30. All checks read-only with `gh api` and the owner's token (account `mnaczenski`, scopes without `admin:org`). Nothing was pushed, tagged or changed on GitHub; the local `origin` was not touched.

## Move

The owner transferred `github.com/mnaczenski/MnRecommendations` to `github.com/ShopwareCommunityProjects/MnRecommendations` on 2026-11-30 (owner: "yep, i moved it"). CI run `46415348948` for `bfdcb94` was cancelled by GitHub ("repository transferred"); its static, unit, JS and package jobs were green, the integration jobs never ran. The repository was private after the transfer; the owner made it public later the same day.

## Repository (`repos/ShopwareCommunityProjects/MnRecommendations`)

| Check | First read (private) | Second read (after the owner made it public) |
|---|---|---|
| Owner | `ShopwareCommunityProjects`, type `Organization` | same |
| Visibility | `private` | `public` |
| Default branch | `main` | `main` |
| `main` on GitHub | `bfdcb94a0b5b84db6f0f2d9e054407c35f8de299` | same |
| Local | `origin/main` = `bfdcb94`; local `HEAD` `bc5d076` is one commit ahead (T9b added to the plan), plus T9b's own commits | same |
| Tags | none | none |
| Licence detected by GitHub | MIT | MIT |
| Owner's permissions on the repository | admin (direct collaborator, role admin) | same |
| Teams with access | none | none |
| Webhooks | none (no Packagist hook yet) | none |
| Environments | none | none |
| Forking | not allowed (`allow_forking: false`) | allowed (`allow_forking: true`) |
| Branch protection on `main` | not readable: "Upgrade to GitHub Pro or make this repository public" (403) | not protected (404 "Branch not protected") |
| Repository rulesets, rules on `main` | not readable (same 403) | none (`[]`) |
| Actions | enabled, `allowed_actions: all`, `sha_pinning_required: false` | same |
| Default workflow token permissions | `read`, cannot approve pull requests | same |
| Workflow access from other repositories | `none` | not applicable to public repositories |
| Private vulnerability reporting | not available (404) | **disabled** (`enabled: false`) |
| Dependabot alerts / security updates, secret scanning | disabled | disabled |
| Community profile | README, licence, contributing present; no code of conduct, issue or pull request templates | not re-read |
| Workflow runs | 2: `46391334499` (`0f2c4e7`, failure, handled by T9 part 1), `46415348948` (`bfdcb94`, cancelled by the transfer) | not re-read |

## Organisation (`orgs/ShopwareCommunityProjects`, what the token can read)

| Check | Result |
|---|---|
| Display name, created | "Shopware Open Foundations", 2026-11-23 |
| Plan | `free` (explains the private-repository 403s above) |
| Owner's membership | active, role `admin` |
| Members | 6 |
| Default repository permission for members | `read` |
| Two-factor requirement | off |
| Web commit sign-off required | no (organisation and repository) |
| Security features for new repositories | off |
| Organisation Actions policy, allowed actions, workflow permissions, organisation rulesets | **not readable**: need the `admin:org` scope (`gh auth refresh -s admin:org`); not requested by the agent. The repository-level reads above show the effective result (all actions allowed). |
| Organisation `.github` repository (shared community health files) | none (404) |
| Organisation guidance | the private repository `Open-Foundations-How-to` (README, CONTRIBUTING). Summary of what applies to this repository: foundations live one per repository in this organisation; contributors follow the `shopware/shopware` CONTRIBUTING (licence terms, pull request checklist, conventional commit titles, tests, release notes, review workflow); large changes go through an RFC on the organisation's project board; every foundation has a named maintainer; write access after the first merged pull request; **security problems are reported through Shopware's security reporting form** (also covering the bug bounty), not in issues or pull requests. |

## Effect on the release

- CI: nothing in `.github/workflows/tests.yml` depends on the repository owner; all actions are allowed and the token is read-only, which the workflow needs. No change to the workflow.
- Packagist: the package isn't registered yet, so there's no old URL to update there; register with the organisation URL (RELEASING.md section 4 step 6).
- Package name: kept `mnaczenski/recommendations` (confirmed by the owner on 2026-11-30).

## What only the owner can confirm

1. ~~Package name~~ **answered 2026-11-30**: `mnaczenski/recommendations` confirmed (owner).
2. ~~Security channel~~ **answered 2026-11-30**: Shopware's security reporting form `https://www.shopware.com/en/contact/security-reporting/` (HTTP 200 on 2026-11-30); private vulnerability reporting not used, SECURITY.md and RELEASING.md updated (owner). Original question: `SECURITY.md` uses GitHub private vulnerability reporting, which is currently **disabled**; the organisation guidance names Shopware's security reporting form. Either enable private vulnerability reporting (RELEASING.md section 4 step 2) or decide to switch `SECURITY.md` to Shopware's channel.
3. ~~Licence and contribution terms~~ **answered 2026-11-30** (owner: adopt the organisation's contribution rules; CONTRIBUTING.md updated, see the PRD decision log). Original question: licence and contribution terms: whether the organisation requires anything beyond the MIT licence (for example a CLA or Shopware's licence terms for contributions) and whether this repository adopts conventional commit titles and the RFC step in its CONTRIBUTING.md.
4. ~~Protection~~ **answered 2026-11-30** (owner): rulesets after the release, RELEASING.md section 4 step 12 (`main`: restrict deletions, block force pushes, no required reviews; tags `[0-9]*.[0-9]*.[0-9]*`: restrict deletions and updates). None exist yet (`rulesets: []`, 2026-11-30). Original question: who may push to `main` and create tags; whether `main` or tags `1.*` get branch protection or a ruleset.
5. The organisation-level Actions policy (needs `admin:org`); the repository-level result is "all actions allowed".
6. The local remote: `git remote set-url origin git@github.com:ShopwareCommunityProjects/MnRecommendations.git` (agents never change remotes).
