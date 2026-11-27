---
id: FEAT-0009
status: approved
owner: m.naczenski
created: 2026-11-26
related: [FEAT-0001, FEAT-0004, FEAT-0008]
---
# Rule-based recommendations through OpenSearch

## Problem (WHY)
Rule-based recommendations (same category, manufacturer, property, price range, tag) find their products with one search in the shop's database per source product: up to 10 searches for a cart with 10 products. Cart, off-canvas cart, checkout and the Store API placements are never served from the HTTP cache, so every such request runs these searches. The "customers also bought" type falls back to the same searches when a product has too few co-purchases.

Measured today only up to 10,000 products: at most +79 ms for a cart with 10 products (FEAT-0001 R28, limit +100 ms). The cost of each search grows with the number of products a rule matches, so on large catalogues these pages get slower and the database carries load the shop's search engine was set up to take. Shops that run OpenSearch for their listings and search gain nothing from it for recommendations today.

Who is affected: merchants with large catalogues who run OpenSearch, their shoppers (slower cart and checkout) and whoever operates the shop's database.

Evidence: owner request (2026-11-24); no external merchant request. A 100,000-product measurement without OpenSearch was started on 2026-11-26 and cancelled before any page was measured, so there are no numbers above 10,000 products yet.

If we do nothing: shops with large catalogues either accept slower cart and checkout pages and higher database load, or switch rule-based recommendations off (and with them the "also bought" fallback).

## Target users and context
- **Merchant / shop operator with a large catalogue and OpenSearch**: expects recommendations to use the search engine the shop already runs, without configuring anything.
- **Shopper**: sees the same recommendations as today, without slower pages.
- **Merchandiser**: setups, rules and placements keep working unchanged.
- **Frontend developer (Store API) and extension developer**: responses and extension points stay as documented.

## Goals and success metrics
- Rule-based recommendations add at most +100 ms per placement on a 50,000-product catalogue with OpenSearch on (R8).
- No rule-based candidate search reaches the database while OpenSearch is in use (R7).
- Identical recommendations: same products in the same order as the database search (R3).

## Non-goals
- Recently viewed, "customers also bought" pair lookups, assigned-setup resolution and statistics: unchanged (only the rule-based searches, including the also-bought fallback, move).
- Shops without OpenSearch: no change, no new limit above 10,000 products.
- Catalogues above 50,000 products: not a target in this feature (possible follow-up).
- A plugin setting to switch it on or off; admin changes of any kind.
- Relevance, personalisation or AI ranking; any change to which products are recommended.
- Loading the final products for display: stays as today.

