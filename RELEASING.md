# Releasing

How a release of `mnaczenski/recommendations` is checked and published: the release gate (R1–R8 of FEAT-0010), the term list of references that must never be published, the one-time history rewrite before the first public push, and the owner's publish steps. Only the owner pushes, registers the package and creates tags; agents prepare and verify.

This file is published. It names the live shop's references **only by category, length and keyed hash**, never in plaintext; the same rule holds for every spec, evidence file, commit message and handoff.

## 1. Release gate

Every item must hold before a tag is created. Run the tools from the repository root.

| Req | What must hold | How it is checked |
|---|---|---|
| R1 | No file and no commit (contents, messages, author and committer data, paths, refs, unreachable objects) contains a term of the term list (section 2), and no IPv4 address outside the allow list | `python3 -I tests/release/check-terms.py files`, `… history`, `… objects`: each exits 0 with `hits 0`; every `FLAG` line (compressed content, not scanned) checked by hand (section 2, *Limits*) |
| R2 | Every author and committer email is `m.naczenski@shopware.com` | `python3 -I tests/release/check-terms.py idents --expect m.naczenski@shopware.com`: exit 0, `wrong identities 0` |
| R3 | The cleaned history keeps every commit (same count, order, names, dates, paths), every blob and message equals the uncleaned one with only the rewrite rules applied, and the HEAD differences are listed by category | `python3 -I tests/release/verify-rewrite.py …` (section 3, step 5): exit 0; output kept in `specs/public-stable-release/evidence/rewrite.md` |
| R4 | Deleting a setup switches its placement rows off; existing broken rows are repaired on update; the placements tab saves | integration suite green (incl. `SetupDeletionPlacementTest` and the repair migration test), JS unit tests green |
| R5 | README *Known limitations* names: no plugin time limit for a hanging OpenSearch, not measured above 50,000 products, verified on the supported versions only | read the README section against this list |
| R6 | Full suite passes on Shopware 6.7.14.0 and on the newest released 6.7 in CI on the public repository | every job of the workflow run for the release commit is `success` (step 8 of section 4) |
| R7 | Public API reviewed once; the 1.0.0 changelog entry names the review and every change; the 1.x promise is in `docs/compatibility.md` | `specs/public-stable-release/api-review.md`, `CHANGELOG.md` `## 1.0.0`, `docs/compatibility.md` |
| R8 | The tag is created only after R1–R7 hold and CI is green for the tagged commit | `gh run list --commit "$SHA" --workflow tests.yml --json conclusion,status --jq 'length>0 and all(.status=="completed" and .conclusion=="success")'` prints `true` (section 4, step 8): at least one run of the `tests.yml` workflow exists for that commit and every one is completed with success. An empty list prints `false`. The run conclusion is the gate: the `trunk` leg is `continue-on-error`, so its failure doesn't fail the run. After the tag push the workflow's tag check passes |

Before every later release, R1 and R2 are re-run (`files`, `history`, `objects`, `idents`) so no reference is reintroduced by new commits.

## 2. Term list

The plaintext list and the key are kept by the owner outside the repository, mode 0600:

- `~/.config/mn-release-terms/terms.tsv`: one `<category><TAB><term>` per line, `#` comments allowed;
- `~/.config/mn-release-terms/key`: the HMAC key (64 hex characters).

Other locations: `--terms`/`--key` or `MN_RELEASE_TERMS`/`MN_RELEASE_KEY`. The scanner refuses to run (exit 2) when either file lies inside the repository or another git work tree, is readable by group or others, when the list is empty or misses a required category, or when the table below and the plaintext list differ in any row.

Matching is case-insensitive and finds a term anywhere, also inside compounds and paths. Every row: category, length of the term in characters, `HMAC-SHA256(key, lowercase(term))` in hex. The same term may appear in two categories (then both rows carry the same hash).

Categories: `shop-name` (the shop name in any case, also inside compounds), `workspace-dir` (the local workspace directory name), `storefront-domain` (the shop's storefront and app domains), `theme-name` (the shop's theme names), `server-host` (the server's host name), `ssh-alias` (the SSH alias of the server), `server-path` (shop root and other server paths), `backup-path` (backup paths on the server), `server-ip` (the server's address), `client-ip` (client addresses; currently none known, so the category may be empty and is covered by the IPv4 rule), `commit-host` and `commit-domain` (machine host name and home-router domain of the machine-generated commit address).

