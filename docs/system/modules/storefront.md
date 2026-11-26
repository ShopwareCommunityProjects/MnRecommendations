# Module: storefront
_Path: plugin root (paths below relative to it). Scope: `src/Cms/**`, `src/Placement/**`, `src/Controller/Storefront/WidgetController.php`, `src/Resources/config/services/{storefront,placements,auto-recently-viewed}.php`, `src/Resources/views/**`, `src/Resources/app/storefront/**`, `src/Resources/snippet/mn-recommendations*`._

Legend: [verified] = read in code/docs this session; [inferred] = concluded, not confirmed in code or by running. Written for FEAT-0001; FEAT-0002 (product box settings) added on 2026-11-24 after a full test run (section "Product box settings").

## Responsibility
Renders recommendations in the shop: the Shopping Experiences element/block `mn-recommendations`, the cart / off-canvas / checkout placements, and the automatic recently-viewed block above the footer. Because storefront pages are HTTP-cached, it renders directly only results that are the same for every shopper. Shopper-specific results go into a placeholder that a small JS plugin fills from an uncached widget route [verified: `specs/recommendations-foundation/architecture.md` l.30, `src/Cms/RecommendationsCmsElementResolver.php`]. The recommendation pipeline itself (types, setups, `RecommendationService`) lives in other modules (Core/Type/Entity).

## Entry points and interfaces

### PHP
- `src/Cms/RecommendationsCmsElementResolver.php`: CMS data resolver, element type `mn-recommendations`, tag `shopware.cms.data_resolver`; registered in `src/Resources/config/services/storefront.php` [verified]. `collect()` returns null, all work is in `enrich()`. Slot config `setupId`, `source` (`fixed`|`assigned`), `boxLayout`, `displayMode`, `elMinWidth`, `boxSettings` (FEAT-0002; read with `BoxSettings::fromArray()`, `null` = not customised). Produces `RecommendationsElementData` with one `RecommendationsElementItem` per setup, either `direct` (result) or `placeholder` [verified].
- `src/Cms/LayoutOptions.php`: whitelists layout values, unknown values fall back to defaults (so query-string values are safe); carries `?BoxSettings $boxSettings` (from the slot config, or `boxSize`/`boxParts` of the widget query) [verified].
- `src/Controller/Storefront/WidgetController.php`: `GET /widgets/mn-recommendations`, route `frontend.mn-recommendations.widget`, defaults `XmlHttpRequest=true`, `_httpCache=false`, `_noStore=true`. Query: `placement`, `setupId`, `productId`, `parentProductId`, layout options, `boxSize`/`boxParts` (element path only; placement paths always use the placement row's settings, a query value can't override them). Returns 204 when the result is empty or the input invalid; otherwise renders `recommendations.html.twig`. For `placement != mn-recommendations` the setup comes from `PlacementSettings` via `recommendForPlacement()` and `setupId` is ignored [verified]. Marked `@internal`.
- `src/Controller/Storefront/RecentlyViewedController.php` (outside the stated path list, but the JS counterpart is in scope): POST/DELETE `/mn-recommendations/recently-viewed`, routes `frontend.mn-recommendations.recently-viewed.record|clear`, `Cache-Control: no-store, private` [verified].
- `src/Placement/Cart/{CartPlacement,OffcanvasCartPlacement,CheckoutPlacement}.php`: placements `cart`, `offcanvasCart`, `checkout` (all types allowed for `cart`; see files for the others), tag `mn.recommendations.placement` in `src/Resources/config/services/placements.php` [verified: CartPlacement; the other two inferred identical].
- `src/Placement/Cart/PlacementPageSubscriber.php`: subscribes to `CheckoutCartPageLoadedEvent`, `OffcanvasCartPageLoadedEvent`, `CheckoutConfirmPageLoadedEvent`. Builds source ids from the cart (variants normalized to parent), calls `recommendForPlacement()`, adds page extension `mnRecommendations` (`PlacementRecommendations`) only when non-empty. Empty cart: no query [verified].
- `src/Placement/AutoRecentlyViewed/AutoRecentlyViewedPlacement.php`: placement `autoRecentlyViewed`, allowed type `recentlyViewed` only, off after install (no placement setting) [verified].
- `src/Placement/AutoRecentlyViewed/AutoRecentlyViewedSubscriber.php`: on `StorefrontRenderEvent` sets template var `mnAutoRecentlyViewed` (setup id) when the page is a full main request (not XHR, not `/widgets/`, `/_esi/`), the route is not `frontend.checkout.confirm.page`, `frontend.checkout.finish.page` or `frontend.account.*`, no recently-viewed element is on the page, and the placement is active with a setup [verified].

