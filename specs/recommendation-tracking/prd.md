---
id: FEAT-0004
status: approved
owner: m.naczenski
created: 2026-11-24
related: [FEAT-0001, FEAT-0002, FEAT-0005, FEAT-0007, FEAT-0008]
---
# Recommendation tracking

## Problem (WHY)
Merchandisers set up recommendations blind. Since FEAT-0001 they can create setups (recently viewed, customers also bought, rule-based) and show them in Shopping Experiences elements, the cart, the off-canvas cart, checkout and the automatic recently-viewed block, but the extension counts nothing: nobody can tell whether a recommendation is seen, clicked or bought.

Questions merchandisers cannot answer today:
- Which setup works better on the product page, rule-based or customers also bought?
- Is the off-canvas cart placement worth it, or does it only distract?
- How much revenue do recommendations bring (to justify the effort to a manager)?

Evidence: owner request (2026-11-24, "how many clicks a recommendation gets"); tracking was planned as iteration 2 of FEAT-0001 (PRD FEAT-0001, non-goals and open questions). External evidence (feedback-board links, merchant requests) is still missing, as for FEAT-0001.

If we do nothing: setups and placements stay guesswork, bad setups keep their space on the page, the value of the extension cannot be shown, and personalized recommendations (FEAT-0005), which depend on this, stay blocked.

## Target users and context
- **Merchandiser** (primary): decides which setups go where; reads the figures in the administration, compares setups and placements over a period, exports them for reports.
- **Shop owner / manager**: wants the revenue from recommendations as one number.
- **Shopper**: is counted; must not notice it (no slower pages) and must not be tracked personally without consent.
- **Extension developer**: placements from other extensions that use the extension's output are counted like the built-in ones.

## Goals and success metrics
- The merchandiser sees impressions, clicks, add to cart, orders, revenue, click-through rate and conversion rate per setup and per placement, per sales channel and period.
- Success: within 4 weeks after going live in a shop, the merchandiser can name the best and the worst setup of a sales channel, backed by the figures in the statistics view.
- Shop pages do not get noticeably slower (R22).

## Non-goals
- A per-customer history of recommendation interactions, and recommendation totals on the customer detail page (later, with FEAT-0005).
- Counting in headless frontends that do not use the storefront (FEAT-0008).
- A/B tests or automatic optimisation of setups.
- Per-product figures (which recommended product is clicked most).
- Tracking for Shopware's core cross-selling or other extensions' product sliders that do not use this extension's output.
- Sending figures to external analytics tools.

## Requirements (WHAT)
**What is counted**
- R1: **Impression:** a recommendation (one setup in one placement) counts one impression per page view when at least half of its box area has been visible in the browser window for at least 1 second without interruption. A slider counts once, not once per product. In tabs (FEAT-0007), only setups whose tab is shown and meets the rule count; a setup in a tab that is never opened gets no impression. A recommendation that renders no products counts nothing.
- R2: **Click:** each click (or keyboard activation) on a recommended product that leads to its product page counts one click for that setup and placement.
- R3: **Add to cart:** each add-to-cart from a recommendation's product box counts one add to cart for that setup and placement (independent of the quantity).
- R4: **Attributed order line:** an order line is attributed to a recommendation when the shopper clicked or added to cart that product, or any variant of the same product, from a recommendation (a) in the same visit, or (b) with consent (R11), within the 7 days before the order. If several recommendations apply, the most recent interaction wins. Each order line is attributed to at most one setup and placement.
- R5: **Orders and revenue:** "orders" is the number of orders with at least one attributed line, per setup and placement (an order with lines attributed to two setups counts once for each). "Revenue" is the sum of the attributed lines' total prices (gross, including tax, as shown on the order), converted into the shop's default currency with the order's currency factor. Orders that are cancelled, now or later, are excluded from orders and revenue.
- R6: **Not counted:** requests from known bots and crawlers, Shopping Experiences previews in the administration, and the administration's own previews.
- R7: All figures are stored as totals per setup, placement, sales channel and calendar day (UTC). Placements of other extensions that render through this extension's output are counted like built-in placements.

