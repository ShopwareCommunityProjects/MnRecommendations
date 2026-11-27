#!/usr/bin/env python3
"""Release term scanner (FEAT-0010 R1, R2).

Searches a git repository for the live shop's references without ever printing
them. The plaintext term list and the HMAC key live outside the repository
(default ``~/.config/mn-release-terms/{terms.tsv,key}``, mode 0600);
``RELEASING.md`` lists every term only as category, length and
HMAC-SHA256(key, lowercase(term)).

Run with ``python3 -I`` (standard library only)::

    python3 -I tests/release/check-terms.py [options] files [PATH ...]
    python3 -I tests/release/check-terms.py [options] history
    python3 -I tests/release/check-terms.py [options] objects
    python3 -I tests/release/check-terms.py [options] idents --expect <email>
    python3 -I tests/release/check-terms.py [options] inventory
    python3 -I tests/release/check-terms.py [options] table

Options: ``--repo DIR`` (default: the repository of the current directory),
``--terms FILE`` / ``--key FILE`` (or ``MN_RELEASE_TERMS`` / ``MN_RELEASE_KEY``),
``--releasing FILE`` (default ``<repo>/RELEASING.md``).

Exit codes: 0 = nothing found, 1 = hits or wrong identities, 2 = refused.
Output names category, location (path or commit/object id) and line only;
term occurrences inside printed paths are replaced by ``<category>``.
"""

import argparse
import bisect
import collections
import hashlib
import hmac
import os
import re
import subprocess
import sys

CATEGORIES = (
    'shop-name',
    'workspace-dir',
    'storefront-domain',
    'theme-name',
    'server-host',
    'ssh-alias',
    'server-path',
    'backup-path',
    'server-ip',
    'client-ip',
    'commit-host',
    'commit-domain',
)
# client-ip may be empty: none is known; every IPv4 address outside the allow
# list is reported by the generic IPv4 rule anyway.
OPTIONAL_CATEGORIES = ('client-ip',)
IPV4_CATEGORY = 'ipv4-unlisted'

IPV4_RE = re.compile(
    rb'(?<![0-9.])'
    rb'((?:25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])'
    rb'(?:\.(?:25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])){3})'
    rb'(?![0-9]|\.[0-9])'
)
# Allow list of the IPv4 rule (stated in RELEASING.md).
IPV4_ALLOW = (
    re.compile(rb'127\.0\.0\.1'),          # loopback
    re.compile(rb'0\.0\.0\.0'),            # any address
    # Shopware 6 versions (6.7.16.0): 6.<one digit>.<1-2 digits>.<1-2 digits>
    re.compile(rb'6\.[0-9]\.[0-9]{1,2}\.[0-9]{1,2}'),
    # browser versions (Chrome/131.0.0.0): <2-3 digits>.0.0.0
    re.compile(rb'[0-9]{2,3}\.0\.0\.0'),
)
# Not scanned inside: compressed content. Files whose content starts with one
# of these signatures are flagged (FLAG lines) for a manual check.
COMPRESSED_MAGIC = (
    (b'\x1f\x8b', 'gzip'),
    (b'PK\x03\x04', 'zip'),
    (b'PK\x05\x06', 'zip'),
    (b'BZh', 'bzip2'),
    (b'\xfd7zXZ\x00', 'xz'),
    (b'\x28\xb5\x2f\xfd', 'zstd'),
    (b'7z\xbc\xaf\x27\x1c', '7z'),
    (b'wOFF', 'woff'),
    (b'wOF2', 'woff2'),
)

TABLE_START = '<!-- term-list:start -->'
TABLE_END = '<!-- term-list:end -->'
ROW_RE = re.compile(r'^\|\s*(\d+)\s*\|\s*([a-z-]+)\s*\|\s*(\d+)\s*\|\s*`?([0-9a-f]{64})`?\s*\|\s*$')

DEFAULT_DIR = os.path.join(os.path.expanduser('~'), '.config', 'mn-release-terms')


class Refused(Exception):
    pass