### Twig (`src/Resources/views/storefront/`)
- `base.html.twig`: extends `@Storefront/storefront/base.html.twig`. Block `base_esi_footer` gets the auto block (`mn_recommendations_auto_recently_viewed`, then `{{ parent() }}`); block `base_body_script` gets `mn_recommendations_recently_viewed_script` with the hidden `[data-mn-recently-viewed]` mount [verified].
- `component/mn-recommendations/recommendations.html.twig`: heading + `data-product-slider`; renders nothing for an empty result. Blocks `component_mn_recommendations{,_heading,_slider,_items,_item,_controls}`. Box settings = template variable `boxSettings` (element), else `result.boxSettings` (placement). Without either it renders the first-release markup byte for byte (the shop's `product/card/box.html.twig`); with them each item uses `product-box.html.twig`, the root gets `mn-recommendations-compact` in compact size and the slider gets the compact options (`productboxMinWidth` 110px, gutter 12; the placement template's `elMinWidth` is then ignored) [verified].
- `component/mn-recommendations/product-box.html.twig` (`@internal`, FEAT-0002): `sw_extends` the shop's `box-standard.html.twig` (top of the chain, so theme overrides stay) and renders each part block with `{{ parent() }}` only when the part is selected; description never; badges and wishlist only with the image in normal size; without add-to-cart the item gets `mn-recommendations-box-link` and the name's stretched link covers the card; without the name an empty stretched link keeps the box clickable [verified].
- `component/mn-recommendations/placeholder.html.twig`: builds the widget URL (adds `boxSize`/`boxParts` only when a `boxSettings` object is passed, so the first-release placeholder stays identical), emits `<div class="mn-recommendations-placeholder" data-mn-recommendation-widget ...>`; block `component_mn_recommendations_placeholder` [verified].
- `element/cms-element-mn-recommendations.html.twig`, `block/cms-block-mn-recommendations.html.twig` (slot `recommendations`): not public API [verified: docs/compatibility.md].
- `page/checkout/cart/index.html.twig` (block `page_checkout_cart_mn_recommendations`, `elMinWidth 250px`), `component/checkout/offcanvas-cart.html.twig` (block `component_offcanvas_cart_mn_recommendations` inside `component_offcanvas_cart_actions`, `minimal` layout, `150px`), `page/checkout/confirm/index.html.twig` (block `page_checkout_confirm_mn_recommendations`, `elMinWidth 250px`) [verified]. These placement templates are unchanged in FEAT-0002: the result carries the box settings.

### JS (`src/Resources/app/storefront/src/`)
- `main.js` registers `MnRecommendationWidget` (`[data-mn-recommendation-widget]`) and `MnRecentlyViewed` (`[data-mn-recently-viewed]`) [verified].
- `mn-recommendation-widget/mn-recommendation-widget.plugin.js`: if `data-mn-requires-cookie` names a missing/empty cookie it sends no request and removes itself; otherwise `fetch` GET with `X-Requested-With`; non-200 (incl. 204), empty body or error removes the placeholder; otherwise injects HTML and re-inits plugins in the element; publishes `MnRecommendationWidget/loaded` [verified].
- `mn-recently-viewed/mn-recently-viewed.plugin.js`: with consent cookie `mn-recently-viewed` POSTs the product id on product pages; on `CookieConfiguration_Update` records (consent given) or DELETEs (revoked) [verified].
- `scss/base.scss`: hides `.cms-block-mn-recommendations` and `.mn-recommendations-auto-recently-viewed` via `:not(:has(.mn-recommendations)):not(:has(.mn-recommendations-placeholder))` so empty blocks leave no space (R20). FEAT-0002 adds the compact styles behind `.mn-recommendations-compact` (image capped, name in at most two smaller lines, price block without fixed heights, saving percentages hidden) and the whole-card link (`.mn-recommendations-box-link`; the tax/shipping link and other controls inside the card are lifted above the stretched link) [verified].

