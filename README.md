# Recommendations

Product recommendations for Shopware 6.7 that merchandisers set up once and reuse everywhere: *recently viewed*, *customers also bought* and *rule-based* recommendations, assigned per category and product, shown through a Shopping Experiences element, in the cart, the off-canvas cart, the checkout and automatically above the footer.

It is also a foundation: other extensions add their own recommendation types and placements through a documented [public API](docs/compatibility.md).

**Contents:** [Features](#features) · [Requirements](#requirements) · [Installation](#installation) · [Updating](#updating) · [Uninstalling](#uninstalling) · [Configuration](#configuration) · [How it works](#how-it-works) · [Headless (Store API)](#headless-store-api) · [Limitations](#limitations) · [Support and versions](#support-and-versions) · [Extending](#extending) · [Development](#development) · [Changelog](CHANGELOG.md) · [Compatibility policy](docs/compatibility.md) · [Data and privacy](docs/data-and-privacy.md) · [Security](SECURITY.md) · [Contributing](CONTRIBUTING.md)

## Features

- **Recommendation setups** (*Marketing > Recommendations*): a name, a type with its rules, a translatable heading, a maximum number of products, and the exclusions *out of stock* and *already in the cart*. One setup can be shown in many places; changing it changes every place.
- **Types** (technical name in brackets)
  - *Recently viewed* (`recentlyViewed`): the shopper's last 20 viewed products, newest first, kept for 30 days. Only with the shopper's cookie consent. Guests keep the list on their device; logged-in customers have the same list on every device, and a guest's list is merged into it on login.
  - *Customers also bought* (`alsoBought`): products ordered together with the current product in the same sales channel in the last 90 days, in at least 3 orders, most shared orders first. Missing slots are filled from the product's rule-based setup.
  - *Rule-based* (`ruleBased`): products matching all chosen rules compared with the current product: same category, same manufacturer, shared property (for example the same colour), price range (percent below and above, cheaper only, more expensive only), same tag. Top sellers first.
- **Assignments per category and product**: a category's setups apply to all its products and subcategories unless something more specific is set; a product's own setups replace its category's. The product page shows which setting applies and where it comes from.
- **Where recommendations appear**
  - the Shopping Experiences element *Recommendations* in product, listing and landing page layouts: a fixed setup, or the setups assigned to the product on the page;
  - the cart page, the off-canvas cart and the checkout confirm page, based on the products in the cart, switched per sales channel;
  - *Recently viewed above the footer*, automatically on every page except the confirm and finish pages and the customer account, switched per sales channel.
- **Configurable product boxes**: per element, and per placement and sales channel, choose which parts a box shows (image, name, price, rating, variant characteristics, add to cart) and a **compact** size that fits about six products in a row, for example for *Recently viewed* above the footer. Without a choice, the shop's full product box is used, exactly as before.
- **Shop rules always hold**: never the current product, inactive products or products not visible in the sales channel; the shop's prices for the customer group and currency, texts in the sales channel's language, and Shopware's product boxes with the usual add to cart.
- **Fast and cache-friendly**: recommendations that are the same for every shopper are part of the cached page; shopper-specific ones are loaded after the page, and not at all without consent. *Customers also bought* is precomputed daily. *Rule-based* recommendations search through OpenSearch whenever the shop's storefront product search does, with nothing to configure (see [Rule-based recommendations and OpenSearch](#rule-based-recommendations-and-opensearch)).
- **Statistics** (off until switched on per sales channel): impressions, clicks, add to cart, orders and revenue per setup and per placement, with click-through and conversion rates, a chart over time and CSV export in the *Statistics* tab; a 30-day summary on each setup; order lines show which recommendation they came from.
- **Headless shops** (Store API): every recommendation, recently viewed, consent and statistics through Store API routes, with the merchant's display settings; see [Headless (Store API)](#headless-store-api).
- **English and German** administration and storefront texts.
- **Built to be extended**: own recommendation types and placements through service tags, events and Twig blocks, covered by a [compatibility policy](docs/compatibility.md). See [Extending](#extending) and the [example plugin](examples/MnRecommendationsExample).

## Requirements

- Shopware 6.7.14 and newer 6.7 releases, installed with Composer (a Composer-based project such as Shopware's production template); PHP 8.2 or newer. Tested in CI on Shopware 6.7.14 and the newest 6.7 release.
- Node.js and npm in the environment where you build the shop's assets, as Shopware's build scripts need them
- MySQL or MariaDB with `binlog_format` `ROW` or `MIXED` (Shopware's default) for *customers also bought*
- A running scheduled task runner (`bin/console scheduled-task:run` or the message queue worker), as for every Shopware shop
- Optional: OpenSearch through Shopware's `shopware/elasticsearch` package, set up as for the shop's listings and search. The extension adds no index of its own

## Installation

The extension is installed with Composer. Its administration and storefront assets aren't part of the package: you build them in the shop, as for every extension installed with Composer. Run the commands in the shop's root directory.

1. Add the package:

   ```bash
   composer require mnaczenski/recommendations
   ```

2. Install and activate the plugin:

   ```bash
   bin/console plugin:refresh
   bin/console plugin:install --activate MnRecommendations
   ```

   You can also install and activate it in the administration (*Extensions > My extensions*) after `plugin:refresh`.

3. Build the administration and storefront assets (with the plugin active):

   ```bash
   SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh
   bin/build-storefront.sh
   bin/console theme:compile
   bin/console cache:clear
   ```

   `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1` builds only the extensions' administration code, not Shopware's own, which is faster and needs less memory. `bin/build-storefront.sh` already compiles the themes; the separate `theme:compile` is only needed if you build the storefront some other way. In a build pipeline, `shopware-cli project ci .` builds the same assets.

4. Fill the *customers also bought* data once instead of waiting for the daily task:

   ```bash
   bin/console mn:recommendations:index-co-purchase
   ```

Nothing is shown in the storefront yet: continue with [Configuration](#configuration).

## Updating

1. Read the [changelog](CHANGELOG.md): its *Upgrade* notes name anything a version needs beyond these steps.
2. Update the package and the plugin, rebuild the assets and clear the cache:

   ```bash
   composer update mnaczenski/recommendations
   bin/console plugin:update MnRecommendations
   SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh
   bin/build-storefront.sh
   bin/console cache:clear
   ```

`plugin:update` runs the new version's database migrations. Within 1.x, updates don't break the public API (see [Support and versions](#support-and-versions)).

## Uninstalling

`bin/console plugin:uninstall MnRecommendations` deletes the extension's tables and configuration: setups, assignments, placements, recently viewed lists, Store API sessions, statistics and the origins of order lines. Add `--keep-user-data` to keep it for a later installation. Then remove the package with `composer remove mnaczenski/recommendations`.

Some items stay in either case (role privileges, the *Recommendations* element in Shopping Experiences layouts, cookies in shoppers' browsers until they expire): see [Data and privacy: Uninstalling](docs/data-and-privacy.md#uninstalling). Remove the element from your layouts before uninstalling.

## Configuration

Nothing is shown after installation: create setups, then decide where they appear.

### Setups

*Marketing > Recommendations > Setups*:

| Field | Notes |
|---|---|
| Name | Only shown in the administration. |
| Type | *Recently viewed*, *Customers also bought*, *Rule-based*, and types added by other extensions. |
| Rules | Only for *Rule-based*: the rules that must all match. |
| Heading | Shown above the products. Translatable: switch the language at the top. |
| Maximum number of products | 8 by default. |
| Exclude products that are out of stock | Hides products without available stock; a product with variants is shown when one of its variants is available. Products marked *closeout* without stock are always hidden when the shop setting *Hide products after clearance* is on. |
| Exclude products already in the cart | Hides products the shopper has in the cart. Such setups are loaded after the page on cached pages. |
| Active | Inactive setups show nothing anywhere. |

### Where recommendations appear

Recommendations appear only in these places:

1. **The Shopping Experiences element** *Recommendations* (block category *Commerce*) where you place it in a layout: product pages, listing and category pages, landing pages. In its settings choose
   - *A fixed setup*: always this setup, or
   - *Setups assigned to the current product*: the setups assigned to the product on the page (its own, else its parent's for variants, else its category's), each shown as its own slider. With *Several setups: As tabs* they are shown as one slider with a tab per setup, like Shopware's cross-selling; setups without products get no tab.

   *Customers also bought* and *Rule-based* need a current product: on listing and landing pages they show nothing (the element's settings warn about it). *Recently viewed* works on every page.
2. **The cart page, the off-canvas cart and the checkout confirm page**, configured in the placements tab (see below). They are based on the products in the cart; an empty cart shows nothing.
3. **Recently viewed above the footer**, configured in the placements tab.

When a recommendation has no products, nothing is shown: no heading, no empty box.

### Product boxes

In the element's settings and in the placements tab (*Product box*), switch on custom box settings to choose
- the **parts**: image, name, price, rating, variant characteristics, add to cart (at least the name or the image);
- the **size**: *normal* or *compact*.

Notes: the product description is not shown with custom settings; compact boxes hide badges, the wishlist button and saving percentages, but always show every price and the legally required price information; a box without *add to cart* links to the product as a whole. Your theme's product box styles also apply, so check compact boxes in your theme.

### Assigning setups to categories and products

- **Category** (*Catalogues > Categories*, tab *Products*, card *Recommendations*): the setups apply to every product in the category and its subcategories, unless a subcategory or product has its own.
- **Product** (*Catalogues > Products*, tab *Cross Selling*, card *Recommendations*): the product's own setups replace the category's completely. The card shows which setting applies: *own setting*, *from category …* or *none*, for a sales channel you choose.

Assigned setups are only shown where a layout contains the element in the mode *Setups assigned to the current product*, typically the product page layout. The cart, checkout and footer placements always use the setup chosen for them, never assignments.

**No recommendations for one product:** there is no switch for that. Give the product a layout without the *Recommendations* element (*Layout* tab of the product). Removing a product's own setups doesn't help: an empty list means "use the category's setups".

### Placements

*Marketing > Recommendations > Placements*: for each placement and sales channel, choose the setup and switch it on. *Product box* sets the box parts and the compact size for that placement and sales channel.

| Placement | Shows |
|---|---|
| Cart | below the cart's content, based on the products in the cart |
| Off-canvas cart | below the checkout buttons, based on the products in the cart |
| Checkout (confirm page) | below the products, based on the products in the cart |
| Recently viewed above the footer | the shopper's recently viewed products above the footer of every page except the confirm and finish pages and the customer account; only *Recently viewed* setups. Not shown on pages that already show a recently viewed element. |

Every placement is off until you switch it on. Deleting a setup switches off every placement that shows it; choose another setup and switch the placement on again. Placements added by other extensions appear in the same list.

### Permissions

The role privileges *Recommendations* (*Settings > Users & permissions*): *Viewer* (see setups and placements), *Editor* (change them), *Creator*, *Deleter*. The plugin also adds what the Shopping Experiences, product and category roles need for the element and the assignment cards (reading setups; changing assignments for editors).

Roles saved before the plugin was installed keep their old privileges until they are saved again: open each role and save it, so users with product, category or Shopping Experiences roles can use the new cards and the element.

### Statistics

Switch counting on in *Extensions > My extensions > Recommendations > Configure* (*Count recommendation statistics*), for all sales channels or per sales channel. It is off after installation and after updating. Then open *Marketing > Recommendations > Statistics*: filter by sales channel, setup and period (7, 30, 90 days or a custom range), compare setups and placements, switch the chart's figure and split, and export the tables as CSV. Days are counted in UTC; revenue is the gross value of the attributed order lines in the default currency, without cancelled orders.

- **What is counted:** an impression when at least half of a recommendation has been visible for 1 second (once per page view; a slider counts once; in tabs only the tab shown); a click on a recommended product; an add to cart from a recommendation's product box; an order line whose product (any variant) the shopper clicked or added from a recommendation earlier in the same visit, or within 7 days with consent. The most recent recommendation wins. Bots and previews are not counted; orders created in the administration are not attributed. Headless frontends report through the Store API, and their orders are attributed by the same rules (see [Headless (Store API)](#headless-store-api)).
- **Privacy:** the counts are anonymous daily totals per setup, placement and sales channel, without customer, session, IP or device data (everything the extension stores: [Data and privacy](docs/data-and-privacy.md)). To link a purchase to a click, the browser keeps a small first-party cookie `mn-recommendation-origins` for the visit; with the consent entry *Recommendation statistics* (cookie group *Statistics*, offered only where counting is on) it is kept for 7 days. Withdrawing consent deletes it. Each order line stores which setup and placement it came from, as part of the order.
- **Retention:** daily totals are deleted after 13 months by the scheduled task `mn_recommendations.purge_statistics`, which also builds monthly totals every night so long periods load fast; the origin of order lines stays with the order.
- **Permissions:** the privilege *Statistics* (`mn_recommendation_statistics:read`) is part of the *Recommendations* viewer role; the order line origin also needs read access to orders.
- **Switching counting on shows the cookie banner again** to shoppers of that sales channel, because a consent entry is added. Switching it off stops counting and attribution at once; cookies already in browsers expire on their own.
- Set the setting from the command line only as a JSON boolean: `bin/console system:config:set MnRecommendations.config.trackingEnabled true --json`.

### Recently viewed and consent

Recently viewed adds the option *Recently viewed products* to the cookie group *Comfort features* of the cookie consent. Without it nothing is recorded or shown. Withdrawing it deletes the shopper's list.

Headless frontends don't use the cookie consent: they state the shopper's consent through the Store API (see [Headless (Store API)](#headless-store-api)).

### Sales Channel Scope

In shops that use the *Sales Channel Scope* plugin, limited administration users see the placement settings of every sales channel. To limit them to the user's channels, register the scope plugin's column rule for `mn_recommendation_placement_setting` in a project plugin; see [Extending: Sales Channel Scope](docs/extending.md#sales-channel-scope). Setups and assignments aren't bound to a sales channel.

## How it works

- Every recommendation goes through one pipeline: load the setup, ask its type for candidate products, drop what must never be shown (the current product and its variants, inactive and invisible products, the setup's exclusions), load the products with the sales channel's prices and texts, keep the type's order and cut to the maximum.
- Pages that are cached (product, category, landing pages) contain recommendations that are the same for every shopper. *Recently viewed* and setups excluding products in the cart are filled in after the page loads. Changing a setup, an assignment or a placement updates cached pages.
- *Customers also bought* reads a table that the scheduled task `mn_recommendations.co_purchase_index` rebuilds daily (`bin/console mn:recommendations:index-co-purchase` rebuilds it now). Orders count once they are placed and not cancelled, whatever the payment state.
- Customers' recently viewed lists are deleted 30 days after the last view by the scheduled task `mn_recommendations.purge_recently_viewed`.

### Rule-based recommendations and OpenSearch

*Rule-based* recommendations search for matching products once per source product (up to 10 in a cart). These searches run on the engine Shopware uses for the storefront product search:

- **When OpenSearch is used:** whenever Shopware's own switch for the storefront product search allows it (`SHOPWARE_ES_ENABLED`). There is no setting in the extension; switching OpenSearch off for the shop switches it off for recommendations too. This covers every place rule-based recommendations appear: the element (fixed and assigned setups, also as tabs), the cart, off-canvas cart and checkout placements, placements of other extensions, the *customers also bought* fallback and the Store API.
- **Freshness:** the searches use the shop's own product index, so product changes (new products, prices, categories, properties) reach recommendations when they reach the shop's listings and search. Nothing extra needs to be indexed.
- **Shop rules still hold:** the products shown are always loaded from the database, as before. Products that were deleted, deactivated or hidden in the sales channel are never shown, even while the index hasn't caught up yet; the *out of stock* exclusion is also decided on the database's current stock, so a product back in stock can appear before the listing shows it.
- **Same results:** the same products in the same order as without OpenSearch, apart from three cases where products tie on sales (see [Limitations](#limitations)).
- **If OpenSearch fails** (refuses connections or answers with an error): recommendations follow Shopware's OpenSearch error setting:
  - `SHOPWARE_ES_THROW_EXCEPTION=0`: Shopware falls back to the database, and recommendations do too, for the rest of the request. They show the database's results, and pages stay cacheable as usual;
  - `SHOPWARE_ES_THROW_EXCEPTION=1` (Shopware's default): Shopware's listings and search fail with an error, while the rule-based placement shows nothing and the rest of the page or Store API response is delivered without an error caused by the extension; a *customers also bought* placement then shows its co-purchase products without the rule-based fill. Such a response is marked `no-store`, so it isn't stored in the HTTP cache: the first request after OpenSearch is back shows the products again, without a cache clear. While the outage lasts, product, category and landing pages that show a rule-based element directly (not as a placeholder) are therefore rendered on every request.

  Shopware logs the OpenSearch error itself at level `critical` in both cases, which its default production logging writes. With `SHOPWARE_ES_THROW_EXCEPTION=1` the extension also logs one warning per request; Shopware's default production logging doesn't write warnings, so it only shows up where warnings are logged. After one failed search, recommendations don't call OpenSearch again for the rest of the request: a failing OpenSearch costs them one failed call per request.
- **If OpenSearch hangs** (accepts the connection but never answers): Shopware's OpenSearch client sets no request timeout, so the request waits until the web server's or proxy's timeout (or until OpenSearch answers). Shopware's own listings and search wait the same way. With the extension this applies to every page or Store API response that shows a rule-based setup, including pages that made no OpenSearch call before 0.6.0 (product pages, cart, off-canvas cart, checkout, the extension's Store API routes). The extension adds no time limit of its own; to bound the wait, set the timeouts of the web server, PHP-FPM or proxy, and monitor OpenSearch.
- **Measured:** on 50,000 products and 50,000 orders with OpenSearch, a rule-based placement with a price range added +65.7 to +79.1 ms to the cart, off-canvas cart, confirm page and Store API cart placement (10 products, logged-in customer) and +18 to +22 ms to the product page, within the limit of +100 ms; on the same catalogue without OpenSearch the cart pages took more than +200 ms ([details](docs/performance.md#feat-0009-rule-based-recommendations-through-opensearch-r7-r8-r9)). Verified on Shopware 6.7.16.

## Headless (Store API)

Shops with their own frontend on the Store API get the whole extension through Store API routes under `/store-api/mn-recommendations/`. The guide for frontend developers, with example requests and responses for each part: [docs/store-api.md](docs/store-api.md).

- **Recommendations** per setup, per placement (`cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed` and placements of other extensions) and for the setups assigned to a product, as Store API product data with the setup's heading, the box settings and whether counting is on. The same products in the same order as in the storefront.
- **Shopping Experiences:** the element's data in product, category and landing page responses contains its recommendations. Shopper-specific setups (such as recently viewed) are marked `deferred` and loaded per shopper, so these responses stay cacheable.
- **Recently viewed:** record, read and clear. Guests keep their list with their context token; logged-in customers share one list with the storefront and across devices.
- **Consent:** the frontend states consent for recently viewed and for statistics per context token. Without a statement, nothing is recorded and orders are attributed only in the same visit.
- **Statistics:** where counting is on, the frontend reports impressions, clicks and add to cart; they go into the same figures as the storefront's, and Store API orders are attributed.
- **Configuration:** headless sales channels appear in the placements tab and in the counting setting like any sales channel.

## Limitations

- **Verified only where CI runs:** the extension is tested on Shopware 6.7.14 and on the newest 6.7 release at the time of the test run, each with and without OpenSearch. The 6.7 releases in between are within the supported range but aren't tested one by one.
- **Not measured above 50,000 products:** performance was measured with up to 50,000 products and 50,000 orders ([details](docs/performance.md)); larger catalogues are untested. At 50,000 products without OpenSearch, a rule-based placement adds more than +100 ms to the cart, off-canvas cart and confirm page (+201.6 to +238.3 ms measured); with OpenSearch it stays within +100 ms.
- *Customers also bought* counts only orders of the same sales channel and can be up to a day old. New shops and new products have no such data yet; the rule-based fallback fills the gap if the product has a rule-based setup.
- *Rule-based* sorts by top sellers, not by the shop's default listing sorting. The price range compares the products' cheapest price: for a product with variants, the cheapest variant counts.
- *Rule-based* with OpenSearch: where products tie on sales, the order can differ from the database search in three ways. Tied products with variants are ordered by the lower of their best-selling matching variant's and their parent's product number (the database uses the lowest matching variant number). Product numbers that differ only in punctuation or non-ASCII letters (`-` vs `_`, `é` vs `f`) can swap places. A product with variants is represented by its best-selling matching variant (the database takes any matching variant). For shoppers with more than 100 active rules, a price range can also differ when another extension has locked the context's rules (Shopware itself never does).
- **No time limit of its own for a hanging OpenSearch:** with *rule-based* recommendations and OpenSearch, a hanging OpenSearch makes every page or Store API response that shows a rule-based setup, including pages that made no OpenSearch call before 0.6.0 (product pages, cart, off-canvas cart, checkout, the extension's Store API routes) wait until the web server's or proxy's timeout, as Shopware's own listings do; the extension sets no time limit (see [If OpenSearch hangs](#rule-based-recommendations-and-opensearch)).
- A theme that replaces the storefront block `base_esi_footer` without `{{ parent() }}` hides the automatic recently-viewed block.
- Store API: the frontend renders the recommendations and reports statistics itself, following the [guide](docs/store-api.md); the extension ships no frontend code. Shopper-specific setups in Shopping Experiences responses need a second request per shopper.
- Statistics: a theme that replaces `base_body_script` without `{{ parent() }}` stops counting; custom add-to-cart buttons that don't submit a form aren't counted as add to cart; a theme's quick-view link without `data-ajax-modal` or `data-bs-toggle` counts as a click. Several sales channels on one host with path prefixes share the origin cookie, so a click in one can be attributed to an order in another when both count. Middle clicks may not be counted in browsers without `auxclick`. A reverse proxy that bypasses its cache when unknown cookies are present sees more misses once `mn-recommendation-origins` exists.

## Support and versions

- **Support:** best effort, no guaranteed response time. Questions and bugs: [GitHub issues](https://github.com/mnaczenski/MnRecommendations/issues). Security problems: never in an issue; report them privately as described in [SECURITY.md](SECURITY.md).
- **Versioning:** [semantic versioning](https://semver.org) for the public API listed in the [compatibility policy](docs/compatibility.md). From 1.0.0 the public API only changes incompatibly in a new major version, and what will be removed is deprecated at least one minor version before. Everything not listed there is internal and may change in any version.
- **Support period:** 1.x receives bug and security fixes for 12 months after 2.0.0 is released.
- **Shopware versions:** 6.7.14 and newer 6.7 releases; tested in CI on 6.7.14 and the newest 6.7. Raising the minimum Shopware version is announced in the changelog.
- **Contributing:** see [CONTRIBUTING.md](CONTRIBUTING.md).

## Extending

| Extension point | What for |
|---|---|
| Recommendation types, tag `mn.recommendations.type` (`RecommendationTypeInterface`) | a new source of recommendations, offered in the setup's type select |
| Placements, tag `mn.recommendations.placement` (`RecommendationPlacementInterface`) | a new place in the storefront, configured in the placements tab |
| `RecommendationService::recommend()`, `recommendForPlacement()` | show a setup or a placement in your own templates |
| `AssignmentResolver::resolve()` | the setups assigned to a product |
| `RecommendationCriteriaEvent`, `RecommendationsLoadedEvent` | change the product search, read or replace the result |
| Twig blocks `component_mn_recommendations_*` and the placement blocks | change the presentation |

How to use them: [docs/extending.md](docs/extending.md), including the `ruleBased` config schema and the caching rules. What stays stable: [docs/compatibility.md](docs/compatibility.md).

The [example plugin](examples/MnRecommendationsExample) adds the type *New arrivals in the same category* and a placement on the order confirmation page, using only the public API.

## Development

How to set up a development shop, run the tests and submit changes: [CONTRIBUTING.md](CONTRIBUTING.md). The tests need Shopware's classes: `tests/bootstrap.php` uses `SHOPWARE_DIR`, then the shop the plugin sits in (`custom/plugins/MnRecommendations`), then the plugin's own `vendor/` (`composer install`, as in CI).

| What | Command |
|---|---|
| Unit tests | `composer test`, or in a shop: `SHOPWARE_DIR=<shop root> <shop root>/vendor/bin/phpunit --testsuite unit` |
| PHPStan (level 8, includes the example plugin) | `composer phpstan` |
| JS unit tests | `node --test tests/js/*.test.mjs` |
| Integration tests | plugin installed and active in a shop; `php tests/ci/seed.php <shop root> > env`, export the printed variables, then from `custom/plugins/MnRecommendations`: `../../../vendor/bin/phpunit --testsuite integration` |
| Administration override check | `php tests/ci/check-admin-overrides.php <shop root>/vendor/shopware/administration/Resources/app/administration/src` |
| Assets | the shop's `bin/build-administration.sh` (with `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1`) and `bin/build-storefront.sh` |

Built assets (`src/Resources/public/administration`, `src/Resources/app/storefront/dist`) are never committed; every shop builds them (see [Installation](#installation)).

## License

MIT, see [LICENSE](LICENSE).
