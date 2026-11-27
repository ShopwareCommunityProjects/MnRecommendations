# T2 evidence: release tooling (term list, scanner, rewrite verifier)

Recorded 2026-11-27 on the host (macOS, `python3` 3.9.6, `git` 2.50.1), repository at `829dd72` (T1 committed; T2's files uncommitted). No term appears in this file: references are named by category only. Scratch paths are written as `<scratch>`.

## Term list

Plaintext list and key in `~/.config/mn-release-terms/` (`terms.tsv`, `key`; directory 0700, files 0600), built from the repository's files and full history (all objects, messages, author/committer data) and the owner's notes on the live shop (server access, storefronts, apps, backups). 17 rows, 16 distinct terms:

| Category | Terms | Source |
|---|---|---|
| shop-name | 1 | files at HEAD, history |
| workspace-dir | 1 | files at HEAD, history (local absolute path) |
| storefront-domain | 4 | owner's notes (storefront and app domains); not in the repository |
| theme-name | 2 | history only (older `docs/system/modules/storefront.md`) |
| server-host | 1 | SSH configuration of the alias (same term as one storefront domain) |
| ssh-alias | 1 | owner's notes (same term as the shop name) |
| server-path | 3 | owner's notes (shop root, a second shop root, app root); not in the repository |
| backup-path | 1 | owner's notes; not in the repository |
| server-ip | 1 | DNS of every shop domain; not in the repository |
| client-ip | 0 | none known (the address the notes call a client is the server's own); covered by the IPv4 rule |
| commit-host | 1 | commit address of every commit |
| commit-domain | 1 | commit address of every commit |

`RELEASING.md` lists the 17 rows as category, length and HMAC-SHA256; `check-terms.py table` regenerates them.

## Inventory of the current repository

`python3 -I tests/release/check-terms.py inventory` (exit 0, informational):

```
TERMS	17 terms in 11 categories (plaintext list outside the repository, hashes match RELEASING.md)
SUMMARY	files	files scanned 1296	hits 52
SUMMARY	files	shop-name	hits 24	locations 16
SUMMARY	files	ssh-alias	hits 24	locations 16
SUMMARY	files	workspace-dir	hits 4	locations 4
SUMMARY	history	commits scanned 98	hits 574
SUMMARY	history	commit-domain	hits 196	commits 98
SUMMARY	history	commit-host	hits 196	commits 98
SUMMARY	history	shop-name	hits 87	commits 35
SUMMARY	history	ssh-alias	hits 87	commits 35
SUMMARY	history	theme-name	hits 2	commits 2
SUMMARY	history	workspace-dir	hits 6	commits 2
SUMMARY	objects	objects scanned 2630	hits 974
SUMMARY	objects	commit-domain	hits 396	locations 101
SUMMARY	objects	commit-host	hits 396	locations 101
SUMMARY	objects	shop-name	hits 87	locations 45
SUMMARY	objects	ssh-alias	hits 87	locations 45
SUMMARY	objects	theme-name	hits 2	locations 2
SUMMARY	objects	workspace-dir	hits 6	locations 6
SUMMARY	inventory	total hits 1600 (informational; files/history/objects fail on any hit)
```

Against the architecture's inventory (*Current state*):

- **Files at HEAD: 8 files**, each as `HEAD:` and `worktree:` (16 locations): `specs/INDEX.md`, `specs/recommendations-foundation/{prd,architecture,tasks}.md` and their `.drafts/` copies, `knowledge/decisions/ADR-0008.md`; shop name, and the workspace directory name in the two `architecture.md` copies. As known.
- **History only:** theme names (one line of `docs/system/modules/storefront.md` in 2 commits) and the local absolute path with the workspace directory name (`docs/system/modules/{core,storefront,tests-ci,types}.md` in one commit, the foundation architecture in another). As known. 35 commits add or change a blob containing the shop name (the architecture's "5 commits" counted the pickaxe, i.e. commits changing the number of occurrences; the scanner reports every commit whose added/changed blob contains it).
- **Commit addresses:** all 98 reachable commits carry the machine host name and router domain as author and committer (196 lines each; 96 at planning + the planning commit + T1's commit). No commit message contains a term (0 `message` hits; all history hits on commit metadata are `author`/`committer` lines). One branch, no tags.
- **Objects:** 105 commit objects, 7 unreachable (`git fsck --unreachable --no-reflogs`): 6 stash commits with the placeholder identity `git@stash` (no term) and 1 dropped commit with the machine address; the reflogs (`.git/logs/HEAD`, `.git/logs/refs/heads/main`) carry the machine address in 99 lines each. All local only, gone in a clone; `objects` reports them, so the post-swap `objects` run proves they were removed.
- **Nothing unexpected:** no hit for storefront domains, server host, server paths, backup path or server address, and no `ipv4-unlisted` hit (every IPv4-like string is on the allow list: loopback, Shopware and browser versions).

## Break runs of check-terms.py (LRN-0043)

A synthetic scratch repository (copies of `src/`, `README.md`, `RELEASING.md`, `tests/release/`, `LICENSE`; commits as `m.naczenski@shopware.com`; a file with `127.0.0.1`, `0.0.0.0`, a Shopware and a browser version) is the positive control; each variant plants one problem (terms read from the term file by the driver, never printed; the driver asserts that no term appears in any tool output).

| Run | Mode | Exit | Result |
|---|---|---|---|
| clean | files / history / objects | 0 / 0 / 0 | `hits 0` each (allowed addresses not reported) |
| clean | idents | 0 | `wrong identities 0` |
| theme name in upper case in the working tree, uncommitted | files | 1 | theme-name (+ shop-name, ssh-alias) in `worktree:README.md` |
| same | history | 0 | not committed: not in history |
| storefront domain committed in a file, then the file deleted | files | 0 | not at HEAD |
| same | history | 1 | storefront-domain, server-host, shop-name, ssh-alias in that commit's file |
| same | objects | 1 | the blob |
| theme name in a commit message | history | 1 | `commit …:message` |
| theme name committed, commit dropped (`reset --hard HEAD~1`, reflog expired) | files / history | 0 / 0 | unreachable |
| same | objects | 1 | the unreachable blob |
| unlisted IPv4 address (private range, not on the allow list) | files | 1 | `ipv4-unlisted` |
| author email `someone@example.org` | idents | 1 | `wrong identities 1` |
| committer email with the machine host and router domain | idents | 1 | printed as `user@<commit-host>.<commit-domain>` |
| `idents --expect ''` | idents | 2 | refused |
| term file copied into the scanned repository | files | 2 | `REFUSED term file lies inside a repository` |
| `RELEASING.md` with one hash row removed | files | 2 | `REFUSED term list and RELEASING.md differ` |
| `RELEASING.md` with an extra hash row | files | 2 | refused, same |
| term list with comments only | files | 2 | `REFUSED term list is empty` |
| term list without the backup-path line | files | 2 | `REFUSED term list has no term for: backup-path` |
| term file mode 0644 | files | 2 | refused (`chmod 600`) |
| different key (all hashes differ) | files | 2 | refused (term list and RELEASING.md differ) |

## verify-rewrite.py

`git-filter-repo` is not installed on the host and was not run. The rewritten repositories for these runs were built by a scratch-only fixture (`<scratch>/tools/replay.py`, not in the repository) that replays every commit with git plumbing (`hash-object`, `update-index --index-info`, `write-tree`, `commit-tree` with the original names and dates), applies the rules with filter-repo's semantics, sets the expected email, translates commit ids in messages and writes a filter-repo style commit map. Old side: a `git clone --no-local` of the repository at `829dd72` (98 commits, 1263 distinct blobs, 40398 path entries). T8 runs the verifier against real filter-repo output (positive control) before relying on it.

| Run | Rewrite | Rules given to the verifier | Exit | Result |
|---|---|---|---|---|
| positive | neutral rule on a feature id (5 files under `specs/`, 1 message), 2 messages with commit ids | same | 0 | all checks `PASS` (count, order, parents, names, dates, emails, headers, messages, paths, blobs, refs, head); 5 changed paths listed as `rule (no listed term)`; `allowed-paths` pass |
| positive with a term | + a scratch commit adding `specs/planted.md` with a theme name, rule `regex:(?i)<theme name>==>custom theme A` | same | 0 | `CHANGED specs/planted.md … shop-name, ssh-alias, theme-name`; summary per category |
| tampered blob | `src/MnRecommendations.php` in the last commit gets one extra line | neutral rule | 1 | `FAIL blobs … src/MnRecommendations.php differs from rules(old blob)`; `FAIL allowed-paths … re-run the suite` |
| rule touching code | rule changing `declare(strict_types=1)` | same | 1 | blobs pass; `FAIL allowed-paths 307 problem(s)` (files under `src/`, `examples/`, `tests/`) |
| wrong email | one commit's author email `other@example.org` | neutral rule | 1 | `FAIL emails … author email is other@example.org` |
| tampered message | one commit message gets an extra line | neutral rule | 1 | `FAIL messages … message differs from rules(old message)` |
| truncated commit map | first 49 commits only | neutral rule | 1 | `FAIL count … has no new commit in the commit map` |
| rules file inside the rewritten repository | – | – | 2 | `REFUSED rules file lies inside a repository` |
| empty rules file | – | – | 2 | `REFUSED rules file … has no rules` |

## This feature's own files

`python3 -I tests/release/check-terms.py files RELEASING.md specs/public-stable-release tests/release` after writing this file. The first run failed (exit 1): `ipv4-unlisted` in this file, the break-run address written out in the table above; replaced by a description, the second run passed (exit 0). 16 files: `RELEASING.md`, the two scripts, this feature's specs and every evidence file present at that time (also other tasks').

```
TERMS	17 terms in 11 categories (plaintext list outside the repository, hashes match RELEASING.md)
SUMMARY	files	files scanned 16	hits 0
```

Scratch repositories and the rules files of these runs (one contained a plaintext term) were deleted after the runs; the two fixture scripts (`<scratch>/tools/replay.py`, `<scratch>/tools/break_runs.py`; no terms, the driver reads them from the term file) stay in the session's scratch area. Nothing was pushed and no remote was added.

## Review round 1 (2026-11-27)

Fixes after the T2 review, each check broken once. Repository at `44c2ad3` (101 commits) for the real-scale runs.

**No term on refusal or error paths.** Refusal messages no longer print paths ("the scanned repository", "the given path"); once the term list is loaded every printed message goes through the redaction (terms become `<category>`); before that, absolute paths are replaced by `<path>`; unexpected exceptions and argparse usage errors are printed the same way (no traceback). Proven with a **synthetic** term list (11 made-up terms, one category each) whose workspace-dir term is part of the scratch path of the scanned repository, `<scratch>/tools/leak_test.sh`. Before the fix, "term file inside the repository" printed the term (1 line). After the fix, 0 lines with the term in all 13 cases:

| Case | Exit | Message |
|---|---|---|
| term file inside the scanned repository | 2 | `term file lies inside the scanned repository` |
| `--repo` not a repository | 2 | `the given --repo is not a git repository` |
| term file missing (before the list is loaded) | 2 | `term file not found at the given path` |
| `RELEASING.md` missing | 2 | `RELEASING.md not found at the given path` |
| `files` with a path outside / a missing path | 2 / 2 | `a given path lies outside the scanned repository` / `does not exist` |
| git failure (repository without `HEAD`) | 2 | `git ls-tree failed (exit 128): …` |
| unexpected error (unreadable file) | 2 | `ERROR PermissionError: … '<scratch>/syn/<workspace-dir>/repo/locked.txt'` |
| verifier: rules file inside a repository / `--old` not a repository / commit map missing | 2 / 2 / 2 | refused, refused, `ERROR FileNotFoundError: … <workspace-dir> …` |
| unknown argument followed by a path (both tools) | 2 / 2 | `usage: unrecognized arguments: --bogus <path>` |

**Merges (`diff-tree -m`).** A term added only in a merge commit and removed in the next commit: before the fix `history` exited 0 (`hits 0`, synthetic list); after the fix exit 1 with the hit in the merge commit's file (reported once, not once per parent). With the real list in the break-run repository: `files` exit 0, `history` exit 1.

**Compressed content.** A gzip file containing a theme name: `files` exits 0 with `compressed (not scanned, flagged) 1` and a `FLAG … compressed-gzip` line; the content itself is not scanned (documented limit, manual check in the gate). Real repository: 0 flagged in `files`, `history` and `objects`.

**Narrowed IPv4 allow list** (`6.<d>.<d{1,2}>.<d{1,2}>`, `<d{2,3}>.0.0.0`): a 6.x address with a three-digit part and a one-digit `n.0.0.0` are now reported (`files` exit 1, `ipv4-unlisted`); the allowed shapes in the clean base are still not reported. Real repository inventory: still 0 `ipv4-unlisted`.

**Term rules in the verifier** (synthetic list, plumbing replay including a merge):

| Rules | Exit | Result |
|---|---|---|
| one `regex:(?i)<re.escape(term)>` rule per term, also as message rules | 0 | `PASS term-rules 9 distinct terms`, `RESULT PASS` |
| one term's rule removed | 1 | `FAIL term-rules … (category backup-path, length 13) has no rule` |
| an extra unescaped rule for a domain | 1 | `FAIL term-rules … has an unescaped or case-sensitive rule` |
| no `--message-rules` | 1 | `FAIL term-rules … commit messages would keep their terms` |
| neutral rule with `--positive-control` | 0 | `SKIP term-rules` (informational), `RESULT PASS` |
| neutral rule, tampered blob, `--positive-control` | 1 | `FAIL blobs`, `FAIL allowed-paths` |
| neutral rule without `--positive-control` | 1 | `FAIL term-rules` (18 problems) |

Real scale (101 commits, plumbing replay, rule `FEAT-0010 ==> FEAT-0010-control`, `--positive-control`): `RESULT PASS`; with `specs/INDEX.md` tampered in the last commit: `FAIL blobs`, exit 1.

All round-1 check-terms break runs from the table above were re-run after the changes: every result as before (0 unexpected). `check-terms.py files RELEASING.md specs/public-stable-release tests/release`: `hits 0`, `compressed … 0`.

The synthetic list, its repositories and the scratch clones were deleted; `<scratch>/tools/leak_test.sh` and `<scratch>/tools/term_rules_test.sh` stay in the scratch area (no real terms).

Round 2 fix: `history` now flags compressed blobs too. A gzip file committed and removed again: `files` 0 flagged, `history` 1 flagged (`FLAG history compressed-gzip commit …:n.gz`), `objects` 1 flagged; exit 0 each. Real repository `history`: 0 flagged.
