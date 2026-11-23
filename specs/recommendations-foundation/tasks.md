# Tasks: Recommendations foundation

Paths are relative to the plugin root (`MnRecommendations/`). Every PHP file has `declare(strict_types=1);`. Services use constructor injection with `private readonly`.

Mark classes `Public API: stable within a major version` only if `architecture.md` "APIs and interfaces" lists them. Mark everything else `@internal`.

Verification shop: the dockware container `tier-app` (Shopware 6.7.16). Copy the plugin to `/var/www/html/custom/plugins/MnRecommendations`, then run `bin/console plugin:refresh && bin/console plugin:install --activate MnRecommendations && bin/console cache:clear`. Build assets with the shop's `bin/build-storefront.sh` and `bin/build-administration.sh`. README and docs never mention the live shop.

The PHPUnit and PHPStan commands and the `tests/bootstrap.php` resolution work like in MnMultiDelivery (`SHOPWARE_DIR=/var/www/html`).

**File ownership.** After T1, every task registers its services only in its own `src/Resources/config/services/<area>.php`. Each task also uses only its own storefront snippet file pair, its own seed file `tests/ci/seed/<area>.php`, and its own controller files under `src/Controller/`. `services.php` imports `services/*.php`, `routes.php` imports `src/Controller`, and `tests/ci/seed.php` includes `tests/ci/seed/*.php`, so nobody else edits these three hotspots. T1 creates stub files for the JS entry points that later tasks own; ownership of each stub moves to the task named in it.

**Decisions:** all open questions are resolved (see `architecture.md` "Resolved"). R29 (automatic recently-viewed block) was added after planning; it is the placement `autoRecentlyViewed`, built in T7 with small contract additions in T2, T8 and T10.

| ID | Title | Depends on | Requirements | Status |
|---|---|---|---|---|
| T1 | Foundation: plugin skeleton, entities, migration, wiring, CI | none | R10, R12, R13, R19, R26 (data); enables all | done |
| T2 | Core pipeline, registries, events, cache invalidation | T1 | R6, R10, R11, R12, R21, R22, R23, R24, R27, R29 (invalidation) | done |
| T2b | Setup config validation on write (added during build) | T2 | R9, R12, R22 | done |
| T3 | Assignment inheritance resolver and effective-assignment API | T1 | R8, R13, R14, R15 | done |
| T4 | Rule-based type | T2 | R9 | done |
| T5 | Customers-also-bought type, co-purchase indexer | T2, T3, T4 | R7, R8, R28 | done |
| T6 | Recently viewed: consent, storage, record/clear routes, login merge, type | T2 | R1, R2, R3, R4, R5, R6 | done |
| T7 | Recently viewed storefront: recording JS, revoke, automatic block above the footer | T6, T8 | R1, R2, R4, R29 | done |
| T8 | Storefront rendering: component, CMS element resolver, widget route and JS | T2, T3 | R16, R20, R21, R24, R26, R28, R29 (suppression flag, consent-gated placeholder) | done |
| T9 | Cart, off-canvas and checkout placements | T2, T8 | R10, R17, R18, R19, R20, R23 | done |
| T10 | Admin: setups module and placements tab | T1, T2 | R12, R19, R22, R26, R29 (admin) | done |
| T11 | Admin: product and category assignment cards | T1, T3 | R13, R15, R26 | done |
| T12 | Admin: Shopping Experiences element and block | T1 | R16, R26 | done |
| T13 | Example plugin, public contract docs, README | T2, T7, T8, T9, T10 | R16 (docs: no per-product opt-out), R22, R23, R25 | done |
| T14 | Cross-cutting acceptance, multi-channel and iteration-2 regression tests | T4, T5, T6, T7, T9 | R6, R11, R21, R24, R27, R29 | done |
| T15 | Performance harness and measurement | T5, T6, T7, T8, T9 | R28, R29 | done (R28 not met → T15b) |
| T15b | Cart-path performance: price-rule scope and batched assignment resolution (added during build) | T15 | R28 | todo |

Parallel waves:
1. T1
2. T2 ‖ T3 ‖ T12
3. T4 ‖ T6 ‖ T8 ‖ T10 ‖ T11
4. T5 ‖ T7 ‖ T9
5. T13 ‖ T14 ‖ T15
6. T15b (added during build; owns files of T3, T4, T5 and T15, all done)

No two tasks in the same wave own the same file.

