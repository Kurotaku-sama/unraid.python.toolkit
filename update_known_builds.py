#!/usr/bin/env python3
"""
Update Known Builds

Refreshes source/default_known_builds.json, the list of every Python build the
plugin ships with. Run it before a release on any computer with internet.

The builds come from three places, merged into one list of file name => SHA256:
    1. the list already in the repository, so nothing it holds is ever lost
    2. the build list of uv (download-metadata.json), which names every build
       python-build-standalone ever made
    3. the SHA256SUMS of the newest python-build-standalone release, in case uv
       has not caught up with it yet

Then the same rules as prune_known_builds() in
source/php/helper_python_versions.php apply. Of a version built several times
only its newest build stays. A pre-release goes once its minor version has a
final release. At the end every added and removed build is listed, so a release
note can name them.
"""

import sys
sys.dont_write_bytecode = True
import json
import re
import urllib.parse
import urllib.request
from pathlib import Path

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Config
# ────────────────────────────────────────────────────────────────────────────────────────────────────

# The list in the repository and the sources of new builds
known_builds_path = Path(__file__).resolve().parent / "source" / "default_known_builds.json"
uv_metadata_url = "https://raw.githubusercontent.com/astral-sh/uv/main/crates/uv-python-managed/download-metadata.json"
release_info_url = "https://raw.githubusercontent.com/astral-sh/python-build-standalone/latest-release/latest-release.json"
download_base_url = "https://github.com/astral-sh/python-build-standalone/releases/download/"

# The variant the plugin uses, the same pattern as parse_runtime_file_name() in helper_python_versions.php.
# Group 1 is the version, group 2 the minor version, group 3 the patch level.
# Group 4 is an optional pre-release tag, group 5 the build date
build_pattern = re.compile(
    r"^cpython-((3\.[0-9]{1,2})\.([0-9]{1,3})((?:a|b|rc)[0-9]{1,2})?)\+([0-9]{8})"
    r"-x86_64-unknown-linux-gnu-install_only_stripped\.tar\.gz$"
)
sha256_pattern = re.compile(r"^[a-f0-9]{64}$")

prerelease_ranks = {"a": 0, "b": 1, "rc": 2}  # Order of the pre-release tags, a final release comes after all of them

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Fetching
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def read_repository_builds():
    """Returns the builds already in the repository, none when the file does not exist yet."""
    if not known_builds_path.is_file():
        return {}

    return json.loads(known_builds_path.read_text(encoding="utf-8"))

def fetch_json(url):
    """Downloads and parses a JSON file."""
    with urllib.request.urlopen(url, timeout=120) as response:
        return json.load(response)

def fetch_uv_builds():
    """Returns every build of the plugin's variant from the build list of uv."""
    builds = {}

    for build in fetch_json(uv_metadata_url).values():
        url = build.get("url") or ""
        sha256 = build.get("sha256") or ""

        # Only links into the releases of python-build-standalone count
        if not url.startswith(download_base_url) or not sha256_pattern.match(sha256):
            continue

        # The file name is the last part of the link
        file_name = urllib.parse.unquote(url.rsplit("/", 1)[-1])

        if build_pattern.match(file_name):
            builds[file_name] = sha256

    return builds

def fetch_release_builds():
    """Returns every build of the plugin's variant from the SHA256SUMS of the newest release."""
    tag = fetch_json(release_info_url)["tag"]
    builds = {}

    with urllib.request.urlopen(f"{download_base_url}{tag}/SHA256SUMS", timeout=120) as response:
        # Every line is "<sha256>  <file name>"
        for line in response.read().decode("utf-8").splitlines():
            parts = line.split()

            if len(parts) == 2 and sha256_pattern.match(parts[0]) and build_pattern.match(parts[1]):
                builds[parts[1]] = parts[0]

    return builds

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Pruning
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def get_sort_key(file_name):
    """Returns the key that sorts builds by minor version, patch level, pre-release and build date."""
    match = build_pattern.match(file_name)
    prerelease = match.group(4) or ""

    # A final release ranks above every pre-release of its version, e.g. 3.16.0 after 3.16.0rc1
    if prerelease:
        tag = re.match(r"[a-z]+", prerelease).group()
        prerelease_key = (prerelease_ranks[tag], int(prerelease[len(tag):]))
    else:
        prerelease_key = (len(prerelease_ranks), 0)

    return (int(match.group(2).split(".")[1]), int(match.group(3)), prerelease_key, match.group(5))

def prune_builds(builds):
    """Keeps the newest build per version and drops pre-releases of minor versions with a final release."""
    newest_of_version = {}

    # The same version can come in several builds, the newest one wins
    for file_name in builds:
        version = build_pattern.match(file_name).group(1)
        previous = newest_of_version.get(version)

        if previous is None or get_sort_key(file_name) > get_sort_key(previous):
            newest_of_version[version] = file_name

    # Minor versions with a final release
    minors_with_final = set()

    for file_name in newest_of_version.values():
        match = build_pattern.match(file_name)

        if not match.group(4):
            minors_with_final.add(match.group(2))

    # Pre-releases of those minor versions are dropped
    kept = []

    for file_name in newest_of_version.values():
        match = build_pattern.match(file_name)

        if not match.group(4) or match.group(2) not in minors_with_final:
            kept.append(file_name)

    kept.sort(key=get_sort_key, reverse=True)

    return {file_name: builds[file_name] for file_name in kept}

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Main
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def main():
    previous_builds = read_repository_builds()
    builds = dict(previous_builds)

    builds.update(fetch_uv_builds())
    builds.update(fetch_release_builds())

    known_builds = prune_builds(builds)
    known_builds_path.write_text(json.dumps(known_builds, indent=4), encoding="utf-8")

    # What changed, so a release note can name the new builds
    for file_name in sorted(set(known_builds) - set(previous_builds), key=get_sort_key):
        print(f"Added   {file_name}")

    for file_name in sorted(set(previous_builds) - set(known_builds), key=get_sort_key):
        print(f"Removed {file_name}")

    print(f"{len(known_builds)} builds in {known_builds_path.name}.")

if __name__ == "__main__":
    main()