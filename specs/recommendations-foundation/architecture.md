---
status: approved
prd: ./prd.md
---
# Architecture: Recommendations foundation

## Approach summary
MnRecommendations is a **Shopware 6.7 platform plugin** (`mn/recommendations`, namespace `Mn\Recommendations`, plugin class `Mn\Recommendations\MnRecommendations`, `shopware/core` + `shopware/storefront` + `shopware/administration` `~6.7.14`), built like the public reference plugin MnMultiDelivery.

The plugin has one central pipeline, `RecommendationService`, with two kinds of extension points:
- **Recommendation types** (tag `mn.recommendations.type`) return ranked candidate product ids for a request (source products, current product, shopper, cart). The built-in types are `recentlyViewed`, `alsoBought` and `ruleBased`.
- **Placements** (tag `mn.recommendations.placement`) say where a setup is shown. The built-in placements are `cart`, `offcanvasCart`, `checkout`, the automatic recently-viewed block `autoRecentlyViewed` above the footer (R29), and the Shopping Experiences element `mn-recommendations`. Apart from cart, checkout and the automatic block, recommendations appear only where the element is placed in a layout (R16).

The pipeline enforces the hard rules in one place, so a new type can't skip them (R10, R11, R20, R21, R27). It:
1. loads the merchandiser's **setup** (DAL entity),
2. asks the type for candidates,
3. drops the current product, the source products, inactive and invisible products, and applies the setup's exclusions,
4. loads the remaining products through `sales_channel.product.repository` (normal prices, availability, language and currency),
5. keeps the type's order and cuts the list to the setup's maximum.

Merchandiser data lives in plugin tables, managed through the DAL and the admin:
- setups with a translated heading,
- product and category assignments,
- per-channel placement settings.

Shopper and statistics data lives in two DBAL-only tables:
- the recently-viewed lists of logged-in customers,
- a precomputed co-purchase table that a scheduled task refreshes daily.

Storefront pages are HTTP-cached. The plugin therefore renders recommendations directly in the page only when the result is the same for every shopper. Shopper-specific results (recently viewed, or any setup with "exclude products already in cart") are a placeholder that a small JS plugin fills from an uncached widget route. Cart, off-canvas and checkout are never cached and always render directly. The automatic recently-viewed block is always a placeholder filled by the widget route.

## Current state (relevant code with paths)
The repository is new. It contains only the agent-stack scaffold (`specs/`, `knowledge/`, `docs/system/_templates`). There is no `docs/system/overview.md`, and `knowledge/INDEX.md` has no learnings or decisions yet, so there is no accepted decision in this repository to follow or deviate from.

The precedents below are in sibling repositories. Paths are relative to `<workspace>/`.

**MnMultiDelivery (reference plugin, conventions reused):**
- Plugin layout, PHP DI config with tagged extension points and a header comment listing them: `MnMultiDelivery/src/Resources/config/services.php:57-64,72-96`.
- A registry that consumes a `tagged_iterator` and lets third-party entries decide via `isAvailable()`: `MnMultiDelivery/src/Strategy/StrategyRegistry.php`, MnMultiDelivery ADR-0010.
- A page-loaded subscriber that adds a page extension: `MnMultiDelivery/src/Subscriber/CartPageSubscriber.php`, `ConfirmPageSubscriber.php`.
- The public API marker `Public API: stable within a major version`, `@internal` on everything else, and a semver policy marked "best effort": `MnMultiDelivery/docs/compatibility.md`, ADR-0005 and ADR-0011.
- The example plugin `examples/MnMultiDeliveryExample`, which is autoloaded by `tests/bootstrap.php` and analysed by PHPStan (`phpstan.neon.dist`), and tested by `tests/Unit/Example/ExamplePluginTest.php`. Gap noted in `docs/system/modules/extension-surface.md`: the example's `services.php` is never compiled in a container. This plan closes that gap for the new plugin (T13).
- Tests and CI:
  - `tests/bootstrap.php` resolves Shopware via `SHOPWARE_DIR`, then the shop the plugin sits in, then the plugin's own `vendor/`.
  - Unit tests run without a database. Integration tests are opt-in and read environment variables printed by `tests/ci/seed.php`.
  - `tests/ci/check-admin-overrides.php` and `tests/ci/admin-overrides.json`.
  - `.github/workflows/tests.yml`: a static job on PHP 8.2–8.4 with lowest and highest dependencies, and an integration job on 6.7.14.0, 6.7.16.0 and trunk via `shopware/github-actions/setup-extension@main`.
- Release zips: MnMultiDelivery ADR-0007 removes built admin and storefront assets from git. A tagged CI job builds the zip with `shopware-cli extension zip`. This plugin follows that from the start.
- Cart errors and add-to-cart: MnMultiDelivery ADR-0013 follows Shopware's default behaviour. Here, the add-to-cart from a recommendation uses Shopware's standard product box and `AddToCart` storefront plugin, so the default notifications and off-canvas behaviour apply unchanged (R21).

**MnSalesChannelScope (precedent for own tables and storage interfaces):**
- A DAL mapping definition plus `EntityExtension`, a migration with FKs, and table drop on uninstall unless `keepUserData()`: `MnSalesChannelScope/src/Entity/AclRoleSalesChannelDefinition.php`, `src/Extension/AclRoleExtension.php`, `src/Migration/Migration1762780000RoleSalesChannel.php`, `src/MnSalesChannelScope.php`.
- A `Tags` constants class: `MnSalesChannelScope/src/Tags.php`.
- Logic classes depend on small storage interfaces with `Dbal*` implementations, and unit tests use static doubles (`tests/Static*.php`). This plan reuses that pattern for the co-purchase, recently-viewed and assignment storage.
- JS unit tests with `node --test tests/js/*.test.mjs`. Use the glob form: a directory argument fails on Node ≥ 22 (MnSalesChannelScope `CLAUDE.md`).

