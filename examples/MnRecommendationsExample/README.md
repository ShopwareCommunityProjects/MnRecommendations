# Recommendations – Example

A project plugin that adds a recommendation type and a placement to [Recommendations](../../README.md) through its public API only ([compatibility policy](../../docs/compatibility.md)). Copy whatever you need.

| File | Extension point | What it does |
|---|---|---|
| `Type/NewArrivalsType.php` | `RecommendationTypeInterface`, tag `mn.recommendations.type` | Type *New arrivals in the same category* (`exampleNewArrivals`): products added in the last 30 days (config `days`) that share a category with the current product or the cart's products, newest first. Validates its config (`validateConfig()`). |
| `Placement/CheckoutFinishPlacement.php` | `RecommendationPlacementInterface`, tag `mn.recommendations.placement` | Placement *Order confirmation page* (`exampleCheckoutFinish`), switched per sales channel, every type allowed. |
| `Subscriber/CheckoutFinishSubscriber.php` | `RecommendationService::recommendForPlacement()` | Loads the placement's recommendations for the finish page, based on the ordered products, as the page extension `mnRecommendationsExample`. |
| `Resources/views/storefront/page/checkout/finish/index.html.twig` | component template `@MnRecommendations/storefront/component/mn-recommendations/recommendations.html.twig` | Shows them below the ordered products. Because it uses the component template, the placement is counted in the statistics (impressions, clicks, add to cart) like the built-in ones when counting is on. |
| `Resources/app/administration/src/snippet/*.json` | snippet conventions `mn-recommendations.types.<name>.label`, `mn-recommendations.placements.<name>.label`, `global.error-codes.<error key>` | Labels of the type and the placement, texts of the config errors. |
| `Resources/app/administration/src/component/mn-recommendations-type-config-exampleNewArrivals` | config component convention `mn-recommendations-type-config-<name>` | The *New for (days)* field on the setup page. |
| `Resources/snippet/*.json` | storefront snippets | A fallback heading for setups without one. |

Install it next to the main plugin and activate it:

```bash
cp -r examples/MnRecommendationsExample <shop root>/custom/plugins/
bin/console plugin:refresh
bin/console plugin:install --activate MnRecommendationsExample
bin/console cache:clear
```

For the administration parts (labels, the days field) build the administration afterwards with the shop's `bin/build-administration.sh`.

Then:

1. Create a setup of the type *New arrivals in the same category (example)* in *Marketing > Recommendations*.
2. Show it like any setup: in the Shopping Experiences element of a product page layout, or in a placement (cart, checkout).
3. In the placements tab, choose a setup for *Order confirmation page (example)* and switch it on for a sales channel. After an order, the finish page shows its products.

Its classes are unit-tested in the main plugin's suite (`tests/Unit/Example`), which also checks that the example uses only classes listed as public in the compatibility policy. CI installs it next to the main plugin for the integration tests.
