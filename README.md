# Recommendations

Product recommendations for Shopware 6.7 that merchandisers set up once and reuse everywhere: *recently viewed*, *customers also bought* and *rule-based* recommendations, assigned per category and product, shown through a Shopping Experiences element, in the cart, the off-canvas cart, the checkout and automatically above the footer.

It is also a foundation: other extensions add their own recommendation types and placements through a documented [public API](docs/compatibility.md).

**Contents:** [Features](#features) · [Requirements](#requirements) · [Installation](#installation) · [Configuration](#configuration) · [How it works](#how-it-works) · [Limitations](#limitations) · [Extending](#extending) · [Development](#development) · [Changelog](CHANGELOG.md) · [Compatibility policy](docs/compatibility.md)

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
- **Fast and cache-friendly**: recommendations that are the same for every shopper are part of the cached page; shopper-specific ones are loaded after the page, and not at all without consent. *Customers also bought* is precomputed daily.
- **English and German** administration and storefront texts.
- **Built to be extended**: own recommendation types and placements through service tags, events and Twig blocks, covered by a [compatibility policy](docs/compatibility.md). See [Extending](#extending) and the [example plugin](examples/MnRecommendationsExample).

## Requirements

- Shopware 6.7.14 or newer 6.7 releases (tested in CI with 6.7.14, 6.7.16 and the next minor), PHP 8.2 or newer
- MySQL or MariaDB with `binlog_format` `ROW` or `MIXED` (Shopware's default) for *customers also bought*
- A running scheduled task runner (`bin/console scheduled-task:run` or the message queue worker), as for every Shopware shop

## Installation

Use the zip of a [release](../../releases): it contains the built administration and storefront assets.

1. Upload it in the administration (*Extensions > My extensions > Upload extension*) and install and activate it, or unzip it into `custom/plugins/MnRecommendations` and run:

   ```bash
   bin/console plugin:refresh
   bin/console plugin:install --activate MnRecommendations
   bin/console theme:compile        # storefront styles
   bin/console cache:clear
   ```

2. Fill the *customers also bought* data once instead of waiting for the daily task:

   ```bash
   bin/console mn:recommendations:index-co-purchase
   ```

Installed from source (a git checkout), the assets aren't built: run the shop's `bin/build-administration.sh` and `bin/build-storefront.sh` (in the shop root, with the plugin active; Node needed). See [Development](#development).

Uninstalling deletes the plugin's tables unless you keep the user data.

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

Every placement is off until you switch it on. Placements added by other extensions appear in the same list.

### Permissions

The role privileges *Recommendations* (*Settings > Users & permissions*): *Viewer* (see setups and placements), *Editor* (change them), *Creator*, *Deleter*. The plugin also adds what the Shopping Experiences, product and category roles need for the element and the assignment cards (reading setups; changing assignments for editors).

Roles saved before the plugin was installed keep their old privileges until they are saved again: open each role and save it, so users with product, category or Shopping Experiences roles can use the new cards and the element.

### Recently viewed and consent

Recently viewed adds the option *Recently viewed products* to the cookie group *Comfort features* of the cookie consent. Without it nothing is recorded or shown. Withdrawing it deletes the shopper's list.

### Sales Channel Scope

In shops that use the *Sales Channel Scope* plugin, limited administration users see the placement settings of every sales channel. To limit them to the user's channels, register the scope plugin's column rule for `mn_recommendation_placement_setting` in a project plugin; see [Extending: Sales Channel Scope](docs/extending.md#sales-channel-scope). Setups and assignments aren't bound to a sales channel.

## How it works

- Every recommendation goes through one pipeline: load the setup, ask its type for candidate products, drop what must never be shown (the current product and its variants, inactive and invisible products, the setup's exclusions), load the products with the sales channel's prices and texts, keep the type's order and cut to the maximum.
- Pages that are cached (product, category, landing pages) contain recommendations that are the same for every shopper. *Recently viewed* and setups excluding products in the cart are filled in after the page loads. Changing a setup, an assignment or a placement updates cached pages.
- *Customers also bought* reads a table that the scheduled task `mn_recommendations.co_purchase_index` rebuilds daily (`bin/console mn:recommendations:index-co-purchase` rebuilds it now). Orders count once they are placed and not cancelled, whatever the payment state.
- Customers' recently viewed lists are deleted 30 days after the last view by the scheduled task `mn_recommendations.purge_recently_viewed`.

## Limitations

- *Customers also bought* counts only orders of the same sales channel and can be up to a day old. New shops and new products have no such data yet; the rule-based fallback fills the gap if the product has a rule-based setup.
- *Rule-based* sorts by top sellers, not by the shop's default listing sorting. The price range compares the products' cheapest price: for a product with variants, the cheapest variant counts.
- A theme that replaces the storefront block `base_esi_footer` without `{{ parent() }}` hides the automatic recently-viewed block.
- No Store API: recommendations are rendered by the Shopware storefront.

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

The tests need Shopware's classes: `tests/bootstrap.php` uses `SHOPWARE_DIR`, then the shop the plugin sits in (`custom/plugins/MnRecommendations`), then the plugin's own `vendor/` (`composer install`, as in CI).

| What | Command |
|---|---|
| Unit tests | `composer test`, or in a shop: `SHOPWARE_DIR=<shop root> <shop root>/vendor/bin/phpunit --testsuite unit` |
| PHPStan (level 8, includes the example plugin) | `composer phpstan` |
| JS unit tests | `node --test tests/js/*.test.mjs` |
| Integration tests | plugin installed and active in a shop; `php tests/ci/seed.php <shop root> > env`, export the printed variables, then from `custom/plugins/MnRecommendations`: `../../../vendor/bin/phpunit --testsuite integration` |
| Administration override check | `php tests/ci/check-admin-overrides.php <shop root>/vendor/shopware/administration/Resources/app/administration/src` |
| Assets | the shop's `bin/build-administration.sh` and `bin/build-storefront.sh` |
| Release zip | `shopware-cli extension package . --output-directory build` (CI builds it for `v*` tags) |

Built assets (`src/Resources/public/administration`, `src/Resources/app/storefront/dist`) are not committed; the release zip contains them.

## License

MIT, see [LICENSE](LICENSE).