**MnRedirects, MnTieredPromotions (apps):** both are apps. Their logic runs in app scripts (`Resources/scripts/*/…twig`) and an external `server/index.php`. They are not reused here (see Alternatives).

**Shopware 6.7.16 core (checked in the `tier-app` dockware container):**
- Cookie consent: `Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent`. `Shopware\Storefront\Framework\Cookie\CookieProviderInterface` is `@deprecated tag:v6.8.0`. The core comfort-features group (`core/Content/Cookie/Service/CookieProvider.php`, `SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES`) is the natural home for the entry. The wishlist's `wishlist-enabled` cookie is the precedent for a "feature enabled" consent cookie.
- Visibility filter used by cross-selling: `new ProductAvailableFilter($salesChannelId, ProductVisibilityDefinition::VISIBILITY_ALL)` in `core/Content/Product/SalesChannel/CrossSelling/ProductCrossSellingRoute.php:253`, plus `handleAvailableStock()` for the out-of-stock setting.
- CMS: `core/Content/Cms/DataResolver/Element/AbstractCmsElementResolver.php`. The storefront element templates are `storefront/Resources/views/storefront/element/cms-element-<type>.html.twig`. The product slider (`cms-element-product-slider.html.twig`) is the presentation to reuse (R21).
- Page events:
  - `Shopware\Storefront\Page\Checkout\Cart\CheckoutCartPageLoadedEvent`
  - `...\Offcanvas\OffcanvasCartPageLoadedEvent`
  - `...\Confirm\CheckoutConfirmPageLoadedEvent`
  - `CustomerLoginEvent`
- HTTP cache: `core/Framework/Adapter/Cache/CacheTagCollector.php` (`addTag()`), `CacheInvalidator`, `Http/*`. Product and navigation pages are cacheable; cart and checkout are not.
- Orders: `order_line_item` has indexes on `product_id` and `order_id`. `order` has `sales_channel_id` and `(order_date, currency_id)`. Both tables are versioned, so only `version_id = LIVE_VERSION` counts.

## Proposed design

### Directory layout (target)
```
composer.json  phpunit.xml.dist  phpstan.neon.dist  .gitignore  LICENSE  CHANGELOG.md  README.md  CLAUDE.md
.github/workflows/tests.yml
src/MnRecommendations.php                      plugin class (uninstall drops tables unless keepUserData)
src/Tags.php                                   service tag constants (public)
src/Entity/{Setup,SetupTranslation,ProductAssignment,CategoryAssignment,PlacementSetting}/…  DAL definitions, entities, collections
src/Extension/{ProductExtension,CategoryExtension}.php
src/Migration/Migration<ts>RecommendationTables.php
src/Core/        RecommendationTypeInterface, RecommendationPlacementInterface, RecommendationRequest,
                 Candidates, RecommendationResult, RecommendationService, TypeRegistry, PlacementRegistry,
                 SetupLoader, ProductFilter, Event/*
src/Assignment/  AssignmentResolver, EffectiveAssignment, AssignmentSource (+ Dbal impl)
src/Type/RuleBased/   RuleBasedType, RuleSet, Rule/* (category, manufacturer, property, price, tag)
src/Type/AlsoBought/  AlsoBoughtType, CoPurchaseSource (+ Dbal), CoPurchaseIndexer, scheduled task + handler, command
src/Type/RecentlyViewed/ RecentlyViewedType, RecentlyViewedStore (+ Dbal), GuestHistoryCookie, ConsentCookie,
                      CookieGroupSubscriber, LoginMergeSubscriber, purge task + handler
src/Placement/Cart/                CartPlacement, OffcanvasCartPlacement, CheckoutPlacement, page subscriber
src/Placement/AutoRecentlyViewed/  AutoRecentlyViewedPlacement, AutoRecentlyViewedSubscriber (R29)
src/Cms/         RecommendationsCmsElementResolver
src/Controller/  Storefront/WidgetController, Storefront/RecentlyViewedController, Admin/RecommendationsAdminController
src/Resources/config/services.php              imports services/*.php (one file per area)
src/Resources/config/services/{entities,core,assignment,rule-based,also-bought,recently-viewed,storefront,placements,admin-api}.php
src/Resources/config/routes.php                imports src/Controller (attribute routes)
src/Resources/snippet/<area>.{en-GB,de-DE}.json   storefront snippets, one file pair per area
src/Resources/views/storefront/…
src/Resources/app/storefront/src/{main.js, mn-recommendation-widget/*, mn-recently-viewed/*}
src/Resources/app/administration/src/{main.js, module/mn-recommendations/*, extension/*, cms/*}
examples/MnRecommendationsExample/…
tests/{bootstrap.php, Unit/…, Integration/…, js/…, ci/{seed.php, seed/*.php, check-admin-overrides.php, admin-overrides.json}, perf/…}
docs/{compatibility.md, extending.md, performance.md}
```
The service, seed and snippet files are split per area, and `routes.php` imports the controller directory. This keeps parallel tasks from editing the same files. The foundation task creates the importers and stub entry points once.

