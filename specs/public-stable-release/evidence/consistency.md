# T7: consistency check (2026-11-27)

`python3 -I specs/public-stable-release/evidence/t7-scripts/consistency.py .` from the repository root: package name and repository URL (T1 convention), tag name (RELEASING.md vs. workflow), supported range and CI wording (README, compatibility.md, CHANGELOG 1.0.0, CONTRIBUTING, `tests.yml`, resolver), the 12-month period, each R5 limitation, each R9 topic, each R11 item, `api-review.md` against every class with the public docblock and every section of compatibility.md's *What is public API*, and T7's own corrections. Exit 1 on any `FAIL`.

First run (before T7's corrections): 3 FAIL: the old package name in CLAUDE.md, CLAUDE.md's release-job claim, and a case error in the check itself (CONTRIBUTING was right; the keyword test was fixed). Final run:

```
PASS composer.json name (mnaczenski/recommendations)
PASS example composer.json name (mnaczenski/recommendations-example)
PASS example requires the package ^1.0 ({'shopware/core': '~6.7.14', 'shopware/storefront': '~6.7.14', 'mnaczenski/recommendations': '^1.0'})
PASS composer.json homepage/support URLs
PASS no old package name outside the CHANGELOG upgrade note
PASS CHANGELOG names the old name only in the 1.0.0 upgrade block (hits at lines [20], 1.0.0 upgrade block lines 18-24)
PASS every github.com/mnaczenski URL is the repository (mnaczenski/MnRecommendations)
PASS README install command
PASS README update command
PASS RELEASING tag 1.0.0 without v
PASS workflow tag trigger matches 1.0.0 and not v1.0.0
PASS composer version 1.0.0 and CHANGELOG ## 1.0.0
PASS RELEASING names the package and repository
PASS composer shopware/core ~6.7.14 (~6.7.14)
PASS composer shopware/storefront ~6.7.14 (~6.7.14)
PASS composer shopware/administration ~6.7.14 (~6.7.14)
PASS example constraint ~6.7.14
PASS README range + CI wording
PASS compatibility range + CI wording
PASS CHANGELOG 1.0.0 range + CI wording
PASS CONTRIBUTING CI wording
PASS workflow minimum v6.7.14.0 and newest resolved
PASS resolver pins minimum v6.7.14.0
PASS workflow has OpenSearch job on both versions
PASS no release upload in workflow
PASS README doesn't offer a release zip install
PASS CLAUDE.md has no release-job claim
PASS 12 months in README
PASS 12 months in compatibility.md
PASS 12 months in CHANGELOG 1.0.0
PASS 12 months in SECURITY.md
PASS R5 hanging OpenSearch, no time limit
PASS R5 not measured above 50,000 products
PASS R5 verified on the supported versions only
PASS R9 README section Installation
PASS R9 README section Updating
PASS R9 README section Configuration
PASS R9 README section Limitations
PASS R9 README section Support and versions
PASS R9 README section Requirements
PASS R9 activation
PASS R9 asset build
PASS R9 support promise
PASS R9 versioning promise
PASS R9 range in Requirements
PASS R10 data page linked from README
PASS R11 SECURITY private reporting
PASS R11 SECURITY what happens next
PASS R11 CONTRIBUTING Setting up a development shop
PASS R11 CONTRIBUTING Running the tests
PASS R11 CONTRIBUTING Rules for the test shop
PASS R11 CONTRIBUTING Submitting a change
PASS R11 test-shop rules: one run at a time, own data, finally, compiled container, admin build, built assets
PASS api-review names every public class (29)
PASS api-review covers compatibility section "PHP"
PASS api-review covers compatibility section "Service tags"
PASS api-review covers compatibility section "Data"
PASS api-review covers compatibility section "Store API"
PASS api-review covers compatibility section "Administration"
PASS api-review covers compatibility section "Storefront"
PASS api-review covers compatibility section "Behaviour with OpenSearch (since 0.6.0)"
PASS no Sales Channel Scope section in docs/README
PASS contributor scripts have no maintainer container default
RESULT PASS (0 failed)
```

Break runs (each on a scratch copy of the repository, one change each, removed afterwards):

| Break | Result |
|---|---|
| example package name back to `mn/recommendations-example` | RESULT FAIL: example name, old name found in `examples/MnRecommendationsExample/composer.json:2` |
| README without the 12-month sentence | RESULT FAIL: `12 months in README` |
| workflow tag trigger `v*` | RESULT FAIL: tag trigger |
| one public class name (`Tags`) removed from `api-review.md` | RESULT FAIL: `api-review names every public class (29) (Tags)` |
| README limitation "Not measured above 50,000 products" reworded | RESULT FAIL: R5 |
| README install command with the old package name | RESULT FAIL: old name in `README.md:44`, install command |
| CHANGELOG: old name added to the 0.6.0 entry (review round 1) | exit 1: `CHANGELOG names the old name only in the 1.0.0 upgrade block` (hits at lines 20, 34; block 18–24) |
| CHANGELOG: old name added to the 1.0.0 intro line, outside the upgrade block | exit 1: same check (hits at lines 5, 20) |

Allowed: `CHANGELOG.md` names `mn/recommendations` only inside the 1.0.0 entry's *Upgrade* block (from its `**Upgrade:**` line to the next `## ` heading; checked by line number) for projects that required the old name. Not checked here (orchestrator's files): `docs/system/` still says `mn/recommendations`, 0.x versions and the old CI jobs; `knowledge/`: ADR-0007 and LRN-0026 have the old package name or "best effort" API wording, ADR-0008 describes the GitHub release upload.
