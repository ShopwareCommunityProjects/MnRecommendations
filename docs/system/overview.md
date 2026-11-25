# System overview
_Last updated: 2026-11-25 by /build (FEAT-0004 recommendation-tracking); first written for FEAT-0001 (recommendations-foundation)_

Legend: [verified] = seen in code, tests or by running it; [inferred] = interpretation.

## What the system is
Recommendations (`mn/recommendations`, version 0.4.0; 0.3.0 live in production since 2026-11-24) is a Shopware 6.7 **plugin** that adds reusable product recommendation setups [verified: composer.json, CHANGELOG.md]. Merchandisers create named setups of three types (recently viewed, customers also bought, rule-based), assign them to categories and products, and show them through a Shopping Experiences element, the cart, off-canvas cart and checkout, and an automatic recently-viewed block above the footer [verified: README.md, src/]. Like MnMultiDelivery it is a public foundation: other extensions add types and placements through tagged services; the contract is documented in `docs/compatibility.md` and `docs/extending.md`, and `examples/MnRecommendationsExample` proves it [verified]. FEAT-0002 (0.2.0) adds **product box settings**: per Shopping Experiences element and per placement and sales channel the merchandiser picks the parts of the product box and a compact size; without settings every place renders exactly as in 0.1.0. It also aligns the setup detail page (tabs *General* and *Configuration*), the setups list and the placements tab with the core administration [verified: CHANGELOG.md, specs/display-admin-polish/]. FEAT-0007 (0.3.0) shows a product's assigned setups as tabs. FEAT-0004 (0.4.0) adds **recommendation statistics**: off by default per sales channel; impressions, clicks, add to cart counted in the browser as anonymous daily totals, orders and revenue attributed through a first-party cookie (visit, or 7 days with the *Statistics* consent) and read at query time; a Statistics tab, setup card and order line origin in the administration [verified: CHANGELOG.md, specs/recommendation-tracking/]. Backlog: FEAT-0003, 0005, 0006, 0008, 0009 in `specs/INDEX.md` [verified].

## Tech stack
- PHP ≥ 8.2, Shopware core, storefront and administration `~6.7.14` (checked against 6.7.14 and 6.7.16) [verified: composer.json, learnings-log Q10]
- 7 own tables, three migrations (tables; `box_settings` JSON column on the placement setting; repair of missing default-language setup translations); 5 DAL entities, 2 DBAL-only tables (recently viewed, co-purchase) [verified]
- Storefront: Twig templates, four JS plugins (widget, recently viewed, tabs, tracking; native `fetch`/`sendBeacon`), one SCSS file; administration: Vue 3 / Meteor components, built assets not committed (release zip via shopware-cli) [verified]
- Tests: PHPUnit (387 unit, 162 integration, incl. a second-kernel regression suite and golden-HTML baselines of the first-release boxes), 57 Node JS tests, PHPStan level 8, admin override check, performance harness `tests/perf/`, visual measurement script `tests/visual/` [verified: full run 2026-11-24 in the dockware shop, default and random order]
- CI: GitHub Actions — static, js, integration (6.7.14, 6.7.16, trunk), release on `v*` tags [verified: .github/workflows/tests.yml; not yet run on GitHub — no remote]

## Modules
| Module | Responsibility | Doc |
|---|---|---|
| Core | Pipeline `RecommendationService`, type/placement registries, hard filters (`ProductFilter`), events, cache invalidation, config and box-settings validation, `BoxSettings`, assignment inheritance (`AssignmentResolver`), entities and migrations, admin API endpoints | [core.md](modules/core.md) |
| Types | `ruleBased` (5 rules, price-rule narrowing), `alsoBought` (co-purchase indexer, R8 fallback), `recentlyViewed` (consent, cookie/table storage, login merge, purge) | [types.md](modules/types.md) |
| Storefront | CMS element resolver, widget route and placeholder, cart/off-canvas/checkout placements, automatic recently-viewed block, templates (incl. the parts-aware product box), JS, SCSS (incl. compact size), HTTP-cache rules | [storefront.md](modules/storefront.md) |
| Administration | Setups module (list, detail with tabs) and placements tab, shared box-settings editor, rule-based config form, product/category assignment cards, CMS element, ACL | [administration.md](modules/administration.md) |
| Tests, CI & tooling | Unit/integration/JS suites, seed scripts, regression kernel, perf harness, CI workflow, example plugin, CLAUDE.md | [tests-ci.md](modules/tests-ci.md) |

