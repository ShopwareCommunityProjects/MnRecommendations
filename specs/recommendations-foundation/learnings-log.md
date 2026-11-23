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
