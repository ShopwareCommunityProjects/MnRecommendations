# Changelog

## 0.1.0

Unreleased: first version.

- **Recommendation setups** in *Marketing > Recommendations*: type, rules, translatable heading, maximum number of products, exclusions *out of stock* and *already in the cart*.
- **Types** *Recently viewed* (`recentlyViewed`, with cookie consent, merged on login), *Customers also bought* (`alsoBought`, 90 days, same sales channel, at least 3 shared orders, rule-based fallback, precomputed daily; `bin/console mn:recommendations:index-co-purchase`) and *Rule-based* (`ruleBased`: same category, manufacturer, shared property, price range, same tag).
- **Assignments** of setups to categories (inherited by subcategories and products) and products, with the effective setting shown on the product.
- **Shopping Experiences element** *Recommendations*: a fixed setup or the setups assigned to the current product.
- **Placements** `cart`, `offcanvasCart`, `checkout` and `autoRecentlyViewed` (recently viewed above the footer), configured per sales channel in the placements tab.
- **Public API** (see `docs/compatibility.md`): the service tags `mn.recommendations.type` and `mn.recommendations.placement`, `Tags`, `RecommendationTypeInterface`, `RecommendationPlacementInterface`, `RecommendationRequest`, `Candidates`, `RecommendationResult`, `RecommendationService::recommend()` and `recommendForPlacement()`, `AssignmentResolver::resolve()`, `EffectiveAssignment`, the events `RecommendationCriteriaEvent` and `RecommendationsLoadedEvent`, the entities and the associations `product.mnRecommendationAssignments` and `category.mnRecommendationAssignments`, the type and placement names, the `ruleBased` config version 1, the component and placeholder templates with their `component_mn_recommendations_*` blocks, the placement blocks and the page extension `mnRecommendations`.
- **Example plugin** `examples/MnRecommendationsExample`: a type (new arrivals in the same category) and a placement (order confirmation page).