### Events / extension points
- Public Twig blocks, page extension `mnRecommendations`, JS plugin names, `data-mn-*` attributes, CSS hook classes and consent cookie are public API; the widget route, request attribute `mn_recommendations.recently_viewed_element`, template variable `mnAutoRecentlyViewed`, block template and all `@internal` classes are not [verified: docs/compatibility.md "Storefront", "What is not"].
- Third parties add a placement by tagging `RecommendationPlacementInterface` and rendering `recommendations.html.twig` (uncached page) or `placeholder.html.twig` (cached page) [verified: docs/extending.md "Adding a placement"].
- Storefront snippets: `src/Resources/snippet/mn-recommendations.{en-GB,de-DE}.json` (element and tab texts), `mn-recommendations-cookie.*.json` (consent group texts; the group itself is registered by `src/Type/RecentlyViewed/CookieGroupSubscriber.php`, outside this module) [verified].

## Product box settings (FEAT-0002)
- Contract: `Core\BoxSettings` JSON v1 `{"v": 1, "size": "normal"|"compact", "parts": [...]}` (core.md). Two sources: the placement setting row (per placement and sales channel, attached to the result by `recommendForPlacement()`) and the element's slot config key `boxSettings`. Saved settings win over the `boxLayout`/`elMinWidth` a template passes [verified].
- `null` everywhere (the state after the update from 0.1.0) means the first-release path; pinned by golden HTML for product page element, category element, cart, off-canvas, confirm and the automatic block (placeholder and widget) in `tests/Integration/Regression/BoxBaselineTest.php` [verified: passed 2026-11-24 with `MN_RECOMMENDATIONS_BOX_BASELINE_REQUIRED=1`].
- No extra query: the placement's settings come from the existing placement-settings query (`BoxSettingsQueryCountTest`: same query count with and without compact settings on product page element, cart, off-canvas, confirm and the automatic block's widget) [verified].
- Compact constants come from a browser prototype (T3, `specs/display-admin-polish/measurements.md`): ≥ 6 per row at 1280 px in the cart/confirm main column (763 px inner width), 9 in the automatic block, ≤ 238 px high in the default theme. Not re-measured with the final stylesheet (owner decision) [verified: docs/performance.md].
- Shopware dependency: the `box-standard.html.twig` blocks `component_product_box_{badges,image,rating,name,variant_characteristics,description,price,action}` and the wishlist block (listed in docs/compatibility.md) [verified].

## Tabs (FEAT-0007, 0.3.0) and statistics (FEAT-0004, 0.4.0)
- JS plugins: `MnRecommendationTabs` (`[data-mn-recommendation-tabs]`, removes empty tabs, unwraps a single remaining one), `MnRecommendationWidget`, `MnRecentlyViewed`, `MnRecommendationTracking` (`[data-mn-recommendation-tracking]`) [verified: src/Resources/app/storefront/src/main.js].
- Element slot key `presentation` (`stacked` | `tabs`, only for source `assigned`); tab blocks `element_mn_recommendations_tabs*` [verified].
- Tracking: mount in block `mn_recommendations_tracking_script` (`base_body_script`), gated by Twig `config('MnRecommendations.config.trackingEnabled')` (which also tags cached pages); page type from core `activeRoute`. Pure modules `impressions.js` (≥ 50 % of the root, or of the viewport for roots taller than 2× viewport, for 1 s; thresholds in 0.01 steps; released when removed) and `origin-store.js` (cookie `mn-recommendation-origins`: session without consent, 7 days with; placement percent-encoded). Beacons via `sendBeacon` text/plain with `fetch` keepalive fallback; never throws or logs [verified: src/Resources/app/storefront/src/mn-recommendation-tracking/].