<!-- term-list:start -->
| # | Category | Length | HMAC-SHA256 |
|---|---|---|---|
| 1 | shop-name | 8 | `58ee09fec5415eac9c8b5e2f6d543face391ac0a4bcc5bab0d7a69f84dfe3ae3` |
| 2 | workspace-dir | 15 | `bbdb52aaeff6dea4721c8dc6386805ca9caa9be21cf0114fc4cf1684ec5e063f` |
| 3 | storefront-domain | 21 | `30d615cc7041af2405ad6b9699162c7652652193430c6af59a9c5352809241fa` |
| 4 | storefront-domain | 22 | `951a27994713b3fbe2c052f20bcb6a1667d530ae8151b6f7194289180613bed7` |
| 5 | storefront-domain | 16 | `be35a33493470b8bb24cd06e9c4c9fd9816c3fb97bdbec55362bd0ba6caab3ed` |
| 6 | storefront-domain | 12 | `d604a2001dc5f0e1deb1c5cc4c797ef9c8ececf8772cb9f2ff7ecc222dcba5c5` |
| 7 | theme-name | 20 | `6a9dafbcf54545d0aab518f82a34469f1f5239dd804b01d0ec92d686c588ab41` |
| 8 | theme-name | 21 | `6e4e32b4ca1c5b3a1a51684e9e593cbebb763f27a2e637b78d04233401061976` |
| 9 | server-host | 12 | `d604a2001dc5f0e1deb1c5cc4c797ef9c8ececf8772cb9f2ff7ecc222dcba5c5` |
| 10 | ssh-alias | 8 | `58ee09fec5415eac9c8b5e2f6d543face391ac0a4bcc5bab0d7a69f84dfe3ae3` |
| 11 | server-path | 16 | `b2813fea8e83a54963c7f00d7da97017270ddb10d839771259c435582dff94c8` |
| 12 | server-path | 26 | `b85201e7858043b0d3bf90429b37bd8fdec6c0c6c2883fd22218cf3b74cdb78f` |
| 13 | server-path | 17 | `ca88418e247698c84a438cbe2ca265e114926f6266db24a1983bc82e9250ead2` |
| 14 | backup-path | 13 | `2f4c7322332ca45d161e723a94b7344c8f859fbff8e92407723a717ae9a78ba4` |
| 15 | server-ip | 13 | `ffc6cd06e76cc66ff9f28509bf4be8ddbff1a6ad170d246cd3cf934274fc1443` |
| 16 | commit-host | 13 | `bb94bc62dc983513c72d65e05f578f93e6106a1b95c8a948fbd6714c56f6662d` |
| 17 | commit-domain | 9 | `fb484b351bf256014adc6eee3b595ca461e62c3b9de720a9439f602c78056ccc` |
<!-- term-list:end -->

**IPv4 rule:** every IPv4 address that isn't a listed term is reported as `ipv4-unlisted`, except the allow list: `127.0.0.1`, `0.0.0.0`, Shopware-6-like versions `6.<one digit>.<one or two digits>.<one or two digits>` (`6.7.16.0`) and browser-like versions `<two or three digits>.0.0.0` (`Chrome/131.0.0.0`). So addresses of exactly these shapes are never reported (for example `6.7.1.20` or `100.0.0.0`); the shop's own addresses are listed terms and are found regardless.

**Limits:**
- Compressed content isn't scanned. Content that starts with a gzip, zip, bzip2, xz, zstd, 7z, WOFF or WOFF2 signature is reported as a `FLAG … compressed-<kind>` line (the scan still exits 0 for it); every flagged file is unpacked and checked by hand before the gate passes. Compressed parts inside other formats (for example compressed text chunks in PNG images) are neither scanned nor flagged.
- Terms are matched as ASCII text only; other encodings (UTF-16, URL or Base64 encoding) aren't decoded.
- A term in a file or directory name is a stop for an owner decision: the rewrite would need `--path-rename` and `verify-rewrite.py` would need a path mapping (it requires the same paths).

