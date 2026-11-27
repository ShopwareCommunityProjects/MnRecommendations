# Public API review before 1.0.0 (FEAT-0010, T5)

Reviewed 2026-11-27 at `44c2ad3` (T1, T3, T4, T6 committed). Scope: every item of every section of `docs/compatibility.md` (as of 0.6.0) and every class with the docblock `Public API: stable within a major version` (`grep -rl "Public API: stable" src`: 29 files, all listed in part B).

Review questions per item (architecture.md, *R7, R12*):

1. **Used:** used by the example plugin (`examples/MnRecommendationsExample`) or documented in `docs/extending.md` / `docs/store-api.md`?
2. **Stable:** can it be kept stable for a whole major version?
3. **Too much:** is a constructor, method, constant or field promised (or left ambiguous) that should be internal?
4. **Still true:** are the 0.x-era statements still true (deleting a setup after R4, verified versions, "best effort")?
5. **Matches code:** does the promise match the code (LRN-0044)?

Verdicts (**widen** is an addition to the plan's set keep / clarify / narrow / change code, for ambiguous public members that are now explicitly promised): **keep** (no change), **clarify** (wording only, nothing narrowed or widened that was relied on), **narrow** (a promise or an ambiguous public member becomes explicitly internal; doc and docblock only), **widen** (an ambiguous public member becomes explicitly promised; doc only), **change code** (breaks code an extension could call; needs owner approval, Open question 15).

## Result

- **No `change code` verdict.** No public class, method, field, route, template block or identifier is removed, renamed or changes behaviour. Nothing waits for owner approval under Open question 15.
- **Narrow (doc and docblock only, `@internal` added):** `BoxSettings::fromQuery()`, `toQuery()`, `QUERY_SIZE`, `QUERY_PARTS`; `RecommendationService::CANDIDATE_FACTOR`, `MIN_CANDIDATES`; `SetupDefinition::DEFAULT_MAX_PRODUCTS`; `AssignmentResolver::reset()` (already: `resolveMany()`, the constructors of `RecommendationService` and `AssignmentResolver`). Subclassing or decorating `RecommendationService` and `AssignmentResolver` stated as not covered (mocking is). None of these was listed in compatibility.md, used by the example or recommended in the guides.
- **Widen (doc only; a verdict added to the plan's set):** the constructors of both events (new constructor arguments only as optional trailing ones) and `EffectiveAssignment::own()`/`parent()`/`category()`/`none()` (the only way for an extension's unit tests to build these values: the events have no other factory, `EffectiveAssignment`'s constructor is private); the definitions' `ENTITY_NAME`; the extensions' `FIELD`; the selectors of `MnRecommendationWidget` and `MnRecentlyViewed`. Each is a value or signature that already has to stay stable for the promised behaviour. Judgment call; the owner can revert any of these before the tag without touching code.
- **Clarify:** the binding promise replaces "best-effort basis" and the "Before 1.0.0" paragraph; support period; deletion behaviour after R4; when `RecommendationsLoadedEvent` isn't dispatched (placement off/without setup/type not allowed was missing); CI legs and OpenSearch "verified" lines; package name.
- **Changelog:** `CHANGELOG.md` `## 1.0.0` names the review and every item above as the last breaking changes before 1.0.0.
- **[ADR candidate]** "Binding SemVer for the public API from 1.0.0; 1.x supported 12 months after 2.0.0; best effort only for support response times" — supersedes the promise part of ADR-0007 (best-effort SemVer); ADR-0007's example-plugin and ExamplePluginTest parts stay.

## A. docs/compatibility.md, item by item

### Introduction and policy

| Item | Used | Verdict | Reason |
|---|---|---|---|
| "followed on a best-effort basis; not a support or warranty commitment" | README *Support and versions* | clarify | Q4: no longer true from 1.0.0 (PRD decision, R7). Replaced by *The promise*: binding for the API, best effort only for support response times, no warranty (MIT). |
| "Before 1.0.0 (the `0.x` releases) … breaking changes possible" | — | clarify | Q4: obsolete at 1.0.0. Replaced by the binding promise, deprecation rule and support period (R12). |
| Package identity | README install | clarify | Q4: package is `mnaczenski/recommendations` (T1); plugin name and namespace unchanged. Named in the first line. |
| "Everything marked `Public API: stable…` in its docblock" | ExamplePluginTest | clarify | Q3: class-level marker plus member-level `@internal` (e.g. `resolveMany()`) was ambiguous. Now: "except members marked `@internal`; for classes, what is promised is listed in the table". |

### PHP

| Item | Used | Verdict | Reason |
|---|---|---|---|
| `Tags` (`TYPE`, `PLACEMENT`) | example `services.php`, extending.md | keep | Q1–Q5 fine; the values match the code. |
| `Core\RecommendationTypeInterface` | example `NewArrivalsType`, extending.md | keep | Q2: rule "no new methods in minors, new optional interface instead" covers it. Docblock statements still true (widget route for shopper-specific setups; Store API defers them, documented in extending.md). |
| `Core\RecommendationPlacementInterface` | example `CheckoutFinishPlacement`, extending.md | keep | Q4: "removing the setup switches it off" stays true; deleting the setup now also switches it off (R4), consistent. |
| `Core\RecommendationRequest` (constructor, `forProduct()`, getters, `with*()`) | example, ExamplePluginTest, extending.md | keep | Q5: all getters incl. `getAllExcludedProductIds()` are covered by "every getter"; immutable copies as documented. |
| `Core\Candidates` | example | keep | Q5: listed members equal the public members. |
| `Core\RecommendationResult` | example `FinishPageRecommendations`, extending.md | keep | Q5: constructor with optional `?BoxSettings`, `empty()`, getters (`getPlacement`, `getSetup`, `getSetupId`, `getType`, `getHeading`, `getProducts`, `getBoxSettings`), `withProducts()`, `withBoxSettings()`, `isEmpty()` all exist. |
| `Core\BoxSettings` | extending.md *Product box settings* | narrow | Q3: `fromQuery()`, `toQuery()`, `QUERY_SIZE`, `QUERY_PARTS` are public members of a public final class but serve the internal widget URL (compatibility already lists `boxSize`/`boxParts` as internal). Marked `@internal`, named internal in the table. Listed members unchanged. |
| `Core\RecommendationService` (rule, `recommend()`, `recommendForPlacement()`, service id) | example subscriber, ExamplePluginTest (mocks it), extending.md | narrow | Q3: public constants `CANDIDATE_FACTOR`, `MIN_CANDIDATES` were unlisted; marked `@internal` (extending.md now says the ×3/24 rule is current behaviour, types use `$limit`). The class isn't final (the example's test mocks it), so subclassing/decorating is stated as not covered; new public methods may come in minors. Q5: box-settings rule matches `recommendForPlacement()`. |
| `Core\Event\RecommendationCriteriaEvent` (event, getters) | extending.md | widen | Q1/Q3: extensions' listener tests need to construct the event; its constructor only takes public types. Constructor listed as public. |
| `Core\Event\RecommendationsLoadedEvent` (event, getters, `setResult()`) | extending.md | widen + clarify | Constructor listed (as above). Q5: the docblock and extending.md listed when it isn't dispatched but missed the placement cases (`recommendForPlacement()` returns early when the placement is off/without setup or doesn't allow the type); docblock and guide corrected. |
| `Assignment\AssignmentResolver` (`resolve()`, service id) | extending.md | narrow | Q3: `reset()` (container reset) now `@internal`; `resolveMany()` and constructor already were; named in the table. Not final: subclassing not covered. |
| `Assignment\EffectiveAssignment` (constants, properties, `isNone()`, JSON shape) | extending.md, Admin API JSON | widen | Q3: the named constructors are the only way to build the value (private constructor); extensions stubbing `resolve()` in tests need them. Listed as public; trivial, stable. |
| Entity definitions, entities, collections (15 classes) | extending.md, Admin API | clarify | Q3: the promise didn't say which members. Now: `ENTITY_NAME`, the entities' getters/setters of the fields under *Data*; `SetupDefinition::DEFAULT_MAX_PRODUCTS` (unlisted default) marked `@internal`. |
| Entity extensions (`mnRecommendationAssignments`) | Admin API, extending.md | widen | The constant `FIELD` equals the promised name; listed so code may use it. |

