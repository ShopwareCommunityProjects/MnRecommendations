# Visual checks: product box geometry (R7, R6)

`measure-boxes.mjs` opens the recommendation places in Chromium and reports, per place and window width, how many product boxes are fully visible in one row and how high the highest box is. R7 (FEAT-0002): compact boxes with image, name and price show at least 6 per row at 1280 px, none higher than 250 px, and at least 2 per row at 390 px, in the automatic block, the cart, the confirm page and full-width elements (not in the off-canvas cart).

It also creates the data to measure on: a **throwaway storefront sales channel** with its own catalogue, setups, placement settings, layout and customer, so the shop's real channels are never touched. Custom themes are assigned only to that channel.

Only for a test shop. Results of the first run: `specs/display-admin-polish/measurements.md`.

## Requirements

- Node 18 or newer and `playwright-core` with Chromium. In the dev container both are in `/var/www/e2e` (found automatically; elsewhere set `PLAYWRIGHT_CORE=<dir of playwright-core>`).
- An Admin API user for `setup`, `theme` and `teardown`: `MN_VISUAL_ADMIN_USER` and `MN_VISUAL_ADMIN_PASSWORD`. Keep them in a file readable only by you and source it; never put them on the command line or in the repository.
- The shop reachable from where the script runs (`--shop-url`, default `http://localhost`, which is right inside the container). `setup`, `theme` and `teardown` print the target host first and refuse any host other than `localhost`, `127.0.0.1` or `*.local` unless `--allow-remote` is given.

Run everything as the web server user from the plugin directory, for example:

```bash
docker exec -u www-data <container> sh -c 'set -a; . /path/to/admin.env; set +a;
  cd /var/www/html/custom/plugins/MnRecommendations && node tests/visual/measure-boxes.mjs <command> ...'
```

`node tests/visual/measure-boxes.mjs --help` lists all options.

## 1. Set up the throwaway channel

```bash
node tests/visual/measure-boxes.mjs setup --state=/tmp/mn-visual-state.json                       # or --language=de-DE
node tests/visual/measure-boxes.mjs theme --theme=Storefront --state=/tmp/mn-visual-state.json
```

Run `setup --language=<locale>` again to switch the channel's storefront language (the domain's language and the snippet set of the same locale); the data stays. Product names get the same text in that language, units are translated (`Liter`/`litre`), all other texts come from the shop's snippets.

`setup` is idempotent (fixed ids) and writes through the Admin API:

- sales channel `MN-VISUAL throwaway storefront` with the domain `<shop url>/mn-visual`, copying language, currency, payment, shipping, country and customer group from the first storefront channel, with its own navigation root `MN-VISUAL root`;
- 18 products `MN-VISUAL …` and one parent with two variants (names of different lengths, covers reused from existing product images), visible only in that channel, in the category `MN-VISUAL products`. They include the price shapes that make a box taller: a list price; graduated prices ("From"; needs a rule named "Always valid …", otherwise `setup` stops unless `--skip-graduated` is given); a reference price (unit `litre`, created by the setup); list and reference price; list and regulation price ("lowest price of the last 30 days"); regulation and reference price; a parent whose variants differ in price (property group `MN-VISUAL size`, created by the setup);
- setups `MN-VISUAL ruleBased` (same category) and `MN-VISUAL recentlyViewed`, 24 products each, so every product shape is rendered;
- placement settings for `cart`, `offcanvasCart`, `checkout` (ruleBased) and `autoRecentlyViewed` (recentlyViewed) in that channel only;
- the product layout `MN-VISUAL product page` with the element twice: in a boxed section and in a full-width section;
- a customer bound to the channel (`mn-visual@example.com`) with a random password.

The state file holds the ids and the customer's password (mode 0600). Keep it outside the repository.

`theme` assigns a theme to the throwaway channel through the Admin API, which compiles it for that channel only. The other channels are not recompiled. It reads the compiled directory (`public/theme/<hash>`) from the storefront's HTML and keeps it in the state file; `teardown` lists every such directory for removal.

## 2. Custom themes (only on the throwaway channel)

A theme that is not installed in the test shop is installed as a copy, measured, and removed again. Theme plugins must never be assigned to any other channel.

