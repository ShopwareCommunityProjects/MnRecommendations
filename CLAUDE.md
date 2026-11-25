# Recommendations (Shopware 6.7 plugin)

Reusable product recommendation setups (types `recentlyViewed`, `alsoBought`, `ruleBased`), assigned per category and product, shown through a Shopping Experiences element, the placements `cart`, `offcanvasCart`, `checkout` and `autoRecentlyViewed`, and placements of other extensions. Start with `README.md`, then `docs/extending.md` (how it works, extension points) and `docs/compatibility.md` (what is public). Decisions and learnings: `knowledge/INDEX.md`. Features: `specs/INDEX.md`.

## Commands
Verified on 2026-11-24 in a dockware Shopware 6.7.16 shop (PHP 8.2, Node 24, `APP_ENV=dev`), plugin in `custom/plugins/MnRecommendations`. The tests need Shopware's classes: `tests/bootstrap.php` uses `SHOPWARE_DIR`, then the shop the plugin sits in, then the plugin's own `vendor/`.

| What | Command (from the plugin directory unless noted) | Result on 2026-11-24 |
|---|---|---|
| Unit tests | `SHOPWARE_DIR=<shop root> <shop root>/vendor/bin/phpunit --testsuite unit` (or `composer test` after `composer install`, as CI does) | all pass |
| PHPStan (level 8; `src`, `tests`, `examples/MnRecommendationsExample/src`) | `SHOPWARE_DIR=<shop root> <phpstan> analyse --memory-limit=2G` (`composer phpstan` with the plugin's vendor; in the dev shop PHPStan is installed separately, not in the shop's `vendor/bin`) | no errors |
| Integration tests | plugin active; `bin/console cache:clear` (shop root); `php tests/ci/seed.php <shop root> > <env file>`; `set -a; . <env file>; set +a`; `<shop root>/vendor/bin/phpunit --testsuite integration` (add `--filter <Test>` for one suite). Without the exported seed variables the tests skip silently. Add `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` to fail instead of skip when the golden-HTML fixtures don't match the shop's environment; `MN_RECOMMENDATIONS_TIMING=1` (with `APP_ENV=prod`) adds the informational timing of `BoxSettingsQueryCountTest`. | all pass (162; default and random order) |
| JS unit tests | `node --test tests/js/*.test.mjs` (glob form: a directory argument fails on Node 22 and newer) | all pass (57) |
| Visual check (box geometry R7, click R6) | `node tests/visual/measure-boxes.mjs --help`; setup, custom themes on a throwaway channel and teardown in `tests/visual/README.md` (needs an Admin API user) | not run in FEAT-0002 T13 (no admin user for agents) |
| Performance: statistics (FEAT-0004) | `tests/perf/README.md` step 4: `seed-statistics`, `measure.php statistics`, `remove-statistics` (prod mode, exclusive shop slot) | all filters ≤ 1 s on about 2 M daily totals (2026-11-25, docs/performance.md) |
| Browser check: statistics (FEAT-0004) | `tests/browser/README.md` (`tests/browser/tracking-check.mjs`, Playwright in tier-app, admin login as above, desktop Chrome user agent: the bot filter drops `HeadlessChrome`) | see specs/recommendation-tracking/verification.md |
| Admin override check | `php tests/ci/check-admin-overrides.php <shop root>/vendor/shopware/administration/Resources/app/administration/src` | 0 problems |
| Administration build | shop root: `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh` | builds every active plugin's administration |
| Storefront build | shop root: `bin/build-storefront.sh` (storefront JS, then `theme:compile`) | OK after the SCSS fix below |
| Install | shop root: `bin/console plugin:refresh && bin/console plugin:install --activate MnRecommendations && bin/console theme:compile && bin/console cache:clear` | installs and activates |
| Example plugin | copy `examples/MnRecommendationsExample` to `custom/plugins/`, `plugin:refresh`, `plugin:install --activate MnRecommendationsExample`, `cache:clear`, then the administration build | type and placement appear in the administration |
| Release zip | `shopware-cli extension package . --output-directory build` (excludes in `.shopware-extension.yml`) | not run locally (no shopware-cli); CI's release job runs it |

**Admin login for agents (test shop only):** agents may log into the dockware test shop's administration (`tier-app`, `http://localhost/admin`) with the user from `~/.config/mn-tier-app-admin.env` (`ADMIN_USER`, `ADMIN_PASSWORD`, `ADMIN_URL`) for screenshots and visual checks, including `measure-boxes.mjs` (map to `MN_VISUAL_ADMIN_USER`/`MN_VISUAL_ADMIN_PASSWORD`). Pass the file with `docker exec --env-file`, never print it or put the values on a command line. Never use it against production. Playwright: `playwright-core` in `/var/www/e2e` inside the container.