### Request pipeline
`RecommendationService::recommend(RecommendationRequest $request, SalesChannelContext $context): RecommendationResult` runs these steps:
1. **Setup.** `SetupLoader` loads the setup (cached per request) with its type, config, exclusions, max products and translated heading. If the setup is missing or inactive, the result is empty.
2. **Type.** `TypeRegistry->get($setup->type)`. If the type is unknown (for example the extension that added it was uninstalled), the result is empty. The type returns `Candidates`: ordered product ids, asking for more than the limit (`limit × 3`, at least 24) so filtering can't starve the list.
3. **Hard filter (R11, R10).** `ProductFilter` builds one criteria:
   - the ids of the candidates;
   - `ProductAvailableFilter(salesChannelId, VISIBILITY_ALL)` (active, visible in this channel);
   - `NotFilter(ids = current product + source products)`;
   - stock if `excludeOutOfStock` is on (same logic as `ProductCrossSellingRoute::handleAvailableStock`);
   - the cart's product ids (and their parents) if `excludeInCart` is on.
4. **Load.** `sales_channel.product.repository->search()` with the product-box associations. Prices follow the customer group, sales channel and currency, and texts follow the language (R21, R27). The pipeline restores the candidate order and cuts the list to `maxProducts`.
5. **Events.** `RecommendationCriteriaEvent` (before the search, criteria can be changed) and `RecommendationsLoadedEvent` (after loading; carries setup id, placement, request and result; the result can be replaced). These are the hooks for iteration-2 tracking and personalization (R24).
6. **Cache tags.** For pages that are rendered directly, the pipeline adds `mn-recommendation-setup-<id>`, `mn-recommendation-co-purchase` (alsoBought only) and the shown product ids' tags through `CacheTagCollector`. A setup, assignment or placement write invalidates `mn-recommendation-setup-<id>` through `CacheInvalidator`. The co-purchase rebuild invalidates `mn-recommendation-co-purchase`. This makes R12 visible on cached pages.

`RecommendationResult` contains the setup, the products (`ProductCollection` of `SalesChannelProductEntity`), the translated heading, the placement and `isEmpty()`. Templates render nothing when the result is empty (R20).

