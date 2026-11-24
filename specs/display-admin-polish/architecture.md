---
status: approved
prd: ./prd.md
---
# Architecture: Display and admin polish (FEAT-0002)

## Approach summary

Two independent halves on top of FEAT-0001.

**Configurable product boxes (R1–R9).** One small, versioned settings object, **box settings** `{"v": 1, "size": "normal"|"compact", "parts": [...]}`. It is stored in two places: in a new nullable JSON column `box_settings` on the existing placement setting row (per placement and sales channel, R4), and in a new slot config key `boxSettings` of the Shopping Experiences element (R3). `null` (the state of every existing row and slot) means "not customised". In that state the storefront takes **exactly the FEAT-0001 code path**, unchanged, so R5 holds by construction and is pinned by golden-HTML baselines captured *before* any template change.

Box settings reach the template in two ways:
- **Placements, including third-party ones (R4, R9):** `RecommendationService::recommendForPlacement()` attaches the row's box settings to the `RecommendationResult` (`getBoxSettings()`). `recommendations.html.twig` reads `result.boxSettings`. Every placement that renders the shared component, built-in or third-party (the example plugin included), therefore gets the merchandiser's settings without code changes. The placements tab offers the settings for every registered placement.
- **CMS element (R3):** the resolver reads slot config `boxSettings` and passes it as the new optional template variable `boxSettings`, which takes precedence over `result.boxSettings`. For placeholders it goes through the widget query.

