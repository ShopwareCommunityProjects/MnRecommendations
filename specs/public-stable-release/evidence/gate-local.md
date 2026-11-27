# T7: local release gate, test runs (2026-11-27)

Content: HEAD `ead6bef` (T1–T6) plus T7's uncommitted corrections (docs, example package name, contributor script defaults). Every check below was also seen to fail once (LRN-0043). Raw JUnit reports and logs stayed in the task's scratch area.

## Dev test shop (dockware Shopware 6.7.16.0, PHP 8.2.35, Node 22.23.4, `APP_ENV=dev`), inside the shop lock

Sync as in CLAUDE.md (`src tests docs examples composer.json phpstan.neon.dist phpunit.xml.dist`), file list compared with the repository: no leftovers besides built assets. Compiled containers and Twig deleted, `plugin:refresh`; plugin `mnaczenski/recommendations` 1.0.0 active. Example plugin copied from `examples/`, installed and activated (`plugin:list` shows the renamed package `mnaczenski/recommendations-example` 0.1.0), removed again at the end (uninstall, directory deleted, `plugin:refresh`, storefront 200).

| Check | Command | Result |
|---|---|---|
| Unit | `phpunit --testsuite unit --log-junit …` | OK, 504 tests, 2026 assertions |
| Unit skip check (CI `static` allow list: none) | `check-skips.php <junit> --min-tests 490` | exit 0: 504 tests, 0 skipped |
| PHPStan level 8 | PHPStan 2.3.6, `phpstan.neon.dist` included from a config with its own `tmpDir` | no errors |
| JS | `node --test tests/js/*.test.mjs` | 107 pass, 0 fail |
| Admin override check | `check-admin-overrides.php <shop>/vendor/shopware/administration/…/src` | 5 components checked, 0 problems |
| Integration, OpenSearch off, default order | seed exported, `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`, `--display-skipped --display-incomplete --log-junit` (`t7-scripts/integ.sh`) | OK, 315 tests, 4725 assertions, 45 skipped (44 `OpenSearch\*`, 1 timing), 1 deprecation (not displayed in this run; T3 recorded it as core's `LandingPageTranslationEntity`) |
| Integration, OpenSearch off, random order | same, `--order-by=random` (seed 1795788061) | OK, 315 tests, 45 skipped |
| Skip check, `integration` job allow list (baseline leg: timing case + `OpenSearch\*`, baselines **not** allowed) | `check-skips.php <junit> --min-tests 300 --allow …` | exit 0 on both runs: 45 skipped, 45 allowed, 0 unexpected. `ExamplePlacement*Test` ran (not skipped): the example plugin was installed |
| OpenSearch on | `MN_SHOP_CONTAINER=tier-app tests/opensearch/switch.sh on --throw=1` | `state: on`, alias with 181 documents, storefront 200 |
| Integration, OpenSearch on, default order | as above plus `es:index --no-queue` after the seed and `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1` | OK, 315 tests, 5980 assertions, 1 skipped (timing) |
| Integration, OpenSearch on, random order | same, `--order-by=random` (seed 1795788359) | OK, 315 tests, 1 skipped |
| Skip check, `integration-opensearch` allow list (timing + `BoxBaselineTest::*`) | `check-skips.php … --min-tests 300` | exit 0 on both runs: 1 skipped, 0 unexpected |
| Guide check | part of each integration run | `GuideExamplesTest: ran 20 examples, 20 mn-example markers` in all four runs |
| OpenSearch off | `switch.sh off`, `switch.sh status` | `state: off`, `.env.local` block absent, config file absent, container absent |
| Unit again after the doc corrections | synced again, full unit suite; `DataPageTest` and `ExamplePluginTest` alone | OK, 504 tests; OK, 23 tests |

PHPUnit's own summary lines of the four integration runs, copied from the kept logs (PHPUnit 11.5.57, PHP 8.2.35). Only the two random-order runs print a seed; the default-order runs have none:

```
off-default:  OK, but there were issues!  Tests: 315, Assertions: 4725, Deprecations: 1, Skipped: 45.
off-random:   Random Seed:   1795788061
              OK, but there were issues!  Tests: 315, Assertions: 4725, Deprecations: 1, Skipped: 45.
on-default:   OK, but there were issues!  Tests: 315, Assertions: 5980, Deprecations: 1, Skipped: 1.
on-random:    Random Seed:   1795788359
              OK, but there were issues!  Tests: 315, Assertions: 5980, Deprecations: 1, Skipped: 1.
```

Break runs:

| Break | Result |
|---|---|
| Skip check of the OpenSearch-off report with the `integration-opensearch` allow list | exit 1: the 44 OpenSearch tests listed as unexpected skips |
| `switch.sh status` without `MN_SHOP_CONTAINER` (new: no maintainer default) | exit 2, message names the variable |

## Static checks against the lowest and newest Shopware (throwaway `php:8.2-cli`, Composer 2.11.1 copied from `composer:2`)

One container (`intl gd zip pdo_mysql bcmath` added with `docker-php-ext-install`, as CI's `setup-php` provides them), no published ports, repository copy without `specs/` and `knowledge/`, removed afterwards. CI runs the newest leg on PHP 8.3 and 8.4; this check used PHP 8.2 for both (tasks.md).

| Leg | Installed | PHPStan (`composer phpstan`) | Unit (`composer test`) |
|---|---|---|---|
| `composer update --prefer-lowest` | `shopware/core`, `storefront`, `administration`, `elasticsearch` v6.7.14.0; PHPStan **2.1.0**; PHPUnit 11.5.50 | **21 errors** (all from PHPStan 2.1.0's older inference/rules, e.g. `BoxSettings.php:103`, `StatisticsReader.php:201/239`, `parity-census.php`) | 504 tests OK with `zend.assertions=-1`; **31 failures** with the image's default `zend.assertions=1` |
| same Shopware, only PHPStan raised | PHPStan 2.1.40: 16 errors; 2.2.0: 4; 2.3.0: 1; 2.3.1: 1; **2.3.2: 0**; 2.3.3, 2.3.6, 2.3.7: 0 | | |
| `composer update` (highest) | `shopware/*` v6.7.16.2 (the resolver's newest), PHPStan 2.3.7, PHPUnit 11.5.58 | no errors | 504 tests OK with `zend.assertions=-1` (skip check exit 0); 31 failures with `zend.assertions=1` |

`python3 -I tests/ci/resolve-shopware-versions.py` (live Packagist): `lowest=v6.7.14.0`, `newest=v6.7.16.2`.

**Findings (not fixed in T7, files not owned):**
1. CI's `static` lowest leg runs `composer update --prefer-lowest` and then `composer phpstan`: with `"phpstan/phpstan": "^2.1"` it installs 2.1.0 and fails with 21 errors. Raising the constraint in `composer.json` `require-dev` to `^2.3.2` makes the lowest leg pass PHPStan (checked above).
2. 31 unit tests (`RecommendationServiceTest` 22, `PlacementPageSubscriberTest` 7, `ExamplePluginTest` 2) fail whenever `zend.assertions=1`: core's `EntitySearchResult` constructor asserts that the entity name matches the collection's first entity (`The entity name must match the entity collection.`), and the tests' stub results don't. Same on 6.7.14.0 and 6.7.16.2; dockware runs with `-1`. Whether CI's PHP setup enables assertions is unverified until the first run.
