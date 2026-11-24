# Measurements: slider geometry and compact constants (FEAT-0002, T3)

Measured on 2026-11-23/24 in the dev shop (Shopware 6.7.16, `APP_ENV=dev`, headless Chromium 131 via `playwright-core` 1.49) with `tests/visual/measure-boxes.mjs` on a throwaway storefront sales channel (setup, method and teardown: `tests/visual/README.md`). Three themes: the default theme, **custom theme A (dark)** and **custom theme B**, each assigned only to the throwaway channel. Plugin code at commit `4dcdbea` (FEAT-0001 templates, unchanged).

Catalogue: 16 products with names of different lengths, including a list price, graduated prices ("From"), a reference price, and a list price together with a reference price (the highest box in every theme). Every place renders 12 recommended products, so "per row" is never limited by the number of products.

## R7 scope

R7 (≥ 6 per row at 1280 px, ≤ 250 px per box; ≥ 2 per row at 390 px) applies to the automatic block, the cart and confirm main column (≈ 763 px inner width at 1280 px), and the element in boxed and full-width sections; not to the off-canvas cart or elements in sidebar sections (architecture, "Resolved" 2). The off-canvas cart is measured for information only.

"Full-width element" is measured twice: in a **boxed** section (the default; the element spans the page container) and in a **full-width** section (the element spans the window).

## Findings that change the plan's assumptions

1. **The cart and the confirm page are not full container width.** The placement sits in the page's main column: 813 px root, **763 px inner width** at 1280 px (the automatic block and a boxed element: 1190 px; a full-width section: 1230 px). Six boxes per row in the cart therefore need `productboxMinWidth + gutter ≤ 127 px`. The architecture's starting point (140–150 px min width, 16 px gutter) gives only 4 per row in the cart and on the confirm page.
2. **At 390 px every place has 300 px inner width** (340 px in a full-width section): the container padding plus the slider's 25 px "nav outside" padding on each side. Two per row need `productboxMinWidth + gutter ≤ 150 px`.
3. **Theme styles load after plugin styles.** Both custom themes list their styles in `theme.json` as separate entries: `overrides.scss`, then `@Storefront`, then their own `base.scss`. The default theme's style list ends with `@Plugins`, so the compiled order is: theme variables, Storefront, the plugins' SCSS (this plugin's `base.scss` included), and only then the custom theme's own SCSS. A compact rule with the same specificity as a theme rule therefore loses. Every compact rule needs strictly higher specificity than the theme rule it overrides. The prefix `.mn-recommendations.mn-recommendations-compact .product-slider-item` (0,3,0) is enough for every rule measured here.
4. **Checkout card rules leak into product boxes.** Both custom themes style `.checkout .checkout-main .card:not(.checkout-product-table)` (theme B: padding on the card; theme A: padding on `> .card-body`, specificity 0,5,0). The recommendation boxes in the cart and on the confirm page are such cards, so they get 40–45 px less content width there. Compact must reset the padding of `.card.product-box` and its `> .card-body` with the prefix above (0,6,0). The normal-size boxes keep this today (FEAT-0001 behaviour, not changed by R5).
5. **Core gives the image wrapper `flex: 1 0 180px`.** In a theme that makes the card body a flex column (theme B), `height` on the image wrapper is ignored and it stays 180 px tall. Compact must set `flex: 0 0 auto` together with the height.
6. **Core reserves fixed heights** for parts a compact box doesn't show: rating 25 px (`min-height`, even when empty), variant characteristics 48 px, description 72 px, price unit 36 px plus a 32 px margin, cheapest price 20 px plus 32 px. Today's default box is 709 px high; compact must zero these.
7. **R6 click (information for T4/T6):** today a click on the price area of a box opens nothing (all themes). With the prototype compact styles the click on the price opened the product page in all three themes, because the name's `stretched-link::after` now happens to cover the short card. T4 still needs the explicit whole-card modifier from the architecture; this is not a proof of R6.

## Today's boxes (FEAT-0001, no setting changed)

"Per row" counts boxes that lie fully inside the slider window; the slider's own item count is in brackets. "Max box height" is the box as shown (core stretches every box to the row's height), "Highest box content" the content height of the highest box.