With box settings present, each product is rendered by a new internal template that `sw_extends` the shop's `box-standard.html.twig`. It keeps the theme's own markup and wraps each part block in `{% if part %}{{ parent() }}{% endif %}` (R1, R8: prices come from core's unchanged price block). A box without add-to-cart becomes one link to the product (R6). Compact size (R2, R7) adds a modifier class, compact slider options (minimum width and gutter) and a small SCSS block. All compact numbers come from an early measurement spike on the default theme and both production custom themes.

**Administration aligned with core (R10–R13).**
- The setup detail page gets the structure of the core promotion detail page: `sw-page`, smart bar with title, Cancel and Save, the language switch, `sw-card-view`, `sw-language-info`, tabs with **child routes** `general` and `configuration`, and the content in router views.
- The setups list and the placements tab follow the core promotion list (smart bar, search, listing). Tabs are placed as in the core flow list `sw-flow-index`, the core list page that has tabs.
- Own SCSS that changes core widths or spacing is removed.
- One shared box-settings editor component is used by the CMS element config and by a per-row modal in the placements tab.

## Current state (relevant code with paths)

Storefront rendering (all verified by reading):
- `src/Resources/views/storefront/component/mn-recommendations/recommendations.html.twig`: product slider markup (`cms-element-product-slider`, `data-product-slider`). Each item is `sw_include '@Storefront/storefront/component/product/card/box.html.twig'` with `layout` (= `boxLayout`, default `standard`) and `displayMode`. Slider options are `productboxMinWidth: elMinWidth` (default `300px`) and `gutter: 30`. Variables: `result`, `boxLayout`, `displayMode`, `elMinWidth` (public, `docs/compatibility.md`).
- `.../component/mn-recommendations/placeholder.html.twig`: builds the widget URL from `placement`, `setupId`, `productId`, `parentProductId`, `boxLayout`, `displayMode`, `elMinWidth`.
- `.../element/cms-element-mn-recommendations.html.twig`: passes `mnData.layout.*` to the component or to the placeholder.
- Placement blocks: `page/checkout/cart/index.html.twig` and `page/checkout/confirm/index.html.twig` pass `elMinWidth: '250px'`. `component/checkout/offcanvas-cart.html.twig` passes `boxLayout: 'minimal', elMinWidth: '150px'`. `base.html.twig` renders the `autoRecentlyViewed` placeholder without layout variables (defaults).
- `src/Cms/LayoutOptions.php` (@internal): whitelists `boxLayout`, `displayMode`, `elMinWidth`. Used by `src/Cms/RecommendationsCmsElementResolver.php` (slot config) and `src/Controller/Storefront/WidgetController.php` (query).
- `src/Resources/app/storefront/src/scss/base.scss`: only the R20 collapse rules (single-class `:has()`, LRN-0010).
- Core box (Shopware 6.7.16, `vendor/shopware/storefront/Resources/views/storefront/component/product/card/`):
  - `box.html.twig` sets `sizes` and includes `box-<layout>.html.twig`.
  - `box-standard.html.twig` has the blocks `component_product_box_badges`, `_image` (including the wishlist button), `_rating` (only with `core.listing.showReview`), `_name` (the name link is the `stretched-link`), `_variant_characteristics`, `_description`, `_price` (includes `price-unit.html.twig`: customer-group prices, list and regulation prices, currency) and `_action` (buy button, or a details button for variants and products with graduated prices).
  - `box-minimal` and `box-image` are `sw_extends` of `box-standard` that empty blocks. This is the same technique this plan uses.
  - Core SCSS `_product-box.scss` fixes heights: image wrapper 200px, name 2.75rem, price-unit 36px, cheapest-price margin 32px, stretched-link `::after` limited to the image height.
- Core `product-slider.plugin.js` computes `items = floor(innerWidth / (parseInt(productboxMinWidth) + gutter))`. `productboxMinWidth` must be in px.
- Custom themes in production: one overrides `box-standard.html.twig` (`component_product_box_image` wrapped with `{{ parent() }}`) and sets `aspect-ratio: 1` on the image wrapper. The other sets `aspect-ratio: 4/3` plus padding. Both make the card a flex column. Neither uses `@extend` (checked by grep). The theme sources are not in the test shop.

Backend (verified):
- `src/Core/PlacementSettings.php` (@internal) loads all rows of a sales channel in one DBAL query, memoised per request (`kernel.reset`).
- `src/Core/RecommendationService.php::recommendForPlacement()` reads `activeSetupId()`, then `recommend()`.
- `src/Core/RecommendationResult.php`: public, `final`, constructor `(placement, ?setup, products)`, `withProducts()`.
- `src/Entity/PlacementSetting/*`: public entity `mn_recommendation_placement_setting` (`placement`, `salesChannelId`, `setupId`, `active`). The table is created in `src/Migration/Migration1795420000RecommendationTables.php`.
- `src/Core/Cache/RecommendationCacheInvalidator.php` invalidates `mn-recommendation-placement-<name>` on every placement setting write. A write that only changes other fields falls back to `loadPlacementSettings()` by id, so a box-settings-only write is covered (to be pinned by a test).
- `src/Core/Validation/SetupConfigValidator.php` is the pattern for Admin-API-only write validation with violations on sub-paths (LRN-0006).
- `src/Resources/config/services.php` imports `services/*.php`, so a new area file needs no shared edit.

Administration (verified):
- `module/mn-recommendations/index.js`: routes `index` and `placements` (both `mn-recommendations-list` with prop `view`), `create`, `detail/:id`.
- `page/mn-recommendations-detail/*`: one `sw-card-view` with four stacked `mt-card`s (general, config, exclusions), an own CSS grid (`mn-recommendations-detail__grid`) and no tabs. Save, language switch and `discard-detail-page-changes` already exist.
- `page/mn-recommendations-list/*`: `mt-tabs` in an own absolutely positioned wrapper, own SCSS overriding `.mt-tabs` margin, full-page `sw-entity-listing`, and the placements Save button in the smart bar.
- `component/mn-recommendations-placements/*`: one `mt-card` per placement, rows in an own CSS grid with `max-width: 960px` and `.mt-field { margin-bottom: 0 }` overrides. Logic is in the pure `service/placement-matrix.js` (tested in `tests/js/admin-helpers.test.mjs`).
- `cms/elements/mn-recommendations/index.js` (defaultConfig `setupId`, `source`, `boxLayout`, `displayMode`, `elMinWidth`) and `config/*` (tabs Content and Settings).
- Snippets: the 6.7 `SnippetFinder` loads every `en-GB.json`/`de-DE.json` below the plugin's `Resources/app/administration/src`, at any depth (`vendor/shopware/administration/Snippet/SnippetFinder.php::addPluginPaths`) and merges them recursively. Each new component can therefore own its snippet files.
- Core references in the test shop:
  - `sw-promotion-v2/page/sw-promotion-v2-detail/*.html.twig`: the smart-bar header `placeholder(entity, 'name', titleCreate)`, Cancel and Save (`sw-button-process`), `#language-switch`, then `sw-card-view` with `sw-language-info`, tabs with child routes (`detail.base`, `detail.conditions`, ...) and `router-view` passing the entity as a prop. Fields in `sw-container columns="2fr 1fr" gap="0 32px"`. In 6.7 (flag `v6.8.0.0` off) core renders `sw-tabs` (deprecated for 6.9) and tabs are hidden in create mode.
  - `sw-promotion-v2-list`: smart bar with title and count, an Add button, the language switch and a full-page `sw-entity-listing`. No tabs.
  - `sw-flow/page/sw-flow-index`: the core list with tabs. `sw-card-view` holds `mt-tabs`/`sw-tabs` (child routes `index.flows`, `index.templates`), and a `router-view` renders an `mt-card` with an `sw-entity-listing` (`plain-appearance`, `full-page=false`).

## Proposed design

### 1. Box settings contract (owner: T1)

`Mn\Recommendations\Core\BoxSettings`: Public API, immutable value object.

| Item | Value |
|---|---|
| JSON shape v1 | `{"v": 1, "size": "normal" \| "compact", "parts": ["image", "name", "price", "rating", "variantCharacteristics", "addToCart"]}` (any subset, order irrelevant) |
| `BoxSettings::PARTS` | `image`, `name`, `price`, `rating`, `variantCharacteristics`, `addToCart` |
| `BoxSettings::SIZES` | `normal`, `compact` |
| `fromArray(mixed): ?self` | `null` for `null`, a non-array, or a version other than 1 (never reinterpreted, as R24 of FEAT-0001). Unknown parts are dropped, an unknown size becomes `normal`. If neither `name` nor `image` is in the list, `name` is added (the storefront never renders an unclickable, anonymous box) |
| `validate(mixed): list<string>` | error keys for writes: `mn-recommendations.boxSettings.errors.nameOrImageRequired`, `...errors.invalid` (not an object, wrong `v`, unknown size or part) |
| getters | `getSize()`, `isCompact()`, `getParts()`, `has(string $part)`, `toArray()` |
| query form (widget, internal) | `boxSize=<size>&boxParts=<comma list>` (`toQuery()` / `fromQuery()`) |

Storage:
- Placement: column `mn_recommendation_placement_setting.box_settings JSON NULL`, DAL `JsonField('box_settings', 'boxSettings')` (Admin API aware), entity `getBoxSettings(): ?array` / `setBoxSettings(?array)`.
- CMS element: slot config key `boxSettings` (`{source: 'static', value: null | <shape v1>}`).

Write validation: `BoxSettingsValidator` (@internal, `PreWriteValidationEvent`, `AdminApiSource` only, as `SetupConfigValidator`). It rejects placement setting writes with invalid `boxSettings`, one violation per error on `/boxSettings/<n>` (never the JSON root, LRN-0006), with the error key as the code. The CMS slot config is not validated on the server (see Open questions 4). The editor prevents the state, and `fromArray()` repairs it when rendering.

### 2. Carrying the settings to the template

- `PlacementSettings` selects `box_settings` in its existing query and gets `boxSettings(string $placement, string $salesChannelId): ?BoxSettings`. No new query (R28).
- `RecommendationResult`: optional 4th constructor argument `?BoxSettings $boxSettings = null`, plus `getBoxSettings()` and `withBoxSettings(?BoxSettings)`. `withProducts()` and `empty()` keep it. Additive, so a minor version (0.2.0).
- `RecommendationService::recommendForPlacement()` returns `->withBoxSettings($this->placementSettings->boxSettings(...))` on every result it returns, including empty ones. It does this after `recommend()`, so a `RecommendationsLoadedEvent::setResult()` replacement still gets the merchandiser's settings.
- CMS: `LayoutOptions` gets `boxSettings` (`?BoxSettings`). The resolver reads `boxSettings` from the slot config. `cms-element-mn-recommendations.html.twig` passes `boxSettings: mnData.layout.boxSettings` to the component and to the placeholder. The placeholder adds `boxSize`/`boxParts` to the widget query. `WidgetController` parses them with `BoxSettings::fromQuery()` for the element path. For placement paths the result already carries the row's settings.
- Template precedence in `recommendations.html.twig`: `boxSettings` variable, then `result.boxSettings`, then neither (legacy path).

### 3. Rendering (owner: T4)

`recommendations.html.twig`:

```
{% set mnBox = boxSettings|default(null) ?? result.boxSettings %}
{% if mnBox is null %}   -> exactly today's markup and options (legacy: boxLayout, displayMode, elMinWidth)
{% else %}               -> same slider markup and blocks, plus:
                            root class mn-recommendations-compact when compact,
                            slider options productboxMinWidth/gutter = compact constants (from T3) when compact,
                            else elMinWidth as passed (cart 250px, off-canvas 150px, element value),
                            items rendered by component/mn-recommendations/product-box.html.twig
```

`component/mn-recommendations/product-box.html.twig` (new, @internal markup):
- `{% sw_extends '@Storefront/storefront/component/product/card/box-standard.html.twig' %}`. This resolves to the top of the template chain, so a theme's `box-standard` override stays in effect (the production theme's image wrapper included).
- It sets `layout: 'standard'` (core CSS hooks), compact `sizes` for thumbnails, and `mnBoxParts`.
- Overridden blocks:
  - `component_product_box_image`, `_rating`, `_name`, `_variant_characteristics`, `_price`, `_action` render `{{ parent() }}` only if their part is selected;
  - `_description` is always empty (not a selectable part);
  - `_badges` and the wishlist button go with the image in normal size and are hidden in compact (Open questions 1).
