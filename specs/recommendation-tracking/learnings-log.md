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