| Theme | Width | Place | Inner width | Per row (slider items) | Box width | Max box height | Highest box content | Image | R7 |
|---|---:|---|---:|---:|---:|---:|---:|---:|---|
| default | 1280 | auto | 1190 | 3 (3) | 377 | 709 | 709 | 200 | not met |
| default | 1280 | cart | 763 | 2 (2) | 367 | 709 | 709 | 200 | not met |
| default | 1280 | confirm | 763 | 2 (2) | 367 | 709 | 709 | 200 | not met |
| default | 1280 | element (boxed section) | 1190 | 3 (3) | 377 | 709 | 709 | 200 | not met |
| default | 1280 | element (full-width section) | 1230 | 3 (3) | 390 | 709 | 709 | 200 | not met |
| default | 1280 | offcanvas | 310 | 1 (1) | 310 | 569 | 569 | 200 | n/a |
| default | 390 | auto | 300 | 1 (1) | 300 | 709 | 709 | 200 | not met |
| default | 390 | cart | 300 | 1 (1) | 300 | 709 | 709 | 200 | not met |
| default | 390 | confirm | 300 | 1 (1) | 300 | 709 | 709 | 200 | not met |
| default | 390 | element (boxed section) | 300 | 1 (1) | 300 | 709 | 709 | 200 | not met |
| default | 390 | element (full-width section) | 340 | 1 (1) | 340 | 709 | 709 | 200 | not met |
| default | 390 | offcanvas | 280 | 1 (1) | 280 | 569 | 569 | 200 | n/a |
| A (dark) | 1280 | auto | 1190 | 3 (3) | 377 | 752 | 752 | 343 | not met |
| A (dark) | 1280 | cart | 763 | 2 (2) | 367 | 722 | 722 | 325 | not met |
| A (dark) | 1280 | confirm | 763 | 2 (2) | 367 | 722 | 722 | 325 | not met |
| A (dark) | 1280 | element (boxed section) | 1190 | 3 (3) | 377 | 752 | 752 | 343 | not met |
| A (dark) | 1280 | element (full-width section) | 1230 | 3 (3) | 390 | 766 | 766 | 356 | not met |
| A (dark) | 1280 | offcanvas | 310 | 1 (1) | 310 | 614 | 614 | 276 | n/a |
| A (dark) | 390 | auto | 300 | 1 (1) | 300 | 654 | 654 | 266 | not met |
| A (dark) | 390 | cart | 300 | 1 (1) | 300 | 646 | 646 | 258 | not met |
| A (dark) | 390 | confirm | 300 | 1 (1) | 300 | 646 | 646 | 258 | not met |
| A (dark) | 390 | element (boxed section) | 300 | 1 (1) | 300 | 676 | 676 | 266 | not met |
| A (dark) | 390 | element (full-width section) | 340 | 1 (1) | 340 | 716 | 716 | 306 | not met |
| A (dark) | 390 | offcanvas | 280 | 1 (1) | 280 | 596 | 596 | 246 | n/a |
| B | 1280 | auto | 1190 | 3 (3) | 377 | 443 | 443 | 180 | not met |
| B | 1280 | cart | 763 | 2 (2) | 367 | 501 | 501 | 180 | not met |
| B | 1280 | confirm | 763 | 2 (2) | 367 | 501 | 501 | 180 | not met |
| B | 1280 | element (boxed section) | 1190 | 3 (3) | 377 | 461 | 461 | 180 | not met |
| B | 1280 | element (full-width section) | 1230 | 3 (3) | 390 | 461 | 461 | 180 | not met |
| B | 1280 | offcanvas | 310 | 1 (1) | 310 | 413 | 413 | 180 | n/a |
| B | 390 | auto | 300 | 1 (1) | 300 | 443 | 443 | 180 | not met |
| B | 390 | cart | 300 | 1 (1) | 300 | 459 | 459 | 180 | not met |
| B | 390 | confirm | 300 | 1 (1) | 300 | 459 | 459 | 180 | not met |
| B | 390 | element (boxed section) | 300 | 1 (1) | 300 | 443 | 443 | 180 | not met |
| B | 390 | element (full-width section) | 340 | 1 (1) | 340 | 443 | 443 | 180 | not met |
| B | 390 | offcanvas | 280 | 1 (1) | 280 | 413 | 413 | 180 | n/a |