**Adding a term:** append it to `terms.tsv`, run `python3 -I tests/release/check-terms.py table` (prints the rows above, never the terms) and replace the table with its output. A key is never rotated without regenerating the table.

**Tools** (`python3 -I`, standard library only; output names category, location and line, never a term; terms inside printed paths become `<category>`):

| Command | Scans | Fails (exit 1) when |
|---|---|---|
| `check-terms.py files [PATH …]` | tracked files at `HEAD` and the working tree (tracked and untracked, not ignored), file contents and paths; with paths only those files or directories | any hit |
| `check-terms.py history` | every commit reachable from any ref: raw commit (author, committer, message), every changed path and every blob it adds or changes (merges compared with each parent, `diff-tree -m`, so content only a merge introduces is scanned), ref names, annotated tags | any hit |
| `check-terms.py objects` | every object in the object database (`git cat-file --batch-all-objects`, also unreachable ones) and the local git metadata outside `objects/` (reflogs, config, packed-refs) | any hit |
| `check-terms.py idents --expect <email>` | author and committer email of every commit, tagger of every annotated tag | any email differs |
| `files`, `history`, `objects` | – | additionally print `FLAG` for compressed content (not scanned, exit unaffected; check by hand) |
| `check-terms.py inventory` | `files`, `history` and `objects` with a summary per category | never (informational, exit 0) |
| `check-terms.py table` | – | – (prints the hashed table) |

## 3. History rewrite (one time, before the first push)

The uncleaned history contains references (section 2) in files of `specs/` and `knowledge/`, in older versions of `docs/system/`, and the machine-generated address in every commit. It is rewritten once, after every other task of the release is committed. Nothing has been pushed before it, so rollback is always possible.

1. **Preconditions:** every task committed, `git status` clean, no agent working in the repository, `git remote -v` empty.
2. **Backup** (outside the repository, kept until three months after publishing, never pushed: it contains the references), each step checked before the next, never a cleanup chained after a copy:
   ```sh
   B=~/Backups/MnRecommendations-pre-rewrite-<date>; mkdir -p "$B"; chmod 700 "$B"
   git rev-parse HEAD > "$B/head.txt"; git rev-list --all --count > "$B/count.txt"
   git ls-files -z | xargs -0 shasum -a 256 > "$B/tracked.sha256"
   git bundle create "$B/pre-rewrite.bundle" --all
   git bundle verify "$B/pre-rewrite.bundle"
   cp -a <repository> "$B/repo"            # full directory incl. .git and untracked files
   ```
   Verify the copy before continuing: `git -C "$B/repo" rev-parse HEAD` equals `head.txt`, `git -C "$B/repo" rev-list --all --count` equals `count.txt`, and `git -C "$B/repo" fsck --full` reports no error. Any mismatch: stop, the original stays untouched.
3. **Rules** in `"$B"` (mode 0600; they contain plaintext): from `check-terms.py inventory`, write
   - `"$B/rules.txt"` for `--replace-text` and `--replace-message`: one rule per term, exactly `regex:(?i)<re.escape(term)>==><replacement>`, generated with Python's `re.escape` (dots in domains and addresses would otherwise match any character). filter-repo's literal rules are **case-sensitive**; use only these regex rules. Put longer terms (compounds, paths, domains) before the bare shop name. `verify-rewrite.py` fails (`term-rules`) when a term has no rule of exactly this form, when a term has an unescaped or case-sensitive rule, or when `--message-rules` is missing. Contextual rules for generic wording may be added before the term rules. Replacements are meaningful and generic (ADR-0014): the shop name becomes "the live shop" or "a merchant's shop", the workspace path `<workspace>/`, the theme names "custom theme A" and "custom theme B"; statements tying a version or date to the shop become "live in the owner's shop".
   - `"$B/mailmap"` (mode 0600): `<m.naczenski@shopware.com> <machine-generated address>` (email only, the name stays).
   Both files are deleted once the evidence commit (step 7) is made; only their hashes stay in the evidence. If a second rewrite is ever needed, regenerate them from the term list with exactly the rule form above.
   filter-repo leaves binary blobs (a NUL byte in the first 8 KiB) unchanged; `check-terms.py objects` still finds a term in one.
   **Assumptions of `verify-rewrite.py` about filter-repo, to confirm in T8 (step 4a):** binary blobs are skipped by that rule; all literal rules run before the regex rules, in file order; commit ids in messages are translated after the message rules, to the same length, only for commits processed earlier; extra commit headers (encoding) are kept, signatures dropped. If the positive control shows a mismatch, **stop for an owner decision**; never adjust the verifier until it passes.
