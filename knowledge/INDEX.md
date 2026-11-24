# Knowledge index
One line per entry. Agents read this file first, then open only the entries relevant to their module or task.
Maintained by /learn, /retro and /tidy. Keep it short: retired entries are removed from this index.

## Learnings
| ID | Type | Scope | Summary | Status |
|---|---|---|---|---|
| LRN-0001 | mistake | global | Lowercase ids before calling Uuid::isValid() (seen 4) | accepted |
| LRN-0002 | gotcha | global | Never name a test helper setup() or service() (seen 5) | accepted |
| LRN-0003 | mistake | global | Integration tests in a shared test shop must own their data, run sequentially and clean up in finally (seen 12) | accepted |
| LRN-0004 | convention | core | Excluding a product means excluding its parent and its whole variant family (seen 3) | accepted |
| LRN-0005 | gotcha | storefront | A cache tag guarding an on/off switch must be set while the switch is off; test caching in-kernel (seen 2) | accepted |
| LRN-0006 | gotcha | administration | Never put a DAL write violation on the root path of a JSON field (seen 2) | accepted |
| LRN-0007 | convention | global | When narrowing or copying core logic, keep core's cut-offs and order and pin it with a parity test per branch (seen 2) | accepted |
| LRN-0008 | gotcha | types | INSERT … SELECT from live shop tables locks them; read with READ COMMITTED (needs binlog ROW/MIXED) (seen 1) | accepted |
| LRN-0009 | gotcha | global | Test price filters with a logged-in customer and a full cart; perf targets need a noise tolerance (seen 2) | accepted |
| LRN-0010 | gotcha | global | Build admin assets only with SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 and run theme:compile after every SCSS change (seen 4) | accepted |
| LRN-0011 | gotcha | storefront | A plugin CMS block needs a storefront template cms-block-<name>.html.twig (seen 1) | accepted |
| LRN-0012 | convention | global | Cross-task conventions need one explicit owner task (seen 5) | accepted |
| LRN-0013 | mistake | planning | Measure performance requirements on realistic data before the last wave (seen 1) | accepted |
| LRN-0014 | mistake | planning | Give every noun of an acceptance criterion its own test case (seen 3) | accepted |
| LRN-0015 | convention | global | Example code meant to be copied gets production-level review (seen 1) | accepted |
| LRN-0016 | gotcha | global | Delete the test kernel's compiled container and Twig after service or template changes (seen 2) | accepted |
| LRN-0017 | mistake | global | Guard hot-path reads of new columns and put cache clearing into upgrade notes of data-repair migrations (seen 2) | accepted |
| LRN-0018 | gotcha | core | Optional translated fields need a system-language translation row (seen 1) | accepted |
| LRN-0019 | mistake | administration | Bind ACL props as plain booleans and test with a read-only user (seen 2) | accepted |
| LRN-0020 | gotcha | administration | Know the 6.7 admin component pitfalls (modals, tabs, route guards, slots) (seen 4) | accepted |
| LRN-0021 | convention | storefront | Cards with a stretched link: lift every control, focus ring on ::after (seen 2) | accepted |
| LRN-0022 | gotcha | storefront | Plugin CSS and themes: higher specificity, real themes, production locale (seen 3) | accepted |
| LRN-0023 | convention | global | Golden-HTML tests: fingerprint, a failing CI leg, raw-byte proof (seen 3) | accepted |
| LRN-0024 | convention | storefront | Never hide legally required price information in product boxes (seen 3) | accepted |
| LRN-0025 | gotcha | core | setTerm() without SearchRanking only searches translated fields (seen 1) | accepted |
| LRN-0026 | mistake | global | Check dependent version constraints when bumping the version (seen 1) | accepted |
| LRN-0027 | preference | global | Size tests by acceptance criterion and risk (seen 1) | accepted |
| LRN-0028 | preference | global | Keep theme-specific fixes out of this repository (seen 1) | accepted |
| LRN-0029 | mistake | planning | Settle how a requirement will be verified at planning time (seen 1) | accepted |
| LRN-0030 | mistake | planning | A restyled page includes every component it renders (seen 1) | accepted |
| LRN-0031 | mistake | planning | Test the first release against non-default languages and restricted roles (seen 1) | accepted |

## Decisions
| ID | Title | Scope | Status |
|---|---|---|---|
| ADR-0001 | Shopware plugin, not an app | global | accepted |
| ADR-0002 | Own tables instead of custom fields and config | global | accepted |
| ADR-0003 | Co-purchase data precomputed daily, read without locks | types | accepted |
| ADR-0004 | Recently viewed: server-written cookie for guests, table for customers | types | accepted |
| ADR-0005 | Shopper-specific output through an uncached widget | storefront | accepted |
| ADR-0006 | Hard filters applied once in the pipeline | core | accepted |
| ADR-0007 | Public contract with a best-effort SemVer promise and an example plugin | global | accepted |
| ADR-0008 | Release zip built by shopware-cli; built assets never committed | global | accepted |
| ADR-0009 | Narrow price rules for priceRange candidate searches | types | accepted |
| ADR-0010 | Product box settings as versioned JSON on the placement row and the element slot | core | accepted |
| ADR-0011 | Render configured boxes through an internal template that extends box-standard | storefront | accepted |
| ADR-0012 | Saved box settings win; a row without settings keeps extension defaults | core | accepted |
| ADR-0013 | Guarantee the system-language translation row for setups | core | accepted |
| ADR-0014 | The plugin stays theme-neutral; theme fixes live in the themes | global | accepted |
