# Measurements: slider geometry and compact constants (FEAT-0002, T3)

Measured on 2026-11-23/24 in the dev shop (Shopware 6.7.16, `APP_ENV=dev`, headless Chromium 131 via `playwright-core` 1.49) with `tests/visual/measure-boxes.mjs` on a throwaway storefront sales channel (setup, method and teardown: `tests/visual/README.md`). Themes: the default theme, **custom theme A (dark)** and **custom theme B**, each assigned only to the throwaway channel. Plugin code at commit `4dcdbea` (FEAT-0001 templates, unchanged).

Two rounds:
- **Round 1** (English): today's boxes in all three themes, and a first compact prototype. Its catalogue had 16 products (plain, list price, graduated prices, reference price, list + reference price), 12 rendered per place.
- **Round 2** (after review; English and German, default theme and custom theme B): the final compact prototype on a catalogue with all price shapes below. Custom theme A was not re-measured: its reference-price height is fixed in that theme (architecture "Resolved" 9, task T15).

Price shapes in round 2 (each a product of the catalogue; 18 products are recommended per place, so "per row" is never limited by the number of products, and the height check covers every shape, also outside the first row):

| Shape | Product |
|---|---|
| plain price | most products |
| list price | sale price with a struck list price |
| graduated prices | "From" price (rule "Always valid") |
| reference price | "Content: 0.75 litre (€42.60 / 1 litre)" |
| list + reference price | both |
| list + regulation price | sale price, list price and "Lowest price (last 30 days)" |
| regulation + reference price | the highest box in every theme and language |
| parent with variants of different prices | the recommendation shows the **parent**, whose box shows its plain price; a variant's "Variants from" line is only rendered for a variant listed by itself, which the recommendation types don't do. Out of scope; height as plain price |

## R7 scope

R7 (≥ 6 per row at 1280 px, ≤ 250 px per box; ≥ 2 per row at 390 px) is defined for compact boxes with **image, name and price, without add-to-cart** (architecture "Resolved" 13). The 240 px design target below is for the same parts. R7 applies to the automatic block, the cart and confirm main column (≈ 763 px inner width at 1280 px), and the element in boxed and full-width sections; not to the off-canvas cart or elements in sidebar sections (architecture, "Resolved" 2). The off-canvas cart is measured for information only.

"Full-width element" is measured twice: in a **boxed** section (the default; the element spans the page container) and in a **full-width** section (the element spans the window).

## Findings that change the plan's assumptions

