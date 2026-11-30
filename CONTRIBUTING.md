# Contributing

Thank you for helping. Bug reports and feature ideas go into [GitHub issues](https://github.com/ShopwareCommunityProjects/MnRecommendations/issues); security problems never do: see [SECURITY.md](SECURITY.md). Changes come as pull requests. Support is best effort, so a review can take a while.

This extension is an Open Foundation of the [ShopwareCommunityProjects](https://github.com/ShopwareCommunityProjects) organisation and follows its contribution rules: the rules of Shopware's own [CONTRIBUTING.md](https://github.com/shopware/shopware/blob/trunk/CONTRIBUTING.md) apply (licence, pull request checklist, conventional commit titles, tests, release notes, review), with the additions below. Maintainer: Moritz Naczenski (GitHub `mnaczenski`), who reviews and decides on changes.

Start with the [README](README.md), then [docs/extending.md](docs/extending.md) (how it works, extension points) and [docs/compatibility.md](docs/compatibility.md) (what is public API).

## Setting up a development shop

You need a Shopware 6.7 shop you can throw away. The simplest is a [dockware](https://dockware.io) container, for example `dockware/shopware:6.7.16.0` (PHP 8.2 or newer and Node are included); any Shopware 6.7.14 or newer development installation works the same way. Never develop or run the tests against a live shop: the integration tests write and delete data, and the scripts below change the shop's configuration.

1. Clone your fork into the shop's `custom/plugins/MnRecommendations` (or copy it there) and make it readable by the web server user.
2. In the shop root:

   ```bash
   bin/console plugin:refresh
   bin/console plugin:install --activate MnRecommendations
   SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh
   bin/build-storefront.sh
   bin/console cache:clear
   ```

3. The tests need Shopware's classes. `tests/bootstrap.php` takes them from `SHOPWARE_DIR`, else from the shop the plugin sits in, else from the plugin's own `vendor/` (`composer install` in the plugin directory, as CI does for the static checks).

Optional: the [example plugin](examples/MnRecommendationsExample) shows the public API in use. Copy it to `custom/plugins/`, `plugin:refresh`, `plugin:install --activate MnRecommendationsExample`, `cache:clear`; the integration tests then also run its type and placement (`ExamplePlacement*Test` skip without it).

## Running the tests

From the plugin directory unless noted. `<shop root>` is the shop's root directory (`/var/www/html` in dockware).

| What | Command |
|---|---|
| Unit tests | `SHOPWARE_DIR=<shop root> <shop root>/vendor/bin/phpunit --testsuite unit`, or `composer test` after `composer install` |
| PHPStan (level 8; `src`, `tests` and the example plugin) | `composer phpstan`, or any PHPStan 2 with `SHOPWARE_DIR=<shop root> phpstan analyse --memory-limit=2G` |
| JS unit tests | `node --test tests/js/*.test.mjs` (the glob form: a directory argument fails on Node 22 and newer) |
| Integration tests | plugin active; `bin/console cache:clear` (shop root); `php tests/ci/seed.php <shop root> > <env file>`; `set -a; . <env file>; set +a`; `<shop root>/vendor/bin/phpunit --testsuite integration` (add `--filter <Test>` for one suite) |
| Administration override check | `php tests/ci/check-admin-overrides.php <shop root>/vendor/shopware/administration/Resources/app/administration/src` |

Notes on the integration tests:
- **Without the exported seed variables they skip silently.** Check the summary for skips.
- `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1` makes the golden-HTML box tests fail instead of skip when the fixtures don't match your shop's environment (CI sets it where they match).
- **OpenSearch suites** (`tests/Integration/OpenSearch`) skip unless Shopware searches products in OpenSearch; `MN_RECOMMENDATIONS_OPENSEARCH_REQUIRED=1` makes them fail instead. `tests/opensearch/switch.sh on`, then `off`, switches a Docker-based test shop to an OpenSearch container and back, restoring the shop's files byte for byte. It runs on the Docker host and needs `MN_SHOP_CONTAINER=<your shop container>` (and `MN_SHOP_ROOT` if the shop isn't in `/var/www/html`); it refuses to run unless you hold the shop lock (`docker exec <your shop container> mkdir /tmp/mn-shop-lock`, released with `rmdir` when you're done; path in `MN_SHOP_LOCK`). Details: [tests/opensearch/README.md](tests/opensearch/README.md).
- Browser, visual and performance checks are described in `tests/browser/README.md`, `tests/visual/README.md` and `tests/perf/README.md`. They need a test shop too; the performance seed adds thousands of products and orders.

CI runs all of this on Shopware 6.7.14 and the newest 6.7 release, with and without OpenSearch, and with the example plugin installed. A pull request is merged only when CI is green.

## Rules for the test shop

- **One integration run at a time per database.** Placement settings are unique per placement and sales channel, and suites set them aside and delete them; two runs at once (or a run next to a browser check) break each other.
- **Tests own their data:** each test creates what it needs (its own customer, setups, placement rows), never relies on rows another test or a seed left behind, never writes raw SQL rows "for a quick check", and removes everything in `finally` (with `parent::tearDown()` in `finally` too).
- **After service or template changes, delete the compiled container and Twig cache:** `cache:clear` rebuilds neither the test kernel's container nor its compiled Twig. After adding, removing or rewiring services delete `<shop root>/var/cache/*/Shopware_Core_Kernel*Container.php*`; after template changes delete `<shop root>/var/cache/*/twig`. Otherwise tests silently run old code or render old templates.
- **Build the administration only with `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1`.** A full administration build needs a lot of memory and, when it fails halfway, leaves the shop's administration broken.
- **Never commit built assets** (`src/Resources/public/administration`, `src/Resources/app/storefront/dist`); `.gitignore` excludes them and every shop builds them.

## Conventions

- `declare(strict_types=1);` in every PHP file; constructor injection with `private readonly`; services in `src/Resources/config/services/<area>.php`; routes as controller attributes.
- **Public API vs internal:** public classes carry the docblock `Public API: stable within a major version`, everything else `@internal`. Everything listed in [docs/compatibility.md](docs/compatibility.md) only changes incompatibly in a major version. A change to the public API updates `docs/compatibility.md`, `docs/extending.md` and the README; a new extension point also goes into the example plugin and its test (`tests/Unit/Example/ExamplePluginTest.php` fails when the example uses a class that isn't public or isn't listed).
- **Data:** a new table, cookie, browser storage key or field on orders goes into [docs/data-and-privacy.md](docs/data-and-privacy.md) with purpose, retention and consent (`tests/Unit/Docs/DataPageTest.php` fails otherwise), and new tables into `MnRecommendations::TABLES` so uninstalling drops them.
- **Store API:** the guide `docs/store-api.md` is checked against the shop (`GuideExamplesTest`); a changed route changes its examples.
- **Changelog:** every change that matters to users gets a line in `CHANGELOG.md` under the next version, with new public API named explicitly and upgrade notes where an update needs more than `plugin:update` and `cache:clear`.
- **Texts in English and German:** storefront snippets `mnRecommendations.*`, administration snippets `mn-recommendations*`; keep both in sync.
- **Templates** add to core blocks with `{{ parent() }}`, never replace them.
- **Theme-neutral:** the extension works with any theme. Fixes for one particular theme belong in that theme, not here; README, docs and tests describe a generic shop.
- **Tests:** one test per requirement and real risk, on the most suitable layer; no tests of Shopware core behaviour the extension only passes through. Every test must be able to fail: break the input once and see it fail before you rely on it.

## Engineering rules

- Use Shopware's extension points only; never patch the core.
- Build for extension: configuration first, so the next project can build on the extension without a fork.
- Stay upgrade-safe: follow the Shopware release cycle and the supported range in [docs/compatibility.md](docs/compatibility.md).
- Add tests that fail without your change.
- Write documentation for humans and for AI coding agents: exact class names, file paths and commands.

## Submitting a change

- **Bug fix:** reproduce it and open an issue; fix it with a test that fails without the fix; open a pull request titled `fix: <what>` that references the issue.
- **Large change** (a new extension point, a changed data model or public API, a new integration): open an **RFC first**, as an issue titled `RFC: <topic>`, before writing the code. Describe the problem, your proposed solution and the alternatives, and give the maintainer a clear decision to make; state a deadline for comments. When it has passed, the maintainer decides and writes the decision and its reasons into the issue. Accepted RFCs are then implemented in pull requests that link the issue. This keeps big discussions out of pull request comments.
- **Everything else:** open a pull request directly; for anything beyond a small fix, an issue first helps to agree on the approach.

Steps:
1. Fork the repository and create a branch.
2. Make the change with tests, update the docs and the changelog as above.
3. Run the unit tests, PHPStan, the JS tests and the integration suites your change touches.
4. Open a pull request with a [conventional commit](https://www.conventionalcommits.org) title (`feat:`, `fix:`, `docs:`, `test:`, `refactor:`, `chore:`; `!` after the type for a breaking change) that says what changed and why, and how you tested it. CI must be green.
5. **Release notes:** a change that matters to users or extension developers gets its `CHANGELOG.md` line under the next version (see *Changelog* above); breaking changes and deprecations also get an upgrade note there. New public API needs its documentation in `docs/compatibility.md` and `docs/extending.md` and an example in the example plugin.
6. **Licence:** state in the pull request that you contribute your code under the project's [MIT license](LICENSE). By contributing you agree that your contribution is licensed under it.

Write access to the repository is granted after your first merged pull request.
