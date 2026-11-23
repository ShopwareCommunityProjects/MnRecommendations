---
id: FEAT-0002
status: approved
owner: m.naczenski
created: 2026-11-23
related: [FEAT-0001]
---
# Display and admin polish

## Problem (WHY)
Since FEAT-0001, recommendations always use the shop's full product box (image, name, variant information, price, add-to-cart button). In the automatic recently-viewed block above the footer this is too much: the boxes are tall and only about 3 products are visible at a glance, so the block takes a lot of space for little value. Only the Shopping Experiences element lets the merchandiser change the box layout (standard, image, minimal) and the minimum width; the automatic block and the cart, off-canvas and checkout placements have no layout settings at all.

The setup detail page in the administration also looks different from the core modules merchandisers know: it is one long page of stacked cards, while comparable modules such as the promotion detail page split their content into tabs and follow the core layout. This makes the module feel foreign and harder to scan.

Evidence: the owner's review of the live shop and the administration after the FEAT-0001 release (2026-11-23).

If we do nothing: merchandisers either accept a block that dominates every page or switch the automatic block off, and the module keeps looking unlike the rest of the administration.

## Target users and context
- **Merchandiser** (primary): decides how recommendations look per place and edits setups in the administration.
- **Shopper**: sees more products at a glance in compact places.
- **Extension developer**: third-party placements can offer the same box settings (FEAT-0001 is a public foundation).

## Goals and success metrics
- In compact mode with image, name and price, at least 6 products are visible in one row at a 1280 px wide window, and each box is at most 250 px high.
- On a 390 px wide window, at least 2 compact products are visible in one row.
- Nothing changes in an existing shop until a merchandiser changes a setting.
- The setup detail page follows the structure of the core promotion detail page (checked side by side at 1280 px).

## Non-goals
- New recommendation types, tracking, personalization, AI (backlog FEAT-0003 to FEAT-0006, see specs/INDEX.md).
- Changing the shop's own product box or the theme.
- Box settings per setup (the setting belongs to the place where recommendations are shown).
- A visual redesign beyond aligning with the core administration.

## Requirements (WHAT)
**Configurable product box**
- R1: Wherever recommendations are shown, the merchandiser can choose which parts a product box shows: image, name, price, rating, variant characteristics, add-to-cart button. Name and image cannot both be switched off.
- R2: The merchandiser can choose between the normal size and a **compact** size for the boxes.
- R3: The settings of R1 and R2 are available per Shopping Experiences element.
- R4: The settings of R1 and R2 are available per placement and sales channel for the automatic recently-viewed block, the cart, the off-canvas cart and the checkout, next to the existing setup and active settings.
- R5: Without a saved setting, every place looks exactly as in FEAT-0001: full boxes everywhere, the off-canvas cart as today.
- R6: A product box without an add-to-cart button links to the product; clicking it opens the product page.
- R7: Compact boxes with image, name and price: at least 6 visible per row at 1280 px window width, each at most 250 px high; at least 2 per row at 390 px.
- R8: Prices in compact and reduced boxes follow the same rules as full boxes (customer-group prices, list prices, currency).
- R9: Placements added by other extensions can offer the same box settings; this is part of the documented public contract.

**Administration aligned with core**
- R10: The setup detail page has the structure of the core promotion detail page: the setup name as page title (or "New setup"), Cancel and Save in the smart bar, the language switch, and the content split into tabs (at least "General" and "Configuration").
- R11: Cards, fields and spacing on the setup detail page, the setups list and the placements tab use the core administration components and widths without own styling that deviates from core.
- R12: The setups list and the placements tab follow the structure of the core promotion list (smart bar, listing, tabs placement).
- R13: All new texts exist in English and German.

## Acceptance criteria
- R1: Given an element with only image, name and price selected, then the boxes show exactly those parts; given name and image both switched off, then saving is refused with a message.
- R2: Given compact selected, then boxes render in the compact size; given normal, as today.
- R3: Given two elements on one page with different box settings, then each shows its own settings.
- R4: Given the automatic block in sales channel S1 set to compact with image, name and price, and S2 not changed, then S1 shows compact boxes and S2 full boxes; the same holds for cart, off-canvas and checkout.
- R5: Given a shop updated from FEAT-0001 without changing any setting, then every page renders the same boxes as before (compared on product, category, cart, off-canvas, confirm and a page with the automatic block).
- R6: Given a box without add-to-cart button, when the shopper clicks it, then the product page opens.
- R7: Given compact with image, name and price, at 1280 px at least 6 products are visible in one row and no box is higher than 250 px; at 390 px at least 2 per row.
- R8: Given a customer group with special prices, then compact boxes show the same price as full boxes for the same product.
- R9: Given the example extension's placement, then the merchandiser can set its box settings and they apply; the documentation lists the settings as public.
- R10: Given the setup detail page and the promotion detail page side by side at 1280 px, then both show the title, smart bar buttons, language switch and tabs in the same places; the setup's fields are split into the "General" and "Configuration" tabs.
- R11: Given the pages at 1280 px, then card widths and spacing match the promotion pages; no plugin stylesheet changes core component widths or spacing.
- R12: Given the setups list and the promotion list side by side, then smart bar, listing and tabs are in the same places.
- R13: Given the administration in German and English, then every new text is translated.

## Constraints and dependencies
- Builds on FEAT-0001 (public contract, placements, CMS element); changes must stay backward compatible with the FEAT-0001 contract (ADR-0007).
- Shopware 6.7 administration (core promotion module as visual reference).
- Must keep R28 of FEAT-0001: at most +100 ms per placement.
- Theme compatibility: the shop's custom themes must keep compiling (LRN-0010).

## Open questions
- Should "compact" also be offered as a choice in the core product slider of other plugins? Out of scope unless asked.
- Does the placements tab need a preview of the box settings? Not required by this PRD.

## Decision log
- 2026-11-23: Iteration 2 of FEAT-0001 split into backlog FEAT-0003 (curated lists, upsell), FEAT-0004 (tracking), FEAT-0005 (personalized, after 0004), FEAT-0006 (AI/Copilot). (user)
- 2026-11-23: Box content configurable (image, name, price, rating, variant characteristics, add-to-cart) plus compact size, per element and per placement and sales channel; defaults unchanged. (user)
- 2026-11-23: Success target: ≥6 per row at 1280 px, ≤250 px high; ≥2 per row at 390 px. (user)
- 2026-11-23: Setup detail page aligned with the core promotion detail page. (user)