## Store API data of the element (FEAT-0008, 0.5.0)
- `RecommendationsCmsElementResolver` has a Store API branch (`StoreApiScope`): the element's data is an `ElementStruct` with `items` (`direct` with products, or `deferred` for shopper-specific setups: recently viewed, exclude in cart) and `layout`/`presentation`. Storefront and Store API share `decide()`, so the storefront output is unchanged (raw-byte proof and golden HTML, FEAT-0008 T9) [verified].
- Correction of an earlier [inferred] risk: in 0.4.0 the element's Store API data for fixed setups was **empty, not leaking**. `RecommendationResult` isn't a `Struct`, so Shopware's `StructNormalizer` encoded it as `[]`; the item fields `productId`, `parentProductId`, `requiresCookie` carried no products and were removed in 0.5.0 (CHANGELOG) [verified: T5 probe with core's encoder].
- Each recommendation carries the box settings the storefront would render (element settings, else those a `RecommendationsLoadedEvent` listener set). Element items don't get the request (`withRequest`), the three routes do [verified].

## HTTP-cache rules
1. Direct render only if the type is not `isShopperSpecific()` AND the setup does not `excludeInCart`; otherwise placeholder [verified: `RecommendationsCmsElementResolver::item()`].
2. Cart, off-canvas and confirm pages are not cached, so their placements render every setup directly, shopper-specific included [verified: PlacementPageSubscriber docblock; learnings-log T9 "Cart/confirm are _noStore and offcanvas has no _httpCache"].
3. `autoRecentlyViewed` is always a placeholder, with `requiresCookie: mn-recently-viewed`, so the page HTML is identical for every shopper [verified: `base.html.twig`].
4. Widget route is `_httpCache=false` plus `_noStore=true` (needed for the `no-store, private` header; `_httpCache=false` alone sets no header) [verified: WidgetController; learnings-log T8].
5. Cache tags added to rendered pages (via `CacheTagCollector`):
   - `mn-recommendation-setup-<id>`: by the CMS resolver for every setup it evaluates, also when it ends as placeholder/inactive/unavailable, and by `RecommendationService` [verified: resolver `item()`, `RecommendationService.php` l.66];
   - `mn-recommendation-assignments`: in `source=assigned` mode [verified];
   - `mn-recommendation-placement-<name>`: by `RecommendationService::recommendForPlacement()` (l.113) and by `AutoRecentlyViewedSubscriber` on every eligible full page, whether the placement is on or off [verified];
   - tags of shown products and the type's `Candidates` cache tags (e.g. `mn-recommendation-co-purchase`) [verified: RecommendationService l.84-85, extending.md l.214].
6. Invalidation is done by `src/Core/Cache/RecommendationCacheInvalidator.php` (Core module) on setup, assignment and placement-setting writes [verified].
7. Consequence: the placement tag is not per sales channel, so any `autoRecentlyViewed` setting write flushes all eligible pages in all channels [verified: learnings-log T7, extending.md l.293].
8. A session on a storefront request makes the response `private`, so it never enters the HTTP cache (relevant for tests) [verified: learnings-log T7].

