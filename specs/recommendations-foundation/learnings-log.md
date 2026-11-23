# Learning candidates: FEAT-0001
Raw log written during /build. Reviewed by /retro. Not read by other features.

| When | Task | Source | Observation |
|---|---|---|---|
| 2026-11-23 | T1 | implementer [LEARNING] | `HttpClient` is deprecated (v6.8) in 6.7 storefront JS; use native `fetch()` in T7/T8. |
| 2026-11-23 | T1 | implementer [LEARNING] | In 6.7 storefront JS only `PluginManager`/`PluginBaseClass` are globals; `CookieStorageHelper`/`HttpClient` are module imports, node tests need resolve hooks. |
| 2026-11-23 | T1 | implementer [LEARNING] | `CI=1 bin/build-administration.sh` skips DB-installed plugins (build "succeeds" without the plugin); full admin build OOMs in tier-app (4 GB). Use `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1` without CI. |
| 2026-11-23 | T1 | implementer [LEARNING] | Admin API plain JSON puts EntityExtension associations under `extensions.<name>`. |
| 2026-11-23 | T1 | implementer [LEARNING] | DAL base fields are ApiAware for every source; `TranslationsAssociationField` has CascadeDelete by default. |
| 2026-11-23 | T1 | implementer [LEARNING] | Lowest PHPStan 2.1.0 flags closure `use` vars as unused when only used by a `require` inside. |
| 2026-11-23 | T1 | implementer surprise | PHPStan lives at /tmp/tools/vendor/bin in tier-app (not shop vendor/bin); container mysql CLI can't reach the socket (use DBAL); docker cp files are root-owned. |
| 2026-11-23 | T1 | implementer surprise | actionlint and shopware-cli images could not be pulled; release job flags unverified. No task owns CLAUDE.md. |
| 2026-11-23 | T1 | Q10 result | `CookieGroupCollectEvent`, `sw-product-detail-cross-selling`, `sw-category-detail-products`, `base_esi_footer`, cart/off-canvas blocks, CMS `product-slider` and `StorefrontRenderEvent` exist identically in v6.7.14.0 and v6.7.16.0 (confirm page gained blocks only in 6.7.16) → `~6.7.14` kept. Verified by implementer and reviewer. |
| 2026-11-23 | T1 | reviewer [LEARNING] | shopware-cli `extension zip` is a deprecated alias of `extension package` (removal 2027-02-10); check release tool commands named in plans for deprecation, or pin the tool version. |
| 2026-11-23 | T1 | reviewer follow-up | `dal:validate`: missing reverse associations language→SetupTranslation and salesChannel→PlacementSetting; DB cascade works but no DAL delete events for placement settings on sales channel delete → consider in T2 cache invalidation. |
| 2026-11-23 | T1 | reviewer follow-up | Extra FK co_purchase.sales_channel_id and Setup reverse associations (productAssignments, categoryAssignments, placementSettings) are public entity contract → T13 lists them in docs/compatibility.md. Release zip would include specs/, knowledge/, tests/ → T13 adds .shopware-extension.yml excludes. |
| 2026-11-23 | T1 | second review round | Round 2 needed: release command deprecation (zip → package, action v3) and stub comments naming their tasks. |
| 2026-11-23 | T3 | implementer [LEARNING] | Area seed files run in `tests/ci/seed.php`'s scope: assigning `$variables = []` silently wiped the base env output. Prefix area variables (e.g. `$assignment*`). |
| 2026-11-23 | T3 | implementer [LEARNING] | PHPStan level 8 flags injected seed-scope variables as undefined; file-level `@var` doesn't help. Use `if (!isset($container, ...)) throw` + `assert(... instanceof ...)`. Relevant for all area seed files. |
| 2026-11-23 | T3 | implementer [LEARNING] | `CategoryBreadcrumbBuilder::getProductSeoCategory()` is public and implements "main category for the channel, else SEO category"; load the product with inheritance for variants; names via `getTranslation('breadcrumb')`. |
| 2026-11-23 | T3 | implementer surprise | tier-app runs APP_ENV=dev. `EffectiveAssignment` marked public API (return type of resolve()) → T13 lists it in compatibility.md. |
| 2026-11-23 | T3 | reviewer [LEARNING] | When testing "default X, else fallback Y", seed data where X and Y differ, or the test can't tell them apart (EffectiveAssignmentTest no-salesChannelId case). |
| 2026-11-23 | T3 | reviewer [LEARNING] | A public resolver's docblock should say what it does not guarantee (AssignmentResolver returns inactive and all-type setup ids) so parallel consumers (T5, T8) filter themselves. |
| 2026-11-23 | T3 | reviewer follow-up (non-blocking) | EffectiveAssignmentController/DbalAssignmentSource: strtolower after Uuid::isValid is dead code, uppercase ids → 400; no-channel case returns `none` without own/parent; restricted-user ACL untested (T11 needs mn_recommendation_setup:read for names). Candidates for T14. |
| 2026-11-23 | T2 | implementer [LEARNING] | `SalesChannelContextFactory::create()` ignores `customerGroupId` without a customer; customer-group price tests need a real customer in that group. |
| 2026-11-23 | T2 | implementer [LEARNING] | `calculatedPrice` is always the base price; advanced (rule) prices land in `calculatedPrices` — R21 price tests must assert those. |
| 2026-11-23 | T2 | implementer [LEARNING] | In the prod-env test kernel CartRuleLoader, CartService, CacheTagCollector aren't public; evaluate rules via CheckoutRuleScope or build instances. |
| 2026-11-23 | T2 | implementer [LEARNING] | Old values in DAL writes: `requestChangeSet()` in PreWriteValidationEvent (covers deletes); `getBefore()` returns raw (binary) values; translation PK arrives as [fkField, languageId]. |
| 2026-11-23 | T2 | implementer [LEARNING] | StaticSalesChannelRepository has no aggregate(); a repository extending SalesChannelRepository needs `@phpstan-ignore class.extendsFinalByPhpDoc`. |
| 2026-11-23 | T2 | implementer surprise | A test helper named `service()` collides with static IntegrationTestCase::service() (fatal). No owner for validateConfig() on setup write. |
| 2026-11-23 | T2 | contract for later tasks | Candidates::withCacheTags (T5 adds CO_PURCHASE_TAG); recommendForPlacement(..., ?Request); label snippet `mn-recommendations.types.<name>.label` + config component `mn-recommendations-type-config-<name>` by convention (T10/T13); endpoints return plain lists; tag `mn-recommendation-assignments` must be added by T8 for `assigned` mode; RegistryEndpointTest to re-run once types/placements exist. |
| 2026-11-23 | T2 | reviewer [LEARNING] | Tests that compare an endpoint's output with the same registry it reads prove nothing when the registry is empty — assert named members (RegistryEndpointTest → T14). |
| 2026-11-23 | T2 | reviewer follow-up | validateConfig() had no caller → new task T2b added to tasks.md by the orchestrator. T14: restricted-user ACL test (403) for registry and effective-assignment endpoints; T13: document stock semantics and contract additions; T15: include parent-product candidates (extra aggregate query). |
