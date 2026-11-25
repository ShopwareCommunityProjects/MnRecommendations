# Learning candidates: FEAT-0004
Raw log written during /build. Reviewed by /retro. Not read by other features.

| When | Task | Source | Observation |
|---|---|---|---|
| 2026-11-24 | T1 | implementer [LEARNING] | FoundationTest lists every plugin table/FK; a task adding tables must own it (here fixed by the orchestrator after the implementer stopped at the owned-file boundary). |
| 2026-11-24 | T1 | implementer [LEARNING] | Shared JSON fixtures re-encoded by PHP turn `{"0": …}` into a list; "not a list" invalid cases need non-numeric keys. |
| 2026-11-24 | T1 | implementer [LEARNING] | Delimiter-based cookie format (`_ . ~`) clashes with free-text placement names (no naming rule); check every free-text field when designing a format. Decision for T4/T5: encode the placement in the cookie. |
| 2026-11-24 | T2 | implementer surprise | Cookieless beacons get a storefront session cookie (session starts before the controller); allowed by R8 but T11's cookie check must expect it, and bots create sessions before being filtered. |
| 2026-11-24 | T1/T2 | implementer surprise | tier-app: MySQL needs -h127.0.0.1; PHPStan at /tmp/tools/vendor/bin/phpstan; macOS tar needs --no-xattrs --no-mac-metadata; shop had the plugin recorded at 0.2.0. |
| 2026-11-24 | T1/T2 | reviewer [LEARNING] | PHP relative month arithmetic (`-13 months`) overflows at month ends; retention/period cutoffs need clamped month math in one shared helper. |
| 2026-11-24 | T1/T2 | implementer [LEARNING] | PHP decodes percent-encoding in cookie values ($_COOKIE / $request->cookies); a percent-encoded cookie format must be read from the raw Cookie header (T5). |
| 2026-11-24 | T1/T2 | orchestrator | Second review round (6 findings: R13 month overflow, test sizing, body size, deadlock retry). |
| 2026-11-24 | T5 | implementer [LEARNING] | PCRE `$` matches before a trailing newline; validation of decoded input needs `\z` or the `D` modifier (BeaconParser fixed by the orchestrator). |
| 2026-11-24 | T5 | implementer [LEARNING] | A variant family's parent is never purchasable; CartService::add drops it silently, so order tests need a variant or a standalone product. |
| 2026-11-24 | T5 | implementer surprise | `request_stack` (not RequestStack::class) is the public id in the test kernel; CheckoutOrderPlacedEvent fires after the order write, outside its transaction. |
| 2026-11-24 | T4 | implementer deviation | No visit-start field in the cookie: without consent, >30 min idle drops all, else entries >24 h dropped. |
| 2026-11-24 | T5 | reviewer [LEARNING] | Server code reading browser state (cookies) on a domain event must check the request comes from the shopper's channel; admin proxy orders and Store API fire the same events with someone else's cookies. |
| 2026-11-24 | T3/T4 | reviewer [LEARNING] | When one task delivers a pure module, the task wiring it in needs each call site in its Done when (T3 lacked startPage/record/setConsent; added). |
| 2026-11-24 | T4/T5 | orchestrator | Second review round (admin-order attribution, clock skew, deleted setup ordering, snippet, test sizing). |
| 2026-11-24 | T6 | implementer [LEARNING] | Test kernel env follows the shop's .env (dev in tier-app): delete var/cache/dev_*/Shopware_Core_KernelDevContainer.php* after service changes; CLAUDE.md/LRN-0016 name only the prod file (for /retro). |
| 2026-11-24 | T6 | implementer [LEARNING] | Admin API money values need JSON_PRESERVE_ZERO_FRACTION (15.0 otherwise becomes 15). |
| 2026-11-24 | T6 | implementer [LEARNING] | Change order states in integration tests through /api/_action/order/{id}/state/{transition}; StateMachineRegistry is not public in the test container. |
| 2026-11-24 | T6 | reviewer [LEARNING] | Pick top-1 per group in SQL, never by fetching all rows sorted and deduplicating in PHP. |
| 2026-11-24 | T6 | reviewer | Index for the default "all channels" origin query missing (T1 DDL); PHP-side distinct order aggregation deviates from the plan's COUNT(DISTINCT); both handed to T10 to measure. |
| 2026-11-24 | T6 | orchestrator | Second review round (setupNames unbounded fetch, distinct-order assertions, docblock/error text, live version). |
| 2026-11-24 | T3 | implementer [LEARNING] | In-kernel storefront tests rendering several URLs must call twig->resetGlobals() between requests (activeRoute etc. persist); a full services reset would empty the in-process HTTP cache. |
| 2026-11-24 | T3 | implementer [LEARNING] | `system:config:set` without --json stores the string "false", which reads as on; use --json for booleans. |
| 2026-11-24 | T3 | implementer [LEARNING] | Gating cached markup with Twig config() already tags the page with the config cache tag, on or off (LRN-0005). |
| 2026-11-24 | T3 | implementer deviation | IntersectionObserver thresholds 0..1 in 0.05 steps (tall roots); page type from core activeRoute. |
| 2026-11-24 | T3 | reviewer [LEARNING] | A viewport-relative visibility rule needs IntersectionObserver threshold steps ≤ 0.5·V/H (thresholds are fractions of the target). |
| 2026-11-24 | T3 | reviewer [LEARNING] | A page-level tracker fed by a MutationObserver must also release removed nodes (unobserve, drop timers). |
| 2026-11-24 | T3 | reviewer notes for T11/T12 | Safari auxclick (middle clicks may be missed); theme quick-view links without data-ajax-modal count as clicks (compatibility note); README: --json for the boolean setting. |
| 2026-11-24 | T9 | implementer [LEARNING] | Extending a core Twig block that is one branch of a v-if/v-else-if/v-else chain must not add siblings after {% parent %}; wrap or use an inner block. |
| 2026-11-24 | T7–T9 | implementer [LEARNING] | Admin order detail creates a draft order version on every open; cleanup must remove draft order/version rows. Locale switching in Playwright: wait after login, navigate by hash only. |
| 2026-11-24 | T7 | orchestrator (screenshots) | Placements table still scrolls horizontally at 1440 px for long element labels ("Conversion" cut); a deleted setup with only daily rows shows "Unknown setup" (no name snapshot). Cosmetic, left for owner feedback. |
| 2026-11-24 | T10 | implementer [LEARNING] | Check opcache cache_full before perf runs; restart the FPM master with kill -USR2 (service reload does nothing in dockware); full OPcache explained a 30 % drift. |
| 2026-11-24 | T10 | implementer [LEARNING] | Aggregate-on-read statistics over ~2 M dense daily rows exceed 1 s from 90 days (3 temp-table GROUP BYs per request); the volume check belongs in planning (LRN-0013/0029). |
| 2026-11-24 | T10 | implementer [LEARNING] | Capture a reader's real SQL for EXPLAIN through a DBAL logging middleware instead of copying it into the harness. |
| 2026-11-25 | T10b | implementer [LEARNING] | Large MySQL GROUP BYs: group in key order or UNION ALL small per-bucket groupings (temp-table grouping ~5 µs/row vs ~0.2 µs); measure shapes with SHOW PROFILES. |
| 2026-11-25 | T10b | implementer [LEARNING] | Joins through order→state_machine_state need the plugin table first (STRAIGHT_JOIN), or MySQL reads every order. |
| 2026-11-25 | T10b | implementer [LEARNING] | ApexCharts category axis needs label strings as x; node tests passed, only the browser caught it. |
| 2026-11-25 | T10b | implementer [LEARNING] | A scheduled-task handler with new side effects leaks data in existing tests that call run(); grep its callers. Perf seed removal missed the new tables (fixed by the orchestrator). |
| 2026-11-25 | T10b | reviewer [LEARNING] | A precomputed table the read path relies on needs an initial fill on update or an upgrade note (LRN-0017 family). |
| 2026-11-25 | T11 | implementer [LEARNING] | Playwright can't read sendBeacon Blob bodies in Chromium; capture them in the page (wrap Blob/sendBeacon + exposeBinding). |
| 2026-11-25 | T11 | implementer [LEARNING] | tier-app's HTTP cache never hits in dev; "served from cache" browser checks need prod mode or an in-kernel test. |
| 2026-11-25 | T11 | implementer [LEARNING] | Restricted admin users for checks: keep the role keys in the saved privileges; admin language follows the user's localeId (set via API, restore). Use instant scrolling (themes set scroll-behavior: smooth). |
