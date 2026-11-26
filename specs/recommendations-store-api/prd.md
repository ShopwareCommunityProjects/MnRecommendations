---
id: FEAT-0008
status: approved
owner: m.naczenski
created: 2026-11-26
related: [FEAT-0001, FEAT-0002, FEAT-0004, FEAT-0005, FEAT-0007, FEAT-0009]
---
# Recommendations in the Store API (headless)

## Problem (WHY)
The extension only works fully in the Shopware storefront. A shop with a headless frontend (own frontend on the Store API) gets the recommendations of a Shopping Experiences element only when the element uses a fixed setup. Everything else is missing:
- "assigned to this product" and its tabs (FEAT-0007);
- the cart, off-canvas cart, checkout and above-the-footer placements;
- recently viewed (it depends on a storefront cookie);
- the merchant's display settings (heading, box parts, compact);
- statistics (FEAT-0004 counts storefront traffic only).

Who is affected: merchants and agencies who run Shopware headless and would use the extension. For them the extension is incomplete today. They either build their own recommendations or fall back to core cross-selling, and the setups a merchandiser maintains in the administration have no effect on their frontend.

Evidence: owner request (2026-11-24) to position the extension as complete for headless shops. There is no headless shop on the owner's side today and no external merchant request yet (open question).

If we do nothing: the extension can't be offered to headless shops, FEAT-0005 (personalized recommendations, which needs shopper history without the browser cookie) and FEAT-0009 (OpenSearch, noted as combinable with this) have no headless path, and headless traffic is missing from the statistics.

## Target users and context
- **Frontend developer of a headless shop** (primary): builds the recommendation sliders, recently viewed, tabs and counting in their own frontend, using only the extension's documentation and the Store API. The extension ships no frontend code.
- **Merchandiser**: configures setups, assignments, placements, box settings and counting once in the administration; the settings apply to headless sales channels as they do to storefronts.
- **Shopper** of a headless shop: sees the same recommendations as in a storefront and has the same privacy rights (no history or attribution beyond the visit without consent).
- **Extension developer**: placements of other extensions are reachable through the same API.

## Goals and success metrics
- Every shopper-facing capability in `docs/system/capabilities.md` (recommendations per setup, per placement and per element, assigned setups with tabs, recently viewed, box settings, statistics with attribution) can be built with the Store API alone; the developer guide has a section and example requests for each (coverage: 100 % of those capabilities).
- An automated check runs every example request in the guide against a test shop and passes; it fails when the guide and the API disagree.
- Recommendation requests stay within the storefront's performance limit (R17).
- The storefront's behaviour and output are unchanged.

## Non-goals
- Frontend code, components, a JavaScript SDK or a sample frontend.
- Rule-based search through OpenSearch (FEAT-0009).
- Personalized recommendations (FEAT-0005).
- Changes to how the storefront works or looks.
- New statistics figures, and showing storefront and headless figures separately in the administration (both go into the same totals).
- Rendered HTML in API responses.
- Customer-level statistics or history (as in FEAT-0004).

## Requirements (WHAT)
**Recommendations**
- R1: **Per setup:** a frontend can request a setup's recommendations for a product (or for no product, for types that don't need one), in the request's sales channel, language, currency and customer group. The result is the same products in the same order as the storefront would show for that setup, product and shopper, with the same exclusions (out of stock, already in the shopper's cart, the current product's variant family, inactive and invisible products).
- R2: **Per placement:** a frontend can request what a placement shows: `cart`, `offcanvasCart`, `checkout`, `autoRecentlyViewed` and placements registered by other extensions. The result follows the placement's settings for the request's sales channel (on or off, setup, box settings) and the shopper's cart. A placement that is off, or a setup without products, returns an empty result, not an error.
- R3: **Assigned to a product:** a frontend can request the setups assigned to a product (own assignment, else inherited from its categories) in the product's order, each with its recommendations; setups without products are left out. The result says whether the merchant chose tabs or separate sliders (FEAT-0007).
- R4: **Shopping Experiences element:** the element's data in the Store API's Shopping Experiences responses (product, listing and landing pages) contains its recommendations for every element mode (fixed setup and "assigned to this product", with tabs), not only for fixed setups.
- R5: **Product data:** recommended products come as Store API product data (prices for the customer group, availability, name, media, rating, variant characteristics), like other Store API product lists. No HTML.
- R6: **Display settings:** every result (R1–R4) contains what the frontend needs to display it as the merchant configured: the setup's heading in the request's language, the box settings (parts and normal/compact size; none set = full box), the presentation (tabs or sliders), and whether counting is on for the sales channel.
- R7: Unknown or inactive setups, products and placements give a documented error response or an empty result; never a server error.