- R6: without `addToCart`, the box gets a modifier class whose CSS lets the existing name `stretched-link::after` cover the whole card. Without the name, the `_name` block renders an empty `<a class="stretched-link" href="…" aria-label="{{ name }}">`. With `addToCart`, core's link area (the image) is kept, so the button stays clickable.
- R8: the price block is core's own (`parent()`). No price logic is copied (LRN-0007).
- Placement blocks (cart, confirm, off-canvas) and `base.html.twig` need **no change**: they pass `result`, and the result carries the settings.

SCSS (`base.scss`, the same file), behind `.mn-recommendations-compact`:
- image wrapper height cap and `aspect-ratio: auto`, which beats the themes' aspect ratios with a specificity of at least 0,3,0;
- name: one or two lines at a smaller size;
- `price-unit` height auto, cheapest-price margin 0, smaller action margin and button;
- `stretched-link::after` height matched to the compact image;
- the "whole card is a link" modifier.

Rules:
- no `:has()` with lists or attribute selectors (LRN-0010);
- `theme:compile` with the default theme and both custom themes is part of done-when.

The compact numbers (min width, gutter, image height) come from T3. Starting point: about 140–150px min width, 16px gutter and about a 120px image. With the core 1140px container, those give 6 items per row at 1280px and 2 at 390px.

