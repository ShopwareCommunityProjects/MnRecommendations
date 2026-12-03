# Knowledge index
One line per entry. Agents read this file first, then open only the entries relevant to their module or task.
Maintained by /learn, /retro and /tidy. Keep it short: retired entries are removed from this index.

## Learnings
| ID | Type | Scope | Summary | Status |
|---|---|---|---|---|
| LRN-0001 | mistake | global | Lowercase ids before calling Uuid::isValid() (seen 4) | accepted |
| LRN-0002 | gotcha | global | Never name a test helper setup() or service() (seen 5) | accepted |
| LRN-0003 | mistake | global | Integration tests in a shared test shop must own their data, run sequentially and clean up in finally (seen 16) | accepted |
| LRN-0004 | convention | core | Excluding a product means excluding its parent and its whole variant family (seen 3) | accepted |
| LRN-0005 | gotcha | storefront | A cache tag guarding an on/off switch must be set while the switch is off; test caching in-kernel (seen 3) | accepted |
| LRN-0006 | gotcha | administration | Never put a DAL write violation on the root path of a JSON field (seen 2) | accepted |
| LRN-0007 | convention | global | When narrowing or copying core logic, keep core's cut-offs and order and pin it with a parity test per branch (seen 4) | accepted |
| LRN-0008 | gotcha | types | INSERT … SELECT from live shop tables locks them; read with READ COMMITTED (needs binlog ROW/MIXED) (seen 1) | accepted |
| LRN-0009 | gotcha | global | Test price filters with a logged-in customer and a full cart; perf targets need a noise tolerance (seen 4) | accepted |
| LRN-0010 | gotcha | global | Build admin assets only with SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 and run theme:compile after every SCSS change (seen 4) | accepted |
| LRN-0011 | gotcha | storefront | A plugin CMS block needs a storefront template cms-block-<name>.html.twig (seen 1) | accepted |
| LRN-0012 | convention | global | Cross-task conventions need one explicit owner task (seen 8) | accepted |
| LRN-0013 | mistake | planning | Measure performance requirements on realistic data before the last wave (seen 4) | accepted |
| LRN-0014 | mistake | planning | Give every noun of an acceptance criterion its own test case (seen 5) | accepted |
| LRN-0015 | convention | global | Example code meant to be copied gets production-level review (seen 1) | accepted |
| LRN-0016 | gotcha | global | Delete `var/cache/*/Shopware_Core_Kernel*Container.php*` and `var/cache/*/twig` after service or template changes (seen 5) | accepted |
| LRN-0017 | mistake | global | Guard hot-path reads of new columns and put cache clearing and asset rebuilds into upgrade notes (seen 4) | accepted |
| LRN-0018 | gotcha | core | Optional translated fields need a system-language translation row (seen 1) | accepted |
| LRN-0019 | mistake | administration | Bind ACL props as plain booleans and test with a read-only user (seen 2) | accepted |
| LRN-0020 | gotcha | administration | Know the 6.7 admin component pitfalls (modals, tabs, route guards, slots) (seen 5) | accepted |
| LRN-0021 | convention | storefront | Cards with a stretched link: lift every control, focus ring on ::after (seen 2) | accepted |
| LRN-0022 | gotcha | storefront | Plugin CSS and themes: higher specificity, real themes, production locale (seen 3) | accepted |
| LRN-0023 | convention | global | Golden-HTML tests: fingerprint, a failing CI leg, raw-byte proof (seen 3) | accepted |
| LRN-0024 | convention | storefront | Never hide legally required price information in product boxes (seen 3) | accepted |
| LRN-0025 | gotcha | core | setTerm() without SearchRanking only searches translated fields (seen 1) | accepted |
| LRN-0026 | mistake | global | Check dependent version constraints when bumping the version (seen 1) | accepted |
| LRN-0027 | preference | global | Size tests by acceptance criterion and risk (seen 2) | accepted |
| LRN-0028 | preference | global | Keep theme-specific fixes out of this repository (seen 1) | accepted |
| LRN-0029 | mistake | planning | Settle how a requirement will be verified at planning time (seen 5) | accepted |
| LRN-0030 | mistake | planning | A restyled page includes every component it renders (seen 1) | accepted |
| LRN-0031 | mistake | planning | Test the first release against non-default languages and restricted roles (seen 1) | accepted |
| LRN-0032 | gotcha | global | Treat PHP input and time handling as hostile (month overflow, PCRE $, decoded cookies, zero fractions, --json) (seen 2) | accepted |
| LRN-0033 | mistake | core | Check the request comes from the shopper's storefront before reading browser state on a domain event (seen 1) | accepted |
| LRN-0034 | gotcha | global | Know the integration test kernel's order and service quirks (seen 4) | accepted |
| LRN-0035 | gotcha | core | Write large statistics SQL for MySQL's planner (seen 1) | accepted |
| LRN-0036 | gotcha | storefront | Follow the browser tracking rules (thresholds, removed nodes, beacon capture) (seen 1) | accepted |
| LRN-0037 | mistake | planning | A plan that adds tables or handler side effects owns the tests that enumerate or call them (seen 3) | accepted |
| LRN-0038 | mistake | planning | Features changing shopper behaviour, cookies or consent need an on/off decision and default in the PRD (seen 1) | accepted |
| LRN-0039 | mistake | planning | Counting and attribution requirements name which sources count (seen 1) | accepted |
| LRN-0040 | gotcha | core | Store API login: expect another token; save the header on kernel.request; test login and register (seen 1) | accepted |
| LRN-0041 | gotcha | core | Prove Store API response claims with core's encoder and the real routes (seen 1) | accepted |
| LRN-0042 | mistake | global | Read-modify-write of stored rows inside the row lock; retry deadlocks (seen 1) | accepted |
| LRN-0043 | mistake | global | Every test and check must be able to fail (seen 3) | accepted |
| LRN-0044 | convention | global | API docs state exactly what the code does, checked route by route; observe lifecycle behaviour before documenting it (seen 3) | accepted |
| LRN-0045 | mistake | global | Scripts that change shared test infrastructure must always restore it (manifest, signals incl. tee, group-signal test, in-script guard) (seen 1) | accepted |
| LRN-0046 | mistake | planning | Plan the failure modes of a new external dependency as tests before the last wave (seen 1) | accepted |
| LRN-0047 | gotcha | types | Know Shopware 6.7's OpenSearch integration quirks (no client timeout, throw default, listener errors, result state) (seen 1) | accepted |
| LRN-0048 | gotcha | global | Test what CI actually installs and runs (lowest deps incl. tools, zend.assertions=1, APP_ENV=test, lowest core's behaviour, setup-extension theme) (seen 1) | accepted |
| LRN-0049 | mistake | planning | Plan a run of the full CI workflow on GitHub before the publish step (seen 1) | accepted |
| LRN-0050 | convention | global | Release tooling and history rewrites must not leak what they remove (seen 1) | accepted |
| LRN-0051 | gotcha | global | After a repository move, re-check the settings docs rely on and read the new home's rules (seen 1) | accepted |
| LRN-0052 | gotcha | core | Follow-up writes on a DAL delete run in system scope and inside the delete's transaction (seen 1) | accepted |

## Decisions
| ID | Title | Scope | Status |
|---|---|---|---|
| ADR-0001 | Shopware plugin, not an app | global | accepted |
| ADR-0002 | Own tables instead of custom fields and config | global | accepted |
| ADR-0003 | Co-purchase data precomputed daily, read without locks | types | accepted |
| ADR-0004 | Recently viewed: server-written cookie for guests, table for customers | types | accepted |
| ADR-0005 | Shopper-specific output through an uncached widget | storefront | accepted |
| ADR-0006 | Hard filters applied once in the pipeline | core | accepted |
| ADR-0007 | Public contract with a best-effort SemVer promise and an example plugin | global | superseded by ADR-0028 |
| ADR-0008 | Release zip built by shopware-cli; built assets never committed | global | superseded by ADR-0029 |
| ADR-0009 | Narrow price rules for priceRange candidate searches | types | accepted |
| ADR-0010 | Product box settings as versioned JSON on the placement row and the element slot | core | accepted |
| ADR-0011 | Render configured boxes through an internal template that extends box-standard | storefront | accepted |
| ADR-0012 | Saved box settings win; a row without settings keeps extension defaults | core | accepted |
| ADR-0013 | Guarantee the system-language translation row for setups | core | accepted |
| ADR-0014 | The plugin stays theme-neutral; theme fixes live in the themes | global | accepted |
| ADR-0015 | Statistics counted in the browser, stored as anonymous daily totals | global | accepted |
| ADR-0016 | Attribution through a browser-written first-party origin cookie | global | accepted |
| ADR-0017 | Orders and revenue calculated when the statistics are read | global | accepted |
| ADR-0018 | Monthly totals with completeness markers for long periods | global | accepted |
| ADR-0019 | Tracking off by default per sales channel; consent entry only where on | global | accepted |
| ADR-0020 | Store API shopper state stored server-side per context token | global | accepted |
| ADR-0021 | Store API responses are plugin-owned structs; products through core's encoder | core | accepted |
| ADR-0022 | Shopper-specific boxes in CMS responses are deferred to the setup route | storefront | accepted |
| ADR-0023 | Rule-based candidates follow core's OpenSearch switch through core's searcher | types | accepted |
| ADR-0024 | OpenSearch failures follow core; no plugin-side timeout | types | accepted |
| ADR-0025 | Responses with an outage-emptied placement are not HTTP-cached | storefront | accepted |
| ADR-0026 | Parity definition between OpenSearch and MySQL candidate searches | types | accepted |
| ADR-0027 | OpenSearch testing with a sibling container in locked slots of the shared test shop | global | accepted |
| ADR-0028 | Binding SemVer for the public API from 1.0.0; 1.x fixes 12 months after 2.0.0, best effort | global | accepted |
| ADR-0029 | Composer is the install path; CI pins the minimum, resolves the newest 6.7 and gates tags | global | accepted |
| ADR-0030 | Release term list as keyed hashes; one-time verified history rewrite | global | accepted |
