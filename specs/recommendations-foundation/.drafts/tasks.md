# Tasks: Recommendations foundation

Paths are relative to the plugin root (`MnRecommendations/`). Every PHP file has `declare(strict_types=1);`. Services use constructor injection with `private readonly`.

Mark classes `Public API: stable within a major version` only if `architecture.md` "APIs and interfaces" lists them. Mark everything else `@internal`.

Verification shop: the dockware container `tier-app` (Shopware 6.7.16). Copy the plugin to `/var/www/html/custom/plugins/MnRecommendations`, then run `bin/console plugin:refresh && bin/console plugin:install --activate MnRecommendations && bin/console cache:clear`. Build assets with the shop's `bin/build-storefront.sh` and `bin/build-administration.sh`. README and docs never mention the live shop.

The PHPUnit and PHPStan commands and the `tests/bootstrap.php` resolution work like in MnMultiDelivery (`SHOPWARE_DIR=/var/www/html`).

**File ownership.** After T1, every task registers its services only in its own `src/Resources/config/services/<area>.php`. Each task also uses only its own storefront snippet file pair, its own seed file `tests/ci/seed/<area>.php`, and its own controller files under `src/Controller/`. `services.php` imports `services/*.php`, `routes.php` imports `src/Controller`, and `tests/ci/seed.php` includes `tests/ci/seed/*.php`, so nobody else edits these three hotspots. T1 creates stub files for the JS entry points that later tasks own; ownership of each stub moves to the task named in it.

**Before T8 and T12 start:** resolve Open questions Q1 and Q2 in `architecture.md`. Q3–Q5 should be answered before T3 and T5 are merged; their proposed defaults are used otherwise.

| ID | Title | Depends on | Requirements | Status |
|---|---|---|---|---|
| T1 | Foundation: plugin skeleton, entities, migration, wiring, CI | none | R10, R12, R13, R19, R26 (data); enables all | todo |
| T2 | Core pipeline, registries, events, cache invalidation | T1 | R6, R10, R11, R12, R21, R22, R23, R24, R27 | todo |
| T3 | Assignment inheritance resolver and effective-assignment API | T1 | R8, R13, R14, R15 | todo |
| T4 | Rule-based type | T2 | R9 | todo |
| T5 | Customers-also-bought type, co-purchase indexer | T2, T3, T4 | R7, R8, R28 | todo |
| T6 | Recently viewed: consent, storage, record/clear routes, login merge, type | T2 | R1, R2, R3, R4, R5, R6 | todo |
| T7 | Recently viewed storefront JS (record, revoke) | T6 | R1, R2, R4 | todo |
| T8 | Storefront rendering: component, CMS element resolver, widget route and JS | T2, T3 (and Q1, Q2) | R16, R20, R21, R24, R26, R28 | todo |
| T9 | Cart, off-canvas and checkout placements | T2, T8 | R10, R17, R18, R19, R20, R23 | todo |
| T10 | Admin: setups module and placements tab | T1, T2 | R12, R19, R22, R26 | todo |
| T11 | Admin: product and category assignment cards | T1, T3 | R13, R15, R26 | todo |
| T12 | Admin: Shopping Experiences element and block | T1 (and Q1, Q2) | R16, R26 | todo |
| T13 | Example plugin, public contract docs, README | T2, T8, T9, T10 | R22, R23, R25 | todo |
| T14 | Cross-cutting acceptance, multi-channel and iteration-2 regression tests | T4, T5, T6, T9 | R6, R11, R21, R24, R27 | todo |
| T15 | Performance harness and measurement | T5, T6, T8, T9 | R28 | todo |

Parallel waves:
1. T1
2. T2 ‖ T3 ‖ T12
3. T4 ‖ T6 ‖ T8 ‖ T10 ‖ T11
4. T5 ‖ T7 ‖ T9
5. T13 ‖ T14 ‖ T15

No two tasks in the same wave own the same file.