**Recently viewed**
- R8: A frontend can record that the shopper viewed a product, read the shopper's recently viewed products and clear them. The same rules as in the storefront apply: 20 newest, 30 days, offline products and the current product never shown.
- R9: For guests, the history belongs to the shopper's Store API session (context token); for logged-in customers it is stored with the customer and is the same across devices and across storefront and headless sales channels of the same shop. On login, the guest history is merged into the customer's as in the storefront.
- R10: **Consent:** the frontend states the shopper's consent for recently viewed and for statistics attribution beyond the visit (FEAT-0004 R4b), each separately, through the API. Without a statement, the extension treats the shopper as not consenting: nothing is recorded, reading returns an empty list, attribution is same-visit only. Withdrawing consent deletes the stored history (and stops attribution beyond the visit) immediately.

**Statistics**
- R11: When counting is on for the sales channel (FEAT-0004 R24), a frontend can report impressions, clicks and add to cart per setup and placement (element per page type). They are added to the same daily totals as the storefront's and appear in the existing statistics view. When counting is off, reports are accepted and dropped.
- R12: Each result says how to count (R6), and the guide states the storefront's rules the frontend must follow: impression = at least half of the recommendation visible for 1 s without interruption, once per page view, slider once, visible tab only; click = activation that leads to the product page; add to cart = one per add, independent of quantity.
- R13: **Attribution:** order lines of orders placed through the Store API are attributed by the FEAT-0004 rules (product or any variant clicked or added from a recommendation, most recent interaction wins, one setup and placement per line, cancelled orders excluded). "Same visit" means the same Store API session (context token) and at most 24 hours since the interaction; beyond that, up to 7 days only with consent (R10). The order line origin is shown in the administration as for storefront orders.
- R14: Reports from known bots and crawlers (by the user agent the frontend's request carries) are not counted. Invalid, oversized or duplicate-flood reports are dropped without an error for the shopper.

**Administration**
- R15: Placements, their setups and box settings, and the counting switch can be set for headless sales channels in the administration, the same way as for storefront sales channels.

**Contract, documentation and verification**
- R16: The routes, request parameters and response fields are part of the extension's public contract (`docs/compatibility.md`) with the existing versioning promise (ADR-0007), and appear in Shopware's Store API reference (the OpenAPI schema the shop generates) with descriptions.
- R17: **Performance:** a recommendation request (R1–R3) takes at most 100 ms more server time than the same Store API request returning no recommendations, measured as in FEAT-0001 R28 (10,000 products, 50,000 orders, prod mode). Placing an order through the Store API takes at most 10 ms more with attribution than without (as FEAT-0004). A statistics report adds at most 10 ms server time over the same report with counting off (as FEAT-0004 R22 measures the storefront beacon).
- R18: Responses that depend on the shopper (cart, customer group, history, consent) are never served to another shopper from any cache.
- R19: **Developer guide** (English, in the extension's docs): for each capability, the request(s), parameters, response fields with an example, and how to build it in a frontend: rendering headings, box parts, compact and tabs; recording and showing recently viewed; asking for and passing consent; implementing the impression, click and add-to-cart rules; how attribution works; error cases; caching advice. No frontend code beyond request examples.
- R20: An automated check runs every example request of the guide against a test shop and compares the response with the documented fields; it fails when they disagree.
- R21: The storefront's output and behaviour are unchanged (existing golden-HTML and storefront tests pass unchanged).

## Acceptance criteria
- R1: Given a rule-based setup and product P in sales channel A, When a frontend requests the setup's recommendations for P with a logged-in customer of a customer group with own prices and P's sibling in the cart, Then it gets the same products in the same order as the storefront element for the same shopper, with that group's prices, without the cart product and without P's variants. Given a recently-viewed setup and no product, Then the request works.
- R2: Given placement `cart` on with setup S in sales channel A and off in B, When a frontend in A requests the cart placement with 2 products in its cart, Then it gets S's recommendations and the placement's box settings; in B it gets an empty result. Given the example extension's placement, Then it is reachable the same way.
- R3: Given product P with setups X (no products) and Y assigned through its category and the element presentation "tabs", When a frontend requests P's assigned setups, Then it gets Y only, in the assignment order, marked as tabs.
- R4: Given a product layout with a recommendations element in mode "assigned" with tabs, When a frontend loads the product page through the Store API, Then the element's data contains the assigned setups with their products and the tab presentation.
- R5: Given any recommendation result, Then each product has the fields of a Store API product list entry and no HTML is returned.
- R6: Given a setup with an English and German heading and a placement with compact boxes without price, When requested in German, Then the result contains the German heading, "compact" and the parts without price, and the counting flag of the sales channel.
- R7: Given an unknown setup id, an inactive product or an unknown placement, Then the response is a documented error or empty result with status below 500.
- R8: Given 22 recorded views, one product taken offline and one view 31 days old, When reading recently viewed for product Q, Then at most 20 products are returned, newest first, without the offline product, the old view or Q; after clear, the list is empty.
- R9: Given a guest with 3 recorded views who logs in as customer C with 2 earlier views on another device, Then C's list contains all 5 (merged as in the storefront) on both devices and in a storefront of the same shop.
- R10: Given a guest without a consent statement, When views are recorded, Then nothing is stored and reading returns an empty list; When consent is stated, Then views are recorded; When consent is withdrawn, Then the history is gone. Given recently-viewed consent only, Then attribution stays same-visit.
- R11: Given counting on in sales channel A and off in B, When a frontend reports 3 impressions, 2 clicks and 1 add to cart for setup S / `cart` in A, Then the statistics view shows these figures for A; the same reports in B change nothing and return no error.
- R12: Given the guide, Then it states the impression, click and add-to-cart rules as in FEAT-0004 R1–R3, and each result contains the counting flag.
- R13: Given a click on P from setup S reported in a session, When the same session orders a variant of P within 24 hours, Then the line is attributed to S; a new session without consent ordering P, or the same session after 25 hours without consent, is not attributed; with consent, an order after 6 days in a new session of the same customer is attributed, after 8 days not. Given clicks from S and then T, Then the line goes to T. The order detail in the administration shows the origin.
- R14: Given reports with a known crawler user agent, Then nothing is counted. Given a report with malformed data or too many events, Then it is dropped and the shopper sees no error.
- R15: Given a headless sales channel, When the merchandiser opens the placements tab and the extension settings, Then they can set placements, box settings and counting for it, and R2/R11 follow those settings.
- R16: Given the shop's generated Store API reference, Then every route of this feature appears with descriptions; `docs/compatibility.md` lists the routes and fields.
- R17: Measured as in FEAT-0001 R28, the slowest of R1–R3 (cart placement with 10 products) is at most 100 ms slower than the same request with the placement off; an order through the Store API is at most 10 ms slower with attribution on; a statistics report is at most 10 ms slower with counting on than with counting off.
- R18: Given two shoppers with different carts, customer groups and histories requesting the same placement in sequence, Then each gets their own result.
- R19: Given the guide, Then it has a section with requests and response examples for each capability in the goals, including consent, counting and attribution, in English.
- R20: Given a field renamed in the API but not in the guide, Then the check fails; with guide and API in agreement, it passes.
- R21: Given the existing storefront test suites and golden-HTML baselines, Then they pass unchanged.

## Constraints and dependencies
- Builds on FEAT-0001 (setups, types, placements, recently viewed), FEAT-0002 (box settings), FEAT-0004 (statistics, counting switch, attribution rules, consent split) and FEAT-0007 (tabs).
- Shopware 6.7 Store API conventions (context token, sales channel access key, language and currency headers); the extension remains a plugin (ADR-0001).
- The public contract and versioning promise of ADR-0007 apply to the new routes and fields; the example plugin's placement must be reachable (LRN-0015).
- Consent for the storefront stays as today (cookie consent); this feature adds the API way without changing the storefront's.
- Test with a non-default language, a customer group with own prices, a logged-in customer with a full cart and a restricted role in the administration (LRN-0009, LRN-0031). Settle at planning how R17 and R20 are verified (LRN-0029). Counting and attribution name their sources: Store API reports and Store API orders (LRN-0039). The feature changes cookies/consent handling only for the API and adds no new switch beyond FEAT-0004's counting switch (LRN-0038).

## Open questions
- Evidence: a headless merchant or agency asking for this (owner).
- Is 24 hours the right limit for "same visit" in headless shops without consent? PM default, owner may change.
- Should FEAT-0009 (OpenSearch) be planned together with this? Kept separate here.

## Decision log
- 2026-11-26: Purpose: make the extension complete for headless shops (merchants and agencies); no own headless frontend today. (owner)
- 2026-11-26: Scope: the whole extension through the API, no frontend code; statistics included, with documentation on how to integrate. (owner)
- 2026-11-26: Consent stated by the frontend, missing statement = no consent, withdrawing deletes history; API returns all admin settings, product data only, no HTML; placements configurable for headless sales channels. (owner accepted PM proposal)
- 2026-11-26: Done when: guide with example requests checked automatically against a test shop, +100 ms limit as in the storefront, part of the public contract. (owner accepted PM proposal)
- 2026-11-26: PM defaults, owner may change at review: same visit = same session and ≤ 24 h; statistics report ≤ 10 ms; storefront and headless figures in the same totals; docs in English.
- 2026-11-26 (during build, T6): R17's report limit changed from 10 ms absolute to +10 ms over the same report with counting off. Measured: any Store API request costs 15–17 ms for Shopware's context alone; the report adds +3.5 ms. (owner)
