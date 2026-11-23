---
id: FEAT-0001
status: approved
owner: m.naczenski
created: 2026-11-23
related: []
---
# Recommendations foundation

## Problem (WHY)
Shopware 6 only offers basic recommendations: cross-selling maintained per product on the product detail page, either as a manual list or as a dynamic product group. There is no central place where a merchandiser defines recommendations once and reuses them across the shop, and there are no contextual recommendations such as "recently viewed" or "customers also bought".

Consequences today:
- Merchandisers maintain cross-selling product by product; a catalogue of thousands of products cannot be covered by hand.
- Recommendations appear only on the product detail page. Cart, off-canvas cart, checkout, listings and landing pages show none, although these are the places where basket value is decided.
- Shoppers lose track of products they looked at before.

Evidence: requests on the Shopware feedback board for recently viewed products, customers-also-bought and recommendations outside the product page (links to be added by the owner). Competing platforms (Shopify, commercetools, Emporix) offer recommendation features.

If we do nothing: merchants keep using third-party recommendation extensions or none at all, and Shopware has no shared foundation that later features (personalization, AI, a Copilot skill) can build on.

## Target users and context
- **Merchandiser** (primary): sets up recommendations in the administration, per category and per product, without developer help.
- **Shopper** (guest or logged-in customer): sees the recommendations in the storefront.
- **Extension developer** (secondary): like MnMultiDelivery, this is a public reference extension and foundation. Developers add their own recommendation types and placements on top of it.

## Goals and success metrics
- Merchandisers can give every product in a category the same recommendations with one setting instead of one setting per product.
- The same recommendation setup can be shown in every first-release placement without being configured again per placement.
- Recently viewed, customers also bought and rule-based recommendations work as specified in the acceptance criteria.
- The second-iteration types (see Non-goals) can be added without changing how merchandisers' existing first-release setups behave.
- Success for the first release is measured against the acceptance criteria and the feedback-board requests they answer. In-product metrics follow with tracking in iteration 2.

## Non-goals
First release does **not** include the following. They are planned for **iteration 2** and documented here so that the foundation is prepared for them:
- **Manual reusable lists:** a merchandiser-curated list of products that can be assigned to many products, categories and placements.
- **Personalized recommendations:** based on the individual shopper's history (viewed, bought, basket).
- **Upsell:** "a better or more expensive version of this product".
- **Tracking:** impressions, clicks and revenue from recommended products, per placement and per recommendation setup, shown to the merchandiser.
- **AI and Copilot:** AI-generated recommendations or a Copilot skill that creates or explains recommendation setups.

Not planned at all:
- Changing or replacing Shopware's existing cross-selling. It keeps working unchanged next to this feature.
- Recommendations in e-mails, documents or the Store API for third-party frontends beyond what the storefront placements need.

## Requirements (WHAT)
**Recommendation types**
- R1: **Recently viewed.** The storefront remembers the products a shopper has viewed and can show them as recommendations.
- R2: Recently viewed is only recorded and shown after the shopper has given cookie consent for it. Without consent nothing is recorded and the recommendation shows nothing.
- R3: Recently viewed holds at most 20 products per shopper, newest first, without duplicates. A product is forgotten 30 days after it was last viewed.
- R4: For guests the list is kept on the device for the 30 days. For logged-in customers the list is the same on every device they log in on.
- R5: When a guest logs in, the guest list and the customer's list are merged (newest first, no duplicates, at most 20).
- R6: Products that are no longer available are never shown in recently viewed: inactive, deleted, or not visible in the current sales channel. The product currently being viewed is not shown in its own recently-viewed recommendation.
- R7: **Customers also bought.** For a product, recommend the products that were ordered together with it in the same order, in the same sales channel, within the last 90 days, ranked by the number of shared orders.
- R8: A product is only recommended as "customers also bought" if it appears together with the current product in at least 3 orders. If fewer products meet this threshold than the placement needs, the remaining slots are filled with the rule-based recommendations configured for that product (R9), if any.
- R9: **Rule-based.** The merchandiser builds a recommendation from one or more of these rules: same category, same manufacturer, shared property (the merchandiser chooses which property group, e.g. colour or material), price range relative to the current product (percentage above and below, or "cheaper only" / "more expensive only"), same tag.
- R10: The merchandiser can optionally exclude out-of-stock products and products already in the shopper's cart from any recommendation type.
- R11: No recommendation ever shows the current product itself, an inactive product, or a product not visible in the current sales channel.

**Setup by the merchandiser**
- R12: The merchandiser creates named recommendation setups in the administration (type, rules, exclusions, maximum number of products) and can reuse each setup in several places.
- R13: The merchandiser can assign recommendation setups to a category. Every product in that category, and in its subcategories, uses them unless something more specific is set.
- R14: A subcategory inherits its parent's setting unless it has its own. A product's own setting replaces the category setting completely (no combining).
- R15: For each product the administration shows which setting applies and where it comes from (own, category name, or none).

