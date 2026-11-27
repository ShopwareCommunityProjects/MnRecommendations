# R4 tests (T3)

Test shop: dockware Shopware 6.7.16 (`tier-app`), plugin 1.0.0, under the shop lock, 2026-11-27. Seed: `tests/ci/seed.php`.

## Suites (final run, after the review findings)

| Suite | Result |
|---|---|
| Unit (`--testsuite unit`) | OK, 504 tests |
| PHPStan level 8 | no errors |
| JS (`node --test tests/js/*.test.mjs`) | 107 pass, 0 fail |
| Integration `tests/Integration/Core` | OK, 33 tests (includes `SetupDeletionPlacementTest`, 5 tests, 84 assertions) |
| Integration `tests/Integration/CrossCutting` | OK, 36 tests, 1 skip (informational timing, `MN_RECOMMENDATIONS_TIMING` not set) |
| Integration `tests/Integration/Placement` | OK, 17 tests, 2 skips (example plugin not installed), 1 core deprecation (`LandingPageTranslationEntity`) |
| Browser `tests/browser/deleted-setup-check.mjs` | 4 of 4 pass (`r4-browser.json`) |

`SetupDeletionPlacementTest` cases: Admin API delete as admin; Admin API delete as a deleter whose role lacks `mn_recommendation_placement_setting:update`; Sync API delete; Sync API delete of two setups in one payload; repair migration (inside a rolled-back transaction, assertions only on the test's own rows).

## PHP break runs (each restored afterwards)

| Break | Result |
|---|---|
| `SetupDeletionSubscriber` unregistered (`kernel.event_subscriber` tag removed in `entities.php`, compiled container deleted) | 4 failures, one per delete case: the three single-setup delete cases fail with "S1 row: off, without a setup", the two-setup Sync case with "first setup's row: off, without a setup". Migration case passes |
| Subscriber handles only the first deleted id (`array_slice($setupIds, 0, 1)`) | only the two-setup Sync case fails ("second setup's row: off, without a setup") |
| Follow-up write in `USER_SCOPE` instead of `SYSTEM_SCOPE` | the deleter case fails: delete answers 403 `FRAMEWORK__MISSING_PRIVILEGE_ERROR`, missing `mn_recommendation_placement_setting:update` |
| Migration `WHERE active = 2` | the migration case fails ("the broken row is switched off") |
| `AutoRecentlyViewedPageTest::restoreSettings()` with the old `'active' => (bool) $row['active']` | a kept active row without a setup comes back active (with the fix: inactive) |

## JS break runs

| Break | Result |
|---|---|
| `isCellChanged` gate removed from `validateMatrix()` | the new R4 test fails |
| `missingSetup` never reported | the new R4 test's positive control and "matrix: validation" fail |

Browser break runs: `r4-browser-break-runs.json`.