## Data model
- No tables, entities or migrations in this module [verified: scope contains none; entities are in `src/Entity/**`, not read here].
- Reads: `mn_recommendation_setup`, `mn_recommendation_placement_setting` (via `SetupLoader`, `PlacementSettings`), `mn_recommendation_product_assignment` / category assignments (via `AssignmentResolver`) [verified by class usage; tables per docs/compatibility.md].
- Runtime structs: `RecommendationsElementData` (items + layout), `RecommendationsElementItem` (api alias `mn_recommendations_element_item`), `PlacementRecommendations` [verified].
- Client state: consent cookie `mn-recently-viewed`; guest history cookie `mn-recently-viewed-list` (written by the Type module's server code) [verified: docs].

## Dependencies
- Uses: Core module (`RecommendationService`, `SetupLoader`, `TypeRegistry`, `PlacementSettings`, `RecommendationCacheInvalidator`, `RecommendationRequest/Result`, `Tags`), `Assignment\AssignmentResolver`, `Type\RecentlyViewed\{RecentlyViewedType,RecentlyViewedHistory}`; Shopware core (`AbstractCmsElementResolver`, `CacheTagCollector`, `Cart`) and storefront (`StorefrontController`, page-loaded events, `StorefrontRenderEvent`, `base.html.twig`, `product/card/box.html.twig`, product slider JS) [verified from imports and templates].
- Used by: the administration module (CMS element/block `mn-recommendations`, placements tab) via the shared contract names `mn-recommendations`, `source`, `setupId`, placement names [inferred: not read]; third-party plugins via placeholder/component templates and `mnRecommendations` extension (example plugin `examples/MnRecommendationsExample`) [verified: docs/extending.md]; the sibling plugin MnMultiDelivery extends the same cart templates, hence "add via `{{ parent() }}`, never replace a block" [verified: tasks.md T9 l.280, learnings-log T14].

## Patterns and conventions
- A typical change: add or change a placement = new class implementing `RecommendationPlacementInterface` + tag in a `services/<area>.php` + a page-loaded subscriber + a Twig block that does `{{ parent() }}` then includes `recommendations.html.twig` [verified: placements.php, cart/index.html.twig].
- Services are registered per area in `src/Resources/config/services/<area>.php` (loaded by `services.php`), PHP DSL, `@internal` docblocks with requirement ids `R16`..`R29` [verified; `services.php` not read, from tasks.md l.11].
- Always lowercase ids before `Uuid::isValid()` (uppercase hex is rejected); this bug recurred four times and is slated for `knowledge/` [verified: WidgetController::id(), resolver, learnings-log T8].
- Empty result renders nothing, 204 from the widget, placeholder removes itself (R20) [verified].
- Template overrides use `sw_extends` and wrap new content in new named blocks (public contract) [verified].
- Snippet keys under `mnRecommendations`, one file pair per area [verified].
- Prefixed hook attributes `data-mn-recommendation-*` on every product wrapper for tracking [verified].

## Tests
- PHP unit: `tests/Unit/Cms/RecommendationsCmsElementResolverTest.php`, `tests/Unit/Placement/{Cart,AutoRecentlyViewed}/`; no unit test for `WidgetController` under `tests/Unit/Controller` (only `Admin/` there) [verified by ls].
- Integration (needs an installed shop; reference env is the dockware `tier-app` with 6.7.16): `tests/Integration/Storefront/{CachedPageTest,WidgetRouteTest,StorefrontTestCase,WidgetFakeType,BoxRenderingTest,ElementBoxSettingsTest}.php`, `tests/Integration/Placement/{BoxSettingsPlacementTest,ExamplePlacementBoxSettingsTest}.php` (the latter skips without the example plugin), `tests/Integration/CrossCutting/{CompactPricesTest,BoxSettingsQueryCountTest}.php`, `tests/Integration/Regression/BoxBaselineTest.php` (golden HTML), `tests/Integration/Placement/{Cart,AutoRecentlyViewed}/`, cross-cutting `tests/Integration/CrossCutting`, `Regression` [verified by ls; environment per tasks.md l.7].
- JS: `tests/js/{widget,recently-viewed,storefront-main}.test.mjs`, run with `node --test tests/js/*.test.mjs` using `tests/js/shopware-stub.mjs` [verified: architecture.md l.354].
- Commands: `composer test` (unit), `composer test:integration`, `composer phpstan` (level 8) [verified: composer.json]. Not run here.
- Coverage impression: broad, each task shipped with unit + integration tests, including HTTP-cache hit/invalidation in one kernel process; no browser tests in the suites; `tests/visual/measure-boxes.mjs` measures box geometry and clicks a box in Chromium (manual, needs an admin user) [verified].

## Hotspots
Git history is short (23 commits, all 2026-11-23, one per task), so counts are small [verified: `git log`]. Touched by 2 commits each in scope: `src/Cms/RecommendationsCmsElementResolver.php`, `src/Controller/Storefront/WidgetController.php`, `src/Controller/Storefront/RecentlyViewedController.php`, `src/Resources/views/storefront/base.html.twig`, `src/Resources/views/storefront/block/cms-block-mn-recommendations.html.twig`, both JS plugins. Most recent activity: T13 (docs/example), T9 (cart placements), T7 (auto block), T8 (rendering) [verified]. By design, `base.html.twig` is owned only by T7 and the cart templates only by T9 (tasks.md). Cross-module conflict point: `base_esi_footer`, `base_body_script`, cart blocks (shared with MnMultiDelivery) [verified].

## Risks
- Auto block depends on Shopware's `base_esi_footer`; a theme replacing it without `{{ parent() }}` silently hides the block. Same for `base_body_script` (recording stops) [verified: compatibility.md].  Custom themes must be checked for this [inferred].
- Auto block cost: every eligible cacheable page carries the placement tag and one extra widget request per consenting shopper; a placement write flushes all eligible pages in all channels [verified: learnings-log T7].
- Compact geometry depends on the theme: a theme's own price typography or image spacing can push compact boxes over 250 px (seen in a custom theme's prototype run, 276 px with a reference price); such fixes belong in the theme, not here (architecture FEAT-0002, Resolved 9). A theme that replaces the `box-standard` part blocks without `{{ parent() }}` changes what the parts show [inferred].
- SCSS relies on `:has()`; browsers without it show empty space. Selectors must stay single-class: a selector list or attribute selector inside `:not(:has())` breaks scssphp when a theme uses `@extend`, and then no theme compiles [verified: `scss/base.scss` header].
- Docs drift: `architecture.md` "Automatic recently-viewed block" still says the tag is added "only when shown" while code adds it on every eligible page (learnings-log T7 reviewer says it is outdated) [verified].
- Suppression flag `mn_recommendations.recently_viewed_element` is set during CMS enrich; on pages served from cache it is irrelevant (static HTML), but the auto placeholder and element placeholder both exist only if the decision ran in the same render; ordering between CMS resolution and `StorefrontRenderEvent` is assumed [inferred; covered by integration tests per tasks.md T14, not verified].
- Widget placement path accepts any placement matching `^[A-Za-z0-9_.-]{1,64}$`; safety relies on `recommendForPlacement()` returning empty for inactive/unknown placements and on type restrictions (`allowedTypes`) [verified controller; behaviour of service inferred]. Learnings note a pending check: widget with `placement=autoRecentlyViewed` and a non-recentlyViewed setup should give 204 [verified: learnings-log T8 follow-up; resolution unknown].
- Performance: cart-path (ruleBased with 10 sources) was +480 ms before T15b, now about +78 ms; remaining cost is `SourceProductLoader` breadcrumb per source [verified: learnings-log T15, T15b]. Off-canvas runs on every add-to-cart.
- Consent mismatch: the cookie name is hard-coded in three places (resolver constant, `base.html.twig`, two JS plugins) [verified].
- Two route-scope notations (`StorefrontRouteScope::ID` vs `['storefront']`) and two no-cache mechanisms (route defaults vs manual header) across the two controllers [verified]; harmless but inconsistent.
- Dead code: none found in scope (`TODO/FIXME` grep returned nothing) [verified].
- Fragile tests: in-process `kernel->handle()` needs `services_resetter->reset()` between requests, but not in cache tests; non-debug test container must be deleted after service-wiring changes [verified: learnings-log T7, T8, T9, T14].