```bash
# shop root; copy the theme plugin into custom/plugins/<ThemePlugin> first
bin/console plugin:refresh
bin/console plugin:install --activate --skip-asset-build <ThemePlugin>   # one name per call: several names make it ask interactively
bin/console theme:refresh                                               # creates the theme row (--skip-asset-build skips it)
node tests/visual/measure-boxes.mjs theme --theme=<ThemePlugin> --state=/tmp/mn-visual-state.json
```

`--skip-asset-build` keeps the install from compiling anything; `theme` then compiles the theme for the throwaway channel only.

Note: an active theme plugin's templates also take part in template rendering that has no theme in its request (for example in-process test renders without the theme attributes). Install theme plugins only while no other task generates golden HTML, and remove them right after measuring.

## 3. Measure

```bash
# today's boxes
node tests/visual/measure-boxes.mjs measure --state=/tmp/mn-visual-state.json --label="default theme" \
  --places=auto,cart,confirm,element,offcanvas --widths=1280,390 --click --json=/tmp/default.json

# a prototype stylesheet and compact slider options injected in the browser (no source change)
node tests/visual/measure-boxes.mjs measure --state=/tmp/mn-visual-state.json --label="default theme, compact" \
  --css=/tmp/compact.css --compact-slider=110,12 --explain
```

What it does per window width (a new browser context each time, consent and cookie-bar cookies set, the Symfony toolbar and the cookie bar hidden):

1. `auto`: opens every product page (each records a view), then the category page, and measures the automatic block once the widget has filled it;
2. `element`: a product page with the element in a boxed and in a full-width section;
3. `cart`, `offcanvas`: adds 2 products to the cart, then opens the cart page, or the off-canvas cart from the header;
4. `confirm`: logs the customer in and opens the confirm page.

Columns of the report:

| Column | Meaning |
|---|---|
| Inner width | the width the core product slider divides: the recommendation root's width minus the slider's padding (core `ProductSliderPlugin._getInnerWidth()`) |
| Per row (slider items) | boxes whose product box lies fully inside the slider window; in brackets the number of items the slider computed (`floor(inner width / (productboxMinWidth + gutter))`) |
| Box width | width of the first visible product box |
| Max box height (content) | highest visible box as shown (core stretches every box to the row's height); in brackets the highest box's own content height |
| Highest of all products | the content height of every recommended product's box, also those outside the first row (same box width); R7's height check uses the larger of this and the visible maximum |
| Image height | the first box's image wrapper |
| R7 | met / not met for the place and width (off-canvas: n/a) |
| R6 click | with `--click`: clicks the price area of the first box and reports whether the product page opened |

`--explain` prints the element heights of the highest box per place, `--screenshots=<dir>` one image per place and width, `--json=<file>` everything including the height of every visible box.

`--compact-slider=W,G` rewrites the `data-product-slider-options` of the recommendation sliders (in pages and widget responses) to `productboxMinWidth: Wpx` and `gutter: G`, and adds the class `mn-recommendations-compact` to their root, so a prototype stylesheet given with `--css` can target compact boxes before the template supports them. Once compact boxes are configurable, measure them by configuring the placement settings and the element instead, without these two options.

A full run (5 places, 2 widths) takes 3 to 8 minutes in the dev container.

## 4. Tear down

```bash
node tests/visual/measure-boxes.mjs teardown --state=/tmp/mn-visual-state.json
```

deletes the placement settings, the customer, the sales channel (with its domain, theme assignment, theme seed config, product visibilities and SEO URLs), the products and variants, the unit, the property group, the layout, the categories and the setups, then the state file. It prints the compiled theme directories of the channel and the asset directories of the custom themes used. Then, from the shop root:

```bash
# custom themes, if installed: one name per call
bin/console plugin:uninstall --skip-asset-build <ThemePlugin>
rm -rf custom/plugins/<ThemePlugin>     # files copied in with `docker cp` belong to the host user: delete them as root
bin/console plugin:refresh               # removes the plugin rows; uninstalling already removed the theme rows
# the directories teardown printed (check them against a listing taken before the setup; other tasks
# may have compiled in the meantime: delete only the throwaway channel's and the removed themes')
rm -rf public/theme/<hash> public/theme/<theme id>
bin/console cache:clear
# the remaining channels must still compile
bin/console theme:compile --sync
```
