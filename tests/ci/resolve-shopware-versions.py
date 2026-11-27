"""Shopware versions the CI workflow tests against (.github/workflows/tests.yml, job `versions`).

    python3 -I tests/ci/resolve-shopware-versions.py [--url <packagist p2 url>] [--github-output <file>]

Reads shopware/core's release list from Packagist and picks the newest stable
v6.7.* tag. The minimum stays pinned (MINIMUM, the lowest version composer.json
allows) and must exist in the list. The box baselines
(tests/Integration/Regression/BoxBaselineTest.php) are required on the leg whose
major.minor.patch equals the one recorded in the fixtures' headers; when no
resolved leg matches, the pinned BASELINE_LEG is added (it must match the
fixtures, so re-recording them forces updating it here).

Fails without fallback (exit 1) when the request fails, the answer can't be
read, no stable 6.7 release is found, the minimum is missing or the fixtures
don't agree. Prints KEY=value lines (and appends them to --github-output):

    lowest            v6.7.14.0
    newest            the newest stable v6.7.* tag
    baseline_release  major.minor.patch recorded in the box baseline fixtures
    static            JSON matrix include list for the PHPStan/unit job
    integration       JSON matrix include list (+ trunk, allowed to fail)
    opensearch        JSON matrix include list (the two resolved versions)

Standard library only.
"""

import argparse
import glob
import json
import os
import re
import sys
import urllib.request

PACKAGIST_URL = "https://repo.packagist.org/p2/shopware/core.json"
MINIMUM = "v6.7.14.0"
BASELINE_LEG = "v6.7.16.2"
LINE = (6, 7)
FIXTURES = os.path.join(
    os.path.dirname(os.path.abspath(__file__)),
    "..", "Integration", "Regression", "fixtures", "box-baseline", "*.html",
)
STABLE = re.compile(r"^(\d+)\.(\d+)\.(\d+)\.(\d+)$")
FIXTURE_VERSION = re.compile(r"\bshopware=(\d+\.\d+\.\d+)\b")


class ResolveError(Exception):
    pass


def release(tag):
    """major.minor.patch of a tag like v6.7.16.2."""
    return ".".join(tag.lstrip("v").split(".")[:3])


def fetch_versions(url):
    try:
        with urllib.request.urlopen(url, timeout=30) as response:
            data = json.load(response)
    except Exception as error:  # any network or JSON error: no fallback
        raise ResolveError("could not read {}: {}".format(url, error))
    try:
        entries = data["packages"]["shopware/core"]
    except (KeyError, TypeError):
        raise ResolveError("no shopware/core packages in {}".format(url))
    if not isinstance(entries, list):
        raise ResolveError("unexpected format in {}".format(url))
    versions = {}
    for entry in entries:
        if not isinstance(entry, dict):
            continue
        tag = entry.get("version")
        normalized = entry.get("version_normalized")
        if not isinstance(tag, str) or not isinstance(normalized, str):
            continue
        match = STABLE.match(normalized)
        if match is None:
            continue  # dev, RC, beta
        numbers = tuple(int(part) for part in match.groups())
        if numbers[:2] == LINE:
            versions[tag] = numbers
    return versions


def fixture_release(pattern):
    files = sorted(glob.glob(pattern))
    if not files:
        raise ResolveError("no box baseline fixtures found ({})".format(pattern))
    found = set()
    for path in files:
        with open(path, encoding="utf-8") as handle:
            header = handle.readline()
        match = FIXTURE_VERSION.search(header)
        if match is None:
            raise ResolveError("no shopware= fingerprint in the first line of {}".format(path))
        found.add(match.group(1))
    if len(found) != 1:
        raise ResolveError("box baseline fixtures disagree on the Shopware version: {}".format(", ".join(sorted(found))))
    return found.pop()


def resolve(url, fixtures):
    versions = fetch_versions(url)
    if not versions:
        raise ResolveError("no stable Shopware {}.{} release found in {}".format(LINE[0], LINE[1], url))
    if MINIMUM not in versions:
        raise ResolveError("the minimum {} is not in {}".format(MINIMUM, url))
    newest = max(versions, key=lambda tag: versions[tag])
    baseline = fixture_release(fixtures)
    if release(BASELINE_LEG) != baseline:
        raise ResolveError(
            "the pinned baseline leg {} doesn't match the fixtures ({}); update BASELINE_LEG".format(BASELINE_LEG, baseline)
        )
    if BASELINE_LEG not in versions:
        raise ResolveError("the pinned baseline leg {} is not in {}".format(BASELINE_LEG, url))

    resolved = [MINIMUM] if newest == MINIMUM else [MINIMUM, newest]
    integration = [
        {"shopware": tag, "baselines": release(tag) == baseline, "trunk": False}
        for tag in resolved
    ]
    if not any(leg["baselines"] for leg in integration):
        integration.append({"shopware": BASELINE_LEG, "baselines": True, "trunk": False})
    integration.append({"shopware": "trunk", "baselines": False, "trunk": True})

    return {
        "lowest": MINIMUM,
        "newest": newest,
        "baseline_release": baseline,
        "static": json.dumps([
            {"php": "8.2", "dependencies": "lowest", "shopware": MINIMUM},
            {"php": "8.3", "dependencies": "highest", "shopware": newest},
            {"php": "8.4", "dependencies": "highest", "shopware": newest},
        ], separators=(",", ":")),
        "integration": json.dumps(integration, separators=(",", ":")),
        "opensearch": json.dumps([{"shopware": tag} for tag in resolved], separators=(",", ":")),
    }


def main():
    parser = argparse.ArgumentParser(description="Resolve the Shopware versions CI tests against.")
    parser.add_argument("--url", default=PACKAGIST_URL)
    parser.add_argument("--fixtures", default=FIXTURES, help="glob of the box baseline fixtures")
    parser.add_argument("--github-output", help="file to append the outputs to ($GITHUB_OUTPUT)")
    arguments = parser.parse_args()

    try:
        outputs = resolve(arguments.url, arguments.fixtures)
    except ResolveError as error:
        print("error: {}".format(error), file=sys.stderr)
        return 1

    lines = ["{}={}".format(key, value) for key, value in outputs.items()]
    print("\n".join(lines))
    if arguments.github_output:
        with open(arguments.github_output, "a", encoding="utf-8") as handle:
            handle.write("\n".join(lines) + "\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