## Open questions
- R7 with the final stylesheet in the shop's own themes (not measured; needs a visual run with an admin user).
- How the administration module consumes the element contract (not in scope).
- Whether the target shop's custom themes override `base_esi_footer` (would hide the auto block).
- No HTTP-cache behaviour was observed live; in dev `cache.app` is an array adapter, so only in-process tests prove it [verified: learnings-log T8].

## Learnings (from knowledge/)
- LRN-0005 (seen 3): Twig `config()` tags cached pages whether a setting is on or off; in-kernel tests rendering several URLs call `twig->resetGlobals()` between requests.
- LRN-0036: browser tracking rules (IntersectionObserver thresholds vs. viewport, release removed nodes, capture beacon bodies in Playwright, instant scrolling).
- LRN-0005: cache tags guarding an on/off switch are set while off too; prove caching in one kernel process (raw SQL vs DAL write).
- LRN-0011: every CMS block needs `views/storefront/block/cms-block-<name>.html.twig`, otherwise it renders nothing silently.
- LRN-0021: stretched-link cards — every control gets its own z-index, focus ring on `::after`.
- LRN-0022: plugin SCSS loads before theme SCSS — use higher specificity; measure in real themes and the production locale.
- LRN-0024: never hide legally required price information (reference price and label, regulation price, shipping link).
