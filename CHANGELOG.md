# Changelog

## 0.5.0

- **Recommendations in the Store API (headless):** headless frontends can build every part of the extension with the Store API alone. That covers recommendations per setup, per placement (including placements of other extensions) and for the setups assigned to a product, with tabs, as Store API product data with the setup's heading, the box settings and the counting flag. It also covers recently viewed (record, read, clear; guests per context token, customers shared with the storefront and merged on login), consent per context token, and statistics reports. Guide with example requests and responses: `docs/store-api.md`. The routes are in the shop's generated Store API reference.
- **Shopping Experiences element in Store API responses:** the element's data in product, category and landing page responses now contains its recommendations with Store API products, for fixed setups and for assigned setups with tabs. Shopper-specific setups are `deferred` items that the frontend loads per shopper through the setup route, so these responses stay cacheable.
- **Statistics from headless frontends:** where counting is on, Store API reports of impressions, clicks and add to cart go into the same daily totals as the storefront's. Bot user agents are dropped, and each context token may report up to 300 valid events in a fixed 10-minute window.
- **New public API** (see `docs/compatibility.md`, section *Store API*): the routes `store-api.mn-recommendations.setup`, `.placement`, `.assigned`, `.recently-viewed`, `.recently-viewed.record`, `.recently-viewed.clear`, `.consent`, `.consent.update` and `.events` with their parameters; the response objects `mn_recommendations_recommendation`, `mn_recommendations_assigned`, `mn_recommendations_recently_viewed`, `mn_recommendations_consent`, `mn_recommendations_element` (fields `source`, `presentation`, `layout`, `countingEnabled`, `items`) and `mn_recommendations_element_item`; the report event fields; the error codes `MN_RECOMMENDATIONS__INVALID_ID`, `MN_RECOMMENDATIONS__INVALID_PARAMETER`, `MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND` and `MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND`; the consent rules of the Store API. The PHP classes behind the routes are internal.
- **Changed: Store API orders are attributed.** Where counting is on, orders placed through the Store API are now attributed to recommendations from the Store API reports of the order's context token: in the same visit (same token, 24 hours), or within 7 days with statistics consent. Before, they were never attributed. Shops that already place orders through the Store API with counting on will see these orders in the statistics, and in the origin of their order lines, from now on. Storefront orders are attributed as before.
- **Changed: the element's Store API item fields.** The element items in Store API Shopping Experiences responses no longer have the fields `productId`, `parentProductId` and `requiresCookie`; they now have `setupId`, `type`, `heading`, `mode` (`direct` or `deferred`) and `recommendation`. In 0.4.0, these items carried no products in Store API responses at all. `layout.boxSettings` stays where it was. The storefront is unchanged.

**Upgrade:** run `bin/console plugin:update MnRecommendations` (adds the table `mn_recommendation_api_session`), then `bin/console cache:clear`. Nothing changes for storefront shoppers. If the new code serves requests before the update has run, Store API requests behave as if no consent was given.

## 0.4.0

- **Recommendation statistics**: impressions, clicks, add to cart, orders and revenue per setup and per placement and sales channel, with click-through and conversion rates, in the new *Statistics* tab (filters for sales channel, setup and period up to 13 months, a chart over time, CSV export), a 30-day summary on each setup, and the origin (setup and placement) on attributed order lines. Revenue is the gross value of attributed order lines in the default currency, without cancelled orders.
- **Off by default, per sales channel**: the setting *Count recommendation statistics* in the extension's configuration. Where it is on, the consent entry *Recommendation statistics* (cookie group *Statistics*) is offered; with consent, purchases within 7 days are attributed, otherwise only purchases in the same visit. Counts are anonymous daily totals; daily totals are kept for 13 months.
- **New public API** (see `docs/compatibility.md`): the configuration key `MnRecommendations.config.trackingEnabled`; the privilege `mn_recommendation_statistics:read` (part of the viewer role); the Twig block `mn_recommendations_tracking_script` in `base.html.twig`; the storefront plugin `MnRecommendationTracking` on `[data-mn-recommendation-tracking]`; the consent cookie `mn-recommendation-statistics`; the rule which placements are counted.

**Upgrade:** run `bin/console plugin:update MnRecommendations` (adds the statistics tables and the privilege to saved roles that have the Recommendations viewer role), build the administration (`SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh`, or use the release zip), then `bin/console theme:compile` and `bin/console cache:clear`. Nothing changes for shoppers until counting is switched on for a sales channel; then shoppers of that sales channel see the cookie banner again. Very long periods load faster from the first night on, when the scheduled task `mn_recommendations.purge_statistics` has built the monthly totals.

## 0.3.0