### 4. Administration

- **Shared editor** `mn-recommendations-box-settings` (owner: T7), in its own area `src/Resources/app/administration/src/box-settings/` and imported by `main.js`. It is used by the CMS config and the placements modal and is not part of the module routes.
  - Props: `modelValue` (`null` or shape v1), `disabled`. Emits `update:modelValue`.
  - UI: an `mt-switch` "Customise product box". Off means `null`, the default as in FEAT-0001. On starts at `{v:1, size:'normal', parts: all six}` (Open questions 8).
  - Then an `mt-select` for the size and one `mt-checkbox` per part. Switching off the last of name and image is refused with an inline message (R1).
  - Pure logic, node-tested, lives in `box-settings/box-settings.js`: `PARTS`, `SIZES`, `defaultBoxSettings()`, `normalize()`, `validate()`, `canDeselect()`, `summary()`.
- **CMS element** (owner: T8): defaultConfig `boxSettings: {source: 'static', value: null}`. In the Settings tab, the editor appears below display mode. While the box settings are on, the `boxLayout` select is hidden (the settings supersede it); `displayMode` and `elMinWidth` stay (Open questions 7). The element preview shows the compact size if set.
- **Placements tab** (owner: T9):
  - Matrix cells get `boxSettings` and `originalBoxSettings` (deep compare in `isCellChanged`). `collectChanges` writes `boxSettings`, and `validateMatrix` adds `boxSettingsInvalid`.
  - Each row gets an `mt-button` (small, secondary) "Product box" and a one-line summary ("Default" or "Compact · Image, Name, Price"). It opens an `sw-modal` with the editor. Apply stores the value in the cell, and the page's existing Save writes it.
  - Server violations on `/boxSettings/<n>` are shown on the cell.
  - Layout: rows in `sw-container` with core gaps; the own grid, `max-width` and `margin-bottom` overrides are removed (R11). The component's public behaviour (`save()`, `loading` event) stays.
- **Setup detail** (owner: T10):
  - Routes: `create` redirects to `create.general`, and `detail/:id` redirects to `detail.general`. Children are `general` and `configuration`, under the existing route names. `mn.recommendations.detail` keeps working through the redirect, as do `sw-entity-listing`'s `detail-route` and the post-save push.
  - The parent page `mn-recommendations-detail` keeps loading, saving, the language switch, shortcuts and discard-changes. It renders `sw-language-info` and tabs as in core: `mt-tabs` with route items, `small`, `position-identifier`, with `has-error` on the tab whose fields have errors. Then a `router-view` passes `setup`, `types`, `configErrors`, `canEdit` and `isLoading` as props.
  - View `mn-recommendations-detail-general`: name, type, heading, maximum, active, unknown-type banner. Fields in `sw-container columns="1fr 1fr" gap="0 32px"` as in `sw-promotion-v2-detail-base`.
  - View `mn-recommendations-detail-configuration`: the type config component (public contract unchanged: `config`, `setup`, `disabled`, `errors`, `update:config`), the config error banner, and the exclusions card with the shopper-specific hint. For types without a config component it shows a short text.
  - Tabs are shown in create mode too (Open questions 6). The own grid SCSS is removed.
