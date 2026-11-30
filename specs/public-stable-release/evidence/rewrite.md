# T8: History rewrite, verification, swap (2026-11-30)

Every term is named by category only. Rule files, the mailmap and the term list stayed outside the repository. No rule pattern is reproduced here.

## Result

| | Before | After |
|---|---|---|
| `HEAD` | `fae21b2cc7d54d49328888ed36bd2a02ab22a611` | `29d2d89ac07016f7afe2bbe45177922af987aa26` (the evidence commit follows) |
| Commits (`rev-list --all --count`) | 105 | 105 |
| Refs | `refs/heads/main` | `refs/heads/main`, no remotes, no `refs/original`, no reflog entries of old commits |
| Objects | 2811 loose (incl. 3 dangling commits) | 2768 in one pack, `git fsck --full` clean |
| `check-terms.py files` | 52 hits (shop-name 24, ssh-alias 24, workspace-dir 4; 16 locations) | 0 hits, 1360 files |
| `check-terms.py history` | 602 hits (commit-host 210, commit-domain 210, shop-name 87, ssh-alias 87, workspace-dir 6, theme-name 2) | 0 hits, 105 commits |
| `check-terms.py objects` | 1030 hits | 0 hits, 2768 objects |
| `check-terms.py idents --expect m.naczenski@shopware.com` | 210 wrong (one machine-generated address in every author and committer) | 0 wrong, 105 commits |
| `FLAG` lines (compressed content) | 0 | 0 |

shop-name and ssh-alias are the same term (same hash in `RELEASING.md`), so every such hit is counted in both categories. No commit message contained a term. The storefront-domain, server-host, server-path, backup-path, server-ip and client-ip categories had no hits.

## Tools

- `git-filter-repo` 3b75eadd81d7 at `/opt/homebrew/bin/git-filter-repo` (installed by the owner; not in a virtual environment as RELEASING.md step 4 suggests). It runs on the system `python3` 3.9.6.
- git 2.50.1.
- `tests/release/check-terms.py` and `tests/release/verify-rewrite.py` as committed in T2/T7.

## Backup (step 2)

`~/Backups/MnRecommendations-pre-rewrite-2026-11-30/`, mode 700. Kept until three months after publishing. Never pushed, because it contains the references.

