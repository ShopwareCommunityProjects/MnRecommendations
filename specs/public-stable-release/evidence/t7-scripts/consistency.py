"""T7 consistency check (FEAT-0010). Usage: python3 -I consistency.py <repo root>. Exit 1 on any FAIL."""
import json, re, subprocess, sys
from pathlib import Path

root = Path(sys.argv[1])
fails = 0
def check(name, ok, detail=''):
    global fails
    fails += 0 if ok else 1
    print(('PASS ' if ok else 'FAIL ') + name + (f' ({detail})' if detail else ''))
def read(p): return (root / p).read_text(encoding='utf-8')

PKG, EXPKG, URL = 'mnaczenski/recommendations', 'mnaczenski/recommendations-example', 'https://github.com/mnaczenski/MnRecommendations'
public = ['README.md', 'CHANGELOG.md', 'CONTRIBUTING.md', 'SECURITY.md', 'RELEASING.md', 'CLAUDE.md', 'composer.json',
          'examples/MnRecommendationsExample/composer.json', '.github/workflows/tests.yml', '.shopware-extension.yml']
public += [str(p.relative_to(root)) for p in (root / 'docs').glob('*.md')]
public += [str(p.relative_to(root)) for p in (root / 'examples').rglob('*') if p.is_file() and p.suffix in ('.md', '.json', '.php', '.twig', '.js')]
public += [str(p.relative_to(root)) for p in (root / 'tests').rglob('*') if p.is_file() and p.suffix in ('.md', '.sh', '.php', '.py', '.yml', '.mjs')]

# 1 package name and URL (T1 convention)
c = json.loads(read('composer.json')); e = json.loads(read('examples/MnRecommendationsExample/composer.json'))
check('composer.json name', c['name'] == PKG, c['name'])
check('example composer.json name', e['name'] == EXPKG, e['name'])
check('example requires the package ^1.0', e['require'].get(PKG) == '^1.0', str(e['require']))
check('composer.json homepage/support URLs', c['homepage'] == URL and c['support']['source'] == URL and c['support']['issues'] == URL + '/issues', '')
old = []
for f in public:
    for n, line in enumerate(read(f).splitlines(), 1):
        for m in re.finditer(r'(?<![A-Za-z0-9_])mn/recommendations(-example)?(?![A-Za-z0-9_/-])', line):
            ctx = line[max(0, m.start() - 2):m.start()]
            if ctx.endswith('#/'):            # administration route #/mn/recommendations/...
                continue
            old.append(f'{f}:{n}')
allowed_old = {'CHANGELOG.md'}               # the 1.0.0 upgrade note names the old name on purpose
bad = [o for o in old if o.split(':')[0] not in allowed_old]
check('no old package name outside the CHANGELOG upgrade note', not bad, ', '.join(bad))
chl_all = read('CHANGELOG.md')
block_start = chl_all.index('\n## 1.0.0\n'); block_end = chl_all.find('\n## ', block_start + 1)
block_end = len(chl_all) if block_end == -1 else block_end
upgrade = chl_all.find('Upgrade', block_start)
first_line = chl_all[:block_start].count('\n') + 2; last_line = chl_all[:block_end].count('\n') + 1
upgrade_line = chl_all[:upgrade].count('\n') + 1 if block_start < upgrade < block_end else None
ch_hits = [int(o.split(':')[1]) for o in old if o.startswith('CHANGELOG.md:')]
check('CHANGELOG names the old name only in the 1.0.0 upgrade block', bool(ch_hits) and upgrade_line is not None and all(upgrade_line <= n <= last_line for n in ch_hits),
      f'hits at lines {sorted(set(ch_hits))}, 1.0.0 upgrade block lines {upgrade_line}-{last_line}')
urls = set()
for f in public:
    for u in re.findall(r'https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)', read(f)):
        urls.add((u, f))
own = {u for u, f in urls if u.lower().startswith('mnaczenski/')}
check('every github.com/mnaczenski URL is the repository', own <= {'mnaczenski/MnRecommendations'}, ', '.join(sorted(own)))
check('README install command', f'composer require {PKG}' in read('README.md'))
check('README update command', f'composer update {PKG}' in read('README.md'))

# 2 tag name (T2 RELEASING, T4 workflow)
rel, wf = read('RELEASING.md'), read('.github/workflows/tests.yml')
check('RELEASING tag 1.0.0 without v', 'tag `1.0.0` (no `v` prefix' in rel and 'git tag -a 1.0.0' in rel)
check('workflow tag trigger matches 1.0.0 and not v1.0.0', "tags: ['[0-9]+.[0-9]+.[0-9]+']" in wf)
check('composer version 1.0.0 and CHANGELOG ## 1.0.0', c['version'] == '1.0.0' and '\n## 1.0.0\n' in read('CHANGELOG.md'))
check('RELEASING names the package and repository', PKG in rel and URL in rel)

# 3 supported range and CI wording
for k in ('shopware/core', 'shopware/storefront', 'shopware/administration'):
    check(f'composer {k} ~6.7.14', c['require'][k] == '~6.7.14', c['require'][k])