- **Setups list** (owner: T11): structure as `sw-flow-index`. The smart bar keeps the title with count, the search bar, the Add button and the placements Save button. The language switch is not needed: setup names are not translated, and the promotion list has one, so that's Open questions 5. Content is `sw-card-view`, then `mt-tabs` (Setups, Placements), then the listing in an `mt-card` (`plain-appearance`, not full page) or the placements component. The own absolute layout and the `.mt-tabs` margin override are removed.

### 5. Cross-task conventions and owners (LRN-0012)

| Convention | Values owned by | Verified by |
|---|---|---|
| Box settings JSON v1, part and size names, `fromArray`/`validate` semantics | T1 (`Core\BoxSettings`) | T7 mirrors them in `box-settings.js` (test lists the same names); T13 cross-checks |
| Error codes `mn-recommendations.boxSettings.errors.nameOrImageRequired`, `.invalid` | T1 (PHP) | texts under `global.error-codes.mn-recommendations.boxSettings.errors.*` owned by T7; shown by T9; T13 |
| Entity field `boxSettings` / column `box_settings` | T1 | T9 (saves it), T12 (docs) |
| Slot config key `boxSettings` | T5 (storefront reader), T8 (admin defaultConfig) | T13 renders an element saved by the admin |
| Template variable `boxSettings` (`recommendations.html.twig`, `placeholder.html.twig`), CSS hook `mn-recommendations-compact` | T4 (component), T5 (placeholder) | T12 documents them as public |
| Widget query `boxSize`, `boxParts` (internal) | T5 | T5 tests |
| Compact constants (min width, gutter, image cap) | T3 measures and proposes | T4 implements; T6 and T13 re-measure |
| Admin snippets | `mn-recommendations.boxSettings.*` and the error texts: T7 (`box-settings/snippet/`); `mn-recommendations.detail.*`: T10 (`module/.../snippet/`, the only owner of those two files); new `mn-recommendations.placementsTab.*` keys: T9 (`component/mn-recommendations-placements/snippet/`); new list keys, if any: T11 (`page/mn-recommendations-list/snippet/`); `mn-recommendations-cms.*`: T8 | `tests/js/snippets.test.mjs` (T7) checks de/en key parity for every pair; T13 |
| Admin route names `mn.recommendations.{create,detail}.{general,configuration}` | T10 | T11 (list links), T13 |

## Data model and migrations

- New migration `src/Migration/Migration1795430000PlacementBoxSettings.php` (timestamp after `1795420000`). It runs `ALTER TABLE mn_recommendation_placement_setting ADD COLUMN box_settings JSON NULL` with `CHECK (JSON_VALID(box_settings))`, guarded by a column-exists check, and has no destructive step. Existing rows get `NULL`, so R5 holds.
- `MnRecommendations::TABLES` is unchanged (no new table).
- The CMS slot config needs no migration: a missing key means `null`.
- Public data contract additions: the entity field `mn_recommendation_placement_setting.boxSettings` and the slot config key `boxSettings`, both with the JSON v1 schema.

## APIs and interfaces

Public additions (documented by T12 in `docs/compatibility.md` and `docs/extending.md`; CHANGELOG 0.2.0):
- `Core\BoxSettings` (class, constants, `fromArray()`, `validate()`, getters, `toArray()`).
- `RecommendationResult::getBoxSettings()`, `withBoxSettings()`, and the optional constructor argument.
- Entity field `boxSettings`; slot config key `boxSettings`; JSON schema v1.
- Template variable `boxSettings` on `recommendations.html.twig` and `placeholder.html.twig`; CSS class `mn-recommendations-compact`.
- New Shopware dependency to list: the `box-standard.html.twig` blocks `component_product_box_{badges,image,rating,name,variant_characteristics,description,price,action}`.
- No change to `RecommendationPlacementInterface`: compatibility.md forbids new methods in minor versions. Every placement offers box settings; a placement that renders its own markup can read `result.boxSettings` or ignore it.