4. **Positive control** (4a) on a second clone, before the real rewrite (`git-filter-repo` in a throwaway virtual environment, no system change):
   ```sh
   python3 -m venv <scratch>/fr-venv && <scratch>/fr-venv/bin/pip install git-filter-repo
   printf 'regex:<token>==><token>-control\n' > "$B/neutral.txt"; chmod 600 "$B/neutral.txt"   # <token>: see below
   git clone --no-local <repository> <scratch>/control && cd <scratch>/control
   <scratch>/fr-venv/bin/git-filter-repo --replace-text "$B/neutral.txt" --replace-message "$B/neutral.txt" \
     --mailmap "$B/mailmap" --prune-empty never --prune-degenerate never
   python3 -I <repository>/tests/release/verify-rewrite.py --old "$B/repo" --new <scratch>/control \
     --commit-map <scratch>/control/.git/filter-repo/commit-map --rules "$B/neutral.txt" --message-rules "$B/neutral.txt" \
     --expect-email m.naczenski@shopware.com --releasing <repository>/RELEASING.md --positive-control
   ```
   The control token is picked at run time, not taken from this file: a token that occurs only in files under the allowed paths of step 5 (`specs/`, `knowledge/`, `docs/`, `CLAUDE.md`, `README.md`) and in at least one commit message, so the control changes blobs and a message without touching any other path (check across the whole history: `git log --all -i -G '<token>' --name-only --format= | sort -u` lists only allowed paths, `git log --all -i --grep '<token>' --format=%h` lists at least one commit; a token printed here, such as a feature id, also matches this file and the release tools and fails `allowed-paths`). Use `(?i)` in the rule if the token's case varies.
   Must print `RESULT PASS` (`term-rules` is `SKIP`, informational). Then break it once: run filter-repo again on a fresh `control2` clone with one extra rule that changes a word in one file, verify with `neutral.txt` only: must fail (`blobs`). Any other outcome: stop (see the assumptions in step 3). Remove both control clones.
   **Rewrite on a clone** (4b) in a scratch directory:
   ```sh
   git clone --no-local <repository> <scratch>/rewrite && cd <scratch>/rewrite
   <scratch>/fr-venv/bin/git-filter-repo --replace-text "$B/rules.txt" --replace-message "$B/rules.txt" \
     --mailmap "$B/mailmap" --prune-empty never --prune-degenerate never
   ```
   `--prune-empty never` keeps commits whose only change disappears after replacement (R3: same commit count). filter-repo writes the commit map to `.git/filter-repo/commit-map`.
5. **Verify on the clone** (all must pass):
   ```sh
   python3 -I <repository>/tests/release/check-terms.py --repo <scratch>/rewrite --releasing <repository>/RELEASING.md files
   … history; … objects; … idents --expect m.naczenski@shopware.com
   python3 -I <repository>/tests/release/verify-rewrite.py --old "$B/repo" --new <scratch>/rewrite \
     --commit-map <scratch>/rewrite/.git/filter-repo/commit-map --rules "$B/rules.txt" --message-rules "$B/rules.txt" \
     --expect-email m.naczenski@shopware.com --releasing <repository>/RELEASING.md
   git -C <scratch>/rewrite fsck --full
   ```
   The verifier output of this real run must show `PASS term-rules` and `RESULT PASS`; it is never run with `--positive-control` (that flag is only for step 4a).
   `verify-rewrite.py` checks: every term has its escaped case-insensitive rule (`term-rules`); commit count, order and parents through the commit map; per commit the author and committer names and dates, both emails equal the expected one, the message equals the rules applied to the old message with commit ids translated as filter-repo does; per commit the same paths and modes, and every blob equals the rules applied to the old blob; branches and tags point at the mapped commits; it lists the HEAD differences per path by category. It fails when a path outside `specs/`, `knowledge/`, `docs/` (incl. `docs/system/`), `CLAUDE.md`, `README.md` changed: then the full suite is re-run on the rewritten content before continuing.