check('example constraint ~6.7.14', e['require']['shopware/core'] == '~6.7.14')
readme, comp, chl = read('README.md'), read('docs/compatibility.md'), read('CHANGELOG.md').split('\n## ')[1]
check('README range + CI wording', '6.7.14 and newer 6.7 releases' in readme and 'tested in CI on 6.7.14 and the newest 6.7' in readme)
check('compatibility range + CI wording', '`~6.7.14`: Shopware 6.7.14 and newer 6.7 releases' in comp and '**Shopware 6.7.14.0** (the minimum) and on **the newest released 6.7**' in comp)
check('CHANGELOG 1.0.0 range + CI wording', 'Shopware 6.7.14 and newer 6.7 releases' in chl and '6.7.14.0 and on the newest released 6.7' in chl and 'OpenSearch off and on' in chl)
check('CONTRIBUTING CI wording', 'CI runs all of this on Shopware 6.7.14 and the newest 6.7 release, with and without OpenSearch' in read('CONTRIBUTING.md'))
check('workflow minimum v6.7.14.0 and newest resolved', 'minimum 6.7.14.0, newest 6.7 from Packagist' in wf)
res = read('tests/ci/resolve-shopware-versions.py')
check('resolver pins minimum v6.7.14.0', "v6.7.14.0" in res)
check('workflow has OpenSearch job on both versions', 'integration-opensearch' in wf and 'needs.versions.outputs.opensearch' in wf)
check('no release upload in workflow', 'gh release' not in wf and 'softprops/action-gh-release' not in wf)
check('README doesn\'t offer a release zip install', not re.search(r'release zip|\.zip', readme, re.I))
check('CLAUDE.md has no release-job claim', "CI's release job" not in read('CLAUDE.md'))

# 4 12-month period
p12 = '1.x receives bug and security fixes for 12 months after 2.0.0 is released'
check('12 months in README', p12 in readme)
check('12 months in compatibility.md', p12 in comp or 'after 2.0.0 is released, 1.x receives bug and security fixes for 12 months' in comp)
check('12 months in CHANGELOG 1.0.0', p12 in chl)
check('12 months in SECURITY.md', 'After 2.0.0 is released, for 12 months more' in read('SECURITY.md'))

# 5 R5 limitations
lim = readme.split('## Limitations')[1].split('\n## ')[0]
check('R5 hanging OpenSearch, no time limit', 'No time limit of its own for a hanging OpenSearch' in lim)
check('R5 not measured above 50,000 products', 'Not measured above 50,000 products' in lim)
check('R5 verified on the supported versions only', 'Verified only where CI runs' in lim)

# 6 R9 topics
sections = re.findall(r'^## (.+)$', readme, re.M)
for s in ('Installation', 'Updating', 'Configuration', 'Limitations', 'Support and versions', 'Requirements'):
    check(f'R9 README section {s}', s in sections)
inst = readme.split('## Installation')[1].split('\n## ')[0]
check('R9 activation', 'plugin:install --activate MnRecommendations' in inst)
check('R9 asset build', 'SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 bin/build-administration.sh' in inst and 'bin/build-storefront.sh' in inst)
sv = readme.split('## Support and versions')[1].split('\n## ')[0]
check('R9 support promise', 'best effort, no guaranteed response time' in sv)
check('R9 versioning promise', 'semantic versioning' in sv and 'docs/compatibility.md' in sv)
check('R9 range in Requirements', '6.7.14 and newer 6.7 releases' in readme.split('## Requirements')[1].split('\n## ')[0])
check('R10 data page linked from README', 'docs/data-and-privacy.md' in readme)

# 7 R11
sec, con = read('SECURITY.md'), read('CONTRIBUTING.md')
check('R11 SECURITY private reporting', 'private vulnerability reporting' in sec and '/security/advisories/new' in sec)
check('R11 SECURITY what happens next', '## What happens next' in sec and 'Acknowledgement' in sec and 'Disclosure' in sec)
for h in ('## Setting up a development shop', '## Running the tests', '## Rules for the test shop', '## Submitting a change'):
    check(f'R11 CONTRIBUTING {h[3:]}', h in con)
rules = con.split('## Rules for the test shop')[1].split('\n## ')[0]
check('R11 test-shop rules: one run at a time, own data, finally, compiled container, admin build, built assets',
      all(k.lower() in rules.lower() for k in ('One integration run at a time', 'Tests own their data', 'finally', 'Container.php', 'SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1', 'Never commit built assets')), '')

# 8 api-review covers every public class
api = read('specs/public-stable-release/api-review.md') if (root / 'specs/public-stable-release/api-review.md').exists() else ''
pub = subprocess.run(['grep', '-rl', 'Public API: stable', str(root / 'src')], capture_output=True, text=True).stdout.split()
missing = [Path(p).stem for p in pub if Path(p).stem not in api]
check(f'api-review names every public class ({len(pub)})', len(pub) > 0 and not missing, ', '.join(missing))
for sec_name in re.findall(r'^##+ (.+)$', comp.split('## What is public API')[1].split('\n## What is not')[0], re.M):
    check(f'api-review covers compatibility section "{sec_name}"', sec_name.split(' (')[0].lower() in api.lower())

# 9 removed private-plugin section
check('no Sales Channel Scope section in docs/README', 'Sales Channel Scope' not in read('docs/extending.md') and 'Sales Channel Scope' not in readme)
check('contributor scripts have no maintainer container default', 'tier-app' not in read('tests/opensearch/switch.sh') and 'tier-app' not in read('tests/opensearch/README.md') and 'tier-app' not in read('tests/perf/README.md'))

print(f'RESULT {"PASS" if fails == 0 else "FAIL"} ({fails} failed)')
sys.exit(1 if fails else 0)