### Service tags

| Item | Used | Verdict | Reason |
|---|---|---|---|
| `mn.recommendations.type` | example | keep | Matches `Tags::TYPE`; example registered with it (ExamplePluginTest). |
| `mn.recommendations.placement` | example | keep | Matches `Tags::PLACEMENT`. |

### Data

| Item | Used | Verdict | Reason |
|---|---|---|---|
| Entities and fields (5 entities, reverse associations) | Admin API, extending.md | clarify | Q5: fields equal the definitions' `defineFields()` (checked per definition); the translation entity's core-generated fields (`mnRecommendationSetupId`, `languageId`, `mnRecommendationSetup`, `language`) were missing and are added (see part B, `SetupTranslationEntity`). |
| What deleting does: a setup | README *Placements* | clarify | Q4: no longer true after R4. Now: placement settings keep their row with `setupId` null and are switched off, on every DAL delete path, as a normal write (events fire); the update to 1.0.0 repairs old rows once (T3 handoff). |
| What deleting does: product/category, sales channel, language, customer | data-and-privacy.md | keep | Q5: matches the `ON DELETE CASCADE` foreign keys in the migrations. Statistics rows of a sales channel are deleted too, but those tables are internal (data page lists them). |
| Type names and configs (`recentlyViewed`, `alsoBought`, `ruleBased` v1) | extending.md | keep | Stable by the "never reinterpret a config version" rule. |
| Placement names | extending.md | keep | |
| Configuration `trackingEnabled` | README | keep | Matches `config.xml`. |
| Statistics counting rule | extending.md | keep | Unchanged since 0.4.0; covered by tests. |
| Product box settings v1 | extending.md | keep | Matches `BoxSettings::validate()` codes. |
| Shopping Experiences element, slot keys, block | extending.md | keep | |
| Cache tags | extending.md | keep | |
| Criteria title `mn-recommendations::rule-based::candidates` | extending.md | keep | Promised in 0.6.0; stable string. |
| Console command `mn:recommendations:index-co-purchase` (`-s`, repeatable) | extending.md | keep | Matches `IndexCoPurchaseCommand` (`VALUE_IS_ARRAY`). |
| Validation of setup writes | extending.md | keep | |