1. **The cart and the confirm page are not full container width.** The placement sits in the page's main column: 813 px root, **763 px inner width** at 1280 px (the automatic block and a boxed element: 1190 px; a full-width section: 1230 px). Six boxes per row in the cart therefore need `productboxMinWidth + gutter ≤ 127 px`. The architecture's starting point (140–150 px min width, 16 px gutter) gives only 4 per row in the cart and on the confirm page.
2. **At 390 px every place has 300 px inner width** (340 px in a full-width section): the container padding plus the slider's 25 px "nav outside" padding on each side. Two per row need `productboxMinWidth + gutter ≤ 150 px`.
3. **Theme styles load after plugin styles.** Both custom themes list their styles in `theme.json` as separate entries: `overrides.scss`, then `@Storefront`, then their own `base.scss`. The default theme's style list ends with `@Plugins`, so the compiled order is: theme variables, Storefront, the plugins' SCSS (this plugin's `base.scss` included), and only then the custom theme's own SCSS. A compact rule with the same specificity as a theme rule therefore loses. Every compact rule needs strictly higher specificity than the theme rule it overrides. The prefix `.mn-recommendations.mn-recommendations-compact .product-slider-item` (0,3,0) is enough for every rule measured here.
4. **Checkout card rules leak into product boxes.** Both custom themes style `.checkout .checkout-main .card:not(.checkout-product-table)` (theme B: padding on the card; theme A: padding on `> .card-body`, specificity 0,5,0). The recommendation boxes in the cart and on the confirm page are such cards, so they get 40–45 px less content width there. Compact must reset the padding of `.card.product-box` and its `> .card-body` with the prefix above (0,6,0). The normal-size boxes keep this today (FEAT-0001 behaviour, not changed by R5).
5. **Core gives the image wrapper `flex: 1 0 180px`.** In a theme that makes the card body a flex column (theme B), `height` on the image wrapper is ignored and it stays 180 px tall. Compact must set `flex: 0 0 auto` together with the height.
6. **Core reserves fixed heights** for parts a compact box doesn't show: rating 25 px (`min-height`, even when empty), variant characteristics 48 px, description 72 px, price unit 36 px plus a 32 px margin, cheapest price 20 px plus 32 px. Today's default box is 709 px high; compact must zero these.
7. **R6 click (information for T4/T6):** today a click on the price area of a box opens nothing (all themes). With the prototype compact styles the click on the price opened the product page in all three themes, because the name's `stretched-link::after` now happens to cover the short card. T4 still needs the explicit whole-card modifier from the architecture; this is not a proof of R6.

## Today's boxes (FEAT-0001, no setting changed; round 1, English)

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

## Compact prototype, round 2 (final; injected in the browser, no source change)

Run with `--compact-slider=110,12 --css=<the stylesheet below>` (see `tests/visual/README.md`): the sliders get `productboxMinWidth: 110px` and `gutter: 12`, the root gets `mn-recommendations-compact`, and part 1 of the stylesheet hides the parts T4 leaves out of the template (image, name and price remain). "Max box height shown" is the highest box of the visible row as shown; "Highest box, all products" the content height of every recommended product at the same box width. R7's height check uses the larger of the two.

| Theme | Language | Width | Place | Inner width | Per row (slider items) | Box width | Max box height shown | Highest box, all products | R7 |
|---|---|---:|---|---:|---:|---:|---:|---:|---|
| default | en-GB | 1280 | auto | 1190 | 9 (9) | 122 | 210 | 224 | met |
| default | en-GB | 1280 | cart | 763 | 6 (6) | 117 | 210 | 224 | met |
| default | en-GB | 1280 | confirm | 763 | 6 (6) | 117 | 210 | 224 | met |
| default | en-GB | 1280 | element (boxed section) | 1190 | 9 (9) | 122 | 210 | 224 | met |
| default | en-GB | 1280 | element (full-width section) | 1230 | 10 (10) | 112 | 210 | 224 | met |
| default | en-GB | 1280 | offcanvas | 310 | 2 (2) | 149 | 183 | 210 | n/a |
| default | en-GB | 390 | auto | 300 | 2 (2) | 144 | 183 | 224 | met |
| default | en-GB | 390 | cart | 300 | 2 (2) | 144 | 197 | 224 | met |
| default | en-GB | 390 | confirm | 300 | 2 (2) | 144 | 197 | 224 | met |
| default | en-GB | 390 | element (boxed section) | 300 | 2 (2) | 144 | 183 | 224 | met |
| default | en-GB | 390 | element (full-width section) | 340 | 2 (2) | 164 | 183 | 210 | met |
| default | en-GB | 390 | offcanvas | 280 | 2 (2) | 134 | 197 | 224 | n/a |
| default | de-DE | 1280 | auto | 1190 | 9 (9) | 122 | 210 | 238 | met |
| default | de-DE | 1280 | cart | 763 | 6 (6) | 117 | 210 | 238 | met |
| default | de-DE | 1280 | confirm | 763 | 6 (6) | 117 | 210 | 238 | met |
| default | de-DE | 1280 | element (boxed section) | 1190 | 9 (9) | 122 | 210 | 238 | met |
| default | de-DE | 1280 | element (full-width section) | 1230 | 10 (10) | 112 | 210 | 238 | met |
| default | de-DE | 1280 | offcanvas | 310 | 2 (2) | 149 | 197 | 224 | n/a |
| default | de-DE | 390 | auto | 300 | 2 (2) | 144 | 183 | 224 | met |
| default | de-DE | 390 | cart | 300 | 2 (2) | 144 | 197 | 224 | met |
| default | de-DE | 390 | confirm | 300 | 2 (2) | 144 | 197 | 224 | met |
| default | de-DE | 390 | element (boxed section) | 300 | 2 (2) | 144 | 183 | 224 | met |
| default | de-DE | 390 | element (full-width section) | 340 | 2 (2) | 164 | 183 | 210 | met |
| default | de-DE | 390 | offcanvas | 280 | 2 (2) | 134 | 197 | 238 | n/a |
| B | en-GB | 1280 | auto | 1190 | 9 (9) | 122 | 208 | 222 | met |
| B | en-GB | 1280 | cart | 763 | 6 (6) | 117 | 208 | 222 | met |
| B | en-GB | 1280 | confirm | 763 | 6 (6) | 117 | 208 | 222 | met |
| B | en-GB | 1280 | element (boxed section) | 1190 | 9 (9) | 122 | 208 | 222 | met |
| B | en-GB | 1280 | element (full-width section) | 1230 | 10 (10) | 112 | 208 | 222 | met |
| B | en-GB | 1280 | offcanvas | 310 | 2 (2) | 149 | 181 | 208 | n/a |
| B | en-GB | 390 | auto | 300 | 2 (2) | 144 | 181 | 222 | met |
| B | en-GB | 390 | cart | 300 | 2 (2) | 144 | 195 | 222 | met |
| B | en-GB | 390 | confirm | 300 | 2 (2) | 144 | 195 | 222 | met |
| B | en-GB | 390 | element (boxed section) | 300 | 2 (2) | 144 | 181 | 222 | met |
| B | en-GB | 390 | element (full-width section) | 340 | 2 (2) | 164 | 181 | 208 | met |
| B | en-GB | 390 | offcanvas | 280 | 2 (2) | 134 | 195 | 222 | n/a |
| B | de-DE | 1280 | auto | 1190 | 9 (9) | 122 | 208 | 236 | met |
| B | de-DE | 1280 | cart | 763 | 6 (6) | 117 | 208 | 236 | met |
| B | de-DE | 1280 | confirm | 763 | 6 (6) | 117 | 208 | 236 | met |
| B | de-DE | 1280 | element (boxed section) | 1190 | 9 (9) | 122 | 208 | 236 | met |
| B | de-DE | 1280 | element (full-width section) | 1230 | 10 (10) | 112 | 208 | 236 | met |
| B | de-DE | 1280 | offcanvas | 310 | 2 (2) | 149 | 195 | 222 | n/a |
| B | de-DE | 390 | auto | 300 | 2 (2) | 144 | 181 | 222 | met |
| B | de-DE | 390 | cart | 300 | 2 (2) | 144 | 195 | 222 | met |
| B | de-DE | 390 | confirm | 300 | 2 (2) | 144 | 195 | 222 | met |
| B | de-DE | 390 | element (boxed section) | 300 | 2 (2) | 144 | 181 | 222 | met |
| B | de-DE | 390 | element (full-width section) | 340 | 2 (2) | 164 | 181 | 208 | met |
| B | de-DE | 390 | offcanvas | 280 | 2 (2) | 134 | 195 | 236 | n/a |

**Result:** R7 is met in every R7 place, in both languages, in the default theme and custom theme B. The highest box is **238 px** (default theme, German, regulation + reference price), so every shape stays within the 240 px design target (2 px margin) and 12 px below R7's 250 px. All other shapes are 224 px or less.

Height per shape, the highest of all R7 places at 1280 px:

| Shape | default en-GB | default de-DE | B en-GB | B de-DE |
|---|---:|---:|---:|---:|
| plain price, parent with variants | 169 | 169 | 167 | 167 |
| list price; graduated prices ("From") | 183 | 183 | 181 | 181 |
| reference price | 197 | 197 | 195 | 195 |
| list + reference price | 210 | 210 | 208 | 208 |
| list + regulation price | 197 | 210 | 195 | 208 |
| regulation + reference price | 224 | **238** | 222 | 236 |

German adds one line to the regulation price ("Niedrigster Preis (letzte 30 Tage): …") at box widths of 112–122 px. At 390 px (box width 144 px) every shape fits one line more and stays at 224 px or less.

The margin is thin for the worst shape. **T4 and T6 must re-measure** with the real template and SCSS (`measure-boxes.mjs` in both languages, all three themes): the template adds the R6 whole-card link and may change the price block's spacing.

### Informational (not an R7 case): reference-price label and add-to-cart

Default theme, German, the round-2 prototype otherwise unchanged, cart and elements; highest box over all products:

| Variant | 1280 px (box 112–122 px) | 390 px (box 144 px) |
|---|---:|---|
| image + name + price, label hidden (the R7 case above) | 238 | 224 |
| image + name + price, label shown | 238 | 224 |
| image + name + price + add-to-cart, label shown (core's buy button and its margins, no compact styling for it) | 366 | 318 |

Worst shape in every row: regulation + reference price. The label fits on the line of the quantity, so it adds no height. Add-to-cart adds about 128 px at 1280 px: core's button (40 px high, 20 px margin) wraps "In den Warenkorb" to two lines in a 104–114 px wide box. Compact boxes with add-to-cart are outside R7 ("Resolved" 13); if they should be shorter, T4 would need compact styles for the button, which this prototype doesn't propose.

The prototype measured in round 2 hid the label in all boxes (stylesheet above, before this decision); the numbers above show the decision doesn't change R7.

### Custom theme A (dark), round 1

Round 1 measured custom theme A with the first prototype (90 px image, 0.375rem padding, no regulation-price shapes): 9 per row (auto, boxed element), 10 (full-width section), 6 (cart, confirm), 2 at 390 px; boxes 221 px (plain), 235 px (list price, "From"), 262 px (reference price), 276 px (list + reference price). Cause of the reference-price height: the theme sets the price unit, reference price and tax link in a monospace font with letter spacing (3 lines each in a 103 px box) and wraps the image in its own element with an 18 px margin, which plugin CSS can't reach without naming theme classes. Fixed in that theme (architecture "Resolved" 9, task T15).

### Round 1 for comparison

The first prototype (90 px image, 0.375rem card padding, unit label shown, regulation price unstyled) gave 230–246 px for the round-1 shapes in the default theme and theme B (English). With the regulation shapes added it gave up to 310 px (English, full-width section): core sets the regulation line in the main price's font size after a `<br>`. Round 2 fixes this with the regulation-price rules and gains the rest from the smaller image and padding.

## Proposed compact constants

| Constant | Value | Why |
|---|---|---|
| `productboxMinWidth` | **110px** | with the gutter 122 px per item: 6 per row down to 732 px inner width (cart/confirm have 763 px, 31 px headroom, which also covers a classic 17 px scrollbar); 2 per row down to 244 px (390 px windows give 300 px). 9 per row in the automatic block and a boxed element, 10 in a full-width section at 1280 px. A box is never narrower than the min width, so 110 px is also the narrowest box at any window width |
| `gutter` | **12** | a smaller gutter gives the boxes the width; 12 px still separates bordered cards |
| image height cap | **72px** (`height` and `max-height`, `object-fit: contain`, `aspect-ratio: auto`, `flex: 0 0 auto`) | 90 px gave 252 px (German, regulation + reference price) and 80 px 246 px; 72 px gives 238 px |
| card padding | card `0`, card body `0.25rem` | 4 px around the content (more text width); resets the checkout card padding of both custom themes |
| name | `0.8125rem`, `line-height: 1.25`, at most 2 lines (`-webkit-line-clamp: 2`, `max-height: 2.5em`), `height: auto`, `min-height: 0` | 2 lines of a long name stay readable at 100–110 px width |
| price texts | price `0.9375rem` on its own line; price unit, "From", cheapest price, list price, regulation price `0.6875rem`, `line-height: 1.25`, no fixed heights or margins; list price on its own line; regulation line without its `<br>` and in the small size; the saving percentage hidden (architecture "Resolved" 10); tax link `0.625rem !important` (core sets it with `fs-6`, which is `!important`), as a block | the price block is core's (R8); only spacing and size change. The reference price, the regulation price and the tax note stay complete (required price information) |
| unit label | the label "Content:"/"Inhalt:" before the reference quantity may be hidden **only when the add-to-cart part is off** (architecture "Resolved" 13); with add-to-cart on it stays. The quantity and the reference price always stay | measured: showing the label costs **0 px** at the R7 box widths (German, worst shape 238 px with and without it; see "Informational" below). **Recommendation: don't hide it at all**, which needs no hook. If T4 hides it anyway, it needs a modifier for "add-to-cart is off"; assumed here: the R6 whole-card-link modifier on the box, `.product-box.mn-recommendations-box-link` (name assumed, T4 owns it) |
| product info | `padding: 0` | theme B adds 16 px above the name |
| specificity | prefix `.mn-recommendations.mn-recommendations-compact .product-slider-item` (0,3,0); card padding with `.card.product-box > .card-body` (0,6,0) | themes load after plugin styles (finding 3), their checkout rules reach 0,5,0 (finding 4) |

Selectors stay free of `:has()` (LRN-0010). Neither custom theme uses `@extend`, and the rules need no attribute selectors.

### The prototype stylesheet (as measured in round 2)

Part 1 only emulates the parts selection; T4 does this in the template. Part 2 is the proposal for `base.scss`.

```css
/* 1. emulate the parts image+name+price (T4 leaves these blocks out in the template) */
.mn-recommendations-compact .product-box .product-badges,
.mn-recommendations-compact .product-box .product-wishlist,
.mn-recommendations-compact .product-box .product-rating,
.mn-recommendations-compact .product-box .product-variant-characteristics,
.mn-recommendations-compact .product-box .product-description,
.mn-recommendations-compact .product-box .product-action { display: none !important; }

/* 2. proposed compact styles. Prefix .mn-recommendations.mn-recommendations-compact .product-slider-item (0,3,0):
      themes load after plugin styles, so every rule must be MORE specific than the theme's rule. */
.mn-recommendations.mn-recommendations-compact .product-slider-item .card.product-box { padding: 0; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .card.product-box > .card-body { padding: 0.25rem; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-image-wrapper { flex: 0 0 auto; height: 72px; aspect-ratio: auto; padding: 0; margin: 0 0 0.375rem; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-image { width: 100%; height: 100%; max-height: 72px; object-fit: contain; }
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
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-price.with-regulation-price { font-size: 0.6875rem; line-height: 1.25; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .product-price.with-regulation-price br { display: none; }
/* only when add-to-cart is off ("Resolved" 13); measured gain 0 px, so T4 may leave this rule out.
   Assumes T4's R6 modifier on the box for "no add-to-cart" (name assumed: mn-recommendations-box-link). */
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box.mn-recommendations-box-link .product-unit-label { display: none; }
.mn-recommendations.mn-recommendations-compact .product-slider-item .product-box .regulation-price { font-size: 0.6875rem; line-height: 1.25; }
```

Not covered by the prototype, left to T4: the `stretched-link::after` height and the whole-card link modifier (R6), the compact `sizes` for thumbnails, and the empty stretched link without the name. Their height effect is part of the T4/T6 re-measurement.

## Performance baseline for T6

Not run in T3. `tests/perf/measure.php` deletes and restores the main sales channel's placement settings while it measures, and the prod run switches the shared shop to `APP_ENV=prod`, so it needs a slot in which no other task uses the shop (LRN-0003). T6 records the baseline in such a slot and compares each compact case with its FEAT-0001 counterpart in the same run (LRN-0009).

The last FEAT-0001 numbers for the five cases (`APP_ENV=prod`, N = 30, median ms; `docs/performance.md`):

| Case | Without | With | Delta |
|---|---:|---:|---:|
| `cart-ruleBased` | 161.1 | 239.8 | +78.6 |
| `offcanvas-alsoBought` | 133.2 | 144.0 | +10.7 |
| `confirm-ruleBased` | 225.0 | 302.7 | +77.7 |
| `pdp-ruleBased-fixed` | 79.0 | 96.2 | +17.2 |
| `widget-auto` | 20.1 | 42.0 | +21.9 |