## T1: Foundation: plugin skeleton, entities, migration, wiring, CI
- **Goal:** an installable, empty plugin with all tables, DAL entities and associations, the per-area wiring importers, the test and CI infrastructure and the JS entry stubs. Later tasks then only add files.
- **Owns files:**
  - `composer.json`: `mn/recommendations`, type `shopware-platform-plugin`, `shopware/core`, `shopware/storefront` and `shopware/administration` `~6.7.14` (resolved Q10: keep unless the check below fails), labels and descriptions in English and German, scripts `test`, `test:integration`, `phpstan`
  - `.gitignore` (vendor, `.phpunit.cache`, `node_modules`, `src/Resources/app/storefront/dist/`, `src/Resources/public/administration/`), `LICENSE` (MIT), `CHANGELOG.md` (stub `## 0.1.0`)
  - `phpunit.xml.dist` (suites `unit` and `integration`), `phpstan.neon.dist` (level 8, `src` and `tests`)
  - `.github/workflows/tests.yml`: static and integration jobs as in MnMultiDelivery, plus a `release` job on `v*` tags running `shopware-cli extension zip` and attaching the zip
  - `src/MnRecommendations.php` (uninstall drops all `mn_recommendation_*` tables unless `keepUserData()`), `src/Tags.php`
  - `src/Entity/**`: Setup, SetupTranslation, ProductAssignment, CategoryAssignment and PlacementSetting definitions, entities and collections; `src/Extension/ProductExtension.php`, `src/Extension/CategoryExtension.php`
  - `src/Migration/Migration<ts>RecommendationTables.php`: all 7 tables from `architecture.md` "Data model"
  - `src/Resources/config/services.php` (imports `services/*.php`), `src/Resources/config/services/entities.php`, `src/Resources/config/routes.php` (attribute import of `src/Controller`)
  - `src/Resources/app/administration/src/main.js`, which imports the stubs `module/mn-recommendations/index.js`, `extension/index.js` and `cms/index.js` (each stub is empty)
  - `src/Resources/app/storefront/src/main.js`, which registers `MnRecommendationWidget` and `MnRecentlyViewed` from the stubs `mn-recommendation-widget/mn-recommendation-widget.plugin.js` and `mn-recently-viewed/mn-recently-viewed.plugin.js` (empty plugin classes)
  - `tests/bootstrap.php` (as MnMultiDelivery, namespaces `Mn\Recommendations\`, `Mn\Recommendations\Tests\`, `Mn\RecommendationsExample\`), `tests/Integration/IntegrationTestCase.php`, `tests/ci/seed.php` (boots the kernel, includes `tests/ci/seed/*.php`, prints `KEY=value`; base data: sales channel id, a customer), `tests/ci/check-admin-overrides.php` (copied from MnMultiDelivery), `tests/js/shopware-stub.mjs` (minimal `window.PluginManager`, `Plugin` base class, `CookieStorageHelper` and `HttpClient` stubs for the storefront JS tests of T7 and T8; frozen after T1)
  - `tests/Unit/Entity/**`, `tests/Integration/Foundation/**`
  - `tests/js/storefront-main.test.mjs`
- **Depends on:** none
- **Requirements:** R10, R12, R13, R19 (storage); R26 (translatable heading); prerequisite for all
- **Done when:**
  - `composer test` and `composer phpstan` pass, including unit tests checking every definition's fields and flags (setup heading translated, `ApiAware` for the admin).
  - In `tier-app`, the plugin installs and activates, and all 7 tables exist with the FKs from the data model.
  - Through the admin API: a setup with headings in English and German, a product assignment, a category assignment and a placement setting can be created, read with `product.mnRecommendationAssignments` and `category.mnRecommendationAssignments`, and deleted; deleting a product cascades.
  - Uninstall without keeping data drops the tables; with keeping data they stay.
  - The integration suite (`tests/Integration/Foundation`) passes against `tier-app`, and the CI workflow file passes `actionlint` (or a YAML lint).
  - The admin and storefront builds succeed with the stubs.
  - It's written down whether `CookieGroupCollectEvent` and the targeted admin blocks exist in 6.7.14 (resolved Q10), and `composer.json` is adjusted to match.

## T2: Core pipeline, registries, events, cache invalidation
- **Goal:** the public extension contract and `RecommendationService`. The service loads a setup, asks the type, enforces the hard filters and exclusions, loads sales channel products in the type's order, dispatches events and handles cache tags.
- **Owns files:**
  - `src/Core/**`: `RecommendationTypeInterface`, `RecommendationPlacementInterface`, `RecommendationRequest`, `Candidates`, `RecommendationResult`, `RecommendationService`, `TypeRegistry`, `PlacementRegistry`, `PlacementSettings`, `SetupLoader`, `ProductFilter`, `Event/RecommendationCriteriaEvent`, `Event/RecommendationsLoadedEvent`, `Cache/RecommendationCacheInvalidator` (invalidates `mn-recommendation-setup-<id>` on writes to setups, assignments and placement settings, and `mn-recommendation-placement-<placement>` on every placement-setting write, needed by R29)
  - `src/Resources/config/services/core.php`
  - `src/Controller/Admin/RegistryController.php`: `GET /api/_action/mn-recommendations/types` and `/placements` (name, label snippet, optional admin config component, `isShopperSpecific`, `requiresSourceProduct`)
  - `tests/Unit/Core/**`, `tests/Integration/Core/**`, `tests/ci/seed/core.php`
- **Depends on:** T1
- **Requirements:** R6, R10, R11, R12, R21, R22, R23, R24, R27
- **Done when:**
  - Unit tests with fake types prove:
    - candidate order is kept;
    - the list is cut to `maxProducts`;
    - the current and source products are never returned;
    - `excludeOutOfStock` and `excludeInCart` (cart products and their parents) work;
    - an unknown type or inactive setup returns an empty result;
    - a third-party type registered via `Tags::TYPE` is resolved and listed;
    - `RecommendationsLoadedEvent` can replace the result.
  - An integration test against `tier-app` with a fake type returning ids of an inactive product, a product invisible in the channel and a valid product returns only the valid one, priced for a customer group with special prices.
  - Writing a setup triggers invalidation of `mn-recommendation-setup-<id>`, and writing a placement setting for `autoRecentlyViewed` triggers `mn-recommendation-placement-autoRecentlyViewed` (unit tests with a mocked `CacheInvalidator`).
  - `PlacementSettings` returns "inactive" for a placement without a row (R29: off after install).
  - The admin endpoints return the registered types and placements (integration test).
  - PHPStan level 8 is clean.
  - Public classes carry the marker.

## T2b: Setup config validation on write (added during build)
- **Why:** `RecommendationTypeInterface::validateConfig()` is documented as "used by the admin API on write", but no task owned the caller (T2 reviewer finding, 2026-11-23). Added by the orchestrator.
- **Goal:** writes of `mn_recommendation_setup` with an invalid type or config are rejected through the Admin API and Sync API.
- **Owns files:**
  - `src/Core/Validation/SetupConfigValidator.php` (`PreWriteValidationEvent` subscriber, `@internal`)
  - `src/Resources/config/services/core.php` (register it; T2's file, T2 is done)
  - `tests/Unit/Core/Validation/**`, `tests/Integration/Core/SetupConfigValidationTest.php`
- **Depends on:** T2
- **Requirements:** R9, R12, R22
- **Done when:**
  - On insert or update of a setup with `type` or `config` in the payload, the stored type/config is loaded for partial updates, the type's `validateConfig()` is called, and returned error keys become a `WriteConstraintViolationException` with property path `/config`.
  - An unknown type is rejected on insert.
  - Unit test with `FakeType` returning error keys; integration test where an Admin API write with an invalid config fails and a valid one succeeds.
  - PHPStan level 8 clean.

## T3: Assignment inheritance resolver and effective-assignment API
- **Goal:** resolve a product's effective setups and their source (own, parent, category name, none) for a sales channel. Expose this to the admin.
- **Owns files:**
  - `src/Assignment/**`: `AssignmentResolver`, `EffectiveAssignment`, `AssignmentSource` interface, `DbalAssignmentSource`
  - `src/Resources/config/services/assignment.php`
  - `src/Controller/Admin/EffectiveAssignmentController.php` (`GET /api/_action/mn-recommendations/effective-assignment/{productId}?salesChannelId=`)
  - `tests/Unit/Assignment/**` (with a static `AssignmentSource` double), `tests/Integration/Assignment/**`, `tests/ci/seed/assignment.php`
- **Depends on:** T1
- **Requirements:** R8 (fallback source), R13, R14, R15
- **Done when:**
  - Unit tests cover the R13 and R14 acceptance cases:
    - S on "Shirts" applies to products in "Shirts" and "Shirts > Polo";
    - T on "Polo" wins for Polo products;
    - a product's own U replaces S completely;
    - a variant without its own setting uses the parent's;
    - no assignment gives source `none`.
  - The main category is the product's main category for the sales channel, falling back to Shopware's SEO category choice (resolved Q3). Variants: own assignment, then parent's (resolved Q4).
  - Resolution uses one query for the ancestor categories (asserted through the double's call count).
  - An integration test against seeded categories in `tier-app` returns the same results through the admin endpoint, including the category name for `source=category`.

## T4: Rule-based type
- **Goal:** the `ruleBased` type with its five rules, config v1 validation and multi-source handling (resolved Q8: per source in cart order, interleaved round-robin, deduplicated).
- **Owns files:**
  - `src/Type/RuleBased/**`: `RuleBasedType`, `RuleSet`, `Rule/SameCategoryRule`, `SameManufacturerRule`, `SharedPropertyRule`, `PriceRangeRule`, `SameTagRule`, `RuleConfig`
  - `src/Resources/config/services/rule-based.php`
  - `src/Core/ProductFilter.php` and `tests/Unit/Core/**` / `tests/Integration/Core/**` for it (added during build, T4 review round 1: exclude the whole variant family of current and source products centrally for all types; T2 is done)
  - `tests/Integration/Foundation/FoundationTest.php` (added during build, payload only: its `ruleBased` setup must use a config that `RuleBasedType::validateConfig()` accepts, since T2b validates Admin API writes)
  - `tests/Unit/Type/RuleBased/**`, `tests/Integration/Type/RuleBased/**`, `tests/ci/seed/rule-based.php`
- **Depends on:** T2
- **Requirements:** R9
- **Done when:**
  - Unit tests check that each rule builds the expected DAL filter on its own, and that rules combine with AND.
  - Price modes `±x%`, `cheaperOnly` and `moreExpensiveOnly` use the source product's calculated price.
  - Invalid config (unknown rule, missing property group, negative percentage) returns validation errors.
  - An integration test in `tier-app` with seeded products passes:
    - "same manufacturer + price ±20%" on a €100 product from manufacturer M returns only M products priced €80–120;
    - "shared property: colour" on a red product returns only red products;
    - each of the five rules passes individually and in combination.
  - Several source products interleave their results round-robin, deduplicated (resolved Q8).

## T5: Customers-also-bought type, co-purchase indexer
- **Goal:** precompute co-purchase pairs per sales channel (90 days, at least 3 shared orders) and recommend from them, filling up from the product's rule-based setup.
- **Owns files:**
  - `src/Type/AlsoBought/**`: `AlsoBoughtType`, `CoPurchaseSource` with `DbalCoPurchaseSource`, `CoPurchaseIndexer`, `CoPurchaseIndexTask` with handler, `Command/IndexCoPurchaseCommand` (`mn:recommendations:index-co-purchase`)
  - `src/Resources/config/services/also-bought.php`
  - `tests/Unit/Type/AlsoBought/**`, `tests/Integration/Type/AlsoBought/**`, `tests/ci/seed/also-bought.php`
- **Depends on:** T2, T3, T4
- **Requirements:** R7, R8, R28 (read cost)
- **Done when:**
  - Unit tests with a static `CoPurchaseSource` cover:
    - ranking by count;
    - summing over several sources;
    - the threshold of 3 (2 shared orders are not recommended);
    - the fallback filling the remaining slots from the first `ruleBased` setup of the source's effective assignment;
    - no fallback when there is no such setup (6 slots, 2 qualifying products: 2 shown).
  - An integration test seeds orders in `tier-app`: A with B in 5, with C in 4, with D in 2 orders; plus an order older than 90 days and one in another sales channel. After running the indexer, A's recommendation is B, C (no D, the old and foreign orders not counted).
  - Cancelled orders are excluded whatever their payment state; ordered variants count as their parent (resolved Q4, Q5). Daily rebuild is the default interval.
  - The rebuild swaps atomically per channel and invalidates the `mn-recommendation-co-purchase` tag.
  - The scheduled task is registered, and the command prints the pair count per channel.

## T6: Recently viewed: consent, storage, record/clear routes, login merge, type
- **Goal:** the server side of recently viewed. It covers:
  - the cookie consent entry and a server-side consent check;
  - the guest cookie and the customer table (20 entries, 30 days, deduplicated);
  - record and clear routes;
  - the merge on login;
  - the purge task;
  - the `recentlyViewed` type.
- **Owns files:**
  - `src/Type/RecentlyViewed/**`: `RecentlyViewedType`, `RecentlyViewedList` (pure list logic), `RecentlyViewedStore` with `DbalRecentlyViewedStore`, `GuestHistoryCookie`, `ConsentCookie`, `CookieGroupSubscriber`, `LoginMergeSubscriber`, `PurgeRecentlyViewedTask` with handler
  - `src/Controller/Storefront/RecentlyViewedController.php` (POST and DELETE `/mn-recommendations/recently-viewed`, `_httpCache=false`)
  - `src/Resources/config/services/recently-viewed.php`
  - `src/Resources/snippet/mn-recommendations-cookie.en-GB.json`, `src/Resources/snippet/mn-recommendations-cookie.de-DE.json`
  - `tests/Unit/Type/RecentlyViewed/**`, `tests/Integration/Type/RecentlyViewed/**`, `tests/ci/seed/recently-viewed.php`
- **Depends on:** T2
- **Requirements:** R1, R2, R3, R4, R5, R6
- **Done when:**
  - Unit tests on `RecentlyViewedList`:
    - views A, B, C give C, B, A;
    - 25 views keep the 20 newest;
    - an entry 31 days old is dropped;
    - a repeated view moves the product to the front without duplicates;
    - merging guest (X, Y) with customer (Y, Z) gives the view-time order, at most 20.
  - Unit tests on the controller and subscriber:
    - without the consent cookie nothing is written and the type returns nothing;
    - with consent, a guest gets the cookie and a customer gets table rows.
  - In `tier-app`:
    - the cookie consent dialog shows "Recently viewed products" in English and German in the comfort group;
    - a login with a guest cookie merges into the table and expires the cookie (integration test with `KernelBrowser`, or a manual check with notes);
    - DELETE clears the cookie and the rows (resolved Q6);
    - the purge task deletes rows older than 30 days.
  - The type excludes the current product. Offline products are filtered by the pipeline (an integration test deactivates B and B disappears).

## T7: Recently viewed storefront: recording JS, revoke, automatic block above the footer
- **Goal:**
  - the storefront plugin that records product views after consent (automatic on every product view, independent of any block) and clears the history when consent is revoked;
  - the automatic recently-viewed block (R29): placement `autoRecentlyViewed` (`allowedTypes = ['recentlyViewed']`, off after install), a `StorefrontRenderEvent` subscriber that decides per page, and the placeholder above the footer, loaded by T8's widget route.
- **Owns files:**
  - `src/Resources/app/storefront/src/mn-recently-viewed/**` (replaces the T1 stub)
  - `src/Placement/AutoRecentlyViewed/**`: `AutoRecentlyViewedPlacement`, `AutoRecentlyViewedSubscriber` (full page only, not XHR; excludes `frontend.checkout.confirm.page`, `frontend.checkout.finish.page` and `frontend.account.*`; requires an active `PlacementSettings` row with a setup; skips when request attribute `mn_recommendations.recently_viewed_element` is set; adds template variable `mnAutoRecentlyViewed` and cache tag `mn-recommendation-placement-autoRecentlyViewed`)
  - `src/Resources/config/services/auto-recently-viewed.php`
  - `src/Resources/views/storefront/base.html.twig` (`sw_extends`, the only owner of this file):
    - attaches `MnRecentlyViewed` with product id and route URLs in `base_body_script` (with `{{ parent() }}`);
    - in `base_esi_footer`, renders T8's `component/mn-recommendations/placeholder.html.twig` with `placement=autoRecentlyViewed`, the setup id and `data-mn-requires-cookie="mn-recently-viewed"` before `{{ parent() }}` when `mnAutoRecentlyViewed` is set.
  - `tests/js/recently-viewed.test.mjs` (uses the T1 stub `tests/js/shopware-stub.mjs` read-only)
  - `tests/Unit/Placement/AutoRecentlyViewed/**`, `tests/Integration/Placement/AutoRecentlyViewed/**`, `tests/ci/seed/auto-recently-viewed.php`
- **Depends on:** T6, T8 (placeholder template, widget route, suppression attribute)
- **Requirements:** R1, R2, R4, R29
- **Done when:**
  - `node --test tests/js/*.test.mjs` passes, covering:
    - no request without the `mn-recently-viewed` consent cookie;
    - a POST with the product id on a product page with consent;
    - no POST on other pages;
    - a DELETE when the cookie-configuration update reports the consent as revoked.
  - Unit tests on `AutoRecentlyViewedSubscriber`:
    - no row or an inactive row: nothing (off after install);
    - active with a setup: the variable and the cache tag are added on home, category, product, cart, landing and search routes;
    - confirm, finish and any `frontend.account.*` route: nothing;
    - XHR and widget requests: nothing;
    - request attribute set by a recently-viewed CMS element: nothing.
  - Integration test (R29 acceptance), with the automatic block on in S1 and off in S2:
    - rendered pages in S1 (home, category, product, cart, landing page, search) contain the placeholder above the footer, and the same pages in S2 don't;
    - the confirm, finish and account pages in S1 never contain it;
    - a product page whose layout has a recently-viewed `mn-recommendations` element contains only the element's placeholder, not the automatic one;
    - the widget request for the placeholder returns 204 without the consent cookie or without viewed products.
  - In `tier-app` with the storefront built:
    - as a guest with consent, viewing A, B, C, D sets the cookie, and the automatic block (switched on in the admin) shows C, B, A on D's page and the other pages;
    - as a guest without consent, no cookie is written, the block sends no widget request and nothing is shown;
    - after accepting consent and viewing a product, recording starts with that product (R2 acceptance);
    - a logged-in customer's views appear in the table, and logging in on a second browser shows the same list in the block;
    - switching the block off in the admin removes it from already cached pages (cache tag invalidation).

## T8: Storefront rendering: component, CMS element resolver, widget route and JS
- **Goal:** the shared recommendations component (heading, product slider, product boxes, data attributes, nothing when empty). Also the CMS element resolver for `mn-recommendations` (direct or placeholder; source mode `fixed`/`assigned` per resolved Q1; nothing on source-less pages per resolved Q2), the uncached widget route and the JS loader.
- **Owns files:**
  - `src/Cms/**` (`RecommendationsCmsElementResolver`)
  - `src/Controller/Storefront/WidgetController.php` (`GET /widgets/mn-recommendations`, XHR, `_httpCache=false`, 204 when empty)
  - `src/Resources/config/services/storefront.php`
  - `src/Resources/views/storefront/block/cms-block-mn-recommendations.html.twig` (added during build: storefront template for T12's block, slot `recommendations`; without it the block renders nothing)
  - `src/Resources/views/storefront/component/mn-recommendations/**` (`recommendations.html.twig`, `placeholder.html.twig`, which T7 includes with `placement`, `setupId` and an optional `requiresCookie`), `src/Resources/views/storefront/element/cms-element-mn-recommendations.html.twig`
  - `src/Resources/app/storefront/src/mn-recommendation-widget/**` (replaces the T1 stub)
  - `src/Resources/snippet/mn-recommendations.en-GB.json`, `src/Resources/snippet/mn-recommendations.de-DE.json`
  - `tests/Unit/Cms/**`, `tests/Integration/Storefront/**`, `tests/js/widget.test.mjs`, `tests/ci/seed/storefront.php`
- **Depends on:** T2, T3
- **Requirements:** R16, R20, R21, R24 (data attributes), R26 (translated heading), R28 (async only where needed), R29 (contract for T7)
- **Done when:**
  - Unit tests on the resolver:
    - a product page passes the current product as source;
    - a shopper-specific type or `excludeInCart` produces a placeholder, otherwise a direct result;
    - the `assigned` mode renders the effective setups;
    - an empty result renders nothing;
    - on a listing or landing page, `alsoBought` and `ruleBased` render nothing, `recentlyViewed` renders a placeholder;
    - rendering a `recentlyViewed` setup sets the request attribute `mn_recommendations.recently_viewed_element`.
  - An integration test: the widget route returns 204 for an empty result and HTML with `data-mn-recommendation-setup` for a result, and responses carry no-cache headers.
  - JS test: the loader replaces the placeholder, re-initialises plugins and removes the placeholder on 204; a placeholder with `data-mn-requires-cookie` sends no request and removes itself while that cookie is missing.
  - The widget route accepts `placement=autoRecentlyViewed` and reads the setup from `PlacementSettings` for that placement (it doesn't trust a client-sent setup id for placements).
  - In `tier-app`:
    - one element with setup S on a product page layout, a category layout and a landing page shows S's products on all three (R16);
    - the English and German storefronts show their own heading (R26);
    - add to cart from a recommendation opens the off-canvas cart like the listing (R21);
    - an empty result leaves no heading, box or spacing (R20);
    - after changing S's rules in the admin, the cached product page shows the new result (cache tag invalidation).

## T9: Cart, off-canvas and checkout placements
- **Goal:** the built-in placements `cart`, `offcanvasCart` and `checkout`, driven by the placement settings per sales channel and using the page's cart as source and exclusion.
- **Owns files:**
  - `src/Placement/Cart/**`: `CartPlacement`, `OffcanvasCartPlacement`, `CheckoutPlacement`, `PlacementPageSubscriber` (`src/Placement/AutoRecentlyViewed/**` belongs to T7)
  - `src/Resources/config/services/placements.php`
  - `src/Resources/views/storefront/page/checkout/cart/index.html.twig`, `src/Resources/views/storefront/component/checkout/offcanvas-cart.html.twig`, `src/Resources/views/storefront/page/checkout/confirm/index.html.twig` (new content via existing blocks with `{{ parent() }}`; never replace a block, because MnMultiDelivery extends the same templates)
  - `tests/Unit/Placement/Cart/**`, `tests/Integration/Placement/Cart/**`, `tests/ci/seed/placements.php`
- **Depends on:** T2, T8
- **Requirements:** R10, R17, R18, R19, R20, R23 (through `recommendForPlacement`)
- **Done when:**
  - Unit tests on the subscriber:
    - the active placement adds the page extension `mnRecommendations` with the cart's products as sources and exclusions;
    - an inactive placement or a missing row adds nothing;
    - an empty result adds nothing.
  - An integration test: active in S1, inactive in S2. The cart page in S1 shows recommendations and the one in S2 shows none.
  - In `tier-app`:
    - with an `alsoBought` cart setup and A and B in the cart, the cart page and the off-canvas cart show recommendations without A and B;
    - the confirm page shows them when `checkout` is active and none when it is inactive;
    - with MnMultiDelivery installed, its cart hint and planner still render.

## T10: Admin: setups module and placements tab
- **Goal:** the merchandiser creates, edits and deletes named setups, and assigns a setup and the active state per placement and sales channel.
  - A setup has: type (from the registry endpoint, including third-party types), type config (the `ruleBased` config component; third-party component by naming convention), exclusions, max products and a translated heading.
- **Owns files:**
  - `src/Resources/app/administration/src/module/mn-recommendations/**`: module registration with ACL privileges, `page/mn-recommendations-list`, `page/mn-recommendations-detail`, `component/mn-recommendations-type-config-ruleBased`, `component/mn-recommendations-placements` (the setup select only offers the placement's `allowedTypes`), `snippet/en-GB.json` (including placement labels for `cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed`), `snippet/de-DE.json`. Replaces the T1 stub `module/mn-recommendations/index.js`.
- **Depends on:** T1, T2
- **Requirements:** R12, R19, R22 (admin side), R26, R29 (switch and setup per sales channel)
- **Done when:**
  - The administration build succeeds.
  - In `tier-app`:
    - the merchandiser creates "Similar shirts" (`ruleBased`, same manufacturer + price ±20 %, exclude out of stock, max 6, heading in English and German);
    - the merchandiser edits and deletes setups;
    - the placements tab shows `cart`, `offcanvasCart`, `checkout` and `autoRecentlyViewed` ("Recently viewed above the footer") for every sales channel with setup select and active switch, and saving persists one row per placement and channel;
    - `autoRecentlyViewed` is off for every sales channel after installation, and its setup select lists only `recentlyViewed` setups;
    - a type registered by another plugin appears in the type select (checked once T13 exists, or with a temporary tagged service in the shop);
    - all texts are translated in an English and a German admin;
    - a user without the privileges can't see the module.

## T11: Admin: product and category assignment cards
- **Goal:** the merchandiser assigns setups to categories and products. The product shows which setting applies and where it comes from.
- **Owns files:**
  - `src/Resources/app/administration/src/extension/**`: `index.js` (replaces the T1 stub), `sw-product-detail-cross-selling/*` (card with assignment multi-select and the "Applies:" line), `sw-category-detail-products/*` (assignment card), `snippet/en-GB.json`, `snippet/de-DE.json`, `component/mn-recommendations-assignment-card/*`
  - `tests/ci/admin-overrides.json` (the overridden components, blocks and members)
- **Depends on:** T1, T3
- **Requirements:** R13, R15, R26
- **Done when:**
  - The administration build succeeds.
  - `php tests/ci/check-admin-overrides.php <shop>/vendor/shopware/administration/Resources/app/administration/src` reports 0 problems in `tier-app`.
  - In `tier-app`:
    - assigning S to "Shirts" shows "from category Shirts" on a product in "Shirts > Polo";
    - giving the product its own setup shows "own setting";
    - a product without any shows "none" (R15 acceptance);
    - the settings are saved with the product or category save button;
    - texts are in English and German.

## T12: Admin: Shopping Experiences element and block
- **Goal:** the CMS element `mn-recommendations` (component, config and preview) and the block `mn-recommendations` in the Commerce category.
  - Config: `setupId`, `source` (`fixed`/`assigned`), `boxLayout`, `displayMode`, `elMinWidth`.
  - The config shows a hint when the chosen type needs a source product and the layout isn't a product page (resolved Q2: such types show nothing on listing and landing pages).
- **Owns files:**
  - `src/Resources/app/administration/src/cms/**`: `index.js` (replaces the T1 stub), `elements/mn-recommendations/{index.js, component/*, config/*, preview/*}`, `blocks/mn-recommendations/{index.js, component/*, preview/*}`, `snippet/en-GB.json`, `snippet/de-DE.json`
- **Depends on:** T1. The slot config keys must match T8; they're fixed in `architecture.md` "Placements".
- **Requirements:** R16, R26
- **Done when:**
  - The administration build succeeds.
  - In `tier-app`:
    - the block can be added to product, listing and landing page layouts;
    - the element config lists the setups and stores the keys above in the slot config;
    - the preview renders;
    - texts are in English and German.
  - With T8 merged: the stored config renders in the storefront (shared check with T8).

## T13: Example plugin, public contract docs, README
- **Goal:** an example extension that adds a recommendation type (for example "new arrivals in the same category") and a placement (for example on the checkout finish page) using only the public contract. Also the documentation of the contract and its versioning promise.
- **Owns files:**
  - `examples/MnRecommendationsExample/**` (`composer.json` requiring `mn/recommendations ^0.1 || ^1.0`, plugin class, type, placement, page subscriber, Twig template, `services.php`, snippets in English and German, admin snippet for the type label, README)
  - `tests/Unit/Example/ExamplePluginTest.php`
  - `docs/compatibility.md` (public API list from `architecture.md`, semver rules, best-effort note as in MnMultiDelivery ADR-0011, "Known dependencies on Shopware internals" table, including `base.html.twig` block `base_esi_footer`, `StorefrontRenderEvent` and the excluded route names for the automatic block)
  - `docs/extending.md` (types, placements including `autoRecentlyViewed`, events, Twig blocks, `ruleBased` config v1 schema, cache rules for shopper-specific types)
  - `README.md` (features, requirements, installation from the release zip, configuration, extending, development; no mention of the live shop). The configuration section explains: where recommendations appear (CMS element, cart, checkout, automatic recently-viewed block, R16, R29); that assigned setups show only through the element in `assigned` mode; and that a product shows no recommendations when it gets a layout without the element (resolved Q9, no per-product opt-out). It also documents the optional MnSalesChannelScope rule for placement settings (resolved Q7)., `CHANGELOG.md` (takes over the T1 stub)
  - `phpstan.neon.dist` and `tests/bootstrap.php` (add the example path and namespace; taken over from T1)
  - `.github/workflows/tests.yml` (install the example plugin in the integration job; taken over from T1)
- **Added during build (orchestrator, from review follow-ups in learnings-log.md):** `CLAUDE.md` (no owner so far), `.shopware-extension.yml` (release zip excludes: specs/, knowledge/, docs/system, tests/, examples/ as appropriate), a storefront SCSS file (e.g. `src/Resources/app/storefront/src/scss/base.scss`) taking over the inline `:has` styles from `src/Resources/views/storefront/block/cms-block-mn-recommendations.html.twig` (T8) and `src/Resources/views/storefront/base.html.twig` (T7) — both templates granted for that change only. Review round 1 also grants `src/Core/RecommendationPlacementInterface.php` (docblock of `supportsSalesChannelSwitch()` only).
- **Depends on:** T2, T7, T8, T9, T10
- **Requirements:** R16 (documentation of where recommendations appear, no per-product opt-out), R22, R23, R25
- **Done when:**
  - `ExamplePluginTest` covers the example type's candidates and the example placement's subscriber.
  - PHPStan covers the example.
  - In `tier-app` with both plugins active:
    - the example type is selectable in the setup admin, and its products show in the CMS element and the cart placement (R22);
    - the example placement is listed in the placements tab, can get a setup, and shows its products on its page (R23).
  - A grep proves the example imports only classes listed as public in `docs/compatibility.md`.
  - The docs name every public class, tag, event, type and placement name, entity, Twig block and snippet namespace.
  - `grep -ri <live-shop-name> README.md docs examples` finds nothing.

## T14: Cross-cutting acceptance, multi-channel and iteration-2 regression tests
- **Goal:** tests that span types and placements:
  - R11 and R6 hold for every type and placement;
  - R27 holds across two channels with different language and currency;
  - R21 customer-group prices hold;
  - the R24 regression fixture is in place;
  - the plugin coexists with MnMultiDelivery and MnSalesChannelScope.
- **Owns files:**
  - `tests/Integration/CrossCutting/**`, `tests/Integration/Regression/**`, `tests/Integration/Regression/fixtures/first-release-setups.json`, `tests/ci/seed/cross-cutting.php`
- **Added during build (orchestrator, from review follow-ups in learnings-log.md):** `src/Controller/Admin/EffectiveAssignmentController.php` and `src/Assignment/DbalAssignmentSource.php` (lowercase before validate; own/parent result when no sales channel is found); `tests/Integration/Placement/Cart/CartPlacementStorefrontTest.php` (tearDown try/finally); `tests/Integration/Placement/AutoRecentlyViewed/AutoRecentlyViewedPageTest.php` (comment at :220); `tests/ci/seed/auto-recently-viewed.php` (header note on S2); `tests/Integration/Core/RegistryEndpointTest.php` (assert named members); `tests/Unit/Core/Validation/**` and `tests/Integration/Core/SetupConfigValidationTest.php` (missing cases); `tests/Integration/Type/RecentlyViewed/RecentlyViewedStorefrontTest.php` (order dependence); `tests/js/admin-helpers.test.mjs` (adopt T10's helper tests).
- **Depends on:** T4, T5, T6, T7, T9
- **Requirements:** R6, R11, R21, R24, R27, R29 (in the matrix and the coexistence check)
- **Done when:**
  - A data-provider test over {`recentlyViewed`, `alsoBought`, `ruleBased`} × {CMS element, `cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed` (recently viewed only)} proves the current product, inactive products and products invisible in the channel are never returned.
  - A setup shown in two channels returns names in each channel's language and prices in each channel's currency, and only products visible there.
  - A customer group with special prices gets those prices on recommended products.
  - The regression test stores the release-1 results, registers an extra dummy type through the tag, and asserts identical results.
  - A manual check in `tier-app` with MnMultiDelivery and MnSalesChannelScope active shows cart, checkout and admin working, and the automatic block renders above the footer next to MnMultiDelivery's cart hint; notes go into the task log.
  - The suite passes in `tier-app`.

## T15: Performance harness and measurement
- **Goal:** prove R28 on 10,000 products and 50,000 orders, including the automatic recently-viewed block (R29) that appears on most pages, and record the results.
- **Owns files:**
  - `tests/perf/seed-catalogue.php` (idempotent, tagged data, removable), `tests/perf/measure.php` (N requests per page with and without one placement, HTTP cache bypassed, median server time from `Server-Timing` or response time), `tests/perf/README.md`
  - `docs/performance.md`
- **Depends on:** T5, T6, T7, T8, T9
- **Requirements:** R28, R29
- **Done when:**
  - In `tier-app`, the seed creates at least 10,000 products and 50,000 orders, and the co-purchase indexer has run; its duration is recorded.
  - Median server-time differences are recorded in `docs/performance.md` for: product page (`ruleBased` and `alsoBought` element, direct), product page widget request (`recentlyViewed`), cart page, off-canvas cart and confirm page; and, with the automatic block on, a category page and a product page (page render with the subscriber, plus the widget request with 20 viewed products). Each is at most 100 ms. Also recorded: the widget request count for a shopper without consent is 0.
  - If a budget is exceeded, the task records the profile (queries, timings) and adds a follow-up task to this file's table, without editing files owned by other tasks.
  - The test data can be removed with one command.

## T15b: Cart-path performance: price-rule scope and batched assignment resolution (added during build)
- **Why:** T15 measured R28 misses on the cart, off-canvas cart and confirm page with 10 products (`docs/performance.md`, APP_ENV=prod): `ruleBased` with a `priceRange` rule +476 to +486 ms; `alsoBought` with its fallback for all 10 sources +504 ms. Causes, from the profile:
  1. Each per-source candidate search filters on `cheapestPrice`. The DAL expands that to a COALESCE over the context's rule ids (`CheapestPriceAccessorBuilder` keeps the first `dal.max_rule_prices` = 100). A logged-in customer with a filled cart matched more than 100 rules, so each search cost about 45 ms instead of 4 ms.
  2. The `alsoBought` fallback calls `AssignmentResolver::resolve()` once per source, about 14 queries each (`CategoryBreadcrumbBuilder` loads the product and its main categories twice).
  An experiment in the test shop (not committed) ran the candidate search with only the rule ids of area `product`. That brought the `ruleBased` cases to +79 to +80 ms; the fallback case stayed at +131 ms.
- **Goal:** every case of `tests/perf/measure.php pages` is at most +100 ms in APP_ENV=prod on the T15 data, without changing which products are recommended.
- **Owns files:**
  - `src/Type/RuleBased/RuleBasedType.php` (T4, done) and a new `@internal` helper in `src/Type/RuleBased/` (e.g. `PriceRuleIds`, implements `ResetInterface`), registered in `src/Resources/config/services/rule-based.php` (T4, done). Rules:
    - **Price rule ids:** `SELECT DISTINCT rule_id FROM product_price` (or the rules whose `areas` contain `product`), loaded once and memoized per request (reset through `ResetInterface`).
    - **Narrowing, exactly:** `array_values(array_intersect(array_slice($ruleIds, 0, %shopware.dal.max_rule_prices%), $priceRuleIds))`, where `$ruleIds` is `$context->getContext()->getRuleIds()`. Keep the context's order and the 100-rule cut-off: core uses only the first `max_rule_prices` ids, and a price rule behind that cut-off must stay ignored, as in the listing.
    - **Scope:** only around the candidate `searchIds()` call in `RuleBasedType::search()`. Set the ids with `$context->getContext()->setRuleIds()` and restore the original ids in `finally`. `SourceProductLoader` stays unchanged (the source's price as the shopper sees it).
    - **Locked rules:** `Context::setRuleIds()` throws `FrameworkException::contextRulesLocked()` after `lockRules()`. Catch it and run the search un-narrowed.
    - **Docblock:** event listeners and subscribers running during that search (criteria/search events) see the reduced rule ids.
  - `src/Assignment/**` (T3, done): `AssignmentResolver::resolveMany(array $productIds, SalesChannelContext): array<string, EffectiveAssignment>`, **`@internal`** (not public API; no `docs/compatibility.md`, `docs/extending.md` or `CHANGELOG.md` API entry). It batches:
    - product assignments in one query;
    - category paths in one product search, plus one query for the main/SEO categories of all products;
    - category assignments in one query.
    Results equal `resolve()` per id and share its memo. Where the batched category lookup can't decide (e.g. a product only in a product stream's category), fall back to the core `CategoryBreadcrumbBuilder::getProductSeoCategory()` call for that product.
  - `src/Type/AlsoBought/AlsoBoughtType.php` (T5, done): `fillFromRuleBased()` uses `resolveMany()` and `SetupLoader::loadMany()` once for all sources.
  - `docs/performance.md` (T15's file): updated results.
  - tests: `tests/Unit/Assignment/**`, `tests/Unit/Type/RuleBased/**`, `tests/Unit/Type/AlsoBought/**`, `tests/Integration/Assignment/**`, `tests/Integration/Type/RuleBased/**`.
- **Depends on:** T15
- **Requirements:** R28 (keeps R8, R9, R13, R14 behaviour)
- **Done when:**
  - **priceRange integration test** (`tests/Integration/Type/RuleBased/**`), compared with and without the narrowing (the same expected ids both ways):
    - a context with many non-price rules and the price rule not first;
    - a candidate that is inside the range only through its advanced price (customer-group rule), and the reverse: outside only through its advanced price;
    - a locked-rules context (search un-narrowed, same result);
    - the context's rule ids are unchanged after the search, also when it throws.
  - **resolveMany() parity** (`tests/Integration/Assignment/**`): equal to `resolve()` for own, parent, category and no assignment. The category it picks equals `CategoryBreadcrumbBuilder::getProductSeoCategory()` for:
    - a product with a main category for the sales channel;
    - several categories and no main category;
    - a hidden category;
    - a category outside the sales channel's navigation tree;
    - a stream-only product (the fallback to the core call);
    - an inheriting variant (no own categories).
  - **Measurement:** on the T15 data in APP_ENV=prod (`tests/perf/seed-catalogue.php seed`, `tests/perf/measure.php pages --n=10 --rounds=3`):
    - `cart-ruleBased`, `offcanvas-ruleBased`, `confirm-ruleBased` and `cart-alsoBought-fallback` are at most +100 ms;
    - no other case is more than 10 ms worse than in T15;
    - `docs/performance.md` shows the new numbers.
  - **If `cart-alsoBought-fallback` is still above +100 ms after `resolveMany()`:** record the profile in `docs/performance.md` and name the next step as a follow-up row in this table. Candidates: skip the category lookup for sources whose own or parent assignment already decides; cap the fallback sources (e.g. the first 3 cart products — changes R8 behaviour, needs a user decision first) while `alsoBought` itself keeps `MAX_SOURCES`.
  - **Cleanup and checks:** the test data is removed afterwards (`tests/perf/seed-catalogue.php remove`); PHPStan level 8 clean.