Internal: `PlacementSettings::boxSettings()`, `BoxSettingsValidator`, `LayoutOptions::$boxSettings`, the widget query params, `product-box.html.twig`, the admin editor component and views.

## Alternatives considered

- **Hide parts with CSS only** (wrapper classes plus `display: none`). Cheapest, but the hidden name removes the only link, hidden buttons stay in the DOM and in tab order, and R1 "shows exactly those parts" becomes a styling claim. Rejected. [ADR candidate: parts rendered through a `box-standard` `sw_extends` with conditional `parent()`.]
- **A new core box layout `box-mn-…`** via `box.html.twig`'s `ignore missing` include. That loses the `box-standard` CSS class hooks themes style, and can't vary parts per placement without variables. Rejected.
- **A new optional placement interface** (`supportsBoxSettings()`) for R9. It adds API surface for no current need, and the shared component already applies the settings to every placement. Kept as an open question rather than built.
- **Box settings in the setup**: a PRD non-goal.
- **Separate columns** (`box_size`, `box_parts`) instead of JSON. Versioned JSON matches the type-config convention (`"v"`, never reinterpreted) and can grow without a migration per part. [ADR candidate: box settings as versioned JSON on the placement setting row and in the slot config, carried on `RecommendationResult`.]
- **Reading box settings in Twig through a function** (`mn_box_settings(placement)`). It is implicit and needs the sales channel in Twig; carrying them on the result is explicit and testable. Rejected.

Deviations: none from accepted ADRs. The CLAUDE.md rule "templates add to core blocks with `{{ parent() }}`, never replace them" is honoured for overrides of core templates. `product-box.html.twig` is a separate internal template that only this plugin includes, and it omits `parent()` only for parts the merchandiser switched off. Other extensions' overrides of those blocks still render whenever the part is shown.

## Risks and mitigations

1. **R7 is not reachable in a custom theme.** The production themes force square or 4:3 images, flex columns and their own paddings, and the 390px container may leave no room for 2 items after the slider's outside navigation padding. Mitigation: T3 measures the real slider widths and box heights at 1280 and 390 in the default theme and both custom themes before T4 starts, and fixes the compact constants. The compact SCSS beats the theme selectors by specificity. T6 re-measures right after T4/T5, before the admin work finishes, and T13 checks the final build.
2. **R5 regressions.** The new path could leak into uncustomised boxes, or the placeholder and widget query could change for the auto block. Mitigation: the legacy branch stays byte-identical. T2 captures golden HTML for product, category, cart, off-canvas, confirm and auto-block widget **before** T4. T4 and T5 must keep those baselines green, and the auto-block placeholder HTML is part of the baseline.
3. **Admin restructure breaks the public type-config contract or navigation.** Mitigation: the config component keeps props and event unchanged and is rendered in the Configuration view. Old route names redirect. The example plugin's config component is checked in T13. `mt-tabs` vs core-rendered `sw-tabs` (6.7) is settled by the side-by-side screenshot check (Open questions 10).
4. **Shared test shop (LRN-0003).** T2, T3, T4, T5, T6, T9, T12 and T13 all need tier-app. Integration suites run one at a time. T3, T6 and T13 install the custom themes only on a throwaway sales channel and remove it afterwards.
5. **Performance (R28).** The `sw_extends` template and the larger query column could add render time. Mitigation: no new queries. Compact uses smaller thumbnails. T6 measures compact cases against their FEAT-0001 counterparts in the same run (tolerance 10 ms, LRN-0009).

## Test strategy

One case per AC noun (LRN-0014):

