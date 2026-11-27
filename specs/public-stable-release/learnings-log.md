# Learning candidates: FEAT-0010
Raw log written during /build. Reviewed by /retro. Not read by other features.

| When | Task | Source | Observation |
|---|---|---|---|
| 2026-11-27 | T1 | implementer surprise | `composer validate --strict` always fails for a Shopware plugin because the required `version` field is a warning under `--strict`; use `--strict --no-check-lock --no-check-version`. Read-only docker mounts of files in the session scratch dir failed; mount from inside the repository. |
| 2026-11-27 | T1 | handoff | Old package name `mn/recommendations` remains in docs/system/overview.md, docs/system/modules/core.md (orchestrator's docs/system update), CLAUDE.md and LRN-0026 (rule text, owner/retro), and the example's own name `mn/recommendations-example` (T5–T7 to decide). |