## Requirements (WHAT)
- R1: When Shopware core uses OpenSearch for the storefront product search of a sales channel, rule-based recommendations of that sales channel find their products through OpenSearch. This covers fixed setups, "assigned to this product" (also as tabs), every placement that can show rule-based recommendations (cart, off-canvas cart, checkout, other extensions' placements), the "also bought" fallback and the Store API routes.
- R2: There is no plugin setting. Whether OpenSearch is used follows core's own switches for the storefront product search, including core's ways to turn it off.
- R3: With an up-to-date index, the recommended products and their order are the same as with the database search for the same shopper, setup and source products. This holds for every rule (category including subcategories, manufacturer, shared property, price range with customer-group prices, tag), their AND combination, the interleaving of several cart products, the exclusions (source and current products' variant families, products in the cart, out of stock where excluded today) and the maximum number of products.
- R4: A product that is offline, inactive, not visible in the sales channel or excluded as out of stock is never recommended, even when the index has not caught up with that change yet.
- R5: Changes to products (new products, prices, stock, categories, properties) reach rule-based recommendations at the same time as they reach the shop's listings and search.
- R6: If OpenSearch is unreachable or fails with an error, recommendations behave like the shop's listings: where core falls back to the database, recommendations do too; where it does not, the placement shows no recommendations, is not stored in the HTTP cache, and the page or Store API response is otherwise delivered normally (no error page, no 5xx caused by the plugin). If OpenSearch hangs without answering, requests follow Shopware's default behaviour and wait until the web server's timeout; this is documented, not prevented.
- R7: While OpenSearch is in use, rule-based recommendations send no product candidate search to the database.
- R8: On a test shop with 50,000 products, 50,000 orders and OpenSearch on, the median server time of a page with one rule-based placement (with a price-range rule) is at most 100 ms above the same page without the placement for: cart, off-canvas cart and checkout confirmation with 10 products and a logged-in customer; the product page; the Store API cart placement. A noise tolerance and the comparison of baselines are stated with the measurement.
- R9: Without OpenSearch nothing changes: same results as today and FEAT-0001 R28 still met on 10,000 products.
- R10: HTTP caching, cache invalidation, product box settings, statistics counting and the Store API responses behave as today.
- R11: Existing public extension points keep working; any change in which events or criteria extensions see during a rule-based search is documented in docs/compatibility.md and docs/extending.md. README and docs/performance.md state when OpenSearch is used, that freshness follows the shop's index, and the measured results.

## Acceptance criteria
- R1: Given a sales channel where core uses OpenSearch for the storefront product search, when each listed surface (fixed setup, assigned setup, assigned tabs, cart, off-canvas cart, checkout, an example extension placement, also-bought fallback, each Store API route) shows rule-based recommendations, then their candidates come from OpenSearch.
- R2: Given OpenSearch is enabled in the shop, when core's storefront product search is switched off from OpenSearch by core's own configuration, then rule-based recommendations use the database; no plugin configuration exists for it.
- R3: Given the same catalogue indexed and up to date, when every rule type, an AND combination, a cart with several products, each exclusion and a maximum number of products are run once with OpenSearch and once with the database, then both return the same products in the same order (one case per rule type and per exclusion).
- R4: Given a recommended product, when it is set offline, inactive, invisible in the sales channel or out of stock (with out-of-stock exclusion) and the index is not updated yet, then it is not recommended.
- R5: Given a product change, when the shop's listing search shows it, then rule-based recommendations show it as well (and not before the index has it, except for R4's exclusions).
- R6: Given OpenSearch is stopped, when a page and a Store API request with a rule-based placement are requested, then with core's fallback to the database the recommendations match the database results, and without fallback the placement is empty, the page and response are delivered without a plugin-caused error and are not stored in the HTTP cache. Given OpenSearch hangs, the observed behaviour (waiting until the web server's timeout) is recorded and documented.
- R7: Given OpenSearch in use, when the cart with 10 products and the product page are rendered with rule-based placements, then the database query log contains no product candidate search of the plugin.
- R8: Given the R8 test shop, when each listed case is measured with and without the placement (N ≥ 30 per state in alternating rounds), then the median difference is at most 100 ms within the stated tolerance.
- R9: Given OpenSearch off, when the FEAT-0001 performance cases and the existing rule-based tests run on 10,000 products, then results equal today's and R28 is met.
- R10: Given OpenSearch on, when the existing caching, box-settings, statistics and Store API tests run, then they pass unchanged.
- R11: Given the example plugin installed, when its tests run with OpenSearch on and off, then they pass; the docs name any changed event behaviour and the measured results.

## Constraints and dependencies
- Shopware 6.7.16 core with its OpenSearch integration; the plugin uses core's product index, no index of its own is required by this PRD.
- The test shop needs a running OpenSearch and enough disk for a 50,000-product catalogue (on 2026-11-26 the shared test shop's Docker disk ran full during a 100,000-product seed). How R8 is measured must be settled at planning (LRN-0029), and measured before the last wave (LRN-0013).
- R8 is a delta against the same page without the placement, not an absolute time (LRN-0013).
- Results must equal the database path (LRN-0007: keep core's order and cut-offs; parity tests per branch).

## Open questions
- External evidence: is there a merchant with a large catalogue asking for this? (owner)
- Catalogues above 50,000 products: measure later and decide whether a follow-up is needed. (owner)
- How large is the catalogue on the owner's live shop, which runs OpenSearch? (owner)

## Decision log
- 2026-11-24: Noted as backlog item after FEAT-0001 measurements; could be combined with FEAT-0008. (owner)
- 2026-11-26: Use OpenSearch only when core uses it; no plugin setting, follow core's switches. (owner)
- 2026-11-26: Results must be identical to the database search; freshness follows the shop's index; an unreachable OpenSearch behaves like the shop's listings without breaking the page. (owner)
- 2026-11-26: Performance target measured on 50,000 products (not 100,000) with the existing +100 ms per placement limit; no product candidate search reaches the database while OpenSearch is in use. (owner)
- 2026-11-26: The 100,000-product measurement without OpenSearch was cancelled; no numbers above 10,000 products exist. (owner)
- 2026-11-26: "Above the footer" removed from R1: that placement only allows recently viewed, so it never shows rule-based recommendations (architecture open question 5, owner accepted).
- 2026-11-27: Acceptance (T8) found that a hanging OpenSearch blocks requests until the web server's timeout (core's client has no request timeout) and that an outage-emptied placement was HTTP-cached. No plugin-side time limit (it would put the plugin in front of every database search); a hang follows Shopware's default behaviour and is documented. Outage-emptied placements are not stored in the HTTP cache. R6 amended accordingly. (owner)