| Item | Check |
|---|---|
| `head.txt` | `fae21b2cc7d54d49328888ed36bd2a02ab22a611` |
| `count.txt` | 105 |
| `tracked.sha256` | 680 tracked files, SHA-256 `ee9acffae4ce69b6b9b5770cd4100cabf2e9c107a415cbd4471913f493951a4f` |
| `pre-rewrite.bundle` | 1,884,985 bytes, SHA-256 `c9781c5228882de344d9823e9b3a4be9ded7358dc4a01ec93cc1e990a99beb60`. `git bundle verify`: okay, complete history, `refs/heads/main` and `HEAD` at `fae21b2` |
| `repo/` (`cp -a`, incl. `.git` and untracked files) | HEAD = `head.txt`, count = `count.txt`, `fsck --full` exit 0 with no errors, `shasum -c tracked.sha256` all OK, `git status` clean |
| `git-original/` (the repository's `.git` moved there during the swap) | HEAD = `head.txt`, `fsck --full` exit 0 |

The backup was verified before any further step.

## Rules (step 3)

The rules lived in a mode-700 scratch directory outside the repository and were deleted after this commit (see *Deviations*). Recorded by hash only:

| File | Content | SHA-256 |
|---|---|---|
| rules (`--replace-text` and `--replace-message`) | 22 rules, all `regex:(?i)…` | `33cb53fbe9b59b2c2390d52446d648936a0130742be4202e5a36a46a706cf39f` |
| mailmap | 1 line: `<m.naczenski@shopware.com> <machine-generated address>`, email only, names unchanged ("Moritz Naczenski" on all 105 commits) | `c96a74f7360035411c9812d82c34e52b9cce6c47f2f767ee26d7f47962a26667` |

The rules were generated from the term list with Python's `re.escape`. Contextual rules come first (7), then one term rule per distinct term (15), longest first, each exactly `regex:(?i)<re.escape(term)>==><replacement>`:

| Contextual rule (by category) | Replacement |
|---|---|
| local home path + workspace-dir + `/` | `<workspace>/` |
| "Relevant to" shop-name "custom themes (" theme-name, theme-name ")" | "Relevant to the live shop's custom themes (custom theme A, custom theme B)" |
| "the" shop-name "production setup" | "the live shop's production setup" |
| "first" shop-name "deploy" | "first deploy to the live shop" |
| "live on" shop-name (deploy note with date) | "live in the owner's shop" (Open question 10) |
| "grep -ri" shop-name | `grep -ri <live-shop-name>` |
| "the" shop-name "shop" | "the live shop" |

| Term rule category | Replacement |
|---|---|
| shop-name / ssh-alias | "the live shop" |
| workspace-dir | `<workspace>` |
| theme-name | "custom theme A", "custom theme B" (ADR-0014; in the order the docs named them) |
| storefront-domain / server-host | `shop.example.com` |
| server-path | `<shop root>` |
| backup-path | `<backup path>` |
| server-ip | `<server address>` (not an IPv4 literal, so the IPv4 rule never flags a replacement) |
| commit-host | `<machine>` |
| commit-domain | `<home router domain>` |

A generator check made sure that no replacement contains a term or a backslash and that every pattern compiles.

## Positive control (step 4a)

Run on a `--no-local` clone with the real filter-repo, the mailmap and a neutral rule, then checked with `verify-rewrite.py … --positive-control`:

1. The rule from RELEASING.md, `regex:FEAT-0010==>FEAT-0010-control`: all 12 semantic checks PASS (count, order, parents, names, dates, emails, headers, messages, paths with 45042 entries, blobs with 45042 entries from 1356 distinct old blobs, refs, head). `allowed-paths` FAIL (3): since T2, the token also appears in `RELEASING.md`, `tests/release/check-terms.py` and `tests/release/verify-rewrite.py`. So the rule no longer meets its own stated purpose ("changes only specs and a message").
2. A neutral rule that meets that purpose, `regex:(?i)lrn-0045==>LRN-0045-control`: it occurs only under `knowledge/` and `specs/` and in one commit message. The lowercase pattern also proves that filter-repo honours the inline `(?i)` flag on uppercase text. **`RESULT PASS`**: all checks PASS, `term-rules` SKIP, 8 changed paths at HEAD, all allowed, 1 message changed. This confirms the assumptions of RELEASING.md step 3: the blob rules are applied as the verifier applies them, commit ids in messages are translated the same way (two message lines with commit ids), the extra headers are kept, and the mailmap sets the email.
3. Break run: a fresh clone was rewritten with the neutral rule plus one extra rule that changes a phrase in `RELEASING.md`, then verified with the neutral rule only. **`RESULT FAIL (5)`**: `blobs` 4 (RELEASING.md in 4 commits), `allowed-paths` 1. Exit 1.

Both control clones were removed.

## Rewrite (step 4b)

```sh
git clone --no-local <repository> <scratch>/rewrite && cd <scratch>/rewrite
git-filter-repo --replace-text <rules> --replace-message <rules> \
  --mailmap <mailmap> --prune-empty never --prune-degenerate never
```

Exit 0. 105 commits parsed, new `HEAD` `29d2d89`, commit map with 105 entries. filter-repo removed the clone's `origin` remote itself.

## Verification on the clone (step 5)

| Check | Result |
|---|---|
| `check-terms.py --repo <clone> files` | exit 0, hits 0, 1360 files, 0 FLAG |
| `… history` | exit 0, hits 0, 105 commits, 0 FLAG |
| `… objects` | exit 0, hits 0, 2768 objects, 0 FLAG |
| `… idents --expect m.naczenski@shopware.com` | exit 0, 105 commits, wrong identities 0 |
| `git fsck --full` | exit 0, no output |

`verify-rewrite.py --old <backup>/repo --new <clone> --commit-map <clone>/.git/filter-repo/commit-map --rules <rules> --message-rules <rules> --expect-email m.naczenski@shopware.com --releasing RELEASING.md` (without `--positive-control`): exit 0.

```
INPUT	old commits 105, new commits 105, blob rules 22, message rules 22
PASS	term-rules	15 distinct terms with an escaped rule
PASS	count	105 commits, all mapped
PASS	order	105 commits in the same order
PASS	parents	105 commits
PASS	names	105 commits
PASS	dates	105 commits
PASS	emails	105 commits
PASS	headers	105 commits
PASS	messages	105 commits
PASS	paths	45042 path entries
PASS	blobs	45042 blob entries (1356 distinct old blobs)
PASS	refs	1 branches/tags
PASS	head	1 HEAD mapped
CHANGED	knowledge/decisions/ADR-0008.md	removed 1	added 1	shop-name, ssh-alias
CHANGED	specs/INDEX.md	removed 1	added 1	shop-name, ssh-alias
CHANGED	specs/recommendations-foundation/.drafts/architecture.md	removed 1	added 1	shop-name, ssh-alias, workspace-dir
CHANGED	specs/recommendations-foundation/.drafts/prd.md	removed 1	added 1	shop-name, ssh-alias
CHANGED	specs/recommendations-foundation/.drafts/tasks.md	removed 3	added 3	shop-name, ssh-alias
CHANGED	specs/recommendations-foundation/architecture.md	removed 1	added 1	shop-name, ssh-alias, workspace-dir
CHANGED	specs/recommendations-foundation/prd.md	removed 1	added 1	shop-name, ssh-alias
CHANGED	specs/recommendations-foundation/tasks.md	removed 3	added 3	shop-name, ssh-alias
PASS	allowed-paths	8 changed paths at HEAD
SUMMARY	HEAD changes	shop-name	8 path(s)
SUMMARY	HEAD changes	ssh-alias	8 path(s)
SUMMARY	HEAD changes	workspace-dir	2 path(s)
RESULT	PASS
```

At HEAD, 8 paths changed, with 12 lines removed and 12 added. All of them are under `specs/` and `knowledge/`, so nothing under `src/`, `tests/`, `examples/` or `composer.json` changed and the suite doesn't need a re-run. In the history, earlier versions of `docs/system/modules/{core,storefront,types,tests-ci}.md` were also cleaned: the workspace path, the shop name and the two theme names. The replaced passages were read for sense, for example "README and docs must not mention the live shop", "Paths are relative to `<workspace>/`" and "live in the owner's shop 2026-11-23".

## Swap (step 6)

1. The repository's `.git` was moved to `<backup>/git-original` and checked there (HEAD `fae21b2`, `fsck` exit 0).
2. The clone's `.git` was copied in. The local config keys and `info/exclude` were identical to the original's, and there were no custom hooks.
3. Then `git reset --hard HEAD` (now `29d2d89`). `git status --porcelain`: 0 lines. `git remote -v`: empty. `refs/original`: none.
4. `.git/filter-repo` was removed, then `git reflog expire --expire=now --all && git gc --prune=now`. `fsck --full`: no output.
5. Repository-local identity set: `user.email = m.naczenski@shopware.com`, `user.name = Moritz Naczenski` (not global; Open question 14).

The scanners were repeated on the swapped repository:

| Mode | Result |
|---|---|
| `files` | exit 0, hits 0 (1360 files), 0 FLAG |
| `history` | exit 0, hits 0 (105 commits), 0 FLAG |
| `objects` | exit 0, hits 0 (2768 objects: no old object or reflog survived), 0 FLAG |
| `idents --expect m.naczenski@shopware.com` | exit 0, wrong identities 0 (105) |

## Rollback (shown)

- `git clone <backup>/pre-rewrite.bundle <scratch>/restore`: exit 0. HEAD `fae21b2…` equals `head.txt`, the commit count 105 equals `count.txt`, the HEAD tree equals the backup copy's, and `shasum -c tracked.sha256` matches in the restored work tree. The restore directory was removed afterwards.
- `git --git-dir=<backup>/git-original rev-parse HEAD` equals `head.txt`, and `fsck` exits 0. Moving it back to `.git` restores the old repository (RELEASING.md section 3, *Rollback*).

Old commit ids cited as text in specs and knowledge stay as they are. The bundle and `git-original` keep them resolvable.

## Deviations

- **Neutral rule of the positive control:** the `FEAT-0010` rule printed in RELEASING.md step 4 now also matches `RELEASING.md` and `tests/release/*.py`, so it fails `allowed-paths` while all semantic checks pass. The control used a token that matches only allowed paths and one message (see above). RELEASING.md should get a neutral rule that stays valid (follow-up for the owner/T9; not changed here because T8 doesn't own RELEASING.md).
- **filter-repo** came from the owner's system install, not a throwaway virtual environment.
- **Rule files and mailmap** lived in a scratch directory and were deleted after this commit (orchestrator instruction), not kept in the backup folder as RELEASING.md step 3 says. They can be regenerated from the term list with the rule form documented above. Their hashes are recorded here.
- **`user.name`** was set locally in addition to `user.email`.
