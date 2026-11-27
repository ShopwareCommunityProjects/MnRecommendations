# T7: README-only install and uninstall in a throwaway shop (2026-11-27)

One throwaway container from an image already present, `dockware/shopware:6.7.16.0` (fresh demo shop, Composer project, `APP_ENV=dev`), started without published ports, removed afterwards; nothing in the dev test shop was changed by it (Playwright and its browser were copied out of the dev shop read-only). **6.7.14:** no `dockware/shopware:6.7.14.x` image is present locally, so the lowest supported version was not installed (only its static checks ran, see `gate-local.md`); the first install on 6.7.14 is CI's (T9).

Package source: a throwaway git copy of the release content (HEAD `ead6bef` plus T7's uncommitted corrections; 664 files, tracked and untracked-not-ignored) with the annotated tag `1.0.0`, in the container at `/opt/vcs/mn-recommendations`. The one step not in the README stands in for Packagist: `composer config repositories.mn-local vcs /opt/vcs/mn-recommendations`. Everything else follows the README word for word, as `www-data` in the shop root. Scripts: `t7-scripts/`.

## Install (README *Installation*)

| Step | Command | Result |
|---|---|---|
| 1 | `composer require mnaczenski/recommendations` | locks and installs `mnaczenski/recommendations (1.0.0)`, constraint `^1.0` written to the project's `composer.json`, `assets:install` OK |
| 2 | `bin/console plugin:refresh`, `bin/console plugin:install --activate MnRecommendations` | installed and active, 1.0.0, *Required by composer: Yes*; 12 tables, 8 migration rows, config key `MnRecommendations.config.trackingEnabled`, 3 scheduled tasks (`obs.sh`) |
| 3 | `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh`, `bin/build-storefront.sh`, `bin/console theme:compile`, `bin/console cache:clear` | each exit 0; the administration build built "MnRecommendations" into the package's `src/Resources/public/administration`; storefront script `…/js/mn-recommendations/mn-recommendations.js` served with 200, the administration bundle files with 200 |
| 4 | `bin/console mn:recommendations:index-co-purchase` | `Co-purchase pairs rebuilt for 2 sales channel(s).` |

## Configure and see it work (README *Configuration*)

The configuration was written through the Admin API, the same writes the administration makes (`configure.php`): a *Rule-based* setup "T7 same category" (`sameCategory`, heading "Similar products (T7)"), the *Cart* placement for the storefront channel with that setup, switched on, and a block with the *Recommendations* element (fixed setup) in the default product page layout. Then the storefront (`sfcheck.sh`) and the administration (`admincheck.mjs`, Playwright, the throwaway image's own default admin login) were checked:

| Check | Result |
|---|---|
| Product page with the element | HTTP 200, 1 element, heading shown, 1 recommended product (the category's other product) |
| Cart page after adding a product | HTTP 200, `data-mn-recommendation-placement="cart"` present, heading shown |
| Administration: *Marketing > Recommendations* setups list | PASS, the setup is listed (`t7-admin/1-setups.png`) |
| Setup detail | PASS, name shown (checked in the page's input values; its screenshot isn't kept, so `t7-admin/` has no file 2) |
| Placements tab, *Cart* card | PASS, storefront row: "T7 same category", *Active* on (`t7-admin/3-placements-cart.png`) |
| Layout editor | PASS, the element renders the heading and product boxes (`t7-admin/4-layout-element.png`) |
| JavaScript errors in the administration | none |
| Break: the same administration check with the plugin deactivated | exit 1: setups list, detail and placements tab FAIL |

Not done: clicking through the administration to create the setup, the placement and the layout block (the writes went through the Admin API); the screens that show them were checked.

## Uninstall (README *Uninstalling*, data page *Uninstalling*)

Before uninstalling, a role with the *Recommendations* privileges (`extra.php`, Admin API) and a per-sales-channel value of `trackingEnabled` were added, so every leftover category has something to show. Observed with `obs.sh` (database) and `sfcheck.sh` (storefront) after each step:

| Step | Tables | Config keys | Migration rows | Scheduled tasks | Roles with the privileges | `cms_slot` of the element | Storefront |
|---|---|---|---|---|---|---|---|
| 1 active, configured | 12 | 2 (global + channel) | 8 | 3 (`scheduled`) | 1 | 1 | element and cart placement shown |
| 2 `plugin:deactivate` | 12 (rows kept) | 2 | 8 | **0** | 1 | 1 | product page 200, nothing rendered; cart 200, no placement |
| 3 `plugin:uninstall --keep-user-data` | 12 (rows kept: 1 setup, 1 placement) | 2 | 8 | 0 | 1 | 1 | product page 200: only an empty block wrapper `cms-block-mn-recommendations` (no heading, no products); cart 200 |
| 4 `plugin:install --activate` again | 12, same rows | 2 | 8 | 3 | 1 | 1 | element and cart placement shown again with the kept setup |
| 5 `plugin:uninstall` (no keep) | **0** | **0** | **0** | 0 | **1** (stays) | **1** (stays) | product page 200, empty block wrapper only; cart 200; no error |
| 6 `composer remove mnaczenski/recommendations`, `plugin:refresh` | 0 | 0 | 0 | 0 | 1 | 1 | as 5; plugin row gone; administration login 200 |

After step 6, `public/bundles/mnrecommendations` and the extension's script in compiled theme folders remain (also after `assets:install` and `theme:compile`); they hold no data.

Compared with `docs/data-and-privacy.md` (as written by T6): tables, configuration, migration records, scheduled tasks (deactivation removes them, activation registers them again), role privileges and layout elements all behave as the page said. One correction: the page said the storefront "shows nothing" for leftover elements; it renders an empty block wrapper. Added: the observation note and the leftover built files.