**Placements**
- R16: A **Shopping Experiences element** shows a recommendation setup and can be placed on product detail pages, listing/category pages and landing pages. Apart from the cart, checkout (R17, R18) and the automatic recently-viewed block (R29), recommendations appear only where this element is placed in a layout. Setups assigned to categories and products (R13) are shown through this element: it either shows a fixed setup or "the setup assigned to the current product". To show no recommendations for one product, the merchandiser gives that product a layout without the element. Types that need a current product (customers also bought, rule-based) show nothing on pages without one, such as listings and landing pages.
- R17: The **cart page and off-canvas cart** can show a recommendation setup, based on the products in the cart.
- R18: The **checkout** (confirm page) can show a recommendation setup, based on the products in the cart.
- R19: The merchandiser decides per placement which setup is shown and per sales channel whether the cart, off-canvas and checkout placements are active.
- R20: When a recommendation has no products to show, the placement shows nothing (no empty heading or box).
- R21: Shown products use the shop's normal product presentation (price incl. customer-group and sales-channel pricing, availability, add to cart), and adding to cart from a recommendation behaves like adding from a listing.

**Foundation for extensions and iteration 2**
- R22: Other extensions can add their own recommendation types; these appear as options in the merchandiser's setup like the built-in ones.
- R23: Other extensions can add their own placements that use the merchandiser's setups.
- R24: The iteration-2 types (manual lists, personalized, upsell) and tracking can be added as new types or additions without changing the behaviour of setups merchandisers created in the first release.
- R25: The extension's public contract (what other extensions may rely on) is documented, including a versioning promise like MnMultiDelivery's.

**General**
- R26: All merchandiser-facing texts are available in English and German; recommendation headings are translatable per language.
- R27: Recommendations respect the sales channel's language, currency, customer group and product visibility.
- R29: **Automatic recently viewed.** Per sales channel the merchandiser can switch on an automatic recently-viewed block that appears above the footer on every storefront page except the checkout (confirm and finish pages) and the customer account, without placing a Shopping Experiences element. The merchandiser chooses which recently-viewed setup it uses. It is off after installation. A page that already contains a recently-viewed Shopping Experiences element does not show the automatic block as well.
- R28: Showing recommendations must not make product, cart or checkout pages noticeably slower: a page with one recommendation placement may take at most 100 ms longer (server time, median) than the same page without it, measured on a catalogue of at least 10,000 products and 50,000 orders.