| AC | Cases (task) |
|---|---|
| R1 | Integration render, one case per part: only image+name+price shows those three and none of rating, variant text, description, price block of another part, action (T4). Each single part off: `image`, `name`, `price`, `rating` (with `showReview` on), `variantCharacteristics` (variant product), `addToCart` (T4). Name and image both off: rejected on the Admin API write with code `nameOrImageRequired` on `/boxSettings/0` (T1); refused in the editor with a message (T7 node test of `canDeselect`/`validate`, plus a manual check in T8 and T9). |
| R2 | Compact has the class and the compact slider options; normal equals the "all parts" markup without the class (T4) |
| R3 | Two elements on one page with different `boxSettings`, each with its own markup; one direct and one placeholder, whose widget query carries its own settings (T5) |
| R4 | For each of `autoRecentlyViewed` (widget), `cart`, `offcanvasCart` and `checkout`: S1 compact image+name+price and S2 untouched, so S1 is compact and S2 matches the T2 baseline (T4). Two sales channels in the test shop (T4 creates the second one in its own data, LRN-0003). |
| R5 | T2 golden baselines for product page element, category page element, cart, off-canvas, confirm, auto-block widget and the auto-block placeholder, captured before T4 and asserted unchanged by T4, T5 and T13. Migration on existing rows gives `NULL` (T1). |
| R6 | Without `addToCart`: the box has a link to the product's SEO URL that covers the card (modifier class present), with and without the name. Browser click check in T6 and T13 (Playwright: click the price area, the product page opens). |
| R7 | Playwright script `tests/visual/measure-boxes.mjs` (T3): items per row and max box height at 1280 and 390 for the auto block, cart and a full-width element, in the default theme and both custom themes (T6 and T13). |
| R8 | Logged-in customer with a customer-group price, a list price, and a second currency: the compact box's price markup equals the full box's (T4; base it on `tests/Integration/CrossCutting/CustomerGroupPricesTest.php`). |
| R9 | Example placement `exampleCheckoutFinish` with box settings shows compact boxes on the finish page; docs list the settings (T12) |
| R10–R12 | Screenshots side by side with `sw-promotion-v2` detail and list and `sw-flow-index` at 1280 (T10, T11, T13); grep that no plugin SCSS in the module sets core component widths, margins or paddings (T13) |
| R13 | `tests/js/snippets.test.mjs`: every admin and storefront snippet pair has identical keys (T7); manual DE/EN pass in T13 |
| R28 | T6: `measure.php` cases `cart-ruleBased-compact`, `offcanvas-alsoBought-compact`, `confirm-ruleBased-compact`, `pdp-ruleBased-fixed-compact`, `widget-auto-compact` |

Unit tests: `BoxSettings`, `PlacementSettings`, `RecommendationResult`, `RecommendationService::recommendForPlacement`, `BoxSettingsValidator`, `LayoutOptions`, the resolver. JS: `box-settings.js`, `placement-matrix.js`. `theme:compile` after every SCSS change (LRN-0010). Admin build only with `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1`.

## Requirement traceability

| Requirement | Components | Tasks |
|---|---|---|
| R1 | `BoxSettings` parts, `product-box.html.twig`, validator, editor | T1, T4, T7, T8, T9 |
| R2 | `BoxSettings` size, compact slider options and SCSS | T1, T3, T4, T7 |
| R3 | slot config `boxSettings`, resolver, element template, placeholder, widget, CMS config | T5, T8 |
| R4 | `box_settings` column, `PlacementSettings`, `recommendForPlacement`, placements tab | T1, T4, T9 |
| R5 | `null` = legacy path, baselines | T1, T2, T4, T5, T13 |
| R6 | whole-box link in `product-box.html.twig` and SCSS | T4, T6, T13 |
| R7 | compact constants and SCSS, visual script | T3, T4, T6, T13 |
| R8 | core price block via `parent()` | T4 |
| R9 | settings on `RecommendationResult` for every placement, docs, example test | T1, T9, T12 |
| R10 | detail page with child-route tabs | T10, T13 |
| R11 | core components and widths, own SCSS removed | T9, T10, T11, T13 |
| R12 | list per core list structure | T11, T13 |
| R13 | snippets en/de, parity test | T7, T8, T9, T10, T11, T13 |

## Open questions

1. **Parts outside R1's list.** Proposal:
   - the description is never shown when box settings are saved, since it is not a selectable part and R1 says "exactly those parts";
   - badges (sale, new, top seller) and the wishlist button go with the image in normal size and are hidden in compact.

   As a consequence, saving "all six parts, normal" removes the description compared with the FEAT-0001 box. Owner to confirm.
