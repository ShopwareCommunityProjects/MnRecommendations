# Learning candidates: FEAT-0008
Raw log written during /build. Reviewed by /retro. Not read by other features.

| When | Task | Source | Observation |
|---|---|---|---|
| 2026-11-26 | T1 | implementer surprise | `StructEncoder`, `serializer`, `DefinitionRegistryChain` are private in the test kernel; encode a Store API struct in a test via `StoreApiResponseListener` taken from the event dispatcher. |
| 2026-11-26 | T1 | implementer surprise | `cart` has no `sales_channel_id`; clean a channel's carts through `sales_channel_api_context.token`. |
| 2026-11-26 | T1 | implementer surprise | A plugin's OpenAPI fragment paths are kept even if no route exists, so an openapi3.json smoke check proves nothing about routes; the check must also assert the routes exist. |
| 2026-11-26 | T1 | implementer surprise | tier-app `plugin:list` showed 0.3.0 while composer.json says 0.4.0 (no plugin:refresh); plugin:update still runs new migrations. |
| 2026-11-26 | T1 | plan deviation | Handler argument added from another area's service file (`store-api.php` → `PurgeRecentlyViewedTaskHandler` in `recently-viewed.php`) via `->get()`, relying on import name order; a plan adding a handler side effect should own the handler's wiring file (extends LRN-0037). |
| 2026-11-26 | T1 | reviewer [LEARNING] | When a plan says "inject a clock so tests can set the time" and later tasks test through HTTP, wire the framework's global `clock` service in the owning task; a constructor default is unreachable from route tests. |
| 2026-11-26 | T1 | reviewer [LEARNING] | Read-modify-write on a row that may not exist (`SELECT … FOR UPDATE` then upsert) deadlocks under InnoDB REPEATABLE READ (gap locks); retry on `RetryableException` or create the row first. |
| 2026-11-26 | T1 | reviewer [LEARNING] | A shared teardown helper with several delete steps must run every step even when one fails ("cleanup in finally" applies inside the helper too). |
| 2026-11-26 | T1 | reviewer | Login transfer semantics: an old token row that exists only because of a report counter overwrote the target token's consent; consent carry-over must depend on an explicit statement, and the returning-customer case (CartRestorer gives back the customer's token) needs a test. |
| 2026-11-26 | T1 | second review round | Round 2 needed after 7 findings (clock wiring, deadlock retry, login consent rule, channel filter, teardown, 2 minor). |
| 2026-11-26 | T1 | implementer surprise | Changing an unreleased `CREATE TABLE IF NOT EXISTS` migration in a shop where it already ran needs dropping the table and its `migration` row before `plugin:update`. |
| 2026-11-26 | T1 | plan deviation | New column `consent_stated` (not in the architecture DDL) to distinguish "no statement" from "stated false" for the login transfer. |
| 2026-11-26 | T4 | implementer surprise | Core's JsonRequestTransformerListener returns 400 for malformed `application/json` before any Store API route; an "always 204" route can't promise it for that case (docs must say so). |
| 2026-11-26 | T4 | implementer surprise | A second Store API login of the same customer reuses the customer's context token (CartRestorer); "new session of the same customer" needs a logout first. |
| 2026-11-26 | T4 | implementer surprise | `phpunit --testsuite` in a shared tree fails when any other task's test file is fatal; parallel tasks run their suites by file path. |
| 2026-11-26 | T4 | cross-task | T3's ApiLoginSubscriber transfers on Store API login, which breaks T1's ApiSessionStoreTest transfer case (explicit transfer after login finds no old row). |
| 2026-11-26 | T3 | implementer surprise | CartRestorer gives a customer their existing context token on Store API login; "the new token" is often the customer's earlier token, and the guest's consent statement then overrides it. |
| 2026-11-26 | T3 | learning candidate | When a later task wires a subscriber to a domain event, foundation tests that trigger the event become tests of that subscriber; the plan should name them (LRN-0037 style). |
| 2026-11-26 | T3 | owned-file exception | T3 adjusted T1's ApiSessionStoreTest transfer case (orchestrator-approved) because its login subscriber changed what the test exercises. |
| 2026-11-26 | T5 | implementer surprise | Store API encoding goes through StructNormalizer (json round trip): anything not a Struct/JsonSerializable becomes `[]`. 0.4.0's element data had no products in Store API responses (no leak, but fixed setups didn't work headless either). Prove encoding claims with core's encoder. |
| 2026-11-26 | T5 | implementer surprise | With parallel tasks syncing the whole `src` into one shop, "before" behaviour of a shared class can only be measured before the first sync; plan baseline probes before the wave. |
| 2026-11-26 | T5 | plan deviation | Each RecommendationStruct in element items and the assigned route carries the element's box settings; lookup uses two queries; no closeout filter in the assigned route (open). |
| 2026-11-26 | T4 | reviewer [LEARNING] | A negative case is only real when the positive precondition on the other side exists (a consenting, linked session must exist for "a token without consent doesn't use it" to test anything); extends LRN-0014. |
| 2026-11-26 | T4 | reviewer [LEARNING] | A Store API route can't promise "always 2xx" for malformed JSON; plans copying the storefront beacon's "always 204" must state the exception. |
| 2026-11-26 | T2 | process incident | `mkdir lock; rm lock` chained after a failed mkdir removed another task's shop lock for a few seconds; lock scripts must release only a lock they acquired (extends LRN-0003). |
| 2026-11-26 | T2 | implementer surprise | SalesChannelContextService isn't public in the test kernel; capture the request's context on `kernel.response` (as CrossCuttingTestCase does). |
| 2026-11-26 | T2 | implementer surprise | `StoreApiResponse` is generic: PHPStan level 8 needs `@return StoreApiResponse<…>`. Headless channels return variant ids for single-variant families; assert on whole families. |
| 2026-11-26 | T4 | second review round | Round 2 after privacy-guard test gap, missing admin-proxy report case and unfiltered origins. |
| 2026-11-26 | T3 | reviewer [LEARNING] | A read-modify-write of a whole stored list outside the row lock loses parallel updates and can bring back data that was just deleted; do the change inside the locked transaction. |
| 2026-11-26 | T3 | reviewer [LEARNING] | Shopware's login returns the customer's existing context token (CartRestorer); code moving state on CustomerLoginEvent must expect another device's token, and tests must assert which token they got. |
| 2026-11-26 | T3 | owned-file exception | Orchestrator allowed T3 to add `ApiSessionStore::recordGuestView()` (and a nullable customer id on `transfer()` if needed) in the committed T1 store, to make guest clear/withdrawal airtight. |
| 2026-11-26 | T5 | reviewer [LEARNING] | When an API reproduces what a template renders, copy the template's fallbacks too (`boxSettings ?? result.boxSettings`), not just the primary variable. |
| 2026-11-26 | T5 | reviewer [LEARNING] | When "load as core does" is the spec, list every filter core's route adds (`addFilters()`), including config-dependent ones (closeout). |
| 2026-11-26 | T4 | reviewer [LEARNING] | A "dropped" assertion needs proof the request reached the code under test (exact status or a positive control), not just "below 500". |
| 2026-11-26 | T2 | reviewer [LEARNING] | A parity test must take its expected value from the reference path's own code, never from a copy of the code under test (LRN-0007). |
| 2026-11-26 | T2 | reviewer [LEARNING] | A route that short-circuits a public pipeline method must keep that method's documented promises for the result (box settings on every placement result). |
| 2026-11-26 | T2 | reviewer [LEARNING] | An AC noun that depends on another task's capability (R18 "histories" needs T3) must be put into a named task's done-when in the plan. |
| 2026-11-26 | T3 | second review round | Round 2 after guest-account login gap, list record outside the lock, vacuous token assertions. |
| 2026-11-26 | T3 | implementer surprise | Core's RegisterRoute switches the request's context token (SalesChannelContextService::get()) before dispatching CustomerLoginEvent; a subscriber needing the client's token must save it on kernel.request. Login and register reach the event through different code: test both. |
| 2026-11-26 | T3 | implementer surprise | tier-app's shared PHPStan cache /tmp/phpstan no longer writable for www-data; use an own tmpDir config. |
| 2026-11-26 | T2 | second review round | Round 2 after R18 histories gap, vacuous offline case, empty-cart box settings, copied parity, inactive setup exposure, variant sources. |
| 2026-11-26 | T5 | second review round | Round 2 after box-settings fallback, closeout filter, language chain, missing shopper-specific case. |
| 2026-11-26 | T2 | reviewer [LEARNING] | A route that hides inactive/draft records must check the raw response body too, not only decoded fields. |
| 2026-11-26 | T3 | reviewer [LEARNING] | RegisterRoute/RegisterConfirmRoute switch the request's token and context before CustomerLoginEvent; save the incoming header on kernel.request (main request only). Only a test through the register route shows it. |
| 2026-11-26 | T7 | implementer surprise | Core's malformed-JSON 400 has errors[0].code "0" and `Cache-Control: no-cache, private`, not the plugin's no-store. |
| 2026-11-26 | T7 | implementer surprise | The setup route returns `boxSettings: null` for a setup the element lists as deferred (route doesn't know the element); frontends use the element's layout.boxSettings. Possible API addition later. |
| 2026-11-26 | T7 | implementer surprise | Element items don't get the request (`decide()` never calls withRequest) while the three routes do; listeners reading getRequest() differ. |
| 2026-11-26 | T7 | learning candidate | Guide example marker formats must state that a 204 response has no body block. Capture example responses before a long exclusive shop slot starts. |
| 2026-11-26 | T7 | reviewer [LEARNING] | A guide's general error-code rule must be checked against every route's parameter parsing; routes sharing a convention but not a helper drift apart. |
| 2026-11-26 | T7 | reviewer [LEARNING] | Describe rate limits exactly as implemented (fixed vs. sliding window, "would exceed" vs. "has reached", which events count). |
| 2026-11-26 | T7 | reviewer [LEARNING] | When a done-when names capabilities ("including consent, counting and attribution"), check each has its own marked example. |
| 2026-11-26 | T7 | second review round | Round 2 after missing attribution example, wrong error code, overpromised box settings, flood-window wording. |
| 2026-11-26 | T6 | escalation | R17 "statistics report ≤ 10 ms server time" (absolute, a PM default) fails: 20.5/18.9 ms median, while the Store API floor (context build) is 15–17 ms and the report adds +3.5 ms. Absolute limits need a measured floor of a no-op request of the same API before the PRD fixes them (extends LRN-0013/0029). |
| 2026-11-26 | T6 | implementer surprise | After route changes, CLI `cache:clear` doesn't reset PHP-FPM's prod router cache in a dev shop; delete `var/cache/prod_*`, clear, restart the FPM master (extends LRN-0016). `pgrep -f "php-fpm: master"` inside `sh -c` matches the shell itself. |
| 2026-11-26 | T6 | reviewer [LEARNING] | When a requirement changes after a measurement, re-run the edited harness or record in the results doc which harness version produced the raw files. |
| 2026-11-26 | T6 | second review round | Round 2 after docs/raw verdict mismatch (harness changed after the run), cleanup ordering, unsourced floor numbers. |
| 2026-11-26 | T8 | implementer surprise | Integration tests reading repo files outside src/tests (docs/store-api.md, docs/compatibility.md) need `docs` synced into the shop; the standard sync copies only src and tests. |
| 2026-11-26 | T8 | implementer surprise | The PHPStan config is phpstan.neon.dist; a wrapper config with its own tmpDir must include the .dist file. |
| 2026-11-26 | T8 | reviewer [LEARNING] | A contract check comparing responses is vacuous for fire-and-forget (always 204) routes; each such example needs a side-effect assertion, and the check must be proven to fail by renaming a request field too. |
| 2026-11-26 | T8 | second review round | Round 2 after vacuous 204 examples (request-field rename passed), values unchecked, marker count not independent. |
| 2026-11-26 | T9 | implementer surprise | Deleting a setup nulls its placement rows' setup id but leaves them active; the placements tab then refuses to save anything in any channel (existing behaviour, not headless-specific; follow-up). Keep-aside test helpers can write this state back. |
| 2026-11-26 | T9 | implementer surprise | Shopware stores created_at in UTC while the DB time zone is CET; compare in UTC before attributing data to a run. tier-app container has Node 22, not 24. |
| 2026-11-26 | T9 | learning candidate | Admin browser checks that save shared matrices must keep aside and restore invalid rows they don't own before saving. |
| 2026-11-26 | T9 | reviewer [LEARNING] | A check that cannot fail must not count as a pass; report informational entries separately. |
| 2026-11-26 | T9 | reviewer [LEARNING] | Restore helpers must not write back a state the product treats as invalid (CrossCuttingTestCase::restorePlacementSettings restores active rows without a setup). |
| 2026-11-26 | T9 | second review round | Round 2 after locale not restored, unfailable checks counted as passes, no proof other channels' rows were untouched. tracking-check.mjs (FEAT-0004) has the same locale bug (follow-up). |
| 2026-11-26 | T9 | reviewer [LEARNING] | Browser checks that change a shared user's settings must read the original value from the real response shape, refuse to run when they can't, and assert the restore as a check. |
