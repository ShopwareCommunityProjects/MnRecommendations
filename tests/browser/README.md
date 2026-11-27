# Browser check: recommendation statistics (FEAT-0004)

`tracking-check.mjs` checks recommendation tracking in a real browser (Chromium through `playwright-core`) and in the administration: the acceptance criteria that unit and integration tests can't reach (visibility timing, keyboard activation, cookies and consent, blocked requests, the per-sales-channel setting, the admin views in English and German, restricted users). Results of the FEAT-0004 acceptance run: `specs/recommendation-tracking/verification.md`.

Only for a test shop: it writes through the Admin API and refuses any host other than `localhost`, `127.0.0.1` or `*.local`.

## Requirements

- Node 18 or newer and `playwright-core` with Chromium. In the dev container both are in `/var/www/e2e` (found automatically; elsewhere set `PLAYWRIGHT_CORE=<dir of playwright-core>`).
- An administration user with full rights: `ADMIN_USER`, `ADMIN_PASSWORD` in the environment. Pass them with `docker exec --env-file <file>`; never print them or put them on a command line.
- Two storefront sales channels on the same host: A with the domain `--shop-url` (default `http://localhost`) and a German domain `--german` (default `/de-tiers`), and B with the domain `<shop url><--channel-b>` (default `/mn-rec-s2`, the second storefront of `tests/ci/seed.php`). Both must share the navigation root (the check category is created under it, hidden from the menu).
- The plugin's storefront and administration assets built (`bin/build-storefront.sh`; `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh`).
- The shop for itself: the commands switch *Count recommendation statistics* for sales channel A and change the agent user's interface language for a moment. Never run them while integration suites or other browser checks run (LRN-0003).

## Run

From the plugin directory inside the container, one command after the other:

```bash
docker exec --env-file ~/.config/<admin env file> -u www-data <container> sh -c '
  cd /var/www/html/custom/plugins/MnRecommendations
  S=--state=/tmp/mn-track-check-state.json; O=--out=/tmp/mn-track-check
  node tests/browser/tracking-check.mjs setup $S &&
  node tests/browser/tracking-check.mjs storefront $S $O &&
  node tests/browser/tracking-check.mjs designer $S $O &&
  node tests/browser/tracking-check.mjs admin $S $O;
  node tests/browser/tracking-check.mjs teardown $S'
```

Each check prints `PASS` or `FAIL` with its measured details; `storefront-results.json`, `designer-results.json`, `admin-results.json`, the screenshots and the CSV downloads go to `--out`. A full run takes about 6 minutes.

| Command | What it does |
|---|---|
| `setup` | creates, with fixed ids: category `MN-TRACK products` (hidden, under the navigation root), 8 products, a variant family (S, M), two host products with their own product layouts (`MN-TRACK below the fold`: a tall text block, then the element with setup A; `MN-TRACK tabs and widget`: the element with source *assigned* as tabs, then a recently-viewed element), setups `MN-TRACK A`, `MN-TRACK B` (heading only in German) and `MN-TRACK recently viewed`, the assignments A, B to the tabs host, the `offcanvasCart` placement setting of channel A (setup A), and a customer of channel A with a random password (state file, mode 0600) |
| `storefront` | runs the storefront scenarios below, switching counting on for A only and off again; the override of A is removed in any case |
| `designer` | opens the below-the-fold layout in the Shopping Experiences designer with counting on for A and records requests to the counting route (R6, expected none); removes the override |
| `admin` | logs in as the agent user in English and German (through the user's locale, restored afterwards); creates a viewer-only user and a user whose role lacks `mn_recommendation_statistics:read` (privileges taken from the administration's own mapping) and deletes them again; deletes setup `MN-TRACK recently viewed` to show the deleted marker |
| `teardown` | deletes the setting overrides of A and B, the restricted users and roles, the check customer's orders (all versions, including the draft versions the order detail creates), the placement setting, assignments, customer, products, layouts, category, property group and setups, then the statistics rows of the check setups (daily, monthly, order line origins) through `mysql` with the shop's `DATABASE_URL` |

### Storefront scenarios