2. **R7 scope.** Proposal: R7 applies to full-container-width places (automatic block, cart, confirm, an element in a full-width section). The off-canvas cart (about 400–500px wide) and narrow CMS columns can't show 6 per row.
3. **Precedence.** Proposal: saved box settings override `boxLayout`/`elMinWidth` passed by a template (also by a theme or extension that overrides the placement block). Compact ignores `elMinWidth`; normal size uses it.
4. **CMS element "saving is refused" (R1).** A plugin can't block the core Shopping Experiences save without overriding `sw-cms-detail`. Proposal: the editor refuses the toggle with a message (the invalid state can't be reached), and the storefront repairs stored invalid values. No server-side `cms_slot` validation. Placement settings are rejected on the server.
5. **R12 "tabs placement".** The core promotion list has no tabs. Proposal: take the smart bar and listing from `sw-promotion-v2-list` and the tab placement from `sw-flow-index` (the core list with tabs). Language switch on the list: promotion has one, but setup names are not translatable. Proposal: show it only if it changes something (headings aren't in the list), so omit it.
6. **R10 create mode.** Core promotion hides the tabs while creating. A setup needs its type config before the first save (`ruleBased` requires rules), so the plan shows both tabs in create mode too.
7. **CMS element `boxLayout`.** Proposal: hidden while box settings are on, shown (and used) while they are off. The slot key stays (public).
8. **Editor default when switched on.** Normal size with all six parts, or compact with image, name and price (the PRD's motivating case)? Proposal: normal with all parts. It is least surprising, and compact is one click away.
9. **Optional placement opt-out (R9).** Every placement offers box settings. Should a third-party placement be able to hide them (new optional interface)? Not needed now.
10. **Tabs component.** In 6.7 core renders `sw-tabs` (deprecated for 6.9) and the `mt-tabs` branch only with flag `v6.8.0.0`. Plan: `mt-tabs` as today, unless the T10 side-by-side check shows a visible difference.

Corrections to `docs/system` (T13 updates them):
- `storefront.md` says the confirm template was "only checked by name". It exists and passes `elMinWidth: '250px'` (verified).
- `overview.md` says version 0.1.0 "unreleased" and that iteration 2 is "planned in the PRD". The plugin is live (2026-11-23), and iteration 2 is now FEAT-0003 to FEAT-0006 in `specs/INDEX.md`.
- `administration.md`: the snippet finder loads `en-GB.json`/`de-DE.json` at any depth below `src` (not only `*/snippet`). That allows per-component snippet files.
- The compatibility table "Product presentation" must add the `box-standard.html.twig` block names (T12).

## Resolved (owner, 2026-11-23)
All six proposals under "Open questions" accepted as proposed:
1. Saved box settings never show the description; badges and wishlist go with the image in normal size, hidden in compact.
2. R7 (≥6 per row at 1280 px, ≤250 px) applies to the automatic block, the cart and confirm main column (≈763 px inner at 1280), and the element in boxed and full-width sections; not to the off-canvas cart or elements in sidebar sections. (Wording clarified after T3.)
3. Saved settings take precedence over boxLayout/elMinWidth passed by templates, including theme or extension overrides.
4. Element: the editor refuses switching off both name and image with a message; the Shopping Experiences save is not blocked. Placement settings are rejected on the server.
5. Create mode shows both tabs.
6. The setups list has no language switch.
7. (T10 review) Open question 10: keep `mt-tabs`; the only difference to core `sw-tabs` is the active underline width.
8. (T1 review) A placement row WITHOUT box settings leaves settings set by a RecommendationsLoadedEvent listener untouched; saved row settings always win (orchestrator decision, refines 3).
9. (owner, 2026-11-24, after T3) Where a specific custom theme's own typography or spacing pushes compact boxes over R7, that is fixed in the theme, outside this repository; the plugin stays theme-neutral and this repository documents no theme-specific fixes.
10. (owner, 2026-11-24) Compact boxes hide the saving percentage next to the list price; the list price itself stays visible. Normal boxes keep it.
11. (T9 review) Modals in the placements tab use `mt-modal-root`/`mt-modal` instead of `sw-modal` (sw-modal breaks on re-open with v-if); saving uses one `repository.sync()` (all-or-nothing).
12. (T11 review) The setups list puts the listing in `mt-card`'s `#grid` slot: same look as `sw-flow-list` (which removes the default-slot padding with own SCSS) without any own SCSS.
13. (owner, 2026-11-24) The reference-price label ("Inhalt:"/"Content:") is legally required as soon as the product can be put in the cart from the box. Compact boxes may hide the label ONLY when the add-to-cart part is off; with add-to-cart on, the label stays. (R7's target is defined for image, name and price, i.e. without add-to-cart.)
14. (orchestrator, applying 10 and 13) Compact hides saving percentages (also the one next to the regulation price); all prices and price lines stay visible. The reference-price label is never hidden (0 px cost, measured) — keeps 13 true by default.
15. (owner, 2026-11-24) No full tests/perf run for FEAT-0002 (no extra queries or data); T6 does a query-count test and the R7/R6 checks instead.
16. (owner, 2026-11-24) No visual measurement with measure-boxes.mjs (no admin login for agents). R7 is reported as 'not measured with the final SCSS'; T3's prototype measurements serve as indication.
17. (owner, 2026-11-24) Remaining tasks: T6 is merged into T13 (one agent); T12 (docs) is done by the orchestrator without a separate reviewer; T5 keeps implementer + reviewer.
