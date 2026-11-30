# Compatibility policy

Recommendations (Composer package `mnaczenski/recommendations`, plugin `MnRecommendations`, PHP namespace `Mn\Recommendations`) follows [semantic versioning](https://semver.org) for its **public API**.

Recommendations is a reference plugin and a foundation: it shows how a Shopware plugin can be built to be extended, and other extensions add their own recommendation types and placements on top of it.

## The promise

- **From 1.0.0 on, the public API below only changes incompatibly in a new major version.** Patch and minor versions never remove or incompatibly change anything listed here (see [Versions](#versions)).
- **Deprecation first:** anything a major version removes or changes incompatibly is first marked `@deprecated` (for things that aren't PHP: named as deprecated in this file) in a minor version released before that major version, with the replacement named in the docblock and the changelog.
- **Support period:** 1.x receives bug and security fixes for 12 months after 2.0.0 is released, on a best-effort basis (no guarantee that a problem is fixed, nor when).
- **Everything not listed here is internal** and may change in any version, also in a patch version.
- **Support and fixes** (answers to questions, bug reports, bug and security fixes) are best effort, without a guaranteed response time or fix; this applies to support and fixes only, not to the API promise above. This is not a warranty; the licence is MIT.

The public API was reviewed once before 1.0.0; every change from that review is named in the changelog (1.0.0).

## What is public API

Everything marked `Public API: stable within a major version` in its docblock (except members marked `@internal`), plus the contracts below; for classes, what is promised is listed in the table. How to use them: [extending.md](extending.md).

### PHP

Namespace `Mn\Recommendations`.

| Class | What is promised |
|---|---|
| `Tags` | the constants `TYPE` (`mn.recommendations.type`) and `PLACEMENT` (`mn.recommendations.placement`) |
| `Core\RecommendationTypeInterface` | the interface; a recommendation type implements it |
| `Core\RecommendationPlacementInterface` | the interface; a placement implements it |
| `Core\RecommendationRequest` | the class, its constructor, `forProduct()`, every getter and `with*()` method |
| `Core\Candidates` | the class, its constructor, `empty()`, `getIds()`, `getScores()`, `getScore()`, `count()`, `isEmpty()`, `getCacheTags()`, `withCacheTags()` |
| `Core\RecommendationResult` | the class, its constructor (including the optional fourth argument `?BoxSettings`), `empty()` (including its optional box settings argument), every getter including `getBoxSettings()`, `withProducts()`, `withBoxSettings()`, `isEmpty()` |
| `Core\BoxSettings` | the class (product box settings version 1): the constants `VERSION`, `SIZE_NORMAL`, `SIZE_COMPACT`, `SIZES`, `PART_*`, `PARTS`, `ERROR_NAME_OR_IMAGE_REQUIRED`, `ERROR_INVALID`; `fromArray()`, `validate()`, `toArray()`, `getSize()`, `isCompact()`, `getParts()`, `has()`. The widget URL helpers `fromQuery()`, `toQuery()`, `QUERY_SIZE` and `QUERY_PARTS` are internal. |
| `Core\RecommendationService` | the rule that `recommendForPlacement()` attaches the placement's saved box settings to the result; a saved value always wins, and without one the result keeps what a `RecommendationsLoadedEvent` listener set. The public methods `recommend(RecommendationRequest, SalesChannelContext)` and `recommendForPlacement(string $placement, array $sourceProductIds, SalesChannelContext, ?Cart = null, ?Request = null)`, and the service id (the class name). The constructor and the constants `CANDIDATE_FACTOR` and `MIN_CANDIDATES` are internal. Mocking the class in tests is fine; subclassing or decorating it isn't covered, and public methods may be added in minor versions. |
| `Core\Event\RecommendationCriteriaEvent` | the event, its constructor (for tests of listeners; new constructor arguments are only added as optional trailing ones) and its getters |
| `Core\Event\RecommendationsLoadedEvent` | the event, its constructor (for tests of listeners; new constructor arguments are only added as optional trailing ones), its getters and `setResult()` |
| `Assignment\AssignmentResolver` | the public method `resolve(string $productId, SalesChannelContext)` and the service id. The constructor, `resolveMany()` and `reset()` (called by the service container between requests) are internal. As for `RecommendationService`, mocking is fine, subclassing isn't covered. |
| `Assignment\EffectiveAssignment` | the return value of `resolve()`: the constants `SOURCE_OWN`, `SOURCE_PARENT`, `SOURCE_CATEGORY`, `SOURCE_NONE`, the properties `source`, `setupIds`, `categoryId`, `categoryName`, `isNone()`, the named constructors `own()`, `parent()`, `category()`, `none()` (for tests of code that calls `resolve()`), and the JSON shape `{source, setupIds, category: {id, name} or null}` |
| Entity definitions, entities, collections | `Entity\Setup\SetupDefinition`, `SetupEntity`, `SetupCollection`; `Entity\SetupTranslation\SetupTranslationDefinition`, `SetupTranslationEntity`, `SetupTranslationCollection`; `Entity\ProductAssignment\ProductAssignmentDefinition`, `ProductAssignmentEntity`, `ProductAssignmentCollection`; `Entity\CategoryAssignment\CategoryAssignmentDefinition`, `CategoryAssignmentEntity`, `CategoryAssignmentCollection`; `Entity\PlacementSetting\PlacementSettingDefinition`, `PlacementSettingEntity`, `PlacementSettingCollection`: the definitions' `ENTITY_NAME` constants, the entities' getters and setters of the fields under [Data](#data). `SetupDefinition::DEFAULT_MAX_PRODUCTS` is internal. |
| Entity extensions | `Extension\ProductExtension`, `Extension\CategoryExtension`: the association name `mnRecommendationAssignments` (also as their constant `FIELD`) |

### Service tags

- `mn.recommendations.type` (`Tags::TYPE`): a `RecommendationTypeInterface` implementation.
- `mn.recommendations.placement` (`Tags::PLACEMENT`): a `RecommendationPlacementInterface` implementation.

### Data

- **Entities** and their fields (Admin API, DAL):
  - `mn_recommendation_setup`: `id`, `name`, `type`, `config`, `maxProducts`, `excludeOutOfStock`, `excludeInCart`, `active`, `heading` (translated), associations `translations`, `productAssignments`, `categoryAssignments`, `placementSettings`;
  - `mn_recommendation_setup_translation`: `heading`, and the fields Shopware's translation definition adds: `mnRecommendationSetupId`, `languageId`, associations `mnRecommendationSetup`, `language`;
  - `mn_recommendation_product_assignment`: `id`, `productId`, `productVersionId`, `setupId`, `position`, associations `product`, `setup`;
  - `mn_recommendation_category_assignment`: `id`, `categoryId`, `categoryVersionId`, `setupId`, `position`, associations `category`, `setup`;
  - `mn_recommendation_placement_setting`: `id`, `placement`, `salesChannelId`, `setupId`, `active`, `boxSettings` (product box settings, see below, or null), associations `salesChannel`, `setup`;
  - the reverse associations `product.mnRecommendationAssignments` and `category.mnRecommendationAssignments` (in plain Admin API JSON under `extensions.mnRecommendationAssignments`).
- **What deleting does** (database foreign keys and DAL flags):
  - a setup: its product and category assignments are deleted; placement settings keep their row with `setupId` null and are switched off (`active` false), so the placement shows nothing until a setup is chosen and it is switched on again. This holds for every delete through the DAL (administration, Admin API, Sync API, code); the switch-off is a normal write of the placement setting, so its written events fire. The update to 1.0.0 switches off, once, every row that is active without a setup (left behind by earlier versions); a row active without a setup shows nothing either way;
  - a product or category: its assignments are deleted;
  - a sales channel: its placement settings, its "customers also bought" pairs and its Store API session rows (consent statements, guest lists, interactions) are deleted;
  - a language: its setup headings are deleted;
  - a customer: their recently-viewed list and their Store API session rows are deleted.
- **Type names** `recentlyViewed`, `alsoBought`, `ruleBased`, and their config:
  - `ruleBased` config version 1 ([schema](extending.md#rulebased-config-version-1));
  - `recentlyViewed` and `alsoBought`: no settings; the config is empty, `null` or `{"v": 1}`.
  A config version, once released, is never reinterpreted.
- **Placement names** `cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed`.
- **Configuration** (*Extensions > My extensions > Recommendations > Configure*): `MnRecommendations.config.trackingEnabled` (boolean, default `false`, per sales channel with the usual inheritance from *All sales channels*). While it is off for a sales channel, nothing is counted there, no new orders are attributed and the consent entry *Recommendation statistics* isn't offered; figures already collected stay. Set it as a JSON boolean (`bin/console system:config:set MnRecommendations.config.trackingEnabled true --json`); the string `"false"` counts as on.
- **Statistics counting rule:** a placement is counted (impressions, clicks, add to cart, attributed orders) when it renders `recommendations.html.twig`, directly or through `placeholder.html.twig`, so that the root `.mn-recommendations` with `data-mn-recommendation-setup` and `data-mn-recommendation-placement` and the product attributes are in the page, and the page has the tracking mount. Placements with their own markup are not counted. What counts: an impression when at least half of a recommendation (or half of the window, for recommendations taller than twice the window) has been visible for 1 second, once per page view; a click on a product link (left or middle button, keyboard); an add-to-cart form submitted from a product box; an order line of a product (any variant) clicked or added from a recommendation, in the same visit, or within 7 days with consent. Store API reports count by the same rules (see [Store API](#store-api)), and Store API orders are attributed from Store API reports while counting is on. Orders placed through the administration are not attributed.
- **Product box settings version 1** (placement field `boxSettings`, element slot key `boxSettings`): `{"v": 1, "size": "normal" | "compact", "parts": [...]}` with the parts `image`, `name`, `price`, `rating`, `variantCharacteristics`, `addToCart`; at least `name` or `image`. `null` (or no value) means the shop's full product box, unchanged. Admin API and Sync API writes of an invalid value are rejected on `/boxSettings/<n>` with the codes `mn-recommendations.boxSettings.errors.nameOrImageRequired` and `mn-recommendations.boxSettings.errors.invalid`. A released version is never reinterpreted.
- **Shopping Experiences:** the element type `mn-recommendations` and its slot config keys `setupId`, `source` (`fixed` or `assigned`), `presentation` (`stacked` or `tabs`; only read for `assigned`), `boxLayout` (`standard`, `image`, `minimal`), `displayMode` (`standard`, `cover`, `contain`), `elMinWidth`, `boxSettings` (product box settings; when set, they take precedence over `boxLayout` and `elMinWidth`); the block `mn-recommendations` (category Commerce) with its slot `recommendations`.
- **Cache tags** set on HTTP-cached pages and invalidated by the plugin: `mn-recommendation-setup-<setup id>`, `mn-recommendation-placement-<placement name>`, `mn-recommendation-assignments`, `mn-recommendation-co-purchase`. Other extensions may invalidate them.
- **Criteria title** `mn-recommendations::rule-based::candidates` of the rule-based candidate searches (one product id search per source product; since 0.6.0 also on Shopware's OpenSearch searcher events), stable within a major version. Compare with the string: `RuleBasedType` and its constant are internal.
- **Console command** `mn:recommendations:index-co-purchase` (option `--sales-channel-id`/`-s`, repeatable).
- **Validation:** Admin API and Sync API writes of a setup with an unregistered type or an invalid config are rejected with one violation per error. An unregistered type is reported on `/type` with the code `mn-recommendations.setup.errors.unknownType`; a config that isn't a JSON object on `/config/0` with `mn-recommendations.setup.errors.invalidConfig`; each error key returned by the type's `validateConfig()` on `/config/<n>` (`n` is the key's index in the returned list), with the error key as the code. Writes from other sources (system context: migrations, seeds, other extensions' code) are not validated.

### Store API

The HTTP contract for headless frontends: routes, route names, parameters, response fields, apiAliases, error codes and the rules below. How to use it: [store-api.md](store-api.md). The PHP classes behind it (routes, structs, the API session store) are internal.

- **Routes** (scope `store-api`, never HTTP-cached, responses `Cache-Control: no-store, private`):

  | Route name | Method and path | Parameters | Response |
  |---|---|---|---|
  | `store-api.mn-recommendations.setup` | `GET`, `POST` `/store-api/mn-recommendations/setup/{setupId}` | `productId`? | `mn_recommendations_recommendation` |
  | `store-api.mn-recommendations.placement` | `GET`, `POST` `/store-api/mn-recommendations/placement/{placement}` | `productId`?, `sourceProductIds`? (at most 10) | `mn_recommendations_recommendation` |
  | `store-api.mn-recommendations.assigned` | `GET`, `POST` `/store-api/mn-recommendations/product/{productId}/assigned` | none | `mn_recommendations_assigned` |
  | `store-api.mn-recommendations.recently-viewed` | `GET`, `POST` `/store-api/mn-recommendations/recently-viewed` | `productId`? | `mn_recommendations_recently_viewed` |
  | `store-api.mn-recommendations.recently-viewed.record` | `POST` `/store-api/mn-recommendations/recently-viewed/record` | `productId` | `204` |
  | `store-api.mn-recommendations.recently-viewed.clear` | `DELETE` `/store-api/mn-recommendations/recently-viewed` | none | `204` |
  | `store-api.mn-recommendations.consent` | `GET` `/store-api/mn-recommendations/consent` | none | `mn_recommendations_consent` |
  | `store-api.mn-recommendations.consent.update` | `POST` `/store-api/mn-recommendations/consent` | `recentlyViewed`?, `statistics`? (booleans) | `mn_recommendations_consent` |
  | `store-api.mn-recommendations.events` | `POST` `/store-api/mn-recommendations/events` | `events` | `204` |

- **Response objects:**
  - `mn_recommendations_recommendation`: `setupId` (string or null), `type` (string or null), `placement` (string; `mn-recommendations` for the setup and assigned routes and the element), `heading` (string or null, in the request's language), `boxSettings` (product box settings version 1, or null), `countingEnabled` (boolean), `products` (Store API `product` objects, in order);
  - `mn_recommendations_assigned`: `productId`, `presentation` (`stacked` or `tabs`, as configured), `boxSettings` (the element's, or null), `countingEnabled`, `recommendations` (only those with products, in assignment order);
  - `mn_recommendations_recently_viewed`: `consent` (boolean), `products` (newest first, at most 20);
  - `mn_recommendations_consent`: `recentlyViewed`, `statistics` (booleans);
  - the Shopping Experiences element's slot `data` in Store API CMS responses, `mn_recommendations_element`: `source` (`fixed` or `assigned`), `presentation`, `layout` (`boxLayout`, `displayMode`, `elMinWidth`, `boxSettings`), `countingEnabled`, `items`; each item a `mn_recommendations_element_item` with `setupId`, `type`, `heading`, `mode` (`direct` with `recommendation`, or `deferred` with `recommendation` null: shopper-specific setups, loaded per shopper through the setup route) and `recommendation`.
  New fields may be added in minor versions; fields aren't removed or renamed within a major version.
- **Report events** (`events[]`): `type` (`impression`, `click`, `addToCart`), `setupId`, `placement`, `pageType` (`product`, `category`, `home`, `landing`, `other`; only for `mn-recommendations`), `productId` (for `click` and `addToCart`). Limits: 50 events and 16 KB per report; 300 valid events per context token in a fixed 10-minute window that starts with the token's first counted report. A report that would take the token over 300 is dropped whole.
- **Error codes:** `MN_RECOMMENDATIONS__INVALID_ID` (400), `MN_RECOMMENDATIONS__INVALID_PARAMETER` (400), `MN_RECOMMENDATIONS__PLACEMENT_NOT_FOUND` (404), `MN_RECOMMENDATIONS__PRODUCT_NOT_FOUND` (404), in Shopware's Store API error format. Unknown or inactive setups, placements that are off and setups without products give `200` with empty `products`; record, clear and report give `204` (a body sent as `application/json` that isn't valid JSON is rejected by Shopware with `400` first).
- **Results:** the same products in the same order as the storefront shows for the same setup, product and shopper; placement and assigned results and `direct` element items carry the box settings the storefront would render; the setup route's results carry only box settings a `RecommendationsLoadedEvent` listener set. Frontends display `deferred` element items with the element's `layout.boxSettings`. An inactive setup looks like an unknown one.
- **Consent rules:** consent is stated per context token, separately for `recentlyViewed` and `statistics`; without a statement there is no consent. Withdrawing `recentlyViewed` deletes the token's guest list and a logged-in customer's stored list in the same request; withdrawing `statistics` ends attribution beyond the visit for that token. On login a stated consent moves to the customer's token (a withdrawal stated before login wins); after logout or with a new token it must be stated again. The storefront's consent cookies are neither read nor set.
- **Recently viewed:** guests per context token; logged-in customers share one list across devices and all storefront and headless sales channels of the shop; the guest list is merged on login (registered customers with consent).
- **Counting and attribution:** while counting is on, Store API reports go into the same daily totals as storefront beacons, with the same rules for impressions, clicks and add to cart; reports from bot user agents are dropped. Store API orders are attributed from the reports of the order's context token (24 hours without `statistics` consent; 7 days with it, including the customer's other consenting sessions in the same sales channel), with the most recent interaction winning per order line.

### Administration

- **Naming conventions** (no PHP method needed):
  - a type's label: the snippet `mn-recommendations.types.<type name>.label`;
  - a type's config form: the component `mn-recommendations-type-config-<type name>` with the props `config` (object or null), `setup` (the setup entity), `disabled` (boolean), `errors` (translated messages) and the event `update:config` (the new config object);
  - a placement's label: the snippet returned by `getLabelSnippet()`, by convention `mn-recommendations.placements.<placement name>.label`;
  - the text of a config error: the snippet `global.error-codes.<error key>`.
- **Privileges:** the module's roles `mn_recommendation_setup.viewer`, `.editor`, `.creator`, `.deleter`, and the entity privileges they grant; the privilege `mn_recommendation_statistics:read` (statistics tab, the setup's statistics card and the recommendation origin on order lines), part of the viewer role.
- **Snippet keys** under `mn-recommendations`, `mn-recommendations-cms` and `mn-recommendations-assignment`, and the error texts under `global.error-codes.mn-recommendations` (administration).

### Storefront

- **Templates:**
  - `@MnRecommendations/storefront/component/mn-recommendations/recommendations.html.twig`, its variables `result` (a `RecommendationResult`), `boxLayout`, `displayMode`, `elMinWidth`, `boxSettings` (a `BoxSettings` or null; falls back to `result.boxSettings`), and its blocks `component_mn_recommendations`, `component_mn_recommendations_heading`, `component_mn_recommendations_slider`, `component_mn_recommendations_items`, `component_mn_recommendations_item`, `component_mn_recommendations_controls`;
  - `@MnRecommendations/storefront/component/mn-recommendations/placeholder.html.twig`, its variables `placement`, `setupId`, `productId`, `parentProductId`, `requiresCookie`, `boxLayout`, `displayMode`, `elMinWidth`, `boxSettings` (a `Mn\Recommendations\Core\BoxSettings` object or null — not the stored array; only used by the Shopping Experiences element, placements use their saved settings), and its block `component_mn_recommendations_placeholder`;
  - the placement blocks `page_checkout_cart_mn_recommendations` (`page/checkout/cart/index.html.twig`), `component_offcanvas_cart_mn_recommendations` (`component/checkout/offcanvas-cart.html.twig`), `page_checkout_confirm_mn_recommendations` (`page/checkout/confirm/index.html.twig`);
  - the automatic recently-viewed block `mn_recommendations_auto_recently_viewed`, the recording block `mn_recommendations_recently_viewed_script` and the statistics block `mn_recommendations_tracking_script` (`base.html.twig`, inside `base_body_script`; a theme that replaces `base_body_script` without `{{ parent() }}` stops counting);
  - the element blocks `element_mn_recommendations`, `element_mn_recommendations_item`, and for tabs `element_mn_recommendations_tabs`, `element_mn_recommendations_tabs_navigation`, `element_mn_recommendations_tabs_content` (`element/cms-element-mn-recommendations.html.twig`).
- **Page data:** the page extension `mnRecommendations` on the cart, off-canvas cart and confirm pages, with `result` (a `RecommendationResult`): `page.extensions.mnRecommendations.result`. It is only present when there is something to show.
- **Store API data** of the Shopping Experiences element: see [Store API](#store-api).
- **JS plugins** `MnRecommendationWidget` (`[data-mn-recommendation-widget]`), `MnRecentlyViewed` (`[data-mn-recently-viewed]`, rendered by the block `mn_recommendations_recently_viewed_script`; its options are internal), `MnRecommendationTabs` (`[data-mn-recommendation-tabs]`) and `MnRecommendationTracking` (`[data-mn-recommendation-tracking]`, its options are internal); the bubbling DOM event `mn-recommendation-widget:removed`, dispatched on a placeholder's former parent when it removes itself.
- **Data attributes** `data-mn-recommendation-setup`, `data-mn-recommendation-placement`, `data-mn-recommendation-type`, `data-mn-recommendation-product` (on each product), `data-mn-recommendation-widget` and `data-mn-requires-cookie` (placeholders).
- **Consent cookies** `mn-recently-viewed` (value `1`) in the cookie group *Comfort features*, and `mn-recommendation-statistics` (value `1`) in the cookie group *Statistics* (only offered where counting is on).
- **Snippet keys** under `mnRecommendations` (storefront).
- **CSS classes** `mn-recommendations`, `mn-recommendations-placement`, `mn-recommendations-placeholder`, `mn-recommendations-auto-recently-viewed` and `mn-recommendations-compact` (compact product boxes) as hooks for styling. The classes `mn-recommendations-box` and `mn-recommendations-box-link` on the slider items are internal. The markup inside them is not public.

### Behaviour with OpenSearch (since 0.6.0)

The only public addition in 0.6.0 is the promise of the rule-based candidate criteria title (see [Data](#data)). What changed is which engine runs the rule-based candidate searches; details in [extending.md](extending.md#opensearch-and-what-extensions-see).

- **When:** a rule-based candidate search runs through Shopware's OpenSearch searcher whenever Shopware's `ElasticsearchHelper::allowSearch()` allows it for the criteria with `Criteria::STATE_ELASTICSEARCH_AWARE`, as for Shopware's storefront product search (`SHOPWARE_ES_ENABLED`). There is no plugin setting. `shopware/elasticsearch` is optional (`suggest`); without it, or with OpenSearch off, the searches run on the database exactly as in 0.5.
- **What extensions see with OpenSearch in use:** the candidate criteria (title `mn-recommendations::rule-based::candidates`) carry the state `elasticsearchAware`, and Shopware's `ElasticsearchEntitySearcherSearchEvent` and `ElasticsearchEntitySearcherSearchedEvent` fire for them, so listeners of those events affect rule-based candidates. During `priceRange` searches, listeners of the repository's events see the reduced price rule ids, as before; with OpenSearch, listeners of the OpenSearch searcher's events see them too. `RecommendationCriteriaEvent` and `RecommendationsLoadedEvent` are unchanged.
- **What stays on the database:** the pipeline's final product load with its hard filters, so deleted, inactive, invisible and (with the exclusion) out-of-stock products are never shown, whatever the state of the index.
- **Results:** the same products in the same order as on the database, except three documented tie cases (equal sales), and price ranges for shoppers with more than 100 rules when another extension locked the context's rules ([extending.md](extending.md#opensearch-and-what-extensions-see)).
- **Failures** (a failing or refusing OpenSearch): where Shopware falls back to the database, so do recommendations, and the response stays cacheable; where Shopware throws, the rule-based result of that request is empty (no error response caused by the plugin), the response carries `no-store` (request attribute `PlatformRequest::ATTRIBUTE_NO_STORE`) so it isn't stored in the HTTP cache, and the plugin logs one warning per request (Shopware's default production logging doesn't write warnings; Shopware's own `critical` entry for the OpenSearch error is written). The plugin calls a failing OpenSearch once per request. With OpenSearch in use, errors thrown by listeners of `ElasticsearchEntitySearcherSearchEvent` and `ElasticsearchEntitySearcherSearchedEvent` are handled like OpenSearch errors (fallback or failure, per `SHOPWARE_ES_THROW_EXCEPTION`), because Shopware dispatches these events inside its own error handling; errors thrown by listeners of `sales_channel.product.process.criteria` or `sales_channel.product.id.search.result.loaded` always empty the placement. On the database path (also after a fallback) errors propagate as before.
- **A hanging OpenSearch** (accepts the connection, never answers): Shopware's OpenSearch client sets no request timeout (`elasticsearch.search.timeout` is a query timeout that the OpenSearch node evaluates, so a node that doesn't answer never applies it). The plugin's searches then wait like Shopware's own listings and search, until the web server's or proxy's timeout; nothing fails, so neither the fallback nor the `no-store` marking applies. This applies to every page or Store API response that shows a rule-based setup, including pages that made no OpenSearch call before 0.6.0 (product pages, cart, off-canvas cart, checkout, the extension's Store API routes). The plugin adds no time limit.
- **Tested** in CI with OpenSearch 2.19 on Shopware 6.7.14.0 and on the newest 6.7 release, like everything else (see [How compatibility is checked](#how-compatibility-is-checked)). The 6.7 releases in between are in the supported range but aren't tested one by one.

## What is not

- Classes marked `@internal`: controllers, subscribers, registries (`TypeRegistry`, `PlacementRegistry`), `SetupLoader`, `PlacementSettings`, `ProductFilter`, the cache invalidator, the config validator, the CMS element resolver and its data classes, the co-purchase indexer, scheduled tasks, the recently-viewed stores and cookies, and `Placement\Cart\PlacementRecommendations` (use the page extension name and `result` instead).
- Built-in implementations: `RecentlyViewedType`, `AlsoBoughtType`, `RuleBasedType` with its rules, `CartPlacement`, `OffcanvasCartPlacement`, `CheckoutPlacement`, `AutoRecentlyViewedPlacement`. Their **names** are public (see above); use them through the type and placement names, `RecommendationService` and the service tags. Their exact results can improve in minor versions.
- Routes and HTTP endpoints: the storefront routes `frontend.mn-recommendations.widget` and `frontend.mn-recommendations.recently-viewed.*`, and the Admin API endpoints under `/api/_action/mn-recommendations/`. Use the placeholder template instead of calling the widget route.
- Store API internals: the PHP classes under `StoreApi\` and `Controller\StoreApi\`, the table `mn_recommendation_api_session` and the format of what it stores, and how long rows are kept beyond the documented windows.
- The DBAL tables `mn_recommendation_recently_viewed` and `mn_recommendation_co_purchase`, the guest history cookie `mn-recently-viewed-list` and its format.
- Statistics internals: the storefront route `frontend.mn-recommendations.track` and its request body, the Admin API endpoints `/api/_action/mn-recommendations/statistics*` and their responses, the tables `mn_recommendation_daily_stat`, `mn_recommendation_monthly_stat`, `mn_recommendation_monthly_rollup` and `mn_recommendation_order_line_origin`, the cookie `mn-recommendation-origins` and its format, the page type values, the scheduled task `mn_recommendations.purge_statistics`, and the `Tracking\*` classes (`TrackingSwitch`, `StatisticsReader`, `StatisticsWriter`, …).
- Which engine serves a type's internal searches, the criteria titles of the plugin's other searches (everything except the rule-based candidate title listed under [Data](#data)), and the texts of the plugin's log entries.
- The request attribute `mn_recommendations.recently_viewed_element` and the template variable `mnAutoRecentlyViewed`.
- The Shopping Experiences block template `block/cms-block-mn-recommendations.html.twig` and its blocks `block_mn_recommendations`, `block_mn_recommendations_inner`; override the element blocks instead.
- Markup and CSS inside the blocks. Override blocks; don't depend on the HTML they render today.
- Administration components other than the naming conventions above (the setups module, the placements tab, the statistics tab and chart, the setup statistics card, the order line origin, the assignment cards, the element's config, the box settings editor).
- The internal product box template `component/mn-recommendations/product-box.html.twig`, the widget's query parameters `boxSize`/`boxParts`, `LayoutOptions` and `PlacementSettings::boxSettings()`.

## Versions

- **Patch (1.0.x):** bug fixes only.
- **Minor (1.x):** new features, new types, placements and extension points, new config versions. Nothing public is removed or changed incompatibly, and setups merchandisers created keep showing what they showed (a type never reinterprets a stored config).
- **Major (2.0):** may remove or change public API. Anything removed or changed incompatibly is first marked `@deprecated` in an earlier minor version, with the replacement named in the docblock and the changelog.
- **Support period:** after 2.0.0 is released, 1.x receives bug and security fixes for 12 months, on a best-effort basis (no guarantee that a problem is fixed, nor when).

New methods are not added to the public interfaces in minor versions; a new capability gets a new, optional interface instead.

Each minor version supports the Shopware versions named in `composer.json` (currently `~6.7.14`: Shopware 6.7.14 and newer 6.7 releases; PHP 8.2 or newer). Raising the minimum Shopware version is announced in the changelog.

## How compatibility is checked

Every push to `main` and every pull request runs `.github/workflows/tests.yml`. Every job that depends on Shopware runs on **Shopware 6.7.14.0** (the minimum) and on **the newest released 6.7**, which the workflow resolves from Packagist on every run (the job names show the version tested):

- **PHPStan (level 8) and the unit tests**: 6.7.14.0 with the lowest dependencies on PHP 8.2, the newest 6.7 with the highest dependencies on PHP 8.3 and 8.4. PHPStan also analyses the example plugin.
- **The example plugin's test** (`tests/Unit/Example/ExamplePluginTest.php`) checks that every class of this plugin the example uses is marked public and listed in this file.
- **JS unit tests** of the storefront plugins (they don't depend on the Shopware version).
- **Integration tests in an installed shop, with OpenSearch off and with OpenSearch on** (OpenSearch 2.19), each on both versions, with the example plugin installed next to this one; they include the Store API guide check. The integration tests without OpenSearch also run on `trunk` (the next minor; allowed to fail, as an early warning).
- **The administration internals the plugin overrides** (`tests/ci/admin-overrides.json`) are checked against each of these versions.
- **A run without data can't look green:** a check fails the job when tests were skipped that should have run.

Known dependencies on Shopware internals:

| Where | Depends on | If it changes |
|---|---|---|
| Automatic recently-viewed block | `base.html.twig` block `base_esi_footer`; a theme that replaces the block without `{{ parent() }}` hides it | the block is missing above the footer |
| Recording recently viewed | `base.html.twig` block `base_body_script` | product views aren't recorded |
| Automatic block, page decision | `Shopware\Storefront\Event\StorefrontRenderEvent`; the route names `frontend.checkout.confirm.page`, `frontend.checkout.finish.page` and the prefix `frontend.account.` (pages without the block); the path prefixes `/widgets/` and `/_esi/` (partial responses) | the block could show on the confirm, finish or account pages, or inside partial responses; covered by integration tests |
| Cart placements | the blocks `page_checkout_cart` (`page/checkout/cart/index.html.twig`), `component_offcanvas_cart_actions` (`component/checkout/offcanvas-cart.html.twig`), `page_checkout_confirm` (`page/checkout/confirm/index.html.twig`); the events `CheckoutCartPageLoadedEvent`, `OffcanvasCartPageLoadedEvent`, `CheckoutConfirmPageLoadedEvent` | the placement is missing on that page; covered by integration tests |
| Product box settings | `component/product/card/box-standard.html.twig` blocks `component_product_box_badges`, `_image`, `_rating`, `_name`, `_variant_characteristics`, `_description`, `_price`, `_action`; the core price markup (`.product-price-tax-link`, `.list-price-percentage`, `.regulation-price`) | a part can't be switched off, or compact boxes look different |
| Product presentation | `component/product/card/box.html.twig`, the product slider markup and its JS plugin (`data-product-slider`) | recommendations look different from the shop's product sliders |
| Consent | `Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent` and the group `cookie.groupComfortFeatures` | the consent option is missing, so recently viewed records nothing |
| Rule-based search through OpenSearch | `ElasticsearchHelper::allowSearch()`, `Criteria::STATE_ELASTICSEARCH_AWARE`, the result state `loaded-by-elastic` of `ElasticsearchEntitySearcher` (how core's fallback to the database is recognised; a unit test pins the value), and the searcher's fallback and throw behaviour (`SHOPWARE_ES_THROW_EXCEPTION`) | without the result state every OpenSearch search would be taken for a fallback, and the rest of the request would search the database; results stay correct. Covered by the OpenSearch integration tests |
| Outage-emptied responses not HTTP-cached | the request attribute `PlatformRequest::ATTRIBUTE_NO_STORE` (`_noStore`), which Shopware's `CacheResponseSubscriber` turns into `Cache-Control: no-store` for storefront and Store API responses, with and without `CACHE_REWORK` (with `CACHE_REWORK`, only where the route uses Shopware's default cache policy, not a route-specific one) | a page with a rule-based placement emptied by an OpenSearch failure could be stored in the HTTP cache and stay empty after OpenSearch recovers, until the cache entry is invalidated or expires; covered by an integration test |
| Rule-based "same category" | `CategoryBreadcrumbBuilder::getProductSeoCategory()` (main category, else SEO category) and `product.categoriesRo` | another category is used as "the" category |
| Hard filters | `ProductAvailableFilter`, `ProductCloseoutFilterFactory`, the setting `core.listing.hideCloseoutProductsWhenOutOfStock` | covered by unit and integration tests |
| Customers also bought | the tables `order`, `order_line_item`, `product`, the order state `cancelled`; MySQL/MariaDB `binlog_format` `ROW` or `MIXED` (the indexer reads under `READ COMMITTED`) | the daily rebuild fails; covered by integration tests |
| Administration | `sw-product-detail` (`productCriteria`), `sw-product-detail-cross-selling` (`product`, `isChild`, `isLoading`, block `sw_product_detail_cross_selling_items_wrapper`), `sw-category-detail` (`categoryCriteria`), `sw-category-detail-products` (`category`, block `sw_category_detail_product_assignment`) | an assignment card is missing; caught by the override check |
| Empty blocks collapse | Shopware's block wrapper class `cms-block-<type>` and its margins; browser support for `:has()` | an empty Shopping Experiences block or automatic footer block leaves blank space |
| Administration errors | violation codes are shown from `global.error-codes.<code>`; violations on the root of a JSON field crash the 6.7 administration's error handling, so config errors use sub-paths (`/config/<n>`) | config errors aren't shown next to the form |
