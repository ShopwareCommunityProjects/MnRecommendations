# T4: CI for the public repository, local verification (2026-11-27)

CI can only run after the owner pushes (T9). Everything below was checked locally on the workflow as written (`.github/workflows/tests.yml`), the version resolver (`tests/ci/resolve-shopware-versions.py`) and the skip check (`tests/ci/check-skips.php`). Every check was also broken once and seen to fail (LRN-0043). Fixture files, JUnit reports and broken copies stayed in the task's scratch area and are not committed.

## Job matrix (as resolved on 2026-11-27)

| Job | Legs | Notes |
|---|---|---|
| `versions` | 1 | `python3 -I tests/ci/resolve-shopware-versions.py --github-output "$GITHUB_OUTPUT"`; no fallback |
| `static` | `v6.7.14.0` lowest deps / PHP 8.2; `v6.7.16.2` highest / PHP 8.3; `v6.7.16.2` highest / PHP 8.4 | asserts installed `shopware/core` (lowest `6.7.14.*`, highest = resolved newest); PHPStan; unit tests with JUnit; skip check (no skip allowed, at least 490 tests) |
| `js` | 1 | `node --test tests/js/*.test.mjs` (independent of the Shopware version) |
| `integration` (OpenSearch off) | `v6.7.14.0`; `v6.7.16.2` (box baselines required: matches the fixtures' `shopware=6.7.16`); `trunk` (continue-on-error) | asserts `bin/console --version`; adds a German storefront domain; example plugin; admin override check; seed; integration suite incl. guide check with JUnit; skip check |
| `integration-opensearch` | `v6.7.14.0`; `v6.7.16.2` | OpenSearch 2.19.4 service, `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1`, `es:index --no-queue`; same steps; skip check |
| `package` | 1 | `shopware-cli extension package` (shopware-cli 0.22.0), zip uploaded as workflow artifact `plugin-zip` (7 days); no `gh release`, `contents: read` only |
| `tag-check` | tag runs only | tag (`1.0.0` style, trigger `[0-9]+.[0-9]+.[0-9]+`) = `composer.json` `version`, `CHANGELOG.md` has `## <version>` |

If the newest 6.7 leaves the 6.7.16 patch line, the resolver adds a pinned `v6.7.16.2` integration leg with the baselines required (checked below with a crafted Packagist answer).

Skip allow lists (checked with `check-skips.php`):
- unit: none;
- `integration`: `BoxSettingsQueryCountTest::testTimingIsRecorded`, `Integration\OpenSearch\*`, and `BoxBaselineTest::*` only on legs without the baseline flag;
- `integration-opensearch`: the timing case and `BoxBaselineTest::*` (baselines aren't required there). A skipped OpenSearch test fails.

Pinned actions (Open question 16): `actions/checkout` v6.1.0, `actions/setup-node` v6.5.0, `actions/upload-artifact` v6.0.0, `shivammathur/setup-php` 2.37.2, `shopware/shopware-cli-action` v3.0.0, all by commit SHA (the shopware-cli binary itself pinned to release 0.22.0); `shopware/github-actions/setup-extension` by the SHA of `main` on 2026-11-27 (that repository has no tags). The SHAs were read with `git ls-remote` on 2026-11-27.

Test-count floors (`--min-tests`): unit 490, integration and OpenSearch jobs 300, following the suite counts of 2026-11-27 (500 unit, 310 integration); the workflow says to raise them when the suites grow. Not floating: setup-extension's nested `shopware/setup-shopware@main` and `shopware-version@main` still float (stated in the workflow).

## actionlint

`rhysd/actionlint:latest` (1.7.12, pulled once; runs shellcheck on every `run:` script), no network, workflow mounted read-only:

| Run | Result |
|---|---|
| `.github/workflows/tests.yml` | 0 errors, exit 0 (again after the review fixes: CLI pin, header, floors) |
| Break: a scratch copy with `needs.versions.outputs.opensaerch` and an unquoted `[ $TAG = $version ]` | exit 1: `property "opensaerch" is not defined in object type {integration; lowest; newest; opensearch; static}`, shellcheck SC2086 twice |

## Version resolver (host, `python3 -I`, Python 3.9)

| Run | Result |
|---|---|
| Packagist (live) | exit 0: `lowest=v6.7.14.0`, `newest=v6.7.16.2`, `baseline_release=6.7.16`; integration legs `v6.7.14.0`, `v6.7.16.2` (baselines), `trunk`; OpenSearch legs `v6.7.14.0`, `v6.7.16.2` |
| `--github-output <file>` | exit 0, the same six lines appended to the file |
| Unreachable URL (`https://repo.packagist.invalid/...`) | exit 1: `could not read ...: nodename nor servname provided` |
| Answer with only 6.6, 6.8 and a 6.7 RC | exit 1: `no stable Shopware 6.7 release found` |
| Answer without `shopware/core` | exit 1: `no shopware/core packages` |
| Answer without `v6.7.14.0` | exit 1: `the minimum v6.7.14.0 is not in ...` |
| Answer with `v6.7.17.0` newest (and `6.7.17.1-RC1`) | exit 0: newest `v6.7.17.0` (RC ignored), baselines not on it, extra pinned `v6.7.16.2` leg with baselines added |
| Fixtures disagreeing (one copy re-labelled `shopware=6.7.15`) | exit 1: `box baseline fixtures disagree on the Shopware version: 6.7.15, 6.7.16` |
| No fixtures | exit 1: `no box baseline fixtures found` |

## Skip check (`php:8.2-cli` throwaway, no network, repository's `tests/ci` read-only)

Source: real PHPUnit 11.5.57 JUnit reports from tier-app (6.7.16.0, plugin 0.6.0 as synced, OpenSearch off, seed exported, example plugin **not** installed), taken inside the shop lock on 2026-11-27: unit (500 tests, 0 skipped) and integration (310 tests, 48 skipped). Derived fixtures: the three example-placement skips removed ("example installed"), every test skipped ("seed missing"), one box baseline skipped, an empty report.

| Run | Allow list | Result |
|---|---|---|
| A: integration, only allowed skips | integration job, leg without the baseline flag, `--min-tests 300` | exit 0: 310 tests, 45 skipped (44 by `OpenSearch\*`, 1 timing) |
| B: same | integration job, baseline leg | exit 0 (no baseline skipped) |
| C: real tier-app run, example plugin not installed | integration job | exit 1: the 3 `ExamplePlacement*Test` skips listed |
| D: a box baseline skipped | baseline leg | exit 1: `BoxBaselineTest::testProductPageWithTheElement` |
| E: every test skipped (seed missing) | integration job | exit 1: 257 unexpected skips |
| F: OpenSearch tests skipped | `integration-opensearch` job | exit 1: 44 unexpected |
| G: empty report | none | exit 1: `Too few tests: 0` |
| H: real unit run | none, `--min-tests 490` | exit 0: 500 tests, 0 skipped |
| I: unit | `--min-tests 600` | exit 1: `Too few tests: 500` |
| J: missing file | – | exit 2 |
| K: `--allow ...\OpenSearch` without `*` | – | exit 1 (a class prefix needs the wildcard) |

Data-set names (`testX with data set "a"`) appear in the JUnit `name` attribute and are covered by the class wildcards.

PHPStan 2.3.6, level 8, `treatPhpDocTypesAsCertain: false` on `check-skips.php` (in tier-app, from `/tmp`, not the plugin directory): no errors. Break: a copy returning `(string) $tests` → 1 error (`Offset 'tests' (int) does not accept type string`).

## German storefront domain (CI step)

A fresh CI shop has one English domain; `RecentlyViewedStorefrontTest::testConsentEntryInEnglishAndGerman` is then incomplete, which JUnit reports as skipped, and the skip check would fail every integration leg. The workflow adds a German domain (`<first domain>/de`, de-DE language and snippet set) to the first storefront sales channel before the seed. Checked in a throwaway `dockware/shopware:6.7.16.0` container (no network, no ports, removed afterwards), whose fresh shop also has a single English domain:

| Run | Result |
|---|---|
| The step's SQL | 1 German domain; run again: still 1 (idempotent) |
| After `cache:clear`: `/de/` and `/` | both 200, `<html lang="de-DE"` and `<html lang="en-GB"` |
| Break: locale code `xx-XX` instead of `de-DE` | count 0 → the step's `[ "${count:-0}" -ge 1 ]` fails |

The version assertion (`case "$(bin/console --version)" in "Shopware ${EXPECTED#v} "*`) on the same container (`Shopware 6.7.16.0 (env: dev, debug: true)`): matches `v6.7.16.0`, rejects `v6.7.16.2` and `v6.7.1.0`. In CI the setup action sets `COMPOSER_ROOT_VERSION` to the checked-out tag, so the kernel reports that version.

## Not verifiable before the push (T9)

Every job on GitHub Actions: the setup action on 6.7.14.0 and 6.7.16.2, the builtin MySQL accepting `mysql -h 127.0.0.1 -u root` (the setup action itself connects as `root@127.0.0.1` without a password), the integration suites on 6.7.14.0 and with OpenSearch on 6.7.14.0, `composer test -- --log-junit`, the `shopware-cli` package build and the artifact upload, the tag trigger and tag check.