## T1: Foundation: plugin skeleton, entities, migration, wiring, CI
- **Goal:** an installable, empty plugin with all tables, DAL entities and associations, the per-area wiring importers, the test and CI infrastructure and the JS entry stubs. Later tasks then only add files.
- **Owns files:**
  - `composer.json`: `mn/recommendations`, type `shopware-platform-plugin`, `shopware/core`, `shopware/storefront` and `shopware/administration` `~6.7.14` (see Q10), labels and descriptions in English and German, scripts `test`, `test:integration`, `phpstan`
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
- **Depends on:** none
- **Requirements:** R10, R12, R13, R19 (storage); R26 (translatable heading); prerequisite for all
- **Done when:**
  - `composer test` and `composer phpstan` pass, including unit tests checking every definition's fields and flags (setup heading translated, `ApiAware` for the admin).
  - In `tier-app`, the plugin installs and activates, and all 7 tables exist with the FKs from the data model.
  - Through the admin API: a setup with headings in English and German, a product assignment, a category assignment and a placement setting can be created, read with `product.mnRecommendationAssignments` and `category.mnRecommendationAssignments`, and deleted; deleting a product cascades.
  - Uninstall without keeping data drops the tables; with keeping data they stay.
  - The integration suite (`tests/Integration/Foundation`) passes against `tier-app`, and the CI workflow file passes `actionlint` (or a YAML lint).
  - The admin and storefront builds succeed with the stubs.
  - It's written down whether `CookieGroupCollectEvent` and the targeted admin blocks exist in 6.7.14 (Q10), and `composer.json` is adjusted to match.