### Store API

| Item | Used | Verdict | Reason |
|---|---|---|---|
| Routes (9 route names, methods, parameters) | store-api.md | keep | Q5: the 9 route names in `Controller/StoreApi` equal the table; guide examples are checked by GuideExamplesTest/OpenApiSchemaTest in CI. |
| Response objects and apiAliases | store-api.md | keep | Aliases equal `StoreApiConventions::ALIAS_*`. "New fields in minors, none removed" fits a binding promise. |
| Report events and limits | store-api.md | keep | Fixed-window wording already corrected in 0.5.0 (LRN-0044). |
| Error codes (4) | store-api.md | keep | Equal the codes in the routes. |
| Results, consent rules, recently viewed, counting and attribution | store-api.md | keep | Reviewed route by route in 0.5.0; unchanged since. |

### Administration

| Item | Used | Verdict | Reason |
|---|---|---|---|
| Naming conventions (type label, config component and props, placement label, error snippet) | example admin code, extending.md | keep | Example uses all four. |
| Privileges (4 roles, `mn_recommendation_statistics:read`) | README | keep | Present in the administration ACL code. |
| Snippet key namespaces | extending.md | keep | |

### Storefront

| Item | Used | Verdict | Reason |
|---|---|---|---|
| Templates and their variables/blocks (component, placeholder, placement, base, element blocks) | example finish template, extending.md | keep | Q5: all 18 listed blocks exist exactly once in `src/Resources/views`. |
| Page data `mnRecommendations` / `result` | extending.md | keep | |
| Store API data of the element | store-api.md | keep | Points to the Store API section. |
| JS plugins | — | clarify | Q3/Q5: `MnRecommendationTabs` and `MnRecommendationTracking` had selectors, `MnRecommendationWidget` and `MnRecentlyViewed` didn't. Selectors from `main.js` added (`[data-mn-recommendation-widget]`, `[data-mn-recently-viewed]`); `MnRecentlyViewed`'s options internal like the tracking plugin's. |
| Data attributes | extending.md | keep | |
| Consent cookies | README, data-and-privacy.md | keep | |
| Snippet keys `mnRecommendations` | extending.md | keep | |
| CSS classes | extending.md | keep | |