6. **Swap in place** (the directory stays, so open sessions keep working): move the original `.git` to `"$B/git-original"`, copy the clone's `.git` in, `git reset --hard` to its `HEAD`, `git status` clean, `git remote -v` empty, no `refs/original`, `git reflog expire --expire=now --all && git gc --prune=now`; remove `.git/filter-repo`. Run step 5's `check-terms.py files|history|objects|idents` again on the repository (`objects` proves no old object or reflog survived). Set the repository's own identity: `git config user.email m.naczenski@shopware.com` (not global).
7. **Evidence:** commit `specs/public-stable-release/evidence/rewrite.md` (counts, old and new `HEAD`, scanner and verifier output, replacements by category; no term) as a new commit, then re-run `check-terms.py files history objects idents`.

**Rollback** at any step: move the backup `.git` (`"$B/git-original"` or `"$B/repo/.git"`) back, or `git clone "$B/pre-rewrite.bundle"`. Nothing has been pushed.

Commit ids all change. Specs and knowledge that cite old short ids keep them as text; the backup bundle keeps them resolvable.

## 4. Publish (owner)

Package `mnaczenski/recommendations` (kept after the move, confirmed by the owner on 2026-11-30), repository `https://github.com/ShopwareCommunityProjects/MnRecommendations` (organisation ShopwareCommunityProjects, default branch `main`), tag `1.0.0` (no `v` prefix; equals `composer.json`'s `version`).

The repository was first created as `github.com/mnaczenski/MnRecommendations` (2026-11-27), received the rewritten `main`, and was transferred by the owner to the organisation on 2026-11-30. GitHub redirects the old URL, but every step below uses the new one.

1. **Repository and visibility:** the repository must be **public** before anything below continues: Packagist and outsiders can't read a private repository, and branch protection isn't available for private repositories on the organisation's plan. Made public by the owner on 2026-11-30. Check:
   ```sh
   gh repo view ShopwareCommunityProjects/MnRecommendations --json visibility,defaultBranchRef,owner
   ```
   It must show `PUBLIC`, `main` and the organisation.
2. **Settings** (organisation admin or repository admin):
   - *Settings → Actions → General*: actions enabled; the workflow uses third-party actions pinned to tags (see `.github/workflows/tests.yml`), so "Allow all actions" or an allow list containing them. Workflow permissions "read" are enough (the workflow writes nothing to the repository).
   - *Settings → Code security*: private vulnerability reporting is **not used** (owner decision 2026-11-30): `SECURITY.md` sends reports to Shopware's security reporting form, as the organisation's guidance says. Leave it disabled so there's only one channel.
   - Protection for `main` and the release tags: rulesets, created only after the release (step 12).
   - Organisation rules: the contribution rules are adopted (CONTRIBUTING.md, owner decision 2026-11-30) (`specs/public-stable-release/evidence/move.md` lists what was checked and what wasn't readable).
3. **Gate before the push:** section 1 rows R1–R5 and R7 hold on the local repository (`check-terms.py files`, `history`, `objects`, `idents` all exit 0).
4. **Remote and push** (the owner; agents never change remotes): point the existing `origin` at the organisation, then push:
   ```sh
   git remote set-url origin git@github.com:ShopwareCommunityProjects/MnRecommendations.git
   git remote -v                     # both lines show the organisation URL
   git fetch origin
   git push origin main
   ```
   For a fresh clone without a remote: `git remote add origin git@github.com:ShopwareCommunityProjects/MnRecommendations.git` and `git push -u origin main`. No tags yet. Check what was published: `git ls-remote origin` lists only `refs/heads/main` at the local `git rev-parse HEAD`.
5. **Wait for CI:** `gh run watch -R ShopwareCommunityProjects/MnRecommendations` or `gh run list -R ShopwareCommunityProjects/MnRecommendations --branch main`; every job must pass on 6.7.14.0 and on the newest 6.7. A red run is fixed with ordinary commits (re-run section 1 R1/R2 on them) and pushed again.
6. **Packagist:** sign in at <https://packagist.org> with GitHub, *Submit* `https://github.com/ShopwareCommunityProjects/MnRecommendations`; it must show `mnaczenski/recommendations`. Connect the GitHub hook so new tags appear automatically: with Packagist's GitHub integration the submitting account needs admin rights on the repository (the owner has them as organisation admin); otherwise add the repository webhook `https://packagist.org/api/github?username=<packagist user>` (content type `application/json`, secret = the Packagist API token, *Just the push event*) under the repository's *Settings → Webhooks*. Check that the package page shows the organisation URL as its source.
7. **Release commit:** `SHA=$(git rev-parse HEAD)`; check that `composer.json` says `"version": "1.0.0"` and `CHANGELOG.md` has `## 1.0.0`.
8. **CI for exactly that commit** (R6, R8):
   ```sh
   gh run list -R ShopwareCommunityProjects/MnRecommendations --commit "$SHA" --workflow tests.yml --json conclusion,status --jq 'length>0 and all(.status=="completed" and .conclusion=="success")'
   ```
   Must print `true`. `false` (no run, a run still in progress, or any run not successful) means no tag. The run conclusion is the gate: the `trunk` leg is `continue-on-error`, so a failing trunk job doesn't fail the run.
9. **Tag:**
   ```sh
   git tag -a 1.0.0 -m "1.0.0" "$SHA"
   python3 -I tests/release/check-terms.py history                                     # includes the new tag object
   python3 -I tests/release/check-terms.py idents --expect m.naczenski@shopware.com    # includes the tagger
   git push origin 1.0.0
   ```
   Both checks must exit 0 before the push; otherwise delete the local tag (`git tag -d 1.0.0`) and fix the identity first (the tagger is the repository's `user.email`).
   The workflow's tag check (tag = `composer.json` version, changelog entry present) must pass for the tag run.
10. **Packagist:** <https://packagist.org/packages/mnaczenski/recommendations> shows `1.0.0` (after the hook; otherwise *Update* on the package page).
11. **Hand over to T9:** install from Packagist in a fresh Shopware 6.7 shop following only the README, and confirm repository, package and tag exist (R9, R13).
12. **Protection rules** (owner, in the GitHub UI; agents never change GitHub settings): after the release is published and CI is green in the organisation, create two rulesets under *Settings → Rules → Rulesets* (available for public repositories on the organisation's free plan), both *Enforcement status: Active*, bypass list empty:
    - **Branch ruleset** `main`: target the default branch (`main`); rules *Restrict deletions* and *Block force pushes*. No required reviews or pull requests (single maintainer, who pushes to `main` directly). Optional later, once CI has been green in the organisation: *Require status checks to pass* with the `tests.yml` jobs, for merging pull requests.
    - **Tag ruleset** `release tags`: target tags, include the pattern `[0-9]*.[0-9]*.[0-9]*` (the `1.0.0` style tags the workflow's tag trigger runs on); rules *Restrict deletions* and *Restrict updates* (a published version tag never moves; Packagist and Composer lock files rely on it). Creating new tags stays allowed.

    Verify (read-only):
    ```sh
    R=ShopwareCommunityProjects/MnRecommendations
    gh api repos/$R/rulesets --jq '.[] | {id, name, target, enforcement}'          # two rulesets, both "active"
    gh api repos/$R/rulesets/<id> --jq '{target, conditions, rules: [.rules[].type]}'  # per ruleset: pattern and rules
    gh api repos/$R/rules/branches/main --jq '[.[].type]'                          # contains "deletion" and "non_fast_forward"
    ```
    The tag ruleset shows `target: "tag"`, the include pattern `refs/tags/[0-9]*.[0-9]*.[0-9]*` and the rules `deletion` and `update`.