## T2: Core pipeline, registries, events, cache invalidation
- **Goal:** the public extension contract and `RecommendationService`. The service loads a setup, asks the type, enforces the hard filters and exclusions, loads sales channel products in the type's order, dispatches events and handles cache tags.
- **Owns files:**
  - `src/Core/**`: `RecommendationTypeInterface`, `RecommendationPlacementInterface`, `RecommendationRequest`, `Candidates`, `RecommendationResult`, `RecommendationService`, `TypeRegistry`, `PlacementRegistry`, `PlacementSettings`, `SetupLoader`, `ProductFilter`, `Event/RecommendationCriteriaEvent`, `Event/RecommendationsLoadedEvent`, `Cache/RecommendationCacheInvalidator` (invalidates on writes to setups, assignments and placement settings)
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
  - Writing a setup triggers invalidation of `mn-recommendation-setup-<id>` (unit test with a mocked `CacheInvalidator`).
  - The admin endpoints return the registered types and placements (integration test).
  - PHPStan level 8 is clean.
  - Public classes carry the marker.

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
  - The main-category choice follows Q3 (proposed default, if unanswered).
  - Resolution uses one query for the ancestor categories (asserted through the double's call count).
  - An integration test against seeded categories in `tier-app` returns the same results through the admin endpoint, including the category name for `source=category`.

## T4: Rule-based type
- **Goal:** the `ruleBased` type with its five rules, config v1 validation and multi-source handling (Q8).
- **Owns files:**
  - `src/Type/RuleBased/**`: `RuleBasedType`, `RuleSet`, `Rule/SameCategoryRule`, `SameManufacturerRule`, `SharedPropertyRule`, `PriceRangeRule`, `SameTagRule`, `RuleConfig`
  - `src/Resources/config/services/rule-based.php`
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
  - Several source products interleave their results as in Q8.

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
  - Cancelled orders are excluded (Q5).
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
    - DELETE clears the cookie and the rows;
    - the purge task deletes rows older than 30 days.
  - The type excludes the current product. Offline products are filtered by the pipeline (an integration test deactivates B and B disappears).

## T7: Recently viewed storefront JS (record, revoke)
- **Goal:** the storefront plugin that records product views after consent and clears the history when consent is revoked.
- **Owns files:**
  - `src/Resources/app/storefront/src/mn-recently-viewed/**` (replaces the T1 stub)
  - `src/Resources/views/storefront/base.html.twig` (`sw_extends`; attaches the plugin with product id and route URLs in `base_body_script`, or another non-conflicting block using `{{ parent() }}`)
  - `tests/js/recently-viewed.test.mjs` (uses the T1 stub `tests/js/shopware-stub.mjs` read-only)
- **Depends on:** T6
- **Requirements:** R1, R2, R4
- **Done when:**
  - `node --test tests/js/*.test.mjs` passes, covering:
    - no request without the `mn-recently-viewed` consent cookie;
    - a POST with the product id on a product page with consent;
    - no POST on other pages;
    - a DELETE when the cookie-configuration update reports the consent as revoked.
  - In `tier-app` with the storefront built:
    - as a guest with consent, viewing A, B, C, D sets the cookie;
    - as a guest without consent, no cookie is written;
    - after accepting consent and viewing a product, recording starts with that product (R2 acceptance);
    - a logged-in customer's views appear in the table, and logging in on a second browser shows the same list once T8's widget is available (or the table contents are checked directly).

## T8: Storefront rendering: component, CMS element resolver, widget route and JS
- **Goal:** the shared recommendations component (heading, product slider, product boxes, data attributes, nothing when empty). Also the CMS element resolver for `mn-recommendations` (direct or placeholder, source mode per Q1 and Q2), the uncached widget route and the JS loader.
- **Owns files:**
  - `src/Cms/**` (`RecommendationsCmsElementResolver`)
  - `src/Controller/Storefront/WidgetController.php` (`GET /widgets/mn-recommendations`, XHR, `_httpCache=false`, 204 when empty)
  - `src/Resources/config/services/storefront.php`
  - `src/Resources/views/storefront/component/mn-recommendations/**` (`recommendations.html.twig`, `placeholder.html.twig`), `src/Resources/views/storefront/element/cms-element-mn-recommendations.html.twig`
  - `src/Resources/app/storefront/src/mn-recommendation-widget/**` (replaces the T1 stub)
  - `src/Resources/snippet/mn-recommendations.en-GB.json`, `src/Resources/snippet/mn-recommendations.de-DE.json`
  - `tests/Unit/Cms/**`, `tests/Integration/Storefront/**`, `tests/js/widget.test.mjs`, `tests/ci/seed/storefront.php`
- **Depends on:** T2, T3; Q1 and Q2 resolved
- **Requirements:** R16, R20, R21, R24 (data attributes), R26 (translated heading), R28 (async only where needed)
- **Done when:**
  - Unit tests on the resolver:
    - a product page passes the current product as source;
    - a shopper-specific type or `excludeInCart` produces a placeholder, otherwise a direct result;
    - the `assigned` mode renders the effective setups;
    - an empty result renders nothing.
  - An integration test: the widget route returns 204 for an empty result and HTML with `data-mn-recommendation-setup` for a result, and responses carry no-cache headers.
  - JS test: the loader replaces the placeholder, re-initialises plugins and removes the placeholder on 204.
  - In `tier-app`:
    - one element with setup S on a product page layout, a category layout and a landing page shows S's products on all three (R16);
    - the English and German storefronts show their own heading (R26);
    - add to cart from a recommendation opens the off-canvas cart like the listing (R21);
    - an empty result leaves no heading, box or spacing (R20);
    - after changing S's rules in the admin, the cached product page shows the new result (cache tag invalidation).

## T9: Cart, off-canvas and checkout placements
- **Goal:** the built-in placements `cart`, `offcanvasCart` and `checkout`, driven by the placement settings per sales channel and using the page's cart as source and exclusion.
- **Owns files:**
  - `src/Placement/**`: `CartPlacement`, `OffcanvasCartPlacement`, `CheckoutPlacement`, `PlacementPageSubscriber`
  - `src/Resources/config/services/placements.php`
  - `src/Resources/views/storefront/page/checkout/cart/index.html.twig`, `src/Resources/views/storefront/component/checkout/offcanvas-cart.html.twig`, `src/Resources/views/storefront/page/checkout/confirm/index.html.twig` (new content via existing blocks with `{{ parent() }}`; never replace a block, because MnMultiDelivery extends the same templates)
  - `tests/Unit/Placement/**`, `tests/Integration/Placement/**`, `tests/ci/seed/placements.php`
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
  - `src/Resources/app/administration/src/module/mn-recommendations/**`: module registration with ACL privileges, `page/mn-recommendations-list`, `page/mn-recommendations-detail`, `component/mn-recommendations-type-config-ruleBased`, `component/mn-recommendations-placements`, `snippet/en-GB.json`, `snippet/de-DE.json`. Replaces the T1 stub `module/mn-recommendations/index.js`.
- **Depends on:** T1, T2
- **Requirements:** R12, R19, R22 (admin side), R26
- **Done when:**
  - The administration build succeeds.
  - In `tier-app`:
    - the merchandiser creates "Similar shirts" (`ruleBased`, same manufacturer + price ±20 %, exclude out of stock, max 6, heading in English and German);
    - the merchandiser edits and deletes setups;
    - the placements tab shows `cart`, `offcanvasCart` and `checkout` for every sales channel with setup select and active switch, and saving persists one row per placement and channel;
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
  - The config shows a hint when the chosen type needs a source product and the layout isn't a product page (Q2).
- **Owns files:**
  - `src/Resources/app/administration/src/cms/**`: `index.js` (replaces the T1 stub), `elements/mn-recommendations/{index.js, component/*, config/*, preview/*}`, `blocks/mn-recommendations/{index.js, component/*, preview/*}`, `snippet/en-GB.json`, `snippet/de-DE.json`
- **Depends on:** T1; Q1 and Q2 resolved. The slot config keys must match T8; they're fixed in `architecture.md` "Placements".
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
  - `docs/compatibility.md` (public API list from `architecture.md`, semver rules, best-effort note as in MnMultiDelivery ADR-0011, "Known dependencies on Shopware internals" table)
  - `docs/extending.md` (types, placements, events, Twig blocks, `ruleBased` config v1 schema, cache rules for shopper-specific types)
  - `README.md` (features, requirements, installation from the release zip, configuration, extending, development; no mention of the live shop), `CHANGELOG.md` (takes over the T1 stub)
  - `phpstan.neon.dist` and `tests/bootstrap.php` (add the example path and namespace; taken over from T1)
  - `.github/workflows/tests.yml` (install the example plugin in the integration job; taken over from T1)
- **Depends on:** T2, T8, T9, T10
- **Requirements:** R22, R23, R25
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
- **Depends on:** T4, T5, T6, T9
- **Requirements:** R6, R11, R21, R24, R27
- **Done when:**
  - A data-provider test over {`recentlyViewed`, `alsoBought`, `ruleBased`} × {CMS element, `cart`, `offcanvasCart`, `checkout`} proves the current product, inactive products and products invisible in the channel are never returned.
  - A setup shown in two channels returns names in each channel's language and prices in each channel's currency, and only products visible there.
  - A customer group with special prices gets those prices on recommended products.
  - The regression test stores the release-1 results, registers an extra dummy type through the tag, and asserts identical results.
  - A manual check in `tier-app` with MnMultiDelivery and MnSalesChannelScope active shows cart, checkout and admin working; notes go into the task log.
  - The suite passes in `tier-app`.

## T15: Performance harness and measurement
- **Goal:** prove R28 on 10,000 products and 50,000 orders and record the results.
- **Owns files:**
  - `tests/perf/seed-catalogue.php` (idempotent, tagged data, removable), `tests/perf/measure.php` (N requests per page with and without one placement, HTTP cache bypassed, median server time from `Server-Timing` or response time), `tests/perf/README.md`
  - `docs/performance.md`
- **Depends on:** T5, T6, T8, T9
- **Requirements:** R28
- **Done when:**
  - In `tier-app`, the seed creates at least 10,000 products and 50,000 orders, and the co-purchase indexer has run; its duration is recorded.
  - Median server-time differences are recorded in `docs/performance.md` for: product page (`ruleBased` and `alsoBought` element, direct), product page widget request (`recentlyViewed`), cart page, off-canvas cart and confirm page. Each is at most 100 ms.
  - If a budget is exceeded, the task records the profile (queries, timings) and adds a follow-up task to this file's table, without editing files owned by other tasks.
  - The test data can be removed with one command.