**Privacy**
- R8: Impressions, clicks, add to cart and same-visit attribution (R4a) work for every shopper without consent and without storing anything that identifies a person or device beyond the visit; the daily totals contain no personal data.
- R9: Attribution beyond the visit (R4b) happens only for shoppers who gave consent. Without consent, nothing that lets a later visit be linked to an earlier one is stored.
- R10: Revoking consent stops attribution beyond the visit immediately and deletes what was stored for it on the device.
- R11: The consent for R4b is a separate entry in the shop's cookie consent (group "Statistics"), with a name and description in English and German, off by default. It is offered only in sales channels where counting is switched on (R24).
- R12: The origin of an attributed order line (setup and placement) is stored with the order and stays as long as the order exists; it is not personal tracking data and is not deleted after 13 months.
- R13: Daily totals older than 13 months are deleted automatically.

**Administration**
- R14: A statistics view in the Recommendations module with filters: sales channel (all or one) and period (last 7, 30 or 90 days, or a custom date range).
- R15: The view shows one table per setup and one per placement with the columns impressions, clicks, click-through rate (clicks ÷ impressions), add to cart, orders, revenue (default currency) and conversion rate (orders ÷ clicks), sortable by each column. A rate whose divisor is 0 shows "–". Deleted setups appear with a marker and their figures stay until R13 removes them.
- R16: A chart over time shows one chosen figure (impressions, clicks, add to cart, orders, revenue) per day for the filtered period, total and optionally split by setup or by placement.
- R17: The current tables can be exported as CSV (one file per table, the filters applied, figures as in the table).
- R18: A setup's detail page shows its figures for the last 30 days across all sales channels (impressions, clicks, click-through rate, orders, revenue) with a link to the statistics view filtered to this setup.
- R19: The order detail page shows, for each attributed line, that it came from a recommendation, with the setup's name and the placement.
- R20: Who may see the statistics is controlled by a privilege; it is part of the existing Recommendations viewer role and of core roles that already include the Recommendations module. Users without it see neither the view, the setup summary nor the order line origin. All texts in English and German.

**Activation**
- R24: **On/off per sales channel:** the extension's settings contain "Count recommendation statistics" (English and German), **off by default** after installation and after the update, set for all sales channels and overridable per sales channel. When it is off for a sales channel: nothing is counted there (no impressions, clicks or add to cart, no origin memory in the browser, no attribution of new orders), the consent entry of R11 is not offered in that sales channel's cookie consent, and figures already collected stay visible in the administration. A change takes effect on the next page view, also for pages served from the HTTP cache.

**Performance and caching**
- R21: Counting works on pages served from the HTTP cache and in placements loaded through the uncached widget.
- R22: Counting adds at most 10 ms server time to a page request (same measuring conditions as FEAT-0001 R28); sending the counts happens in the background and never delays rendering or the shopper's next click.
- R23: Losing counts (e.g. a blocked request, browser closed) never causes an error for the shopper.

## Acceptance criteria
- R1: Given a product page with a recommendation slider below the fold, When the shopper scrolls so half of it is visible for 1 s, Then one impression is counted for that setup and placement; scrolling away and back on the same page view adds none; visible for 0.5 s only adds none. Given an element with tabs of setups A and B, When only tab A is shown, Then A gets one impression and B none; When B's tab is opened, Then B gets one. Given a recommendation with no products, Then nothing is counted.
- R2: Given a recommendation with 5 products, When the shopper clicks one product (mouse) and later another one via keyboard, Then 2 clicks are counted for that setup and placement.
- R3: Given a box with add to cart, When the shopper adds the product with quantity 3, Then 1 add to cart is counted.
- R4: Given a shopper without consent who clicks product P in setup A on the product page and orders a variant of P in the same visit, Then the order line is attributed to A / product page. Given the same shopper ordering P in a new visit 2 days later, Then the line is not attributed. Given a shopper with consent, When they order P 6 days later, Then it is attributed; 8 days later, Then it is not. Given clicks on P in setup A and later in setup B, Then the line is attributed to B only.
- R5: Given an attributed line of 119.00 EUR in an order paid in a currency with factor 1.1 to the default currency, Then revenue is shown in the default currency as the line total divided by the factor; When the order is cancelled afterwards, Then its orders and revenue disappear from the figures. Given one order with lines from A and B, Then A and B each count 1 order.
- R6: Given a request with a known crawler user agent, or a Shopping Experiences preview, Then nothing is counted.
- R7: Given an extension's own placement that renders a setup through the extension's output, Then its impressions and clicks appear under that placement's name.
- R8: Given a shopper without consent, When they view and click recommendations, Then no new cookie or storage entry beyond the visit is created, and the stored totals contain no customer, session, IP or device identifiers.
- R9/R10: Given a shopper who gave consent and then revokes it, Then a purchase in a later visit is not attributed and the stored data for R4b is gone from the device.
- R11: Given the cookie consent, Then a "Statistics" entry for recommendation tracking exists in English and German and is off by default.
- R12/R13: Given daily totals from 14 months ago and an order from 14 months ago with an attributed line, When the cleanup runs, Then the totals are gone and the order line origin is still shown.
- R14–R16: Given figures for 2 sales channels over 60 days, When the merchandiser filters one sales channel and "last 30 days", Then the tables and the chart show only that channel and period, columns sort, and rates with 0 impressions or 0 clicks show "–".
- R17: When the merchandiser exports, Then each CSV contains the rows and figures shown in the table with the filters applied.
- R18: Given a setup with figures, When its detail page opens, Then the 30-day summary shows and its link opens the statistics view filtered to that setup.
- R19: Given an order with an attributed line, When the order detail opens, Then that line shows "from recommendation" with setup and placement; other lines show nothing.
- R20: Given a user with the Recommendations viewer role, Then they see the statistics; given a user without the privilege, Then the view, the summary and the order line origin are hidden; in English and German.
- R24: Given a fresh installation or an update, Then the setting is off for all sales channels, no counting happens and the cookie consent shows no recommendation statistics entry. When the merchant switches it on for sales channel A only, Then A counts and offers the consent entry, sales channel B does neither; a product page of A cached before the switch counts after it. When A is switched off again, Then counting and the consent entry stop in A and A's figures stay in the statistics view.
- R21: Given a product page served from the HTTP cache, When a shopper sees and clicks a recommendation, Then impressions and clicks are counted.
- R22: Measured as in FEAT-0001 R28 (10,000 products, 50,000 orders, prod mode), a product page with a recommendation is at most 10 ms slower with tracking than without.
- R23: Given the counting requests are blocked, Then the page and the shopper's clicks work normally and no error is shown.

