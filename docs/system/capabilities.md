# Capabilities (as built)
What the product does today, from a user's perspective. This is the baseline new PRDs build on.
_Written 2026-11-23 at the end of FEAT-0001 (recommendations-foundation). "Tested" = automated tests exist and passed on 2026-11-23 in the dockware test shop (Shopware 6.7.16): 293 unit, 108 integration (default and random order), 28 JS tests, PHPStan level 8 [verified]._

| Capability | Users | Modules | Status | Why (if known) |
|---|---|---|---|---|
| Named recommendation setups (type, rules, exclusions, max products, translatable heading), reusable in several places | Merchandiser | core, administration | built, tested | Merchandisers maintain cross-selling product by product today (PRD FEAT-0001) |
| **Recently viewed**: after cookie consent, 20 newest products for 30 days; guests on the device (cookie), customers across devices (table); merged on login; offline products and the current product never shown; revoking consent deletes the history | Shopper | types, storefront | built, tested | Shoppers lose track of products they looked at (PRD) |
| **Customers also bought**: orders of the last 90 days in the same sales channel, non-cancelled, variants count as their parent, min. 3 shared orders; remaining slots filled from the product's rule-based setup; rebuilt daily (scheduled task + `mn:recommendations:index-co-purchase`) without locking shop tables | Shopper, merchandiser | types | built, tested | Feedback-board requests (PRD) |
| **Rule-based**: same category (incl. subcategories), same manufacturer, shared property, price range (±% / cheaper / more expensive, customer-group prices respected), same tag; AND-combined; several cart products interleaved | Merchandiser | types | built, tested | |
| Exclusions: out of stock, already in cart; current/source products' whole variant families, inactive and invisible products never shown | Shopper | core | built, tested | |
| Assignment per category (inherited by subcategories and products) and per product (replaces the category's); the product card shows where the setting comes from | Merchandiser | core, administration | built, tested | One setting per category instead of per product (PRD goal) |
| Shopping Experiences element "Recommendations" on product, listing and landing layouts (fixed setup or "assigned to this product"); no per-product opt-out — use a layout without the element | Merchandiser, shopper | storefront, administration | built, tested | |
| Cart, off-canvas cart and checkout (confirm) placements, per sales channel | Merchandiser, shopper | storefront, administration | built, tested | Basket value is decided there (PRD) |
| Automatic recently-viewed block above the footer on every page except confirm/finish/account, per sales channel, off after install; suppressed where a recently-viewed element is on the page | Merchandiser, shopper | storefront | built, tested | Added after planning (user, 2026-11-23, R29) |
| HTTP-cache safe: shopper-specific output loaded through an uncached widget; cache tags invalidated on setup, assignment and placement changes | Shopper | storefront, core | built, tested (in-kernel; the dev shop's HTTP cache never hits over HTTP) | |
| Performance: ≤ +100 ms per placement in prod mode on 10,000 products / 50,000 orders (worst case +79 ms, cart with 10 products) | Shopper | core, types | built, measured in a 2-CPU test container | R28 |
| Admin: setups module, placements tab, rule form, config errors shown, English/German, ACL privileges (also mapped into core CMS/product/category roles) | Merchandiser, admin | administration | built, checked in the admin UI (Playwright) | |
| Extension API: own recommendation types and placements via tags, events, Twig blocks, placeholder template, cache tags; documented contract and versioning promise; example plugin | Extension developer | core, docs | built, tested; example verified in the test shop by its implementer | Public foundation like MnMultiDelivery (user) |

## Not built yet (iteration 2, documented in the PRD)
Manual reusable lists, personalized recommendations, upsell, tracking (impressions, clicks, revenue), AI/Copilot.

## Open questions about intent
- Feedback-board links as evidence are still missing (PRD open question; owner).
- Should "customers also bought" ever include other sales channels (opt-in)? (owner)
- Iteration 2: which tracking figures first; same or separate consent for personalized recommendations? (owner)