## How modules interact
1. A placement (CMS element, cart page subscriber, automatic block, or a third-party placement) builds a `RecommendationRequest` (setup or placement, current and source products, cart) [verified].
2. `RecommendationService` loads the setup, asks the type (registry, tag `mn.recommendations.type`) for ranked candidate ids, applies the hard filters once (current/source/excluded variant families, inactive, invisible, out of stock, in cart), loads products through the sales channel repository (prices, language, visibility as in a listing) and dispatches the criteria/loaded events [verified].
3. Shopper-specific output (recently viewed, excludeInCart on cacheable pages) is rendered as an identical placeholder and filled by the uncached widget route; cart pages are uncached and render directly [verified].
4. Box settings travel with the result: `recommendForPlacement()` attaches the placement row's settings to the `RecommendationResult` (every placement, third-party ones included); the CMS element passes its slot config `boxSettings` as a template variable (through the widget query for placeholders). `recommendations.html.twig` renders the first-release markup when neither is set [verified].
5. Writes to setups, assignments and placement settings invalidate cache tags (`mn-recommendation-setup-<id>`, `-assignments`, `-placement-<name>`, co-purchase tag) [verified].
6. The administration reads the type/placement registries through `/api/_action/mn-recommendations/types|placements` and the effective assignment through `/effective-assignment/{productId}` [verified].

## Cross-cutting concerns (auth, config, i18n, caching, events)
- **Consent:** recently viewed is its own entry in Shopware's comfort cookie group; nothing is recorded or requested without it; revoking deletes the history [verified].
- **Caching:** see storefront.md; the `autoRecentlyViewed` tag is on every eligible page (on or off) and not per sales channel [verified]. `architecture.md` still says "only when shown" — outdated [verified].
- **Config:** type configs are versioned (`"v"`); validation only for Admin/Sync API writes; errors on `/config/<n>` [verified].
- **ACL:** `mn_recommendation_setup.*` privileges, merged into core cms/product/category roles; existing saved roles keep old privileges until re-saved [verified].
- **i18n:** English and German for storefront and administration; setup headings translatable, setup names not [verified].
- **Performance (R28):** ≤ +79 ms per placement in prod mode on 10,000 products / 50,000 orders, measured in a 2-CPU container; box settings add no query (query-count test, FEAT-0002) [verified: docs/performance.md].

## Global hotspots
The repository has 52 commits from 2026-11-23 and 2026-11-24 (one per task plus follow-ups and spec commits), so churn is not yet meaningful [verified: git log]. FEAT-0002 touched the storefront templates (`recommendations.html.twig`, new `product-box.html.twig`), `base.scss`, the CMS resolver and widget controller, and almost every administration module file [verified]. Most changed: `src/Type/RuleBased/RuleBasedType.php`, `src/Assignment/{AssignmentResolver,DbalAssignmentSource}.php`, `src/Core/ProductFilter.php`, the setup config validator and the recently-viewed storage [verified].

## Open questions
1. Feedback-board links as evidence for the PRD (owner).
2. Release: the zip excludes in `.shopware-extension.yml` and the CI workflow have not run yet (no GitHub remote, no shopware-cli locally) (owner).
3. Should the administration `viewer` role really carry `user_config` write privileges (administration.md)? (author)
4. Backlog order FEAT-0003 to FEAT-0006: tracking metrics, consent for personalized recommendations (owner).
5. Should `architecture.md` be corrected for the placement cache tag, or left as the historic plan (author)?
6. R7 (compact boxes: ≥ 6 per row at 1280 px, ≤ 250 px) was measured only on the browser prototype, not with the final stylesheet (owner decision 2026-11-24); a visual measurement run with an admin user is still open (owner).

