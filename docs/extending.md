# Extending

Other extensions add their own **recommendation types** (where the products come from) and **placements** (where a setup is shown), listen to the pipeline's **events** and override **Twig blocks**. Everything below uses the public API listed in [compatibility.md](compatibility.md); no class of this plugin needs to be replaced or decorated.

The [example plugin](../examples/MnRecommendationsExample) adds a type and a placement with nothing else.

- [How a recommendation is made](#how-a-recommendation-is-made)
- [Adding a type](#adding-a-type)
- [Adding a placement](#adding-a-placement)
- [Using setups in your own code](#using-setups-in-your-own-code)
- [Events](#events)
- [Twig blocks and templates](#twig-blocks-and-templates)
- [HTTP cache](#http-cache)
- [Store API (headless)](#store-api-headless)
- [Built-in types](#built-in-types)
- [Built-in placements](#built-in-placements)
- [Sales Channel Scope](#sales-channel-scope)

## How a recommendation is made

A merchandiser creates **setups** in the administration (*Marketing > Recommendations*): a name, a type, the type's config, a heading, a maximum number of products and two exclusions (*out of stock*, *already in the cart*). A setup is shown by the Shopping Experiences element, or by a placement the merchandiser configured it for per sales channel.

Every recommendation goes through one pipeline, `RecommendationService`:

1. Load the setup. Missing or inactive: nothing is shown.
2. Ask the setup's type for candidates. Nothing is shown if the type isn't registered (for example the extension that added it was removed), `isAvailable()` is false, or the type needs a source product and there is none (listings, landing pages).
   The type is asked for `maxProducts × 3`, at least 24 candidates, so the filters below can't starve the list (currently; the factor isn't public API, so a type uses the `$limit` it is given).
3. Drop what must never be shown:
   - the current product, the source products and the request's excluded products, each with its **whole variant family** (for a variant: its parent and all sibling variants). Families are looked up for products the sales channel can show; for an invisible excluded variant only the id itself is dropped;
   - inactive products and products not visible in the sales channel;
   - with *out of stock* on: products without available stock (`availableStock >= 1`); a parent product only if none of its variants is available. Products marked *closeout* without stock are always dropped when the shop setting *Hide products after clearance* is on, as in Shopware's cross-selling;
   - with *already in the cart* on: the cart's products and their parents.
4. Load the products through `sales_channel.product.repository`: prices for the customer group, currency and sales channel, texts in the sales channel's language (`SalesChannelProductEntity`).
5. Keep the type's order and cut the list to the setup's maximum.

A type therefore returns ids only and never has to apply these rules itself.

## Adding a type

A type implements `Mn\Recommendations\Core\RecommendationTypeInterface` and is tagged `mn.recommendations.type` (`Tags::TYPE`):

```php
// src/Resources/config/services.php of your plugin
use Mn\Recommendations\Tags;

$services->set(NewArrivalsType::class)
    ->args([service('sales_channel.product.repository')])
    ->tag(Tags::TYPE);
```

| Method | Meaning |
|---|---|
| `getName()` | The technical name stored in the setup (`mn_recommendation_setup.type`). Never rename it: existing setups refer to it. Prefix it with your vendor (`acmeNewArrivals`) so it can't clash with a later built-in type. |
| `isShopperSpecific()` | True if the result depends on the shopper (history, cookies, customer, cart). Such setups are never rendered into HTTP-cached pages; they are loaded through the widget route (see [HTTP cache](#http-cache)). |
| `requiresSourceProduct()` | True if the type needs source products (the current product, or the cart's products). Without one, the pipeline shows nothing and doesn't call the type. |
| `isAvailable(SalesChannelContext)` | False to switch the type off for a sales channel; its setups then show nothing there. |
| `getCandidates(RecommendationRequest, SetupEntity, int $limit, SalesChannelContext)` | Up to `$limit` product ids, best first, as `Candidates`. Read the source products, the current product, the cart and the storefront request from the `RecommendationRequest`, and the type's config from `$setup->getConfig()`. |
| `validateConfig(array $config)` | The error keys of an invalid config, an empty list if it is valid. See [Config](#config). |

Search candidates like Shopware's listing does: group by `product.displayGroup` (`$criteria->addGroupField(new FieldGrouping('product.displayGroup'))` plus `NotEqualsFilter('product.displayGroup', null)`), so a product with variants takes one slot instead of several variants and its parent. The pipeline excludes variant families of the current, source and excluded products, but it doesn't deduplicate variants among your candidates.

`Candidates` takes the ids and optional scores (`new Candidates($ids, $scores)`); duplicates are dropped, the first occurrence wins. If the result depends on data the pipeline doesn't know about, add cache tags with `$candidates->withCacheTags('acme-new-arrivals')` and invalidate them when that data changes (see [HTTP cache](#http-cache)).

Source product ids are normalized to the parent for variants. `RecommendationRequest::getRequest()` is the storefront request (cookies) when there is one.

### Label and config form in the administration

The setup's type select lists every registered type (also when your plugin has no administration code) with the label snippet **`mn-recommendations.types.<type name>.label`**. Without that snippet the technical name is shown. Put it into an administration snippet file of your plugin (`src/Resources/app/administration/src/**/snippet/en-GB.json`, `de-DE.json`; they are loaded automatically):

```json
{
    "mn-recommendations": {
        "types": {
            "acmeNewArrivals": { "label": "New arrivals in the same category" }
        }
    }
}
```

If the type has settings, register the administration component **`mn-recommendations-type-config-<type name>`**. The setup page renders it on the *Configuration* tab with these props and stores what it emits:

| Prop or event | Meaning |
|---|---|
| `config` | the stored config object, or `null` |
| `setup` | the setup entity (read only) |
| `disabled` | true when the user may not edit |
| `errors` | the translated messages of the server's config errors |
| `update:config` (event) | the new config object |

Without such a component, only the common fields (name, heading, maximum, exclusions) are shown and the config stays as it is. When the merchandiser switches a setup to another type, its config is reset to `null`.

### Config

The config is stored as JSON in the setup and belongs to the type. Give it a version, `"v": 1`, and never reinterpret a released version: setups merchandisers saved must keep showing the same products (a new meaning is a new version or a new type).

`validateConfig()` is called when a setup is created or changed through the Admin API or the Sync API (the administration uses the Admin API). An empty or `null` config is passed as `[]`. Each returned error key becomes a write violation:

- on `/config/<n>`, where `n` is the key's index in the returned list (a sub-path, because the 6.7 administration crashes on violations on the root of a JSON field);
- with the error key as the violation code. The administration shows the snippet **`global.error-codes.<error key>`**, so ship those texts in your administration snippets (as nested keys: `mn-recommendations.types.acmeNewArrivals.errors.invalidDays` lives under `global` → `error-codes` → `mn-recommendations` → ...).

A type that isn't registered is reported on `/type` (`mn-recommendations.setup.errors.unknownType`), a config that isn't a JSON object on `/config/0` (`mn-recommendations.setup.errors.invalidConfig`).

Writes from other sources aren't validated: code writing with the system context (migrations, seeds, your installer) may store setups of a type that isn't installed yet, and may store any config. `getCandidates()` must therefore cope with a missing or invalid config (show nothing rather than everything).

### When your plugin is removed

Setups of your type stay in the database. They show nothing, the administration lists them as *unknown type*, and changing their type or config is rejected until a registered type is chosen. Reinstalling the plugin brings them back unchanged.

## Adding a placement

A placement is a place in the storefront that shows the setup the merchandiser chose for it in the placements tab (*Marketing > Recommendations > Placements*), per sales channel. It implements `Mn\Recommendations\Core\RecommendationPlacementInterface` and is tagged `mn.recommendations.placement` (`Tags::PLACEMENT`):

| Method | Meaning |
|---|---|
| `getName()` | The technical name stored in the placement settings. Never rename it; prefix it with your vendor. |
| `getLabelSnippet()` | The administration snippet of the placement's label in the placements tab. By convention `mn-recommendations.placements.<placement name>.label`. |
| `supportsSalesChannelSwitch()` | True: the placements tab shows an *active* switch per sales channel next to the setup select. False: no switch; choosing a setup stores the placement as active in that sales channel, removing the setup switches it off. Either way the setting is per sales channel, and a sales channel without a setting shows nothing (a new placement is off everywhere). |
| `allowedTypes()` | The type names a setup must have to be shown here, or `null` for all. The placements tab only offers setups of these types; `recommendForPlacement()` shows nothing for a setup of another type. |

Then load the recommendations where your placement is, usually in a page-loaded subscriber, and render them:

```php
public function onFinishPage(CheckoutFinishPageLoadedEvent $event): void
{
    $result = $this->recommendations->recommendForPlacement(
        'acmeCheckoutFinish',
        $productIds,                        // the source products (variants as their parent)
        $event->getSalesChannelContext(),
        null,                               // the cart, if you have it (needed for "already in the cart")
        $event->getRequest(),               // the storefront request (cookies of shopper-specific types)
    );

    if (!$result->isEmpty()) {
        $event->getPage()->addExtension('acmeRecommendations', new AcmeRecommendations($result));
    }
}
```

`recommendForPlacement()` reads the placement's setting for the sales channel. Inactive, without a setup or with a setup of a type the placement doesn't allow, the result is empty. Without a cart, the pipeline loads the shopper's cart itself when the setup excludes products in the cart.

```twig
{% block page_checkout_finish %}
    {{ parent() }}

    {% set acme = page.extensions.acmeRecommendations|default(null) %}
    {% if acme and not acme.result.isEmpty() %}
        {% sw_include '@MnRecommendations/storefront/component/mn-recommendations/recommendations.html.twig' with {
            result: acme.result,
            elMinWidth: '250px'
        } %}
    {% endif %}
{% endblock %}
```

The component renders the setup's heading and a product slider with Shopware's product boxes, and nothing for an empty result. When the merchandiser saved product box settings for your placement, `result.boxSettings` carries them and the component applies them (see [Product box settings](#product-box-settings)); you don't need to do anything.

On a page that is **HTTP-cached** (product, category, landing pages), render the placeholder instead, so shopper-specific setups are loaded per shopper:

```twig
{% sw_include '@MnRecommendations/storefront/component/mn-recommendations/placeholder.html.twig' with {
    placement: 'acmeProductTabs',
    productId: page.product.id,
    parentProductId: page.product.parentId
} only %}
```

The placeholder asks the storefront for the placement's recommendations after the page has loaded and removes itself when there is nothing to show. For a placement, the setup configured for it is used; a `setupId` in the placeholder is ignored. Pass `requiresCookie: 'mn-recently-viewed'` when your placement only allows `recentlyViewed`, so no request is sent without consent.

Add the label snippet `mn-recommendations.placements.<placement name>.label` to your administration snippets, as for types.

## Product box settings

Merchandisers can choose per Shopping Experiences element, and per placement and sales channel in the placements tab (*Product box*), which parts a product box shows and whether it is **compact**. Every placement offers this, including yours; `RecommendationPlacementInterface` doesn't change.

- **Value** (`Mn\Recommendations\Core\BoxSettings`, version 1): `{"v": 1, "size": "normal" | "compact", "parts": [...]}`, parts `image`, `name`, `price`, `rating`, `variantCharacteristics`, `addToCart`, at least `name` or `image`. `null` means the shop's full product box, exactly as without this feature.
- **Where it comes from:** `recommendForPlacement()` attaches the placement's saved settings to the result (`RecommendationResult::getBoxSettings()`). A saved value always wins; without one, the result keeps what a `RecommendationsLoadedEvent` listener set with `setResult($result->withBoxSettings(...))`, so an extension can give its placement a default.
- **Rendering:** the component template uses its `boxSettings` variable, else `result.boxSettings`. Saved settings take precedence over `boxLayout` and `elMinWidth`. The description is never shown with saved settings; badges and the wishlist button belong to the image in normal size and are hidden in compact; compact hides saving percentages, all prices and legally required price lines stay. A box without the add-to-cart part links to the product as a whole.
- **Own markup:** a placement that renders its own boxes reads `result.boxSettings` (`isCompact()`, `has('price')`, …) or ignores it.
- **Styling:** compact sliders carry the class `mn-recommendations-compact`. Theme rules for product boxes also apply to recommendation boxes; check compact boxes in your theme.

## Statistics

When counting is switched on for a sales channel (`MnRecommendations.config.trackingEnabled`), every recommendation in the storefront is counted, including your placements, as long as it is rendered through `recommendations.html.twig` (directly or through `placeholder.html.twig`). The statistics use the root's `data-mn-recommendation-setup` and `data-mn-recommendation-placement` attributes and each product's `data-mn-recommendation-product`, and the tracking mount in `base.html.twig` (block `mn_recommendations_tracking_script`). Your placement appears in the statistics under its name and its label snippet; it is accepted only while it is registered with the `mn.recommendations.placement` tag. Recommendations rendered with your own markup are not counted. Clicks are counted on product links, add to cart on forms submitted inside a product box. The rules for impressions, clicks and attributed orders are in [compatibility.md](compatibility.md#data).

There is no PHP API for the figures in this version; the Admin API endpoints are internal.

## Using setups in your own code

- `RecommendationService::recommend(RecommendationRequest, SalesChannelContext)` shows a given setup:

  ```php
  $request = RecommendationRequest::forProduct($setupId, 'acmeQuickView', $productId)
      ->withRequest($storefrontRequest);
  $result = $this->recommendations->recommend($request, $salesChannelContext);
  ```

  The placement name you pass is only a label here (events, data attributes); placement settings aren't read.
- `AssignmentResolver::resolve($productId, SalesChannelContext)` returns the setups assigned to a product (`EffectiveAssignment`): its own, else its parent's (variants), else those of its main category in the sales channel (else Shopware's SEO category) or the nearest parent category with assignments. The first level with assignments wins; levels are never combined. The result can contain inactive setups and setups of any type: filter them yourself.

## Events

Both are `ShopwareSalesChannelEvent`s.

| Event | When | Use |
|---|---|---|
| `Core\Event\RecommendationCriteriaEvent` | before the products are loaded | change the criteria: more filters or associations. The hard filters are already in it. The products keep the type's order whatever the criteria's sorting. |
| `Core\Event\RecommendationsLoadedEvent` | after the products of an active setup with an available type were loaded, also when none remained | read the result (impressions), or replace it with `setResult()` (reorder, personalize). A replaced result is shown as it is: the hard filters aren't applied again. Not dispatched when the pipeline stops early (missing or inactive setup, unknown or unavailable type, no source product for a type that needs one) and, for `recommendForPlacement()`, when the placement is off or has no setup in the sales channel or doesn't allow the setup's type. |

## Twig blocks and templates

| Template | Blocks |
|---|---|
| `component/mn-recommendations/recommendations.html.twig` (variables `result`, `boxLayout` = `standard`/`image`/`minimal`, `displayMode` = `standard`/`cover`/`contain`, `elMinWidth`, `boxSettings`) | `component_mn_recommendations`, `component_mn_recommendations_heading`, `component_mn_recommendations_slider`, `component_mn_recommendations_items`, `component_mn_recommendations_item`, `component_mn_recommendations_controls` |
| `component/mn-recommendations/placeholder.html.twig` (variables `placement`, `setupId`, `productId`, `parentProductId`, `requiresCookie`, `boxLayout`, `displayMode`, `elMinWidth`, `boxSettings` — used by the element only; placements use their saved settings) | `component_mn_recommendations_placeholder` |
| `page/checkout/cart/index.html.twig` | `page_checkout_cart_mn_recommendations` (inside `page_checkout_cart`) |
| `component/checkout/offcanvas-cart.html.twig` | `component_offcanvas_cart_mn_recommendations` (inside `component_offcanvas_cart_actions`) |
| `page/checkout/confirm/index.html.twig` | `page_checkout_confirm_mn_recommendations` (inside `page_checkout_confirm`) |
| `base.html.twig` | `mn_recommendations_auto_recently_viewed` (inside `base_esi_footer`), `mn_recommendations_recently_viewed_script` (inside `base_body_script`) |
| `element/cms-element-mn-recommendations.html.twig` | `element_mn_recommendations`, `element_mn_recommendations_item` |

The cart, off-canvas cart and confirm pages carry the page extension `mnRecommendations` when their placement has something to show: `page.extensions.mnRecommendations.result` is the `RecommendationResult`. Each defaults to its own presentation: the cart and confirm pages a slider with `elMinWidth: '250px'`, the off-canvas cart the `minimal` box layout with `elMinWidth: '150px'`. Saved product box settings replace these defaults. Override the placement block to change it.

Every product box wrapper carries `data-mn-recommendation-setup`, `data-mn-recommendation-placement`, `data-mn-recommendation-type` and `data-mn-recommendation-product`, for tracking without template changes.

Storefront snippets live under `mnRecommendations`; administration snippets under `mn-recommendations` (module, types, placements), `mn-recommendations-cms` (Shopping Experiences) and `mn-recommendations-assignment` (product and category cards), error texts under `global.error-codes.mn-recommendations`.

## HTTP cache

Product, category and landing pages are HTTP-cached; the cart, off-canvas cart, confirm and finish pages are not.

- **Rendered directly** (cacheable): setups whose type isn't shopper-specific and that don't exclude products in the cart. The pipeline tags the page with `mn-recommendation-setup-<setup id>`, the shown products' tags, the tags the type added to its `Candidates`, and, for `recommendForPlacement()`, `mn-recommendation-placement-<placement name>`.
- **Placeholder** (filled per shopper by the uncached widget route): setups of shopper-specific types and setups excluding products in the cart. The Shopping Experiences element decides this itself; in your own placement on a cached page, use the placeholder always (see above).

The plugin invalidates its tags:

- a setup or its heading is written or deleted: `mn-recommendation-setup-<id>`;
- an assignment is written or deleted: the old and new setup's tag and `mn-recommendation-assignments`;
- a placement setting is written or deleted: `mn-recommendation-placement-<placement name>` and the old and new setup's tags. Pages only carry the placement tags of the placements they show, so a write to one placement flushes only that placement's pages (except `autoRecentlyViewed`, see [Built-in placements](#built-in-placements)). The tag isn't per sales channel: a write in one sales channel flushes that placement's pages in all sales channels;
- the "customers also bought" rebuild: `mn-recommendation-co-purchase`.

A type reading data of its own must tag its `Candidates` (`withCacheTags()`) and invalidate those tags through Shopware's `CacheInvalidator` when the data changes, or its recommendations stay as they were on cached pages until the cache expires.

**OpenSearch outages:** when an OpenSearch failure empties a rule-based placement (Shopware throws instead of falling back, see [OpenSearch and what extensions see](#opensearch-and-what-extensions-see)), the plugin sets Shopware's request attribute `PlatformRequest::ATTRIBUTE_NO_STORE` (`_noStore`) on the main request and the current one. Shopware's `CacheResponseSubscriber` then answers with `Cache-Control: no-store`, so the response isn't stored in the HTTP cache, and the first request after OpenSearch is back shows the products without a cache clear. This covers the storefront's product, category and landing pages with the element and, with `CACHE_REWORK`, the cacheable Store API responses with the element (with `CACHE_REWORK`, only for routes on Shopware's default cache policy; a route-specific policy in `shopware.http_cache.route_policies` takes precedence). Without `CACHE_REWORK` Store API responses aren't HTTP-cached anyway, but they still carry `no-store`; the cart, off-canvas cart and confirm pages and the plugin's Store API routes aren't cached either way. The whole response is affected, so during such an outage those pages are rendered on every request. Responses filled by Shopware's fallback to the database stay cacheable, because they show the database's results. Your own placements and types get this through the rule-based type; a type of your own that empties its result on a failure has to mark the response itself if the empty result mustn't be cached.

## Store API (headless)

Headless frontends get recommendations, recently viewed, consent and statistics through Store API routes under `/store-api/mn-recommendations/`, and the element's data in Store API Shopping Experiences responses. The frontend developer's guide is [store-api.md](store-api.md); the contract is in [compatibility.md](compatibility.md#store-api). For extensions this means:

- **Your placement is reachable** through `/store-api/mn-recommendations/placement/<your placement name>` as soon as it is registered with the `mn.recommendations.placement` tag. Its sources are the request's `sourceProductIds` (variants are mapped to their parents), else `productId`. The merchant's settings for it (on or off, setup, box settings) apply per sales channel, also for headless sales channels. Reports for it are counted like the storefront's.
- **The events fire for API calls too.** `RecommendationCriteriaEvent` and `RecommendationsLoadedEvent` are dispatched for every Store API recommendation. For the setup, placement and assigned routes, `RecommendationRequest::getRequest()` is the Store API request; for element items it is null, as in the storefront. Box settings a `RecommendationsLoadedEvent` listener sets appear in the Store API result where the storefront would render them.
- **Your type gets no browser state** in Store API requests: no cookies and no storefront session. A shopper-specific type (`isShopperSpecific()` true) appears as a `deferred` item in Store API Shopping Experiences responses, and the frontend loads it per shopper through the setup route, which isn't cached.
- The Store API route and response classes are internal; there is no PHP extension point for the routes in this version.

## Built-in types

### Recently viewed (`recentlyViewed`)

The shopper's last viewed products, newest first, at most 20, each kept for 30 days after its last view. Shopper-specific, needs no source product (works on every page), never shows the current product.

- Only recorded and shown with the shopper's consent: the option *Recently viewed products* in the cookie group *Comfort features* (cookie `mn-recently-viewed`). Revoking consent deletes the list.
- Guests: kept in a cookie on the device. Logged-in customers: stored with the customer account and the same on every device; a guest's list is merged into the customer's list on login.
- Product views are recorded by the storefront JS on product pages, after the page has loaded.
- No settings: the config is empty or `{"v": 1}`; other keys are rejected.

### Customers also bought (`alsoBought`)

The products ordered together with the source products in the same sales channel in the last 90 days, in at least 3 orders, ranked by the number of shared orders. Needs a source product; not shopper-specific.

- Counted: live versions of orders that aren't cancelled (payment state doesn't matter), product line items, variants as their parent, a product once per order.
- With several sources (cart), the counts are summed per product over each source's top related products; only the first 10 sources are used.
- If fewer products qualify than needed, the rest comes from the first active `ruleBased` setup among the source product's assigned setups (see `AssignmentResolver`); without one, only the qualifying products are shown.
- The pairs are precomputed by the scheduled task `mn_recommendations.co_purchase_index` (daily; the interval is the task's `run_interval` in Shopware's `scheduled_task` table), so results are up to one day old. After installing, fill them once with `bin/console mn:recommendations:index-co-purchase` (`-s <sales channel id>` for one channel); until then the type falls back to rule-based setups only.
- The rebuild reads the order tables under `READ COMMITTED` so checkouts aren't blocked. This needs `binlog_format` `ROW` or `MIXED` on MySQL/MariaDB (with `STATEMENT` the rebuild fails with error 1665), and the rebuild must not run inside an open database transaction.
- No settings: the config is empty or `{"v": 1}`.

### Rule-based (`ruleBased`)

Products matching **all** rules of the setup, compared with the source product, top sellers first (`product.sales`, then product number; not the shop's default listing sorting). Needs a source product; not shopper-specific. One product per variant display group, like the listing.

| Rule | Matches |
|---|---|
| `sameCategory` | products in the source product's main category for the sales channel (else Shopware's SEO category) or one of its subcategories |
| `sameManufacturer` | the same manufacturer |
| `sharedProperty` | a property or variant option of the chosen property group that the source product (or its variants) has, e.g. the same colour |
| `priceRange` | priced relative to the source product's price as the shopper sees it (customer group, currency, gross or net): within a range, cheaper only, or more expensive only. Candidates are compared by their *cheapest price* (like the listing's price filter): for a product with variants, the cheapest variant's price counts, which can differ from the variant that is shown |
| `sameTag` | at least one tag of the source product |

With several source products (cart), each of the first 10 is searched on its own, in cart order, and the results are interleaved (first of each, then second of each, ...) without duplicates.

#### OpenSearch and what extensions see

Each of these per-source searches is a `sales_channel.product.repository` id search with the criteria title `mn-recommendations::rule-based::candidates`. It runs on the engine Shopware uses for the storefront product search, decided per search:

- **OpenSearch** when Shopware's `ElasticsearchHelper::allowSearch()` allows it for these criteria with the state `Criteria::STATE_ELASTICSEARCH_AWARE` (`elasticsearchAware`), the same check Shopware's own product listing and search pass. In practice that is `SHOPWARE_ES_ENABLED`. There is no plugin setting. `shopware/elasticsearch` is optional (`suggest` in `composer.json`); without it the database is always used.
- **The database** otherwise, with exactly the criteria of earlier versions (no state added).

The same searches serve every surface: the element (fixed and assigned setups, tabs), the cart, off-canvas cart and checkout placements, your own placements, the `alsoBought` fallback and the Store API routes. Other parts stay on the database whatever the engine: loading the source products, the price rule lookup below, and the pipeline's final product load ([step 4](#how-a-recommendation-is-made)). Because the final load and its filters run on current data, a product that is deleted, inactive, not visible in the sales channel, or out of stock (with the *out of stock* exclusion) is never shown, even while the index is stale. The out-of-stock exclusion is never part of the candidate search, on either engine.

What your listeners see during a rule-based candidate search **with OpenSearch in use**:

- the criteria carry the state `elasticsearchAware` (also in `sales_channel.product.process.criteria`, Shopware's criteria event of the sales channel product repository);
- Shopware's `ElasticsearchEntitySearcherSearchEvent` (before the query is sent) and `ElasticsearchEntitySearcherSearchedEvent` (after) fire for each search. Compare `getCriteria()->getTitle()` with the string `mn-recommendations::rule-based::candidates` (public, see [compatibility.md](compatibility.md#data)) if your listener should leave recommendations alone: a listener that adds filters to every OpenSearch product query (search tuning, for example) narrows the rule-based candidates too;
- for setups with a `priceRange` rule, the context's rule ids are reduced during the search to the rules that carry product prices, within Shopware's first `dal.max_rule_prices` (100) rules, and restored afterwards. Listeners of the repository's events see the reduced ids, as before; with OpenSearch, listeners of the OpenSearch searcher's events see them too. With OpenSearch the reduced ids also apply to Shopware's cheapest-price script, which is what keeps the price comparison identical to the database's. With rules locked on the context (`lockRules()`; Shopware itself doesn't do this), the ids aren't reduced, and a shopper with more than 100 rules can then get a different price comparison on OpenSearch than on the database.

`RecommendationCriteriaEvent` and `RecommendationsLoadedEvent` are unchanged: they belong to the final load, which always runs on the database.

**Results** are the same products in the same order on both engines, except where products tie on sales:

- tied products with variants are ordered by the lower of their best-selling matching variant's and their parent's product number on OpenSearch, by their lowest matching variant number on the database;
- product numbers that differ only in punctuation or non-ASCII letters (`-` vs `_`, `é` vs `f`) compare as lowercase bytes on OpenSearch and by the `utf8mb4_unicode_ci` collation on the database, so they can swap;
- a product with variants is represented by its best-selling matching variant on OpenSearch; the database takes any matching variant.

**Freshness** follows the shop's product index: a change reaches rule-based recommendations when Shopware has indexed it for the listings, with the exceptions above for products that must not be shown.

**Failures** follow Shopware's own handling of OpenSearch errors (`SHOPWARE_ES_THROW_EXCEPTION`, and always throwing in `APP_ENV=test`):

- where Shopware falls back to the database (logging its critical error), the rest of the request's rule-based searches go to the database directly. The results are the database's, and the response stays cacheable;
- where Shopware throws, the whole rule-based result of that request is empty, also when only one of several source searches failed, and the placement shows nothing; for `alsoBought` only the rule-based fill is missing. The rest of the page or Store API response is delivered without an error caused by the plugin, and it isn't stored in the HTTP cache (see [HTTP cache](#http-cache)). Every later rule-based search in the same request is empty at once, without calling OpenSearch, and the plugin logs one warning per request (exception class and message). Shopware's default production logging (`fingers_crossed` with `action_level: error`) doesn't write warnings; Shopware's own `critical` entry for the OpenSearch error is written. An error of a `sales_channel.product.process.criteria` or `sales_channel.product.id.search.result.loaded` listener that empties the placement (below) gets no `critical` entry from Shopware, so it only shows up where warnings are logged;
- errors in listeners, with OpenSearch in use: Shopware dispatches `ElasticsearchEntitySearcherSearchEvent` and `ElasticsearchEntitySearcherSearchedEvent` inside its own error handling, so an error thrown by their listeners is handled like an OpenSearch error (fallback or failure, per `SHOPWARE_ES_THROW_EXCEPTION`). An error thrown by a listener of `sales_channel.product.process.criteria` or `sales_channel.product.id.search.result.loaded` always empties the placement instead of reaching the shopper as an error. On the database path (also after a fallback) errors propagate as before.

So a failing or refusing OpenSearch costs rule-based recommendations one failed call per request.

A **hanging** OpenSearch (it accepts the connection but never answers) is different: nothing fails, so neither the fallback nor the breaker applies. Shopware's OpenSearch client sets no request timeout (`elasticsearch.search.timeout` is a query timeout the OpenSearch node evaluates), so the search waits until OpenSearch answers or the web server's or proxy's timeout ends the request. Shopware's own listings and search behave the same way. With rule-based recommendations this applies to every page or Store API response that shows a rule-based setup, including pages that made no OpenSearch call before 0.6.0 (product pages, cart, off-canvas cart, checkout, the extension's Store API routes): the Shopping Experiences element, the widget route, the cart placements, placements of other extensions, the *customers also bought* fallback and the Store API routes and Shopping Experiences responses all run the same candidate search. The plugin adds no time limit of its own.

#### ruleBased config version 1

```json
{
    "v": 1,
    "rules": [
        {"type": "sameCategory"},
        {"type": "sameManufacturer"},
        {"type": "sharedProperty", "propertyGroupId": "<property group id, hex>"},
        {"type": "priceRange", "mode": "range", "percentBelow": 20, "percentAbove": 20},
        {"type": "sameTag"}
    ]
}
```

- `rules`: one or more; all must match. Each rule type may appear once, `sharedProperty` once per property group.
- `priceRange.mode`: `range` (with `percentBelow` from 0 to 100 and `percentAbove` from 0, numbers, bounds included), `cheaperOnly` or `moreExpensiveOnly` (no percentages).
- A missing or invalid config recommends nothing, never the whole catalogue.
- Error keys of `validateConfig()`: `mn-recommendations.types.ruleBased.errors.` + `unsupportedVersion`, `rulesMissing`, `invalidRule`, `unknownRule`, `duplicateRule`, `propertyGroupMissing`, `invalidPriceMode`, `percentageMissing`, `negativePercentage`, `percentageTooHigh`.

## Built-in placements

| Placement | Where | Source products |
|---|---|---|
| `cart` | cart page, below the cart | the cart's products |
| `offcanvasCart` | off-canvas cart, below the checkout buttons | the cart's products |
| `checkout` | confirm page, below the products | the cart's products |
| `autoRecentlyViewed` | above the footer of every storefront page except the confirm and finish pages and the customer account; only `recentlyViewed` setups | the current product, if any |

- An empty cart shows nothing in `cart`, `offcanvasCart` and `checkout`, whatever the setup's type (also `recentlyViewed`).
- These pages aren't cached, so the cart placements render every setup directly, shopper-specific ones included.
- `autoRecentlyViewed` is always a placeholder. It isn't shown on a page that already shows a recently-viewed Shopping Experiences element. Every page that could show it carries the tag `mn-recommendation-placement-autoRecentlyViewed`, whether the placement is on or off, so switching it on reaches pages that are already cached; a write to the `autoRecentlyViewed` setting therefore flushes all of those pages, in every sales channel (the tag isn't per sales channel; writes to other placements don't flush them).

The Shopping Experiences element `mn-recommendations` isn't a placement in the placements tab: the merchandiser chooses its setup in the layout, either a fixed setup (`source: fixed`, `setupId`) or the setups assigned to the current product (`source: assigned`, each rendered as its own block). On listing and landing pages there is no current product, so only types without `requiresSourceProduct()` show something there. There is no per-product opt-out: to show no recommendations for one product, give it a layout without the element (an empty own assignment means "use the category's setups").

## Sales Channel Scope

Placement settings belong to a sales channel (`mn_recommendation_placement_setting.sales_channel_id`). In shops using the Sales Channel Scope plugin, limited administration users see and change all of them by default. To limit them to the user's sales channels, register the scope plugin's column rule for the entity in a project plugin:

```php
use Mn\SalesChannelScope\Rule\ChannelColumnLookup;
use Mn\SalesChannelScope\Rule\SalesChannelColumnRule;
use Mn\SalesChannelScope\Tags as ScopeTags;

$services->set('acme.scope.recommendation_placement_setting', SalesChannelColumnRule::class)
    ->args(['mn_recommendation_placement_setting', service(ChannelColumnLookup::class)])
    ->tag(ScopeTags::READ_RULE)
    ->tag(ScopeTags::WRITE_RULE);
```

Setups, assignments and headings aren't bound to a sales channel and stay visible to every user with the privileges. Neither plugin depends on the other.