| Check | How |
|---|---|
| R24 default | setting unset for A and B, global off: no mount, no consent entry, no counting request after scrolling and clicking |
| R24 after switching on | the page loaded while off gets the mount after the switch (in this dev shop the HTTP cache never hits, see verification.md) |
| R6 bot | a `HeadlessChrome` user agent: the page sends its beacon, the statistics API shows nothing stored |
| R1 below the fold | 1280 × 800: 0 at load, 0 after 0.5 s at 60 % visible, 1 after 1.3 s, none on scrolling back |
| R1 tall root | 390 × 640, the root made 1,800 px tall by CSS (like a theme that stacks boxes): 0 while it covers 30 % of the viewport for 1.5 s, 1 when it fills the viewport for 1.3 s (36 % of the root) |
| R2 | a mouse click on a product name, then Enter on a focused product link: 2 clicks, both navigate |
| R3, off-canvas | the box's add-to-cart form with quantity 3: 1 add to cart, quantity 3 in the cart; the off-canvas cart recommendation gets 1 impression |
| R1 tabs, widget | tab A counts, B not until its tab is opened; the recently-viewed element (filled by the widget route) counts |
| R8 | without consent after viewing and clicking: the plugin's only cookie is the session cookie `mn-recommendation-origins`; no plugin keys in web storage |
| R11 | the cookie configuration in English and German lists *Recommendation statistics* / *Empfehlungsstatistiken* in *Statistics*, off |
| R9/R10 | a click without consent writes a session cookie; after accepting the entry, a 7-day cookie; revoking it deletes the cookie |
| R23 | the counting route aborted: clicks navigate, no script error, nothing shown (Chromium itself logs the failed request) |
| R24 channel B | no mount, no entry, no requests; A offers the entry |
| End to end | the customer clicks the variant family in A, orders variant M in the same visit: the order line's origin is A / element / product page, A's row shows 1 order and the line's revenue |
| R24 off again | mount, entry and requests gone in A, A's figures still readable |
| R21 | every event the shoppers' pages sent in A equals the stored daily totals per setup, placement and page type |

How beacons are seen: Chromium doesn't expose the body of a `sendBeacon` Blob to Playwright (`request.postData()` is empty). An init script remembers the string parts of each `Blob` and reports the body of every beacon (and fetch fallback) to the counting route through a binding when it is sent; the page's behaviour is unchanged.

## Not covered here

- Safari and Firefox (Chromium only): Safari doesn't fire `auxclick` for every middle click, so middle clicks may be missed there; the middle-click rule is covered by `tests/js/tracking.test.mjs`.
- Attribution over days (2, 6, 8 days), foreign currencies, cancellations and retention: integration tests (`tests/Integration/Tracking/`), which can set the clock and the data.

# Administration check: headless sales channels (FEAT-0008 R15)

`store-api-admin-check.mjs` checks that placements, their setups and box settings, and the counting switch can be set for a headless (Store API) sales channel in the administration as for a storefront, and that the Store API then follows those settings. Results of the FEAT-0008 acceptance run: `specs/recommendations-store-api/verification.md`.

Only for a test shop: it writes through the Admin API and refuses any shop host and any `DATABASE_URL` host other than `localhost`, `127.0.0.1` or `::1`.

## Requirements

- `playwright-core` with Chromium (in the dev container in `/var/www/e2e`; elsewhere `PLAYWRIGHT_CORE=<dir>`), the plugin's administration assets built, `mysql` on the path (to delete the check's statistics rows and carts).
- An administration user with full rights in `ADMIN_USER`, `ADMIN_PASSWORD` (`docker exec --env-file`; never on a command line).
- A storefront sales channel with the domain `--shop-url` (default `http://localhost`): the headless channel copies its language, currency, payment, shipping, country, customer group and navigation.
- The shop for itself (LRN-0003): the check saves the placements tab, switches counting for its own channel and changes the agent user's interface language for a moment.

## Run

```bash
docker exec --env-file ~/.config/<admin env file> -u www-data <container> sh -c '
  cd /var/www/html/custom/plugins/MnRecommendations
  node tests/browser/store-api-admin-check.mjs run --out=/tmp/mn-store-api-admin-check'
```

`run` creates its data, runs the checks, and always deletes the data again; `teardown` does the cleanup alone after an aborted run. **Pass `teardown` the same `--out` as the aborted run**: the rows kept aside (below) are restored from `<out>/kept-placement-rows.json`, and `teardown` warns when it finds no such file. Each check prints `PASS` or `FAIL` with its details, informational findings print `INFO`; `results.json` (`checks` and `info`) and the screenshots go to `--out`. A run takes about 2 minutes.