### Types
| Type (technical name, public) | Shopper-specific | Source | Logic |
|---|---|---|---|
| `recentlyViewed` | yes | the shopper's history | Guests: the cookie `mn-recently-viewed-list`. Customers: the table. Newest first, entries younger than 30 days. |
| `alsoBought` | no (yes if `excludeInCart`) | source products | `mn_recommendation_co_purchase` rows for the sources with `order_count >= 3`, ranked by count. For several sources (cart), counts are summed per related product. If fewer than `limit` remain, the product's effective `ruleBased` setup fills the rest (R8, see `AssignmentResolver`). |
| `ruleBased` | no (yes if `excludeInCart`) | source products | `RuleSet` from the setup config builds DAL filters, all ANDed (R9): same category (`categoryTree` contains the source product's main category for the sales channel, resolved Q3), same manufacturer (`manufacturerId`), shared property (the source product's option and property ids within the chosen property group, `propertyIds`/`optionIds` EqualsAny), price range (`cheapestPrice` RangeFilter relative to the source product's calculated price: `±x%`, `cheaperOnly`, `moreExpensiveOnly`), same tag (`tagIds` EqualsAny). Sorting: Shopware's default listing sort (top seller). The type returns ids only, and the pipeline loads the products. |

`RecommendationTypeInterface` (public, tag `mn.recommendations.type`):
- `getName(): string`
- `isShopperSpecific(): bool`
- `requiresSourceProduct(): bool`
- `isAvailable(SalesChannelContext): bool`
- `getCandidates(RecommendationRequest, SetupEntity, int $limit, SalesChannelContext): Candidates`
- `validateConfig(array $config): list<string>` returns error keys used by the admin API on write.

Type config is stored as JSON in the setup (`config`). Its shape belongs to the type and carries `"v": 1`. New types or new config versions never reinterpret existing JSON (R24).

### Recently viewed (R1–R6)
- **Consent (R2).** `CookieGroupSubscriber` listens to `CookieGroupCollectEvent` and adds the entry `mn-recently-viewed` (snippets in English and German) to the comfort-features group, like the wishlist's `wishlist-enabled`. Every read and write first checks that this consent cookie is in the request, on the server. Without it, nothing is stored and the type returns nothing.
- **Recording.** A JS plugin `MnRecentlyViewed` on the product detail page sends `POST /mn-recommendations/recently-viewed` (`frontend.mn-recommendations.recently-viewed.record`, XHR, `_httpCache=false`) with the product id, but only if consent is given. It doesn't record on the server during page load, because product pages are HTTP-cached.
  - Guest: the server rewrites the cookie `mn-recently-viewed-list` (product id + unix time, max 20, deduplicated, 30-day expiry, `SameSite=Lax`, about 900 bytes).
  - Customer: upsert into `mn_recommendation_recently_viewed`, then trim to 20 (R3, R4).
- **Login merge (R5).** `LoginMergeSubscriber` on `CustomerLoginEvent` reads the guest cookie from the current request and merges it into the table by view time (dedupe, top 20). It then marks the response so a `kernel.response` listener expires the guest cookie.
- **Revoking consent.** When consent is withdrawn (Shopware's cookie-configuration update event in JS), `MnRecentlyViewed` calls `DELETE /mn-recommendations/recently-viewed`. That clears the cookie and, for customers, their rows. Resolved Q6.
- **Expiry (R3).** Reads ignore entries older than 30 days. The scheduled task `mn_recommendations.purge_recently_viewed` (daily) deletes them from the table. The cookie entries are pruned on every write.
- **Offline products (R6)** are filtered by the pipeline (step 3). The current product is excluded through `RecommendationRequest::currentProductId`.

### Customers also bought (R7, R8)
- `CoPurchaseIndexer` rebuilds `mn_recommendation_co_purchase` for each sales channel with one aggregate SQL:
  - self-join `order_line_item` on the same `order_id`, both rows `type='product'` and live version;
  - join `order` filtered by `sales_channel_id` and `order_date_time >= NOW() - 90 days`;
  - exclude cancelled orders (resolved Q5; payment state doesn't matter);
  - normalize both sides to `COALESCE(product.parent_id, product.id)`;
  - `COUNT(DISTINCT order_id)` per pair, `HAVING >= 3`.

  The rebuild writes into a temporary table and swaps per channel inside a transaction, so readers never see a half-built table. It runs:
  - from the scheduled task `mn_recommendations.co_purchase_index` (daily, configurable interval);
  - from `bin/console mn:recommendations:index-co-purchase`;
  - once after install and activation, through the command hint and the scheduled task's first run.
- Reading is one indexed query: `(sales_channel_id, product_id) → related ordered by order_count DESC`. This keeps page cost independent of order volume (R28).

### Setup inheritance (R13–R15)
- **Storage.** Assignments are ordered lists of setups per product (`mn_recommendation_product_assignment`) and per category (`mn_recommendation_category_assignment`), exposed as `product.mnRecommendationAssignments` and `category.mnRecommendationAssignments`.
- **Resolution.** `AssignmentResolver::resolve(productId, SalesChannelContext): EffectiveAssignment` checks, in this order:
  1. the product's own assignments;
  2. the parent product's assignments (for variants);
  3. the product's main category in the sales channel (`main_category`, else the SEO category Shopware's breadcrumb builder picks), walking `category.path` from the deepest category to the root.

  The first level with assignments wins completely; nothing is combined (R14). The result carries the setup ids and `source = own | parent | category(id, name) | none`. One query loads the assignments for all ancestor ids.
- **Admin (R15).** `GET /api/_action/mn-recommendations/effective-assignment/{productId}?salesChannelId=` returns the same structure for the product card. If no channel is given, it uses the first channel the product is visible in (resolved Q3).
- **Using it (resolved Q1).** Assigned setups reach the storefront **only** through the CMS element placed in layouts, plus the R8 fallback:
  - The CMS element has a source mode: `fixed` (one setup chosen in the element) or `assigned` (the current product's effective setups, each rendered as its own block).
  - The cart, off-canvas, checkout and automatic recently-viewed placements use the setup configured for the placement, never assignments.
  - The `alsoBought` fallback uses the first `ruleBased` setup among the source product's effective assignments (R8).
- **No per-product opt-out (resolved Q9).** There is no "no recommendations" option on a product. To show none for one product, the merchandiser gives it a layout without the element. An empty own assignment means "inherit".

### Placements (R16–R19, R23)
- `RecommendationPlacementInterface` (public, tag `mn.recommendations.placement`):
  - `getName()`
  - `getLabelSnippet()`
  - `supportsSalesChannelSwitch(): bool`
  - `allowedTypes(): ?list<string>` (`null` = all)
- `PlacementRegistry` lists the placements for the admin, through the admin API.
- `PlacementSettings` reads `mn_recommendation_placement_setting` (placement, sales_channel_id, setup_id, active). There is one row per placement and sales channel. A missing row means inactive (R19).
- **Built-in placements:**
  - `cart`: `CheckoutCartPageLoadedEvent` with source products = the cart's product line items (parents normalized), then page extension `mnRecommendations`, rendered in a new block in `page/checkout/cart/index.html.twig`.
  - `offcanvasCart`: `OffcanvasCartPageLoadedEvent`, then `component/checkout/offcanvas-cart.html.twig`.
  - `checkout`: `CheckoutConfirmPageLoadedEvent`, then `page/checkout/confirm/index.html.twig`.

  - `autoRecentlyViewed` (R29): see "Automatic recently-viewed block" below. `allowedTypes()` = `['recentlyViewed']`.

  `cart`, `offcanvasCart` and `checkout` use the page's cart directly, so "already in cart" needs no extra cart load (R17, R18).
- **CMS element (R16).**
  - Element type `mn-recommendations`, with a block `mn-recommendations` in the admin "Commerce" block category.
  - Slot config: `setupId`, `source` (`fixed`/`assigned`), `boxLayout`, `displayMode`, `elMinWidth`, mirroring `product-slider`.
  - `RecommendationsCmsElementResolver` reads the current product from `EntityResolverContext` on product pages; on other pages there is no source product. If the setup's type `isShopperSpecific()` or the setup has `excludeInCart`, the element renders a placeholder for the widget route. Otherwise it renders directly.
  - **Source-less pages (resolved Q2).** On listing and landing pages, types with `requiresSourceProduct()` (`alsoBought`, `ruleBased`) return nothing, so the element renders nothing (R20). The admin element config warns when such a setup is chosen. `recentlyViewed` works on every page.
  - When the resolver renders a `recentlyViewed` setup (direct or placeholder), it sets the request attribute `mn_recommendations.recently_viewed_element = true`. The automatic block reads it (R29 suppression). The attribute is internal, shared between T8 and T7.
- **Widget route (async).** `GET /widgets/mn-recommendations` (`frontend.mn-recommendations.widget`, `XmlHttpRequest=true`, `_httpCache=false`, query `setupId`, `placement`, `productId`, layout options) returns the same component template. The JS plugin `MnRecommendationWidget` injects it and re-initialises the storefront plugins (slider, add to cart). An empty result returns `204`, and the placeholder removes itself (R20).
  - A placeholder may carry `data-mn-requires-cookie="mn-recently-viewed"`. The JS then sends no request at all while that consent cookie is missing, and removes the placeholder. This saves a request per page for shoppers without consent (R2, R28).
- **Automatic recently-viewed block (R29).**
  - **Placement and settings.** Placement `autoRecentlyViewed` (`supportsSalesChannelSwitch() = true`, `allowedTypes() = ['recentlyViewed']`). It's configured like the others in the admin placements tab: setup select (only `recentlyViewed` setups) and an active switch per sales channel. No row means off, so it is off after installation.
  - **Decision per page.** `AutoRecentlyViewedSubscriber` listens to `StorefrontRenderEvent` (`storefront/Event/StorefrontRenderEvent.php`, fired for every storefront page render) and checks, in order:
    - the request is a full page, not an XHR or widget;
    - the route isn't excluded: `frontend.checkout.confirm.page`, `frontend.checkout.finish.page` and every `frontend.account.*` route;
    - the placement is active for the sales channel with a setup;
    - the request attribute `mn_recommendations.recently_viewed_element` isn't set.

    If all hold, it adds the template variable `mnAutoRecentlyViewed` (setup id) and the cache tag `mn-recommendation-placement-autoRecentlyViewed`.
  - **Rendering.** `base.html.twig` prepends a placeholder (same widget route, `placement=autoRecentlyViewed`, `data-mn-requires-cookie="mn-recently-viewed"`) to block `base_esi_footer` (`{{ parent() }}` after it), so it sits directly above the footer. Without consent or viewed products nothing is shown (R2, R20).
  - **Caching.** The placeholder doesn't depend on the shopper, so cached pages stay correct. Switching the placement or changing its setup invalidates `mn-recommendation-placement-autoRecentlyViewed`, done by T2's invalidator for every placement-setting write.
  - **Recording** stays automatic on product views (`MnRecentlyViewed`) and doesn't depend on this block.
- **Third-party placements (R23).** An extension tags its placement and calls `RecommendationService::recommendForPlacement(string $placement, array $sourceProductIds, SalesChannelContext, ?Cart)`, which reads `PlacementSettings`. It then includes `@MnRecommendations/storefront/component/mn-recommendations/recommendations.html.twig`, or the widget template for a cached page.

### Storefront presentation (R20, R21, R26)
`component/mn-recommendations/recommendations.html.twig`:
- renders the heading (translated setup heading) and a `base-slider` (product-slider markup) with `component/product/card/box.html.twig`;
- for an empty result: no output at all (R20);
- each box wrapper carries `data-mn-recommendation-setup`, `data-mn-recommendation-placement` and `data-mn-recommendation-type`, so iteration-2 tracking can attach without template changes (R24).

The public Twig blocks are prefixed `component_mn_recommendations_*`.

### Administration (R12, R15, R16, R19, R22, R26)
- **Module `mn-recommendations`** (Marketing menu, ACL privileges `mn_recommendation_setup.viewer/editor/creator/deleter`):
  - **Setups list and detail.** Name, type (select fed by `GET /api/_action/mn-recommendations/types`, which includes third-party types with their label snippet and optional config component name), type config, exclusions, max products, translatable heading (`sw-language-switch`). The `ruleBased` config component offers the five rules. A third-party type may register the admin component `mn-recommendations-type-config-<name>`; without one, only the common fields are shown.
  - **Placements tab.** Every registered placement × sales channel switch: setup select and active toggle.
- **Product detail.** A card in the cross-selling tab:
  - an assignment multi-select with positions;
  - a line "Applies: own setting / from category {name} / none" from the effective-assignment endpoint (R15).
- **Category detail.** An assignment card in the products tab (R13).
- **CMS.** Element `mn-recommendations` (component, config, preview) and block `mn-recommendations`.

Admin overrides of core components are listed in `tests/ci/admin-overrides.json` and checked in CI, like MnMultiDelivery. Every admin text is in English and German.

### Iteration-2 readiness (R24)
- **New types** are new tagged services with new technical names. Existing setups store their type name and versioned config, so their behaviour can't change.
- **Manual lists** become a new entity plus a `manualList` type.
- **Personalized** becomes a type reading `RecentlyViewedStore` and order history. It may reuse the consent (Open question in the PRD).
- **Upsell** becomes a type, or a `ruleBased` config version 2 with a quality rule. The `ruleBased` config v1 stays readable.
- **Tracking:**
  - impressions come from `RecommendationsLoadedEvent` and the data attributes;
  - clicks and revenue come from a line-item payload marker that the add-to-cart form can carry (an iteration-2 change, foreseen: the box wrapper already carries the ids).
- **Regression fixture.** `tests/Integration/Regression/FirstReleaseSetupsTest.php` creates the release-1 setups from a JSON fixture and records their results. An extra dummy type is registered, and the results must stay identical.

## Data model and migrations
There is one migration, `src/Migration/Migration<ts>RecommendationTables.php` (all tables, `utf8mb4_unicode_ci`, FKs with cascade). `MnRecommendations::uninstall()` drops all tables unless `keepUserData()`, following MnSalesChannelScope.

| Table | Columns | DAL |
|---|---|---|
| `mn_recommendation_setup` | `id` BINARY(16) PK, `name` VARCHAR(255) NOT NULL, `type` VARCHAR(64) NOT NULL, `config` JSON NULL, `max_products` INT NOT NULL DEFAULT 8, `exclude_out_of_stock` TINYINT(1) DEFAULT 0, `exclude_in_cart` TINYINT(1) DEFAULT 0, `active` TINYINT(1) DEFAULT 1, `created_at`, `updated_at` | `SetupDefinition` (`mn_recommendation_setup`), public |
| `mn_recommendation_setup_translation` | `mn_recommendation_setup_id`, `language_id` (PK pair), `heading` VARCHAR(255) NULL, `created_at`, `updated_at` | `SetupTranslationDefinition` |
| `mn_recommendation_product_assignment` | `id` PK, `product_id`, `product_version_id`, `setup_id`, `position` INT, timestamps; UNIQUE(`product_id`,`product_version_id`,`setup_id`); FK product (cascade), setup (cascade) | `ProductAssignmentDefinition`, `product.mnRecommendationAssignments` (OneToMany, cascade delete) |
| `mn_recommendation_category_assignment` | `id` PK, `category_id`, `category_version_id`, `setup_id`, `position`, timestamps; UNIQUE; FKs cascade | `CategoryAssignmentDefinition`, `category.mnRecommendationAssignments` |
| `mn_recommendation_placement_setting` | `id` PK, `placement` VARCHAR(64), `sales_channel_id` (FK cascade), `setup_id` NULL (FK set null), `active` TINYINT(1), timestamps; UNIQUE(`placement`,`sales_channel_id`) | `PlacementSettingDefinition` |
| `mn_recommendation_recently_viewed` | `customer_id` (FK cascade), `product_id` BINARY(16), `viewed_at` DATETIME(3); PK(`customer_id`,`product_id`); INDEX(`customer_id`,`viewed_at`), INDEX(`viewed_at`) | none (DBAL, `@internal`). No product FK: deleted products are filtered when read and purged by the task. |
| `mn_recommendation_co_purchase` | `sales_channel_id`, `product_id`, `related_product_id`, `order_count` INT, `updated_at`; PK(`sales_channel_id`,`product_id`,`related_product_id`); INDEX(`sales_channel_id`,`product_id`,`order_count`) | none (DBAL, `@internal`) |

There are no custom fields and no plugin `config.xml` settings in the first release. Placement settings are table rows, so third-party placements need no config schema. The co-purchase interval uses the scheduled task's own interval.

## APIs and interfaces
**Public PHP contract** (docblock `Public API: stable within a major version`, listed in `docs/compatibility.md`):
- `Mn\Recommendations\Tags`: `TYPE = 'mn.recommendations.type'`, `PLACEMENT = 'mn.recommendations.placement'`.
- `Core\RecommendationTypeInterface`, `Core\RecommendationPlacementInterface`.
- `Core\RecommendationRequest`: immutable. Fields: `setupId`, `placement`, `sourceProductIds`, `currentProductId`, `excludeProductIds`, `?Cart`, `?Request`. Built with `with*()` methods.
- `Core\Candidates` (final value object: ordered ids plus optional scores) and `Core\RecommendationResult`.
- `Core\RecommendationService` (public methods `recommend()`, `recommendForPlacement()`) and `Assignment\AssignmentResolver::resolve()`.
- Events `Core\Event\RecommendationCriteriaEvent` and `Core\Event\RecommendationsLoadedEvent` (both `ShopwareSalesChannelEvent`).
- Entity names, their fields, and the association names `mnRecommendationAssignments`.
- Type names `recentlyViewed`, `alsoBought`, `ruleBased`, and `ruleBased` config v1 (JSON schema documented in `docs/extending.md`).
- Placement names `cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed`, the CMS element type `mn-recommendations` and its slot config keys.

**Storefront:**
- the component template path and its `component_mn_recommendations_*` blocks;
- JS plugin names `MnRecommendationWidget` and `MnRecentlyViewed`;
- the consent cookie `mn-recently-viewed`;
- snippet keys under `mnRecommendations`;
- data attributes `data-mn-recommendation-*`.

**Internal (`@internal`):** the routes `frontend.mn-recommendations.widget` and `frontend.mn-recommendations.recently-viewed.*`, the admin API `/api/_action/mn-recommendations/*`, the DBAL stores, the indexer, subscribers and the guest cookie format `mn-recently-viewed-list`.

There is no Store API route in the first release (PRD non-goal).

## Alternatives considered
- **Plugin vs app [ADR candidate].** Chosen: plugin.
  - R22 and R23 require other extensions to add types and placements in PHP that run inside the same request pipeline. Apps can't offer tagged PHP extension points to other extensions.
  - R28 forbids an external round trip per page. An app's recommendation logic would run either in app scripts (sandboxed Twig, no aggregate SQL over 50,000 orders, no scheduled indexer) or on an app server (latency, uncached).
  - R17 and R18 need cart and checkout page hooks with the calculated cart, and R2 needs a cookie-consent entry plus server-side consent checks.

  An app would fit Shopware SaaS. The PRD targets self-hosted shops (same consequence as MnMultiDelivery ADR-0001).
- **Own tables vs custom fields and config only (MnMultiDelivery ADR-0003) [ADR candidate].** Chosen: own tables. Setups are reused in many places (R12), need translations (R26), assignments need ordering and fast lookups by product and category, and co-purchase and recently-viewed data are high-volume. This is a deliberate difference from MnMultiDelivery's no-tables decision, which belongs to that repository and doesn't bind this one.
- **Co-purchase: precomputed table vs live query [ADR candidate].** Chosen: precomputed daily.
  - A live self-join over 90 days of `order_line_item` per page view grows with order volume and risks R28 for popular products.
  - Cost: results can be up to one interval old (24 h by default), and the 90-day window moves daily.
  - Rejected: a live query with an app-cache TTL (simpler, but a cold cache still pays the full query on the request path).
- **Recently viewed: server-written cookie and table vs localStorage [ADR candidate].** Chosen: a cookie written by the server.
  - The server can merge on `CustomerLoginEvent` (R5) whatever login path is used, check consent itself (R2), and render without trusting client-supplied id lists.
  - The cost is about 1 KB per request.
  - localStorage would need JS for merging, and a login through any non-JS path would lose the merge.
- **Rendering on cached pages: async for shopper-specific results, direct otherwise [ADR candidate].** Rejected:
  - always async: one more request per placement, worse first paint;
  - always direct: wrong per-shopper content in the HTTP cache, which breaks R2 and R10 "already in cart".
- **Placement settings as plugin config (`config.xml`, per sales channel) vs a table.** Chosen: a table. Third-party placements (R23) would need to extend the config schema, and the admin needs one screen for all placements.
- **Cookie consent API.** Chosen: `CookieGroupCollectEvent`. Not chosen: `CookieProviderInterface` decoration, which is deprecated for 6.8.
- **Built assets in git vs release zip.** Chosen: release zip via `shopware-cli` from day one, following MnMultiDelivery ADR-0007.
- **Store API routes for recommendations.** Not built (PRD non-goal). The pipeline is a public PHP service, so a later Store API route is a thin addition.

## Risks and mitigations
1. **HTTP cache correctness (R2, R10, R12).** Direct-rendered elements can serve stale or per-shopper content.
   - Mitigation: anything shopper-specific goes through the uncached widget route.
   - Direct output adds cache tags; writes to setups, assignments and placements and the co-purchase rebuild invalidate them.
   - T8 includes an integration test with the HTTP cache on (Shopware's `CacheStore` in test env) or a manual check in `tier-app` with the cache enabled.
2. **Performance (R28).** The rule-based search plus product loading on a cold cache, the off-canvas cart (loaded on every add to cart) and the "assigned" CMS mode with several setups each add queries.
   - Mitigation: one product search per setup (ids only from the type, plus one load); co-purchase precomputed; assignment resolution in one query; per-request memoization of setups and assignments; OpenSearch-compatible criteria only (no script filters).
   - T15 measures with 10,000 products and 50,000 orders in `tier-app`, with the HTTP cache disabled for the measured requests, and records results in `docs/performance.md`.
3. **Automatic recently-viewed block on every page (R29).** It touches every cacheable page and adds a request per page view.
   - Mitigation: the placeholder is shopper-independent (cache-safe); the JS skips the request without the consent cookie; the widget answers 204 without products; T15 measures a page with the block and the widget request.
   - Template collision: the block lives in `base.html.twig` block `base_esi_footer` with `{{ parent() }}`, owned only by T7. A theme that replaces `base_esi_footer` hides the block (documented in `docs/compatibility.md` "Known dependencies").
   - Suppression relies on the CMS resolver running before the render event in the same request, which is true for Shopware's page loaders. An integration test covers it (T7).
4. **Consent and privacy.** Customer histories are personal data. Revocation and customer deletion must remove them.
   - Mitigation: FK cascade on the customer; a DELETE endpoint on revocation; the 30-day purge; the server-side consent check.
5. **Variant handling.** Normalizing ordered variants to parents (co-purchase, cart sources, exclusions) may show a parent that renders as "from" price, or a variant the shop lists separately (accepted in Q4; T14 checks one variant product in `tier-app`).
6. **Core internals.** The plugin depends on the cart, off-canvas and confirm template blocks, `sw-product-detail-cross-selling` and `sw-category-detail-products`, `CookieGroupCollectEvent` (verify it exists in 6.7.14, otherwise raise the minimum to the first version that has it) and `ProductAvailableFilter`.
   - Mitigation: the admin override check in CI, integration tests on 6.7.14, 6.7.16 and trunk, and a "Known dependencies" table in `docs/compatibility.md`.
7. **Coexistence with MnMultiDelivery and MnSalesChannelScope.**
   - MnMultiDelivery also extends `page/checkout/cart/index.html.twig` and `page/checkout/confirm/index.html.twig`. Use new blocks with `{{ parent() }}` only, never replace a block.
   - MnSalesChannelScope filters admin reads by channel. The new entities aren't scoped (setups are global), which is acceptable, but placement settings carry a `sales_channel_id`. Document only (resolved Q7): MnSalesChannelScope users can add a `SalesChannelColumnRule` for `mn_recommendation_placement_setting`; no dependency between the plugins.
   - T14 runs a manual check with both plugins installed in `tier-app`.

## Test strategy
- **Unit tests** (PHPUnit 11.5, no database, `tests/Unit/<Area>` mirroring `src/`):
  - pipeline ordering, filtering and limits with fake types and stores;
  - each rule individually and combined (R9);
  - co-purchase ranking, threshold and fallback (R7, R8);
  - recently-viewed list maths: dedupe, cap 20, 30-day expiry, merge (R3, R5);
  - assignment resolution precedence (R13, R14);
  - placement settings (R19);
  - the automatic block's page decision: excluded routes, off by default, suppression by a recently-viewed element (R29);
  - type and placement registries (R22, R23);
  - the example plugin (`ExamplePluginTest`).

  Storage goes through interfaces with static doubles, following MnSalesChannelScope.
- **Integration tests** (opt-in, installed shop, `tests/ci/seed.php` plus `tests/ci/seed/<area>.php`, environment variables like `MN_RECOMMENDATIONS_SALES_CHANNEL_ID`):
  - migration and DAL CRUD;
  - the co-purchase SQL against seeded orders (90 days, channel, threshold);
  - rule-based criteria against the real product repository;
  - visibility and active filtering (R6, R11);
  - two sales channels with different languages and currencies (R27);
  - customer-group prices (R21);
  - the login merge (R5);
  - placements in rendered pages via `KernelBrowser` where feasible;
  - the R24 regression fixture.
- **JS tests:** `node --test tests/js/*.test.mjs` for the widget loader and the consent logic, with a small Shopware stub as in MnSalesChannelScope.
- **Static analysis:** PHPStan level 8 on `src`, `tests` and `examples/*/src`.
- **CI:** `.github/workflows/tests.yml` as in MnMultiDelivery, plus a `release` job on `v*` tags (`shopware-cli extension zip`, attach to the GitHub release). The example plugin is installed in the integration job, so its `services.php` and tags are compiled.
- **Manual acceptance** in the dockware container `tier-app` (Shopware 6.7.16):
  - each task's "done when" names the storefront and admin checks;
  - assets are built with the shop's `bin/build-storefront.sh` and `bin/build-administration.sh`;
  - copy the plugin to `custom/plugins/MnRecommendations`, then `plugin:refresh`, `plugin:install --activate`, `cache:clear`.
- **Performance:** `tests/perf/seed-catalogue.php` (10,000 products, 50,000 orders) and `tests/perf/measure.php` (median server time of N requests, with and without the placement, HTTP cache bypassed) (R28). The automatic recently-viewed block is measured on a category and a product page, page render plus widget request (R29).

## Requirement traceability
| Requirement | Components | Tasks |
|---|---|---|
| R1 | RecentlyViewedType, RecentlyViewedController, MnRecentlyViewed JS, widget | T6, T7, T8 |
| R2 | CookieGroupSubscriber, server-side consent check, revoke endpoint | T6, T7 |
| R3 | GuestHistoryCookie, RecentlyViewedStore trim, purge task | T6 |
| R4 | guest cookie (30 days), customer table | T6, T7 |
| R5 | LoginMergeSubscriber | T6 |
| R6 | ProductFilter (pipeline), currentProductId | T2, T6, T14 |
| R7 | CoPurchaseIndexer, AlsoBoughtType | T5 |
| R8 | AlsoBoughtType fallback via AssignmentResolver | T3, T5 |
| R9 | RuleBasedType, RuleSet, rules | T4 |
| R10 | ProductFilter exclusions, setup flags | T1, T2, T9 |
| R11 | ProductFilter, cross-type matrix test | T2, T14 |
| R12 | Setup entity, admin module, cache invalidation | T1, T2, T10 |
| R13 | Category assignment entity, AssignmentResolver, category card | T1, T3, T11 |
| R14 | AssignmentResolver precedence | T3 |
| R15 | effective-assignment admin API, product card | T3, T11 |
| R16 | CMS element resolver (fixed/assigned source, nothing on source-less pages), element template, admin CMS element with warning; no per-product opt-out (docs) | T8, T12, T13 |
| R17 | cart and off-canvas placements | T9 |
| R18 | checkout placement | T9 |
| R19 | PlacementSetting entity, PlacementSettings, admin placements tab | T1, T7, T9, T10 |
| R20 | component template empty handling, widget 204 | T8, T9 |
| R21 | sales channel product repository, product box, add to cart | T2, T8 |
| R22 | Tags::TYPE, TypeRegistry, admin types endpoint, example type | T2, T10, T13 |
| R23 | Tags::PLACEMENT, PlacementRegistry, recommendForPlacement, example placement | T2, T9, T13 |
| R24 | versioned type config, events, data attributes, regression fixture | T2, T8, T14 |
| R25 | docs/compatibility.md, docs/extending.md, README, example | T13 |
| R26 | admin and storefront snippets en/de, translated heading | T1, T6, T8, T10, T11, T12 |
| R27 | sales channel repository and context, two-channel integration test | T2, T14 |
| R28 | precomputed co-purchase, async only where needed, consent-gated widget requests, perf harness | T5, T8, T15 |
| R29 | `autoRecentlyViewed` placement, AutoRecentlyViewedSubscriber, `base.html.twig` placeholder, resolver suppression attribute, admin placements tab, invalidation on placement writes | T2, T7, T8, T10, T14, T15 |

## Resolved (owner, 2026-11-23)
- **Q1, assignments to placements:** assigned setups reach the storefront only through the CMS element placed in layouts. The element has a `source` switch, `fixed` setup or `assigned` (the current product's effective setups). Assignments are also the R8 fallback. Accepted as proposed; written into R16.
- **Q2, source-less pages:** `alsoBought` and `ruleBased` return nothing on listing and landing pages; the admin element config warns. `recentlyViewed` works everywhere. Accepted as proposed.
- **Q3, product in several categories:** the product's main category for the sales channel, falling back to Shopware's SEO category choice. The admin (R15) shows it for a chosen sales channel, by default the first one the product is visible in. Accepted.
- **Q4, variants:** co-purchase counts, cart sources and exclusions are normalized to the parent. A variant's own assignment wins over its parent's. Recommended products are loaded by parent id. Accepted.
- **Q5, orders for "customers also bought":** all non-cancelled orders, whatever the payment state. A daily rebuild (up to 24 h delay) is acceptable. Accepted.
- **Q6, consent revocation:** revoking consent deletes the stored list (guest cookie and customer rows). Accepted.
- **Q7, MnSalesChannelScope:** document the optional `SalesChannelColumnRule` for placement settings only; no dependency. Accepted.
- **Q8, rule-based with several sources:** run per cart product in cart order and interleave (round-robin), deduplicated. Accepted.
- **Q9, per-product opt-out:** none. The merchandiser gives the product a layout without the element. Documented in `docs/extending.md` and the README (T13).
- **Q10, minimum Shopware version:** `~6.7.14` if `CookieGroupCollectEvent` and the targeted admin blocks exist there (T1 checks), otherwise `~6.7.16`. Accepted.
- **New requirement R29** (automatic recently-viewed block) added to the PRD after planning; designed as placement `autoRecentlyViewed` (see Placements).

## Open questions
- None blocking.
- **Module docs:** `docs/system/` contains only templates, so there is nothing to correct. After the build, `/onboard` (or the doc step of the flow) should create `docs/system/overview.md` and module docs for core, types, placements, admin and tests-ci.