# Set as soon as the term list is loaded: every message printed afterwards
# has term occurrences replaced. Before that, absolute paths are removed.
REDACTOR = None
PATH_RE = re.compile(r'(?:~|\.{1,2})?/[^\s\'"()<>]+')


def safe(text):
    text = str(text)
    if REDACTOR is not None:
        return REDACTOR.redact(text)
    return PATH_RE.sub('<path>', text)


class SafeArgumentParser(argparse.ArgumentParser):
    """Usage errors repeat the arguments (paths): print them redacted."""

    def error(self, message):
        self.print_usage(sys.stderr)
        print('REFUSED\tusage: %s' % safe(message), file=sys.stderr)
        sys.exit(2)


def compressed_kind(data):
    for magic, kind in COMPRESSED_MAGIC:
        if data.startswith(magic):
            return kind
    return None


Term = collections.namedtuple('Term', 'category text digest')


def git(repo, *args, data=None):
    proc = subprocess.run(['git', '-C', repo] + list(args), input=data,
                          stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    if proc.returncode != 0:
        raise Refused('git %s failed (exit %d): %s' % (args[0], proc.returncode,
                                                      proc.stderr.decode('utf-8', 'replace').strip()))
    return proc.stdout


def toplevel(path):
    proc = subprocess.run(['git', '-C', path, 'rev-parse', '--show-toplevel'],
                          stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    if proc.returncode != 0:
        return None
    return os.path.realpath(proc.stdout.decode().strip())


def git_dir(repo):
    out = git(repo, 'rev-parse', '--absolute-git-dir').decode().strip()
    return os.path.realpath(out)


def inside(path, directory):
    path = os.path.realpath(path)
    directory = os.path.realpath(directory)
    return path == directory or path.startswith(directory + os.sep)


def digest(key, text):
    return hmac.new(key, text.lower().encode('ascii'), hashlib.sha256).hexdigest()


def check_private_file(path, what, forbidden_dirs):
    """forbidden_dirs: list of (directory, description); no path is printed."""
    if not path:
        raise Refused('%s: no path given' % what)
    if not os.path.isfile(path):
        raise Refused('%s not found at the given path (expected outside the repository, see RELEASING.md)' % what)
    for directory, label in forbidden_dirs:
        if directory and inside(path, directory):
            raise Refused('%s lies inside %s; keep it outside, mode 0600' % (what, label))
    if toplevel(os.path.dirname(os.path.realpath(path))):
        raise Refused('%s lies inside a git work tree; keep it outside, mode 0600' % what)
    mode = os.stat(path).st_mode & 0o777
    if mode & 0o077:
        raise Refused('%s is accessible by group or others (mode %o); chmod 600' % (what, mode))


def load_key(path):
    with open(path, 'rb') as handle:
        key = handle.read().strip()
    if len(key) < 32:
        raise Refused('key file is empty or shorter than 32 bytes')
    return key


def load_terms(path, key):
    terms = []
    with open(path, 'rb') as handle:
        for number, raw in enumerate(handle, 1):
            line = raw.rstrip(b'\r\n')
            if not line.strip() or line.lstrip().startswith(b'#'):
                continue
            parts = line.split(b'\t')
            if len(parts) != 2:
                raise Refused('term file line %d: expected <category><TAB><term>' % number)
            category = parts[0].decode('ascii', 'replace').strip()
            try:
                text = parts[1].decode('ascii')
            except UnicodeDecodeError:
                raise Refused('term file line %d: term is not ASCII' % number)
            if category not in CATEGORIES:
                raise Refused('term file line %d: unknown category %r' % (number, category))
            if not text or text != text.strip():
                raise Refused('term file line %d: empty term or surrounding whitespace' % number)
            terms.append(Term(category, text, digest(key, text)))
    if not terms:
        raise Refused('term list is empty')
    missing = [c for c in CATEGORIES if c not in OPTIONAL_CATEGORIES and not any(t.category == c for t in terms)]
    if missing:
        raise Refused('term list has no term for: %s' % ', '.join(missing))
    return terms


def table_rows(terms):
    rows = []
    for number, term in enumerate(sorted(terms, key=lambda t: (CATEGORIES.index(t.category), t.digest)), 1):
        rows.append('| %d | %s | %d | `%s` |' % (number, term.category, len(term.text), term.digest))
    return rows


def check_releasing(path, terms):
    if not os.path.isfile(path):
        raise Refused('RELEASING.md not found at the given path')
    with open(path, encoding='utf-8') as handle:
        content = handle.read()
    if content.count(TABLE_START) != 1 or content.count(TABLE_END) != 1:
        raise Refused('RELEASING.md: term table markers missing or duplicated')
    block = content.split(TABLE_START, 1)[1].split(TABLE_END, 1)[0]
    listed = collections.Counter()
    for line in block.splitlines():
        line = line.strip()
        if not line.startswith('|') or set(line) <= set('|-: '):
            continue
        match = ROW_RE.match(line)
        if not match:
            if line.lower().startswith('| #'):
                continue
            raise Refused('RELEASING.md: unreadable term table row: %s' % line[:80])
        listed[(match.group(2), int(match.group(3)), match.group(4))] += 1
    actual = collections.Counter((t.category, len(t.text), t.digest) for t in terms)
    problems = []
    for item in sorted((actual - listed).elements()):
        problems.append('plaintext term (category %s, length %d) has no matching hash in RELEASING.md' % item[:2])
    for item in sorted((listed - actual).elements()):
        problems.append('RELEASING.md hash %s... (category %s, length %d) has no plaintext term' % (item[2][:12], item[0], item[1]))
    if problems:
        raise Refused('term list and RELEASING.md differ:\n  ' + '\n  '.join(problems))


class Scanner:
    def __init__(self, terms):
        self.terms = terms
        listed = set(t.text.lower().encode('ascii') for t in terms)
        self.needles = [(t.text.lower().encode('ascii'), t.category) for t in terms]
        self.listed_ips = listed

    def scan(self, data):
        """Return sorted set of (line, category) for bytes data."""
        if not data:
            return []
        low = data.lower()
        newlines = None
        found = set()

        def line_of(pos):
            nonlocal newlines
            if newlines is None:
                newlines = [m.start() for m in re.finditer(rb'\n', low)]
            return bisect.bisect_left(newlines, pos) + 1

        for needle, category in self.needles:
            start = low.find(needle)
            while start != -1:
                found.add((line_of(start), category))
                start = low.find(needle, start + 1)
        for match in IPV4_RE.finditer(low):
            address = match.group(1)
            if address in self.listed_ips:
                continue
            if any(allow.fullmatch(address) for allow in IPV4_ALLOW):
                continue
            found.add((line_of(match.start()), IPV4_CATEGORY))
        return sorted(found)

    def redact(self, text):
        """Replace term occurrences in a printable string by <category>."""
        if isinstance(text, bytes):
            text = text.decode('utf-8', 'replace')
        for needle, category in sorted(self.needles, key=lambda n: -len(n[0])):
            text = re.sub(re.escape(needle.decode('ascii')), '<%s>' % category, text, flags=re.IGNORECASE)
        return text


class Report:
    def __init__(self, scanner, mode):
        self.scanner = scanner
        self.mode = mode
        self.hits = []
        self.flags = set()

    def add(self, location, line, category):
        self.hits.append((self.mode, category, location, line))
        print('HIT\t%s\t%s\t%s\tline %s' % (self.mode, category, self.scanner.redact(location), line))

    def add_flag(self, location, kind):
        if kind and location not in self.flags:
            self.flags.add(location)
            print('FLAG\t%s\tcompressed-%s\t%s\tcontent not scanned, check by hand' % (
                self.mode, kind, self.scanner.redact(location)))

    def add_scan(self, location, data):
        self.add_flag(location, compressed_kind(data))
        for line, category in self.scanner.scan(data):
            self.add(location, line, category)

    def add_path(self, location, path):
        for _line, category in self.scanner.scan(path):
            self.add(location, 'path', category)


class Batch:
    """Reads objects through one `git cat-file --batch` process."""

    def __init__(self, repo):
        self.proc = subprocess.Popen(['git', '-C', repo, 'cat-file', '--batch'],
                                     stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                     stderr=subprocess.DEVNULL)

    def read(self, sha):
        self.proc.stdin.write(sha.encode() + b'\n')
        self.proc.stdin.flush()
        header = self.proc.stdout.readline().split()
        if len(header) < 2 or header[1] == b'missing':
            raise Refused('object %s missing' % sha)
        size = int(header[2])
        data = self.proc.stdout.read(size)
        self.proc.stdout.read(1)
        return header[1].decode(), data

    def close(self):
        self.proc.stdin.close()
        self.proc.wait()


def ls_tree(repo, rev):
    out = git(repo, 'ls-tree', '-r', '-z', '--full-tree', rev)
    entries = []
    for item in out.split(b'\0'):
        if not item:
            continue
        meta, path = item.split(b'\t', 1)
        mode, kind, sha = meta.split()
        entries.append((mode.decode(), kind.decode(), sha.decode(), path))
    return entries


def mode_files(repo, scanner, paths):
    report = Report(scanner, 'files')
    if paths:
        targets = []
        for path in paths:
            full = os.path.realpath(path)
            if not inside(full, repo):
                raise Refused('a given path lies outside the scanned repository')
            if os.path.isdir(full):
                for root, dirs, files in os.walk(full):
                    dirs[:] = sorted(d for d in dirs if d != '.git')
                    targets.extend(os.path.join(root, f) for f in sorted(files))
            elif os.path.isfile(full):
                targets.append(full)
            else:
                raise Refused('a given path does not exist')
        if not targets:
            raise Refused('no files to scan')
        for full in targets:
            rel = os.path.relpath(full, repo)
            report.add_path('worktree:' + rel, rel.encode())
            with open(full, 'rb') as handle:
                report.add_scan('worktree:' + rel, handle.read())
        return report, len(targets)

    batch = Batch(repo)
    count = 0
    try:
        for mode, kind, sha, path in ls_tree(repo, 'HEAD'):
            if kind != 'blob':
                continue
            count += 1
            name = path.decode('utf-8', 'replace')
            report.add_path('HEAD:' + name, path)
            report.add_scan('HEAD:' + name, batch.read(sha)[1])
    finally:
        batch.close()
    listed = git(repo, 'ls-files', '-z', '--cached', '--others', '--exclude-standard')
    for path in sorted(set(p for p in listed.split(b'\0') if p)):
        full = os.path.join(repo.encode(), path)
        name = path.decode('utf-8', 'replace')
        if os.path.islink(full):
            data = os.readlink(full)
        elif os.path.isfile(full):
            with open(full, 'rb') as handle:
                data = handle.read()
        else:
            continue
        count += 1
        report.add_path('worktree:' + name, path)
        report.add_scan('worktree:' + name, data)
    return report, count


def commit_fields(data):
    """Map line numbers of a raw commit/tag object to a field name."""
    fields = []
    in_message = False
    for line in data.split(b'\n'):
        if in_message:
            fields.append('message')
        elif line == b'':
            in_message = True
            fields.append('message')
        else:
            fields.append(line.split(b' ', 1)[0].decode('ascii', 'replace') or 'header')
    return fields


def mode_history(repo, scanner):
    report = Report(scanner, 'history')
    refs = git(repo, 'for-each-ref', '--format=%(objectname) %(objecttype) %(refname)').decode()
    for line in refs.splitlines():
        sha, kind, name = line.split(' ', 2)
        report.add_path('ref ' + name, name.encode())
    commits = [c for c in git(repo, 'rev-list', '--all').decode().split() if c]
    if not commits:
        raise Refused('no commits reachable from any ref')
    batch = Batch(repo)
    blob_hits = {}
    try:
        for line in refs.splitlines():
            sha, kind, name = line.split(' ', 2)
            if kind == 'tag':
                data = batch.read(sha)[1]
                fields = commit_fields(data)
                for number, category in scanner.scan(data):
                    report.add('tag %s:%s' % (sha, fields[number - 1]), number, category)
        for commit in commits:
            data = batch.read(commit)[1]
            fields = commit_fields(data)
            for number, category in scanner.scan(data):
                report.add('commit %s:%s' % (commit, fields[number - 1]), number, category)
            # -m: a merge is compared with each parent, so content that only a
            # merge introduces (an evil merge) is scanned too
            raw = git(repo, 'diff-tree', '-m', '-r', '-z', '--root', '--no-commit-id', '--no-renames', commit)
            items = raw.split(b'\0')
            reported = set()  # with -m a merge lists a path once per parent
            index = 0
            while index + 1 < len(items):
                meta, path = items[index], items[index + 1]
                index += 2
                if not meta.startswith(b':'):
                    continue
                parts = meta[1:].split()
                new_mode, new_sha, status = parts[1].decode(), parts[3].decode(), parts[4].decode()
                name = path.decode('utf-8', 'replace')
                location = 'commit %s:%s' % (commit, name)
                if (path, new_sha) in reported:
                    continue
                reported.add((path, new_sha))
                report.add_path(location, path)
                if status.startswith('D') or new_mode == '160000':
                    continue
                if new_sha not in blob_hits:
                    data = batch.read(new_sha)[1]
                    blob_hits[new_sha] = (compressed_kind(data), scanner.scan(data))
                kind, hits = blob_hits[new_sha]
                report.add_flag(location, kind)
                for number, category in hits:
                    report.add(location, number, category)
    finally:
        batch.close()
    return report, len(commits)


def mode_objects(repo, scanner):
    report = Report(scanner, 'objects')
    proc = subprocess.Popen(['git', '-C', repo, 'cat-file', '--batch-all-objects', '--batch', '--unordered'],
                            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
    count = 0
    while True:
        header = proc.stdout.readline()
        if not header:
            break
        sha, kind, size = header.split()
        data = proc.stdout.read(int(size))
        proc.stdout.read(1)
        count += 1
        report.add_scan('object %s (%s)' % (sha.decode(), kind.decode()), data)
    if proc.wait() != 0:
        raise Refused('git cat-file --batch-all-objects failed')
    if count == 0:
        raise Refused('object database is empty')
    # Local repository metadata (reflogs, config, packed-refs, messages):
    # never pushed, but proves that no old data survived a rewrite.
    gitdir = git_dir(repo)
    for root, dirs, files in os.walk(gitdir):
        rel_root = os.path.relpath(root, gitdir)
        if rel_root == 'objects' or rel_root.startswith('objects' + os.sep):
            dirs[:] = []
            continue
        dirs.sort()
        for name in sorted(files):
            full = os.path.join(root, name)
            if not os.path.isfile(full) or os.path.islink(full):
                continue
            rel = os.path.relpath(full, gitdir)
            report.add_path('gitdir:' + rel, rel.encode())
            with open(full, 'rb') as handle:
                report.add_scan('gitdir:' + rel, handle.read())
    return report, count


def mode_idents(repo, scanner, expect):
    if not expect or '@' not in expect or expect != expect.strip():
        raise Refused('--expect needs the expected email address')
    out = git(repo, 'log', '--all', '--format=%H%x00%ae%x00%ce').decode('utf-8', 'replace')
    checked = 0
    wrong = 0
    for line in out.splitlines():
        if not line:
            continue
        sha, author, committer = line.split('\0')
        checked += 1
        for role, email in (('author', author), ('committer', committer)):
            if email != expect:
                wrong += 1
                print('IDENT\tcommit %s\t%s\t%s' % (sha, role, scanner.redact(email) if email else '<empty>'))
    tags = git(repo, 'for-each-ref', '--format=%(objectname) %(objecttype) %(taggeremail)', 'refs/tags').decode()
    for line in tags.splitlines():
        sha, kind, email = (line.split(' ', 2) + [''])[:3]
        if kind != 'tag':
            continue
        email = email.strip('<>')
        checked += 1
        if email != expect:
            wrong += 1
            print('IDENT\ttag %s\ttagger\t%s' % (sha, scanner.redact(email) if email else '<empty>'))
    if checked == 0:
        raise Refused('no commits found')
    print('SUMMARY\tidents\tcommits/tags checked %d\twrong identities %d' % (checked, wrong))
    return wrong == 0


def summarise(report, scanned, unit):
    by_category = collections.Counter(h[1] for h in report.hits)
    places = collections.defaultdict(set)
    for _mode, category, location, _line in report.hits:
        places[category].add(location.split(':', 1)[0] if location.startswith(('commit ', 'tag ')) else location)
    print('SUMMARY\t%s\t%s scanned %d\thits %d\tcompressed (not scanned, flagged) %d' % (
        report.mode, unit, scanned, len(report.hits), len(report.flags)))
    for category in sorted(by_category):
        print('SUMMARY\t%s\t%s\thits %d\t%s %d' % (
            report.mode, category, by_category[category],
            'commits' if report.mode == 'history' else 'locations', len(places[category])))


def main(argv):
    parser = SafeArgumentParser(description=__doc__.split('\n\n')[0])
    parser.add_argument('--repo', default='.')
    parser.add_argument('--terms', default=os.environ.get('MN_RELEASE_TERMS', os.path.join(DEFAULT_DIR, 'terms.tsv')))
    parser.add_argument('--key', default=os.environ.get('MN_RELEASE_KEY', os.path.join(DEFAULT_DIR, 'key')))
    parser.add_argument('--releasing', default=None)
    parser.add_argument('mode', choices=['files', 'history', 'objects', 'idents', 'inventory', 'table'])
    parser.add_argument('paths', nargs='*')
    parser.add_argument('--expect', default=None)
    args = parser.parse_args(argv)

    try:
        repo = toplevel(args.repo)
        if not repo:
            raise Refused('the given --repo is not a git repository')
        script_repo = toplevel(os.path.dirname(os.path.realpath(__file__)))
        forbidden = [(repo, 'the scanned repository'), (script_repo, 'the repository of this script')]
        check_private_file(args.terms, 'term file', forbidden)
        check_private_file(args.key, 'key file', forbidden)
        key = load_key(args.key)
        terms = load_terms(args.terms, key)
        global REDACTOR
        REDACTOR = Scanner(terms)
        if args.mode == 'table':
            print('\n'.join(table_rows(terms)))
            return 0
        check_releasing(args.releasing or os.path.join(repo, 'RELEASING.md'), terms)
        if args.paths and args.mode != 'files':
            raise Refused('paths are only accepted by the files mode')
        scanner = Scanner(terms)
        print('TERMS\t%d terms in %d categories (plaintext list outside the repository, hashes match RELEASING.md)'
              % (len(terms), len(set(t.category for t in terms))))

        if args.mode == 'idents':
            return 0 if mode_idents(repo, scanner, args.expect) else 1
        if args.mode == 'files':
            report, scanned = mode_files(repo, scanner, args.paths)
            summarise(report, scanned, 'files')
            return 1 if report.hits else 0
        if args.mode == 'history':
            report, scanned = mode_history(repo, scanner)
            summarise(report, scanned, 'commits')
            return 1 if report.hits else 0
        if args.mode == 'objects':
            report, scanned = mode_objects(repo, scanner)
            summarise(report, scanned, 'objects')
            return 1 if report.hits else 0
        # inventory: everything, informational
        total = 0
        for name, func, unit in (('files', lambda: mode_files(repo, scanner, []), 'files'),
                                 ('history', lambda: mode_history(repo, scanner), 'commits'),
                                 ('objects', lambda: mode_objects(repo, scanner), 'objects')):
            report, scanned = func()
            report.mode = name
            summarise(report, scanned, unit)
            total += len(report.hits)
        print('SUMMARY\tinventory\ttotal hits %d (informational; files/history/objects fail on any hit)' % total)
        return 0
    except Refused as error:
        print('REFUSED\t%s' % safe(error), file=sys.stderr)
        return 2
    except Exception as error:  # never print a traceback: it would show paths
        print('ERROR\t%s: %s' % (type(error).__name__, safe(error)), file=sys.stderr)
        return 2


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