### Behaviour with OpenSearch

| Item | Used | Verdict | Reason |
|---|---|---|---|
| When / what extensions see / what stays on the database / results / failures / hanging | extending.md | keep | Stated in 0.6.0 and checked then; the hang is also a README limitation (T6). |
| "Verified on Shopware 6.7.16 only … their CI legs run without it" | — | clarify | Q4: no longer true with T4's workflow: OpenSearch integration runs on 6.7.14.0 and the newest 6.7. Now "Tested in CI with OpenSearch 2.19 on 6.7.14.0 and the newest 6.7"; releases in between not tested one by one (matches README limitation). Becomes true with the first green public CI run, which R8 requires before the tag. |

### What is not

| Item | Verdict | Reason |
|---|---|---|
| `@internal` classes, built-in implementations, storefront/Admin API routes, Store API internals, DBAL tables, statistics internals, other criteria titles and log texts, request attribute and template variable, CMS block template, markup and CSS, administration components, product box template/query parameters/`LayoutOptions`/`PlacementSettings::boxSettings()` | keep | Q3: all still internal in code. New since 0.6.0: `SetupDeletionSubscriber` and the repair migration are `@internal` (T3), covered by "classes marked `@internal`". |

### Versions, Shopware range, How compatibility is checked, known dependencies

| Item | Verdict | Reason |
|---|---|---|
| Patch / minor / major rules, "no new methods on public interfaces in minors" | clarify | Major rule reworded to the deprecation rule of *The promise*; support period added (R12). |
| Shopware range `~6.7.14` | clarify | Added PHP 8.2 or newer (`composer.json`). |
| CI description ("lowest and highest", "6.7.14.0, 6.7.16.0 (the latest release) and trunk") | clarify | Q4: outdated (architecture *Corrections*, T4 handoff). Now as T4 runs it: every Shopware-dependent job on 6.7.14.0 and the newest released 6.7 (resolved from Packagist), static on PHP 8.2 lowest / 8.3, 8.4 highest, integration with OpenSearch off and on on both, trunk without OpenSearch allowed to fail, skip check. |
| Known dependencies: "Verified on 6.7.16" in two rows | clarify | Q4: replaced by "covered by the OpenSearch integration tests" / "covered by an integration test" (both run on both legs). |
| Other known-dependency rows | keep | |

## B. Classes with the public docblock (cross-check: `grep -rl "Public API: stable" src`, 29 files)

