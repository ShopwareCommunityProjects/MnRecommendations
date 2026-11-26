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