(The cart and confirm pages use `elMinWidth: 250px` and the automatic block and the element 300 px, all with a 30 px gutter.)

## Compact prototype (injected in the browser, no source change)

Run with `--compact-slider=110,12 --css=<the stylesheet below>`: the sliders get `productboxMinWidth: 110px` and `gutter: 12`, the root gets `mn-recommendations-compact`, and part 1 of the stylesheet hides the parts T4 leaves out of the template (image, name and price remain).

| Theme | Width | Place | Inner width | Per row (slider items) | Box width | Max box height | Highest box content | Image | R7 |
|---|---:|---|---:|---:|---:|---:|---:|---:|---|
| default | 1280 | auto | 1190 | 9 (9) | 122 | 232 | 232 | 90 | met |
| default | 1280 | cart | 763 | 6 (6) | 117 | 232 | 232 | 90 | met |
| default | 1280 | confirm | 763 | 6 (6) | 117 | 232 | 232 | 90 | met |
| default | 1280 | element (boxed section) | 1190 | 9 (9) | 122 | 232 | 232 | 90 | met |
| default | 1280 | element (full-width section) | 1230 | 10 (10) | 112 | 246 | 246 | 90 | met |
| default | 1280 | offcanvas | 310 | 2 (2) | 149 | 219 | 219 | 90 | n/a |
| default | 390 | auto | 300 | 2 (2) | 144 | 205 | 205 | 90 | met |
| default | 390 | cart | 300 | 2 (2) | 144 | 219 | 219 | 90 | met |
| default | 390 | confirm | 300 | 2 (2) | 144 | 219 | 219 | 90 | met |
| default | 390 | element (boxed section) | 300 | 2 (2) | 144 | 205 | 205 | 90 | met |
| default | 390 | element (full-width section) | 340 | 2 (2) | 164 | 205 | 205 | 90 | met |
| default | 390 | offcanvas | 280 | 2 (2) | 134 | 219 | 219 | 90 | n/a |
| A (dark) | 1280 | auto | 1190 | 9 (9) | 122 | 276 | 276 | 90 | **not met** (height) |
| A (dark) | 1280 | cart | 763 | 6 (6) | 117 | 276 | 276 | 90 | **not met** (height) |
| A (dark) | 1280 | confirm | 763 | 6 (6) | 117 | 276 | 276 | 90 | **not met** (height) |
| A (dark) | 1280 | element (boxed section) | 1190 | 9 (9) | 122 | 276 | 276 | 90 | **not met** (height) |
| A (dark) | 1280 | element (full-width section) | 1230 | 10 (10) | 112 | 276 | 276 | 90 | **not met** (height) |
| A (dark) | 1280 | offcanvas | 310 | 2 (2) | 149 | 250 | 250 | 90 | n/a |
| A (dark) | 390 | auto | 300 | 2 (2) | 144 | 222 | 222 | 90 | met |
| A (dark) | 390 | cart | 300 | 2 (2) | 144 | 250 | 250 | 90 | met |
| A (dark) | 390 | confirm | 300 | 2 (2) | 144 | 250 | 250 | 90 | met |
| A (dark) | 390 | element (boxed section) | 300 | 2 (2) | 144 | 222 | 222 | 90 | met |
| A (dark) | 390 | element (full-width section) | 340 | 2 (2) | 164 | 222 | 222 | 90 | met |
| A (dark) | 390 | offcanvas | 280 | 2 (2) | 134 | 250 | 250 | 90 | n/a |
| B | 1280 | auto | 1190 | 9 (9) | 122 | 230 | 230 | 90 | met |
| B | 1280 | cart | 763 | 6 (6) | 117 | 230 | 230 | 90 | met |
| B | 1280 | confirm | 763 | 6 (6) | 117 | 230 | 230 | 90 | met |
| B | 1280 | element (boxed section) | 1190 | 9 (9) | 122 | 230 | 230 | 90 | met |
| B | 1280 | element (full-width section) | 1230 | 10 (10) | 112 | 244 | 244 | 90 | met |
| B | 1280 | offcanvas | 310 | 2 (2) | 149 | 217 | 217 | 90 | n/a |
| B | 390 | auto | 300 | 2 (2) | 144 | 203 | 203 | 90 | met |
| B | 390 | cart | 300 | 2 (2) | 144 | 217 | 217 | 90 | met |
| B | 390 | confirm | 300 | 2 (2) | 144 | 217 | 217 | 90 | met |
| B | 390 | element (boxed section) | 300 | 2 (2) | 144 | 203 | 203 | 90 | met |
| B | 390 | element (full-width section) | 340 | 2 (2) | 164 | 203 | 203 | 90 | met |
| B | 390 | offcanvas | 280 | 2 (2) | 134 | 217 | 217 | 90 | n/a |