| Class | In compatibility.md | Verdict | Change |
|---|---|---|---|
| `Tags` | PHP | keep | — |
| `Core\RecommendationTypeInterface` | PHP | keep | — |
| `Core\RecommendationPlacementInterface` | PHP | keep | — |
| `Core\RecommendationRequest` | PHP | keep | — |
| `Core\Candidates` | PHP | keep | — |
| `Core\RecommendationResult` | PHP | keep | — |
| `Core\BoxSettings` | PHP | narrow | `@internal` on `fromQuery()`, `toQuery()`, `QUERY_SIZE`, `QUERY_PARTS` |
| `Core\RecommendationService` | PHP | narrow | `@internal` on `CANDIDATE_FACTOR`, `MIN_CANDIDATES` |
| `Core\Event\RecommendationCriteriaEvent` | PHP | widen | constructor listed (doc only) |
| `Core\Event\RecommendationsLoadedEvent` | PHP | widen + clarify | constructor listed; docblock: placement early returns |
| `Assignment\AssignmentResolver` | PHP | narrow | `@internal` on `reset()` |
| `Assignment\EffectiveAssignment` | PHP | widen | docblock names the promised named constructors |
| `Entity\Setup\SetupDefinition` | PHP, Data | narrow | `@internal` on `DEFAULT_MAX_PRODUCTS` |
| `Entity\Setup\SetupEntity` | PHP, Data | keep | — |
| `Entity\Setup\SetupCollection` | PHP | keep | — |
| `Entity\SetupTranslation\SetupTranslationDefinition` | PHP, Data | keep | — |
| `Entity\SetupTranslation\SetupTranslationEntity` | PHP, Data | clarify | Data listed only `heading`, but the promise now covers the entities' getters and setters of the fields under *Data*, and the entity has `getMnRecommendationSetupId()`/`getMnRecommendationSetup()` (plus core's `languageId`/`language`). Added `mnRecommendationSetupId`, `languageId`, `mnRecommendationSetup`, `language` to *Data* rather than leaving them out: they are generated by Shopware's translation definition from the entity name, are in every Admin API translation response, and can't change without renaming the entity, so promising them costs nothing and avoids a getter that is public but unpromised. |
| `Entity\SetupTranslation\SetupTranslationCollection` | PHP | keep | — |
| `Entity\ProductAssignment\ProductAssignmentDefinition` | PHP, Data | keep | — |
| `Entity\ProductAssignment\ProductAssignmentEntity` | PHP | keep | — |
| `Entity\ProductAssignment\ProductAssignmentCollection` | PHP | keep | — |
| `Entity\CategoryAssignment\CategoryAssignmentDefinition` | PHP, Data | keep | — |
| `Entity\CategoryAssignment\CategoryAssignmentEntity` | PHP | keep | — |
| `Entity\CategoryAssignment\CategoryAssignmentCollection` | PHP | keep | — |
| `Entity\PlacementSetting\PlacementSettingDefinition` | PHP, Data | clarify | docblock: deleting the setup keeps the row with `setupId` null, switched off |
| `Entity\PlacementSetting\PlacementSettingEntity` | PHP | keep | — |
| `Entity\PlacementSetting\PlacementSettingCollection` | PHP | keep | — |
| `Extension\ProductExtension` | PHP | widen | `FIELD` listed (doc only) |
| `Extension\CategoryExtension` | PHP | widen | `FIELD` listed (doc only) |

Every class in the list is in compatibility.md, and every class in compatibility.md's PHP table carries the docblock.

## C. Decided outside the API

- **Example plugin package name** `mn/recommendations-example`: should become `mnaczenski/recommendations-example`. It is never published and nothing references the name, but the public repository shouldn't show a package in the Packagist vendor `mn`, which belongs to another maintainer, and readers copy the example's `composer.json`. The file isn't owned by T5 (tasks.md: "not its `composer.json`"); handed to the orchestrator.
- **`docs/extending.md` *Sales Channel Scope*** refers to a separate plugin (`Mn\SalesChannelScope`) that is not part of this repository; whether it is publicly available wasn't checked. Left unchanged (not public API of this plugin); handed to the orchestrator.
