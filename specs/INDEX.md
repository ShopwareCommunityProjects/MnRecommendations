# Feature board
One line per feature. Updated by /pm, /plan and /build.

| ID | Slug | Title | Status | Created | Done | Outcome |
|---|---|---|---|---|---|---|
| FEAT-0001 | recommendations-foundation | Recommendations foundation | done | 2026-11-23 | 2026-11-23 | 29/29 AC met (5 after rework: R6, R11, R22, R24, R28); R28 needed T15b; live in the owner's shop 2026-11-23 (unconfigured); retro: LRN-0001..0015, ADR-0001..0009 |
| FEAT-0002 | display-admin-polish | Display and admin polish (configurable/compact product boxes, admin aligned with core) | done | 2026-11-23 | 2026-11-24 | 12/13 AC met, R7 not measured with final styles (owner); 3 FEAT-0001 bugs fixed (heading language, list search, list ACL); retro: LRN-0016..0031, ADR-0010..0014 |
| FEAT-0007 | assigned-setups-tabs | Assigned setups as tabs in the element (quick feature, no PRD: owner decisions 2026-11-24: own tab row, not merged with core cross-selling; tabs only for source "assigned") | done | 2026-11-24 | 2026-11-24 | 0.3.0; integration test + browser check (consent / no consent) |
| FEAT-0003 | curated-recommendations | Curated recommendations: manual reusable lists, upsell ("better version") — from FEAT-0001 iteration 2 | backlog | 2026-11-23 | | |
| FEAT-0004 | recommendation-tracking | Tracking: impressions, clicks, add to cart, orders and revenue per setup and placement; statistics view, chart, CSV, order line origin; anonymous totals + 7-day attribution with consent; on/off per sales channel (default off) | in-progress | 2026-11-23 | | |
| FEAT-0005 | personalized-recommendations | Personalized recommendations from the shopper's history; depends on FEAT-0004; open: same or separate consent — from FEAT-0001 iteration 2 | backlog | 2026-11-23 | | |
| FEAT-0006 | recommendations-ai | AI / Copilot: generate or explain setups; depends on FEAT-0003–0005 and Shopware's Copilot roadmap — from FEAT-0001 iteration 2 | backlog | 2026-11-23 | | |
| FEAT-0008 | recommendations-store-api | Headless: Store API routes for recommendations by setup/product and by placement (with cart), recently viewed record/read/clear tied to the context token instead of the cookie, docs and a check with a headless frontend; today the element data is in the Store API CMS response only for directly rendered setups (owner request 2026-11-24) | backlog | 2026-11-24 | | |
| FEAT-0009 | rule-based-opensearch | Rule-based candidate search through Elasticsearch/OpenSearch when enabled (today all queries run on MySQL; works with OpenSearch on, measured ≤ +79 ms on 10,000 products without it); worth it mainly for catalogues well above 10,000 products; could be combined with FEAT-0008 (owner request 2026-11-24) | backlog | 2026-11-24 | | |