### Custom theme A (dark): where R7 is not met, and why

Content height per product shape at 1280 px (highest of the automatic block, the cart and the boxed element):

| Product shape | Default | A (dark) | B |
|---|---:|---:|---:|
| plain price | 191 | 221 | 189 |
| list price, or graduated prices ("From") | 205 | 235 | 203 |
| reference price ("Content: 0.75 litre (€42.60 / 1 litre)") | 219 | **262** | 217 |
| list price and reference price | 232 | **276** | 230 |

R7 is met in custom theme A for every product **without a reference price**. Boxes with a reference price are 262–276 px. Causes, all from the theme:

- the price unit, the reference price and the "incl. VAT plus shipping" link are set in a monospace font with extra letter spacing (≈ 6.6 px per character at 11 px). In a 103 px wide box the reference price takes 3 lines and the tax link 3 lines, against 2 each in the other themes;
- the theme wraps the image in its own element (the "sleeve") with an 18 px bottom margin, plus the image's own 6 px. The compact styles can't address that element without naming theme classes.

The texts can't be shortened or clipped: the reference price and the tax note are price information required next to the price (and R8 requires the same price markup as the full box). Ways out, none chosen here: a theme-side compact rule for its sleeve margin and font (−20 to −30 px, theme work, outside this plugin); or a smaller image (80 px saves 10 px, not enough alone). With the 1280 px numbers above, the gap is 12–26 px.

## Proposed compact constants

| Constant | Value | Why |
|---|---|---|
| `productboxMinWidth` | **110px** | with the gutter 122 px per item: 6 per row down to 732 px inner width (cart/confirm have 763 px, 31 px headroom); 2 per row down to 244 px (390 px windows give 300 px). 9 per row in the automatic block, 10 in a full-width section at 1280 px |
| `gutter` | **12** | a smaller gutter gives the boxes the width; 12 px still separates bordered cards |
| image height cap | **90px** (`height` + `max-height` on the image, `object-fit: contain`, `aspect-ratio: auto`, `flex: 0 0 auto`) | 100 px gave up to 260 px in the default theme for the reference-price shapes; with 90 px the highest box is 232 px in the default theme (246 px at 112 px box width in a full-width section) and 230/244 px in theme B |
| card padding | card `0`, card body `0.375rem` | 6 px around the content; resets the checkout card padding of both custom themes |
| name | `0.8125rem`, `line-height: 1.25`, at most 2 lines (`-webkit-line-clamp: 2`, `max-height: 2.5em`), `height: auto`, `min-height: 0` | 2 lines of a long name stay readable at 100–110 px width |
| price texts | price `0.9375rem` on its own line; price unit, "From", cheapest price, list price `0.6875rem`, `line-height: 1.25`, no fixed heights or margins; list price on its own line; the saving percentage hidden (decoration, not required); tax link `0.625rem !important` (core sets it with `fs-6`, which is `!important`), as a block | the price block is core's (R8); only spacing and size change |
| product info | `padding: 0` | theme B adds 16 px above the name |
| specificity | prefix `.mn-recommendations.mn-recommendations-compact .product-slider-item` (0,3,0); card padding with `.card.product-box > .card-body` (0,6,0) | themes load after plugin styles (finding 3), their checkout rules reach 0,5,0 (finding 4) |