## Constraints and dependencies
- Builds on FEAT-0001 (setups, placements, widget, recently-viewed consent), FEAT-0002 (box settings: boxes without add to cart are one link) and FEAT-0007 (tabs).
- Shopware 6.7 storefront and administration; the extension stays theme-neutral (ADR-0014): counting must work with custom themes without theme changes.
- HTTP-cache safety as in ADR-0005: shopper-specific behaviour must not end up in cached pages.
- Placements of other extensions only count when they render through this extension's output; the public contract (docs/compatibility.md) states this.
- Volume: totals per setup, placement, sales channel and day; must stay usable for shops with 100 setups × 10 placements × 5 sales channels × 13 months.
- Test with a non-default language and a restricted role (LRN-0031); settle at planning how R1 (visibility timing) and R22 are verified (LRN-0029).

## Open questions
- Evidence from merchants or the feedback board (owner).
- Should the "Statistics" consent also cover FEAT-0005 later, or will personalized recommendations get their own? (decide in FEAT-0005)
- Is UTC as the day boundary good enough, or should days follow a shop time zone? Assumed UTC.

## Decision log
- 2026-11-24: Purpose: show how well each recommendation works per setup and placement (example questions in Problem). (owner)
- 2026-11-24: Figures: impressions, clicks, add to cart, orders, revenue, click-through and conversion rate. (owner)
- 2026-11-24: Privacy model "split": anonymous daily totals and same-visit attribution for everyone; attribution within 7 days only with consent. (owner)
- 2026-11-24: Attribution: clicked or added from a recommendation, any variant, same visit or 7 days with consent, line value, cancelled orders excluded. (owner)
- 2026-11-24: Admin: statistics view with filters, tables per setup and placement, chart over time, CSV, 30-day summary on the setup, 13 months retention. (owner)
- 2026-11-24: Order lines show their recommendation origin; no customer-level figures or history (moved to FEAT-0005). (owner)
- 2026-11-24: Impression rule (≥ 50 % visible ≥ 1 s, once per page view, slider once, visible tab only), bots and previews excluded. (owner accepted PM proposal)
- 2026-11-24: +10 ms server time limit, counting in the background; success = best and worst setup nameable within 4 weeks. (owner accepted PM proposal)
- 2026-11-24 (after PRD approval, at architecture review): R24 added: counting on/off per sales channel in the extension's settings, off by default; the R11 consent entry only where it is on (so the cookie banner reappears only in channels that switch it on). (owner)
- 2026-11-24: PM defaults, owner may change at review: last interaction wins; revenue gross in default currency; days in UTC; consent entry in group "Statistics"; per-product figures out of scope.