## Acceptance criteria
- R1: Given a shopper with consent who views products A, B, C, when they open product D, then a recently-viewed recommendation on D shows C, B, A in that order.
- R2: Given a shopper without consent for recently viewed, when they view products and open a page with a recently-viewed recommendation, then nothing is shown and nothing has been recorded; after they give consent and view a product, recording starts with that product.
- R3: Given a shopper who viewed 25 different products, then the list holds the 20 most recent. Given a product last viewed 31 days ago, then it is no longer in the list. Given a product viewed twice, then it appears once, at the position of its latest view.
- R4: Given a guest with consent who views products and returns on the same device 10 days later, then the products are still shown. Given a logged-in customer who views products on device 1, when they log in on device 2, then the same list is shown.
- R5: Given a guest list (X, Y) and a customer list (Y, Z), when the guest logs in, then the customer's list contains X, Y, Z (most recent first by view time), at most 20 entries.
- R6: Given product B in a shopper's list, when B is deactivated, deleted, or removed from the sales channel, then B is not shown in recently viewed on the next page view. Given the shopper is on product A, then A is not shown in its own recently-viewed recommendation.
- R7: Given product A was ordered together with B in 5 orders and with C in 4 orders in the last 90 days in sales channel S, when the recommendation for A is shown in S, then B appears before C. Orders older than 90 days or from another sales channel are not counted.
- R8: Given product A shares 2 orders with D, then D is not recommended as "customers also bought". Given a placement for 6 products and only 2 products meet the threshold, then the 4 remaining slots are filled from A's rule-based setup; if A has none, only 2 products are shown.
- R9: Given a rule "same manufacturer + price ±20%" on product A (manufacturer M, €100), then only products from M priced €80–€120 are shown. Given a rule "shared property: colour" on a red product, then only red products are shown. Each of the five rules is tested individually and in combination (all rules must match).
- R10: Given the exclusion "out of stock" is on, then products with no available stock are not shown. Given "already in cart" is on and product B is in the cart, then B is not shown in any recommendation of that setup.
- R11: For every recommendation type and placement, the current product, inactive products and products not visible in the sales channel are never shown.
- R12: Given a merchandiser creates setup "Similar shirts" and assigns it to a category and to a Shopping Experiences element, when they change its rules, then both places show the changed result.
- R13: Given setup S on category "Shirts", then every product in "Shirts" and in its subcategory "Shirts > Polo" uses S.
- R14: Given setup S on "Shirts" and setup T on "Shirts > Polo", then products in "Polo" use T. Given product P in "Shirts" has its own setup U, then P uses only U, not S.
- R15: Given product P inherits from category "Shirts", then the administration shows "from category Shirts" on P; given P has its own setting, it shows "own setting"; given neither, it shows "none".
- R16: Given a Shopping Experiences element with setup S placed on a product page layout, a category layout and a landing page, then all three pages show recommendations from S.
- R17: Given the cart placement is active with a "customers also bought" setup, when the cart contains A and B, then recommendations based on A and B are shown on the cart page and in the off-canvas cart, excluding A and B.
- R18: Given the checkout placement is active, then the confirm page shows the setup's recommendations; given it is inactive for sales channel S, then the confirm page in S shows none.
- R19: Given the cart placement is active in sales channel S1 and inactive in S2, then the cart shows recommendations in S1 and none in S2.
- R20: Given a placement whose recommendation returns no products, then the page contains no heading, box or empty space for it.
- R21: Given a customer group with special prices, then recommended products show those prices. Given a shopper adds a recommended product to the cart, then the cart behaves as when adding from a listing (same notifications, same off-canvas behaviour).
- R22: Given an example extension that adds a recommendation type, then the type can be selected in the merchandiser's setup and its products are shown in all placements.
- R23: Given an example extension that adds a placement, then the merchandiser can assign a setup to it and its products are shown there.
- R24: Given setups created in the first release, when iteration-2 types are added, then those setups show the same products as before (regression test).
- R25: Given the documentation, then it lists the public contract and the versioning promise, and the example extensions from R22/R23 use only that contract.
- R26: Given the administration in German or English, then all texts of the feature are translated; given a heading set in English and German, then each storefront language shows its own heading.
- R27: Given two sales channels with different languages and currencies, then the same setup shows products in each channel's language and currency, and only products visible in that channel.
- R29: Given the automatic block is on in sales channel S1 and off in S2, then pages in S1 (home, category, product, cart, landing page, search) show the recently-viewed block above the footer and pages in S2 do not. The confirm, finish and account pages in S1 never show it. Given a product page whose layout contains a recently-viewed element, then only that element is shown, not the automatic block. Given the shopper has no consent or no viewed products, then nothing is shown (R2, R20).
- R28: Given a test shop with 10,000 products and 50,000 orders, when a product page, the cart and the checkout are measured with and without one recommendation placement, then the median server time differs by at most 100 ms.

## Constraints and dependencies
- Shopware 6.7, self-hosted, like the other Mn extensions; available without Shopware Commercial plans.
- Recently viewed depends on Shopware's cookie consent; it must appear as its own consent option.
- Customers also bought depends on order history; new shops or new products show no such recommendations until the threshold is met (R8 fallback applies).
- Must work alongside Shopware's existing cross-selling and alongside MnMultiDelivery and MnSalesChannelScope in the same shop.
- Public reference extension: README and docs must not mention the live shop.

## Open questions
- Feedback-board links: to be added by the owner as evidence.
- Should "customers also bought" eventually include orders from other sales channels (opt-in)? Not in scope for the first release.
- Iteration 2: which tracking figures does the merchandiser need first (impressions, clicks, revenue, conversion rate)? To be specified in the iteration-2 PRD.
- Iteration 2: should personalized recommendations use the same consent as recently viewed or a separate one?

## Decision log
- 2026-11-23: First release types are recently viewed, customers also bought and rule-based; manual lists, personalized and upsell move to iteration 2. (user)
- 2026-11-23: Public foundation extension like MnMultiDelivery; set up by merchandisers. (user)
- 2026-11-23: Placements: Shopping Experiences element (PDP, listing, landing pages), cart and off-canvas cart, checkout. (user)
- 2026-11-23: Category settings are inherited by products and subcategories; a product's own setting replaces the category's. (user)
- 2026-11-23: Recently viewed for guests and customers, after consent, 20 products / 30 days, kept on the device, synced for customers, merged on login; offline products removed. (user)
- 2026-11-23: Customers also bought: 90 days, same sales channel, minimum 3 shared orders, rule-based fallback. (user)
- 2026-11-23: After planning (user): assigned setups are shown only through the Shopping Experiences element in layouts (fixed setup or "assigned to this product"); product-based types show nothing on listing and landing pages; no per-product "no recommendations" option, a layout without the element is used instead; recently viewed is recorded automatically and can also be shown automatically above the footer (R29).
- 2026-11-23: Tracking moves to iteration 2; iteration 2 is documented in this PRD so the foundation is prepared for it. (user)