Selectors stay free of `:has()` (LRN-0010). Neither custom theme uses `@extend`, and the rules need no attribute selectors.

### The prototype stylesheet (as measured)

Part 1 only emulates the parts selection; T4 does this in the template. Part 2 is the proposal for `base.scss`.

```css
/* 1. emulate the parts image+name+price (T4 leaves these blocks out in the template) */
.mn-recommendations-compact .product-box .product-badges,
.mn-recommendations-compact .product-box .product-wishlist,
.mn-recommendations-compact .product-box .product-rating,
.mn-recommendations-compact .product-box .product-variant-characteristics,
.mn-recommendations-compact .product-box .product-description,
.mn-recommendations-compact .product-box .product-action { display: none !important; }

/* 2. proposed compact styles */
.mn-recommendations.mn-recommendations-compact .product-slider-item .card.product-box { padding: 0; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .card.product-box > .card-body { padding: 0.375rem; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-image-wrapper { flex: 0 0 auto; height: 90px; aspect-ratio: auto; padding: 0; margin: 0 0 0.375rem; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-image { width: 100%; height: 100%; max-height: 90px; object-fit: contain; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-info { padding: 0; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-name { display: -webkit-box; height: auto; min-height: 0; max-height: 2.5em; margin: 0 0 0.25rem; overflow: hidden; font-size: 0.8125rem; line-height: 1.25; -webkit-line-clamp: 2; -webkit-box-orient: vertical; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-price-info { margin-top: 0; padding-top: 0; font-size: 0.6875rem; line-height: 1.25; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-price-unit { height: auto; min-height: 0; margin: 0; font-size: 0.6875rem; line-height: 1.25; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-price-wrapper { font-size: 0.6875rem; line-height: 1.25; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-cheapest-price { min-height: 0; margin: 0; font-size: 0.6875rem; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-price { display: block; min-height: 0; margin-top: 0; font-size: 0.9375rem; line-height: 1.3; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .list-price { display: block; font-size: 0.6875rem; line-height: 1.25; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .list-price-percentage { display: none; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-price-tax-link { display: block; padding: 0; text-align: left; font-size: 0.625rem !important; line-height: 1.25; }
```

Not covered by the prototype, left to T4: the `stretched-link::after` height and the whole-card link modifier (R6), the compact `sizes` for thumbnails, and the empty stretched link without the name. Add their height effect to a T4/T6 re-measurement.

## Performance baseline for T6

Not re-run in T3. `tests/perf/measure.php` deletes and restores the main sales channel's placement settings while it measures, and the prod run switches the shared shop to `APP_ENV=prod`. During T3, other tasks ran integration suites and browser checks in the same shop, so the run would have broken their tests (LRN-0003). The run must happen in a slot when no other task uses the shop, at the latest as T6's first step: T6 compares each compact case with its FEAT-0001 counterpart in the same run anyway (LRN-0009).

The last FEAT-0001 numbers for the five cases (`APP_ENV=prod`, N = 30, median ms; `docs/performance.md`):

| Case | Without | With | Delta |
|---|---:|---:|---:|
| `cart-ruleBased` | 161.1 | 239.8 | +78.6 |
| `offcanvas-alsoBought` | 133.2 | 144.0 | +10.7 |
| `confirm-ruleBased` | 225.0 | 302.7 | +77.7 |
| `pdp-ruleBased-fixed` | 79.0 | 96.2 | +17.2 |
| `widget-auto` | 20.1 | 42.0 | +21.9 |