- **Assigned setups as tabs**: the Shopping Experiences element with *Setups assigned to the current product* has the new option *Several setups*: *One below the other* (default, unchanged) or *As tabs*, one slider with a tab per setup in the product's order, titled by the setup's heading, in the markup and style of Shopware's cross-selling tabs. Setups without products get no tab (also shopper-specific ones such as *Recently viewed* without consent); a single remaining setup is shown as a plain slider. Fixed-setup elements never show tabs.
- **New public API** (see `docs/compatibility.md`): the element slot config key `presentation` (`stacked` or `tabs`); the Twig blocks `element_mn_recommendations_tabs`, `element_mn_recommendations_tabs_navigation` and `element_mn_recommendations_tabs_content`; the storefront plugin `MnRecommendationTabs` on `[data-mn-recommendation-tabs]` and the DOM event `mn-recommendation-widget:removed`.

## 0.2.2

- **Administration spacing as in Shopware's modules**: the product box settings list their parts with the core checkbox spacing; in the placements tab the setup field, the *Active* switch and the *Product box* button line up in one row at the same height; the rule-based form uses bordered switches like the other cards.

## 0.2.1

- **Administration closer to Shopware's modules**: the assigned setups on product and category pages are shown in the core data grid (position arrows and a context menu to remove, as in cross-selling) with the core empty state; the rule-based form shows the price fields in the core column layout, without its own indent and widths.

## 0.2.0

- **Configurable product boxes** per Shopping Experiences element and per placement and sales channel: choose the parts (image, name, price, rating, variant characteristics, add to cart) and a **compact** size (about six products per row at 1280 px). Without settings, everything renders exactly as in 0.1.0.
- **Administration aligned with Shopware's modules**: the setup page has the tabs *General* and *Configuration* like the promotion page, the setups list and the placements tab use the core layout. Old links to setups redirect.
- **New public API** (see `docs/compatibility.md`): `Core\BoxSettings`; `RecommendationResult::getBoxSettings()`, `withBoxSettings()` and the optional box settings argument of the constructor and `empty()`; the placement setting field `boxSettings`; the element slot config key `boxSettings`; the product box settings JSON version 1; the template variable `boxSettings` of `recommendations.html.twig` and `placeholder.html.twig`; the CSS class `mn-recommendations-compact`; the element's Store API data `layout.boxSettings`.
- **Fixed:** a setup heading saved only in a language other than the system default language was shown in no language. Existing setups are repaired on update.
- **Fixed:** the setups list search now finds setups by name.
- **Fixed:** users without edit or delete rights no longer get inline edit, delete or bulk selection in the setups list; viewers get *View*.
- **Changed:** the label of the type settings card reads *Type settings* (shown only before a type is chosen).

**Upgrade:** run `bin/console plugin:update MnRecommendations` (adds a column and repairs setup headings), then `bin/console theme:compile` and `bin/console cache:clear`. If the new code serves requests before the update has run, placements keep working and show the full product box.

## 0.1.0

Unreleased: first version.

- **Recommendation setups** in *Marketing > Recommendations*: type, rules, translatable heading, maximum number of products, exclusions *out of stock* and *already in the cart*.
- **Types** *Recently viewed* (`recentlyViewed`, with cookie consent, merged on login), *Customers also bought* (`alsoBought`, 90 days, same sales channel, at least 3 shared orders, rule-based fallback, precomputed daily; `bin/console mn:recommendations:index-co-purchase`) and *Rule-based* (`ruleBased`: same category, manufacturer, shared property, price range, same tag).
- **Assignments** of setups to categories (inherited by subcategories and products) and products, with the effective setting shown on the product.
- **Shopping Experiences element** *Recommendations*: a fixed setup or the setups assigned to the current product.
- **Placements** `cart`, `offcanvasCart`, `checkout` and `autoRecentlyViewed` (recently viewed above the footer), configured per sales channel in the placements tab.
- **Public API** (see `docs/compatibility.md`): the service tags `mn.recommendations.type` and `mn.recommendations.placement`, `Tags`, `RecommendationTypeInterface`, `RecommendationPlacementInterface`, `RecommendationRequest`, `Candidates`, `RecommendationResult`, `RecommendationService::recommend()` and `recommendForPlacement()`, `AssignmentResolver::resolve()`, `EffectiveAssignment`, the events `RecommendationCriteriaEvent` and `RecommendationsLoadedEvent`, the entities and the associations `product.mnRecommendationAssignments` and `category.mnRecommendationAssignments`, the type and placement names, the `ruleBased` config version 1, the component and placeholder templates with their `component_mn_recommendations_*` blocks, the placement blocks and the page extension `mnRecommendations`.
- **Example plugin** `examples/MnRecommendationsExample`: a type (new arrivals in the same category) and a placement (order confirmation page).