| Step | What it checks |
|---|---|
| setup | creates (fixed ids) the headless channel `MN-API-CHECK headless` with English and German, a manufacturer with 3 products visible only there, and the `ruleBased` setup `MN-API-CHECK setup` (same manufacturer) with an English and a German heading |
| Store API before | product 1 in a guest cart; `GET /store-api/mn-recommendations/placement/cart`: no products, `setupId` null, `countingEnabled` false |
| agent user, English | the placements tab has a row for the headless channel in every placement card, with setup select, active switch and box settings button. In the `cart` card it chooses the setup, switches the row on, sets compact boxes without price in the box settings modal and saves; the saved row is read back through the Admin API. On the plugin configuration it selects the headless channel, unlinks the inheritance, switches *Count recommendation statistics* on and saves; the channel's value is `true`, the value for all sales channels unchanged |
| agent user, German | the same rows, the saved setup and the German box summary; the counting switch shown on (*Empfehlungsstatistiken erfassen*) |
| Store API after | the cart placement returns the setup, products 2 and 3 (not the cart product), compact boxes without price, `countingEnabled: true`, the English heading, and the German one with `sw-language-id`; a report of 1 impression and 1 click gives `204` and shows in the statistics of the headless channel |
| after the teardown | every placement row of the other sales channels equals the snapshot taken before rows were kept aside (id, placement, sales channel, setup, active, box settings); the agent user's interface language is the one it had before the run |
| viewer-only user | a role with the administration's privileges for `mn_recommendation_setup.viewer` and a user, both created for the check and deleted again; in English and German the headless rows are shown with the saved setup, every select and switch disabled, Save disabled, and the box settings modal read only without Apply. The plugin configuration is recorded for information (the viewer role doesn't open it, as for every extension's configuration) |

**Rows that blocked the tab's Save before 1.0.0.** Up to 0.6.0 the placements tab refused to save while any cell was active without a setup (a row whose setup was deleted kept `active` and lost its setup). Since 1.0.0 a deleted setup switches its rows off, `plugin:update` repairs old rows, and only a changed cell blocks (see `deleted-setup-check.mjs` below); the check still keeps such rows aside, which is a no-op on an updated shop. Such rows of other sales channels are kept aside for the check and restored exactly afterwards (the check prints them as `INFO`; `kept-placement-rows.json` in `--out` lets `teardown` restore them after an aborted run). After the restore the check compares all placement rows outside its channel with the snapshot and fails on any difference.

# Administration check: a deleted setup never blocks the placements tab (1.0.0 R4)

`deleted-setup-check.mjs` checks the bug fixed in 1.0.0 end to end: a setup used in a placement of sales channel A is deleted, then the same placement is changed in sales channel B in the placements tab and saved. Results of the release run: `specs/public-stable-release/evidence/r4-browser.json` (break runs: `r4-browser-break-runs.json`).

Only for a test shop: it writes through the Admin API and refuses any host other than `localhost`, `127.0.0.1` or `::1`.

## Requirements

- `playwright-core` with Chromium (in the dev container in `/var/www/e2e`; elsewhere `PLAYWRIGHT_CORE=<dir>`) and the plugin's administration assets built from the current sources (`SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh`; an older build shows the old behaviour).
- An administration user with full rights in `ADMIN_USER`, `ADMIN_PASSWORD` (`docker exec --env-file`; never on a command line). The user's settings (interface language) are not changed.
- Sales channel A with the domain `--shop-url` (default `http://localhost`) and sales channel B with the domain `<shop url><--channel-b>` (default `/mn-rec-s2`, the second storefront of `tests/ci/seed.php`).
- The shop for itself (LRN-0003): take the shop lock; no integration suites or other browser checks at the same time.

## Run

```bash
docker exec --env-file ~/.config/<admin env file> -u www-data <container> sh -c '
  cd /var/www/html/custom/plugins/MnRecommendations
  node tests/browser/deleted-setup-check.mjs run --out=/tmp/mn-deleted-setup-check [--result=<file>]'
```

Options: `--placement=<name>` (default `checkout`; it needs a sales channel switch). A run takes about 30 seconds; `results.json` and the screenshots `before-save.png`, `after-save.png` go to `--out`.

| Step | What it checks |
|---|---|
| setup | snapshot of every placement row; two `recentlyViewed` setups with fixed ids (`MN-R4-CHECK deleted setup`, `MN-R4-CHECK kept setup`); A's cell gets the first setup, active; B's cell starts without a row |
| setup deleted | the first setup is deleted through the Admin API with the agent user (the request the setup list's delete sends); it is gone and was assigned and active in A before |
| the tab saved the change in channel B | in the placements tab the kept setup is chosen for B and switched on, Save is clicked; B's row read back through the Admin API has the kept setup and is active |
| channel A's row is switched off | A's row read back: `active` false, `setupId` null |
| every placement row restored | A's and B's cells are put back as in the snapshot (row deleted or original row upserted; an original row that was active without a setup comes back switched off), both setups deleted; every placement row of the shop equals the snapshot, otherwise the check fails (also when a restore step throws) |

Break runs of the release (each check failed once): with the deletion subscriber unregistered and the administration built from 0.6.0, B's save was refused (A's cell showed "Select a setup to activate this placement.") and A stayed active; with the subscriber unregistered and the 1.0.0 administration, B saved but A stayed active; with the restore of B skipped, the restore check listed B's row as added.
