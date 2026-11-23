# System overview
_Last updated: 2026-11-23 by /build (FEAT-0001 recommendations-foundation)_

Legend: [verified] = seen in code, tests or by running it; [inferred] = interpretation.

## What the system is
Recommendations (`mn/recommendations`, version 0.1.0, unreleased) is a Shopware 6.7 **plugin** that adds reusable product recommendation setups [verified: composer.json, CHANGELOG.md]. Merchandisers create named setups of three types (recently viewed, customers also bought, rule-based), assign them to categories and products, and show them through a Shopping Experiences element, the cart, off-canvas cart and checkout, and an automatic recently-viewed block above the footer [verified: README.md, src/]. Like MnMultiDelivery it is a public foundation: other extensions add types and placements through tagged services; the contract is documented in `docs/compatibility.md` and `docs/extending.md`, and `examples/MnRecommendationsExample` proves it [verified]. Iteration 2 (manual lists, personalized, upsell, tracking, AI) is planned in the PRD, not built [verified: specs/recommendations-foundation/prd.md].

## Tech stack
- PHP ≥ 8.2, Shopware core, storefront and administration `~6.7.14` (checked against 6.7.14 and 6.7.16) [verified: composer.json, learnings-log Q10]
- 7 own tables in one migration; 5 DAL entities, 2 DBAL-only tables (recently viewed, co-purchase) [verified]
- Storefront: Twig templates, two JS plugins (native `fetch`), one SCSS file; administration: Vue 3 / Meteor components, built assets not committed (release zip via shopware-cli) [verified]
- Tests: PHPUnit (293 unit, 108 integration, incl. a second-kernel regression suite), 28 Node JS tests, PHPStan level 8, admin override check, performance harness `tests/perf/` [verified: full run 2026-11-23 in the dockware shop, default and random order]
- CI: GitHub Actions — static, js, integration (6.7.14, 6.7.16, trunk), release on `v*` tags [verified: .github/workflows/tests.yml; not yet run on GitHub — no remote]

## Modules
| Module | Responsibility | Doc |
|---|---|---|
| Core | Pipeline `RecommendationService`, type/placement registries, hard filters (`ProductFilter`), events, cache invalidation, config validation, assignment inheritance (`AssignmentResolver`), entities and migration, admin API endpoints | [core.md](modules/core.md) |
| Types | `ruleBased` (5 rules, price-rule narrowing), `alsoBought` (co-purchase indexer, R8 fallback), `recentlyViewed` (consent, cookie/table storage, login merge, purge) | [types.md](modules/types.md) |
| Storefront | CMS element resolver, widget route and placeholder, cart/off-canvas/checkout placements, automatic recently-viewed block, templates, JS, SCSS, HTTP-cache rules | [storefront.md](modules/storefront.md) |
| Administration | Setups module and placements tab, rule-based config form, product/category assignment cards, CMS element, ACL | [administration.md](modules/administration.md) |
| Tests, CI & tooling | Unit/integration/JS suites, seed scripts, regression kernel, perf harness, CI workflow, example plugin, CLAUDE.md | [tests-ci.md](modules/tests-ci.md) |

## How modules interact
1. A placement (CMS element, cart page subscriber, automatic block, or a third-party placement) builds a `RecommendationRequest` (setup or placement, current and source products, cart) [verified].
2. `RecommendationService` loads the setup, asks the type (registry, tag `mn.recommendations.type`) for ranked candidate ids, applies the hard filters once (current/source/excluded variant families, inactive, invisible, out of stock, in cart), loads products through the sales channel repository (prices, language, visibility as in a listing) and dispatches the criteria/loaded events [verified].
3. Shopper-specific output (recently viewed, excludeInCart on cacheable pages) is rendered as an identical placeholder and filled by the uncached widget route; cart pages are uncached and render directly [verified].
4. Writes to setups, assignments and placement settings invalidate cache tags (`mn-recommendation-setup-<id>`, `-assignments`, `-placement-<name>`, co-purchase tag) [verified].
5. The administration reads the type/placement registries through `/api/_action/mn-recommendations/types|placements` and the effective assignment through `/effective-assignment/{productId}` [verified].

## Cross-cutting concerns (auth, config, i18n, caching, events)
- **Consent:** recently viewed is its own entry in Shopware's comfort cookie group; nothing is recorded or requested without it; revoking deletes the history [verified].
- **Caching:** see storefront.md; the `autoRecentlyViewed` tag is on every eligible page (on or off) and not per sales channel [verified]. `architecture.md` still says "only when shown" — outdated [verified].
- **Config:** type configs are versioned (`"v"`); validation only for Admin/Sync API writes; errors on `/config/<n>` [verified].
- **ACL:** `mn_recommendation_setup.*` privileges, merged into core cms/product/category roles; existing saved roles keep old privileges until re-saved [verified].
- **i18n:** English and German for storefront and administration; setup headings translatable, setup names not [verified].
- **Performance (R28):** ≤ +79 ms per placement in prod mode on 10,000 products / 50,000 orders, measured in a 2-CPU container [verified: docs/performance.md].

## Global hotspots
The repository has 26 commits, all from 2026-11-23 (one per task plus follow-ups), so churn is not yet meaningful [verified: git log]. Most changed: `src/Type/RuleBased/RuleBasedType.php`, `src/Assignment/{AssignmentResolver,DbalAssignmentSource}.php`, `src/Core/ProductFilter.php`, the setup config validator and the recently-viewed storage [verified].

## Open questions
1. Feedback-board links as evidence for the PRD (owner).
2. Release: the zip excludes in `.shopware-extension.yml` and the CI workflow have not run yet (no GitHub remote, no shopware-cli locally) (owner).
3. Should the administration `viewer` role really carry `user_config` write privileges (administration.md)? (author)
4. Iteration 2 scope and order: tracking metrics, consent for personalized recommendations (owner).
5. Should `architecture.md` be corrected for the placement cache tag, or left as the historic plan (author)?