**Building assets:** only ever `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1` for the administration. A full administration build runs out of memory in a 4 GB container after emptying the core administration output, which breaks the administration for everyone (restore from the locked `shopware/administration` package and `assets:install`). `CI=1 bin/build-administration.sh` skips plugins installed through the database and "succeeds" without building this plugin. Built assets (`src/Resources/public/administration`, `src/Resources/app/storefront/dist`) are never committed (`.gitignore`); the release zip contains them.

## Conventions
- `declare(strict_types=1);` everywhere; constructor injection with `private readonly`; services in `src/Resources/config/services/<area>.php` (PHP config), imported by `services.php`; routes as controller attributes.
- **Public API vs internal:** public classes carry the docblock `Public API: stable within a major version`, everything else `@internal`. Anything listed in `docs/compatibility.md` (classes, tags, entities and fields, type and placement names, config schemas, Twig blocks, page extensions, snippet namespaces, cache tags, the command) only changes in a major version. Update `docs/compatibility.md`, `docs/extending.md` and the README with every public change; `tests/Unit/Example/ExamplePluginTest.php` fails when the example uses a class that isn't public or isn't listed.
- New extension points belong in `examples/MnRecommendationsExample` and its test.
- **Naming conventions the administration relies on:** type label `mn-recommendations.types.<type>.label`, type config component `mn-recommendations-type-config-<type>`, placement label `mn-recommendations.placements.<placement>.label`, config error texts `global.error-codes.<error key>`. Config write violations go on sub-paths (`/config/<n>`, `/type`), never on the root of a JSON field (the 6.7 administration crashes on those).
- Type configs carry `"v"`; a released config version is never reinterpreted (R24). Config validation runs only for `AdminApiSource` writes (Admin and Sync API).
- **Ids:** lowercase before `Uuid::isValid()` (it rejects uppercase hex). Missed in four tasks.
- **Test helper names:** PHP method names are case-insensitive, so never name a helper `setup()` (collides with PHPUnit's `setUp()`) or `service()` (collides with `IntegrationTestCase::service()`); both are fatal errors.
- **Integration tests in a shared dev shop:**
  - run `bin/console cache:clear` before a run; `cache:clear` rebuilds neither the test kernel's compiled container nor its compiled Twig: after adding, removing or rewiring services delete `var/cache/prod_*/Shopware_Core_KernelProdContainer.php*`, and after template changes delete `var/cache/{dev,prod}_*/twig` (otherwise tests silently render old templates);
  - run suites one after another, never two runs at the same time: placement settings are UNIQUE per placement and sales channel, and suites set them aside and delete them. When several tasks work in parallel, integration runs, browser checks and theme installs are scheduled one at a time (LRN-0003);
  - tests own their data: no shared placement rows in seeds, never raw SQL rows "for a quick check"; a dedicated customer per suite; `parent::tearDown()` in `finally`;
  - "renders nothing" assertions check the marker of the placement under test (`data-mn-recommendation-placement="cart"`), not the plugin's name;
  - in-process storefront requests need a `MockArraySessionStorage` session and `services_resetter->reset()` between requests.
- **Golden-HTML baselines** (`tests/Integration/Regression/BoxBaselineTest.php`): fixtures carry an environment fingerprint and skip on mismatch, but fail with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` (set in the CI 6.7.16 leg). Prove "unchanged" claims on raw output, not only normalised HTML, and record fixtures only while no other change is being synced into the shop (LRN-0023).
- **Test sizing:** one test per acceptance criterion and real risk, on the single most suitable layer; no tests of Shopware core behaviour the plugin only passes through; no exact CSS class-string assertions (LRN-0027).
- **Cross-task conventions** (snippet keys, error codes, component or config names) have one named owner task in the plan, and one task that verifies them (LRN-0012).
- **Version bumps** update every dependent constraint (the example plugin's `mn/recommendations` range, CI): a caret on 0.x excludes the next minor (LRN-0026).
- Area seed files (`tests/ci/seed/<area>.php`) run in `seed.php`'s scope: prefix their variables, and guard injected variables with `isset()` + `assert()` for PHPStan.
- **Storefront SCSS** (`src/Resources/app/storefront/src/scss/base.scss`): keep `:has()` arguments to single class selectors. Shopware's scssphp fails on a selector list or an attribute selector inside `:not(:has(...))` when the theme uses `@extend`, and then no theme compiles.
- Templates add to core blocks with `{{ parent() }}`, never replace them (other plugins extend the same blocks).
- Texts in English and German (storefront snippets `mnRecommendations.*`; administration `mn-recommendations*`); keep both in sync.
- Every version gets a `CHANGELOG.md` entry (`## x.y.z`, bold feature names, new public API named explicitly); version in `composer.json`.
- README and docs describe a generic shop; never mention a specific merchant's shop. The plugin stays theme-neutral: fixes for a specific theme are made and tracked in that theme's repository, never documented here; specs and tests use generic names like "custom theme A" (LRN-0028, ADR-0014).
