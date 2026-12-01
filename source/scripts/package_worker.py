"""
Package Worker

Runs inside the interpreter of one instance (always started with -I, so only the
instance's own site-packages are visible) and does everything that needs pip:
restoring packages from the wheel cache, applying changes of the package list,
updating and checking for updates. The PHP side passes the package list as a
requirements file and reads the outcome from a JSON result file, everything
printed here ends up in the log of the instance.

The wheel cache only ever holds the wheels of the packages on the list and their
dependencies in exactly the installed version. It is rebuilt in a sibling folder
and swapped in at the very end, so a failed download or a lost connection never
leaves a broken or half empty cache behind.

Written for Python 3.8 and newer, the oldest version an instance can use.
"""

import sys
sys.dont_write_bytecode = True
import argparse
import json
import os
import re
import shutil
import subprocess
import tempfile
import importlib.metadata as importlib_metadata
from pip._vendor.packaging.requirements import InvalidRequirement, Requirement
from pip._vendor.packaging.utils import InvalidWheelFilename, canonicalize_name, parse_wheel_filename
from pip._vendor.packaging.version import InvalidVersion, Version

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Config
# ────────────────────────────────────────────────────────────────────────────────────────────────────

# Packages every instance needs to manage itself, they are kept in the cache even when the list does not name them
base_requirements = ["pip", "setuptools"]

# Parts of the pip output that mean a package only exists as source code with compiled parts, Unraid has no compiler
compiler_error_markers = [
    "error: command 'gcc' failed",
    "error: command 'cc' failed",
    "error: command 'clang' failed",
    "No such file or directory: 'clang'",
    "No such file or directory: 'cmake'",
    "cmake: not found",
    "gcc: not found",
    "cc: not found",
    "unable to execute 'gcc'",
    "unable to execute 'cc'",
    "No such file or directory: 'gcc'",
    "No such file or directory: 'cc'",
    "could not find a C compiler",
    "can't find Rust compiler",
    "Cargo, the Rust package manager, is not installed",
    "C compiler cannot create executables",
    "error: Microsoft Visual C++",
    "Failed to build installable wheels",
    "Could not build wheels for",
    "Failed building wheel for",
    "metadata-generation-failed"
]

# Parts of the pip output that mean the package or the requested version does not exist for this Python version
not_found_markers = [
    "No matching distribution found",
    "Could not find a version that satisfies the requirement"
]

# Parts of the pip output that mean the package index could not be reached
network_error_markers = [
    "Failed to establish a new connection",
    "Temporary failure in name resolution",
    "Network is unreachable",
    "Read timed out",
    "Connection reset by peer",
    "ConnectTimeoutError",
    "SSLError"
]

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Actions
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def run_restore(arguments):
    """Installs every package of the list from the wheel cache, used at boot and after Python itself was replaced."""
    requirements = read_requirements(arguments.requirements)
    failures = []

    log(f"Installing {len(requirements)} {'package' if len(requirements) == 1 else 'packages'} from the local cache...")

    # The cache holds exactly one version of every package, --upgrade makes pip take it even where Python already
    # brought its own (pip itself), so the instance is the same after every boot
    install_from_folders(requirements, [arguments.cache], "only-if-needed", failures)

    return {
        "ok": not failures,
        "failures": failures,
        "installed": get_listed_versions(requirements),
        "dependencies": get_listed_dependencies(requirements),
        "cache": get_cache_info(arguments.cache)
    }

def run_apply(arguments, upgrade):
    """Brings the instance in line with the package list, optionally updating every package that is not pinned.

    Online, missing wheels are downloaded first. Offline, only what the cache already holds can be installed, new
    packages are reported as missing. Packages that were removed from the list are uninstalled and their wheels
    leave the cache. With --only-names (pip install in a terminal) only the named packages are resolved and installed,
    every other package of the list is left as it is, also one that failed before. With --upgrade-names (pip install
    --upgrade in a terminal, the update of single packages) the named packages are updated as well, together with the
    dependencies they need newer.
    """
    requirements = read_requirements(arguments.requirements)
    only_names = {canonicalize_name(name) for name in (arguments.only_names or "").split(",") if name.strip()}
    upgrade_names = {canonicalize_name(name) for name in (arguments.upgrade_names or "").split(",") if name.strip()}
    named = only_names | upgrade_names

    # The requirements pip resolves and installs, all of them or only the named ones
    if named:
        targeted = [requirement for requirement in requirements if get_requirement_name(requirement) in named]
    else:
        targeted = requirements

    # How far pip updates: named updates only as far as needed, an upgrade of the list eagerly, otherwise not at all
    if upgrade_names:
        upgrade_strategy = "only-if-needed"
    elif upgrade:
        upgrade_strategy = "eager"
    else:
        upgrade_strategy = None

    cache_dir = arguments.cache
    staging_dir = tempfile.mkdtemp(prefix="python_toolkit_staging_")
    failures = []
    missing_wheels = []

    os.makedirs(cache_dir, exist_ok=True)

    # Packages that had a wheel in the cache before are the ones this plugin manages, only those are ever removed,
    # packages installed by hand with pip are left alone
    previously_managed = {name for name, _ in list_cache_wheels(cache_dir)}

    try:
        usable = targeted

        if arguments.online:
            log("Resolving the package list...")
            usable, items = resolve_with_isolation(targeted, cache_dir, upgrade_strategy, failures)

            # Distributions found in the cache need no download, every other one is fetched in its exact version
            cache_prefix = f"file://{os.path.realpath(cache_dir)}"
            pins = [f"{item['name']}=={item['version']}" for item in items if not item["url"].startswith(cache_prefix)]
            # Distributions pip only found as source archive, a failed fetch of one of them means it had to be built
            source_only = {item["name"] for item in items if item["url"] and not item["url"].endswith(".whl")}
            fetch_wheels(pins, staging_dir, cache_dir, failures, source_only)

        install_failures = []
        installed_requirements = install_from_folders(usable, [cache_dir, staging_dir], upgrade_strategy, install_failures if arguments.online else failures)

        # Online, a requirement that failed to install after its wheels were fetched is reported once. When the
        # cause is a dependency that could not be fetched, the requirement takes over its reason and names it
        if arguments.online:
            failed_names = {failure["name"] for failure in failures}
            fetch_failures = {failure["name"]: failure for failure in failures if failure["name"]}

            for requirement in usable:
                name = get_requirement_name(requirement)

                if requirement in installed_requirements or name in failed_names:
                    continue

                install_failure = next((failure for failure in install_failures if failure["name"] == name), None)
                dependency = find_failed_dependency(install_failure["detail"] if install_failure else "", fetch_failures)

                # pip stops at the first missing dependency, the resolved items name every other one that failed as well.
                # The one pip named comes first, its reason is the one the package takes over
                if dependency:
                    others = [failure["name"] for failure in find_failed_dependencies(name, items, fetch_failures) if failure["name"] != dependency["name"]]
                    dependency_names = ", ".join([dependency["name"], *others])
                    failures.append({"name": name, "requirement": requirement, "reason": dependency["reason"], "detail": dependency["detail"], "dependency": dependency_names})
                else:
                    failures.append({"name": name, "requirement": requirement, "reason": "error", "detail": "The package could not be installed, see the log."})

        # Every package of the list that is installed belongs to the cache, not only the ones this run touched. A package
        # that failed in this run stays installed in its previous version and keeps its wheel
        closure = compute_closure(requirements)

        # Installed distributions without a wheel yet (e.g. the pip that came with Python) are fetched for the cache
        available = list_cache_wheels(cache_dir, staging_dir)
        without_wheel = [f"{name}=={normalize_version(version)}" for name, version in closure.items() if (name, normalize_version(version)) not in available]

        if arguments.online and without_wheel:
            fetch_wheels(without_wheel, staging_dir, cache_dir, [])

        # Only packages this plugin installed are removed, the base packages always stay
        removable = previously_managed - set(closure) - set(base_requirements)
        uninstall_distributions(removable & set(get_installed_distributions()))

        missing_wheels = rebuild_cache(cache_dir, closure, [cache_dir, staging_dir])

        if missing_wheels:
            log(f"No wheel for {', '.join(missing_wheels)}, these packages will be missing after a reboot without internet.")
    except ConnectionError as error:
        failures.append({"name": "", "requirement": "", "reason": "network", "detail": str(error)})
    finally:
        shutil.rmtree(staging_dir, ignore_errors=True)

    return {
        "ok": not failures and not missing_wheels,
        "failures": failures,
        "missing_wheels": missing_wheels,
        "installed": get_listed_versions(requirements),
        "dependencies": get_listed_dependencies(requirements),
        "cache": get_cache_info(cache_dir)
    }

def run_check(arguments):
    """Looks for newer versions of the installed packages of the list and their dependencies without changing anything.

    A package of the list that is not installed (it failed, e.g. without a wheel for this Python version, or it was
    added offline) is no update, the list already shows it as missing. pip could still resolve it from the metadata
    of a source archive and the check would offer it again after every run, although it can never be installed.
    """
    requirements = read_requirements(arguments.requirements)
    failures = []
    installed = get_installed_distributions()
    listed_names = {get_requirement_name(requirement) for requirement in requirements}
    installed_requirements = [requirement for requirement in requirements if get_requirement_name(requirement) in installed]

    log("Checking for package updates...")

    try:
        # Nothing installed yet means nothing to update, pip is not asked at all
        _, items = resolve_with_isolation(installed_requirements, arguments.cache, "eager", failures) if installed_requirements else ([], [])
    except ConnectionError as error:
        return {"ok": False, "failures": [{"name": "", "requirement": "", "reason": "network", "detail": str(error)}], "updates": []}

    updates = []

    for item in items:
        distribution = installed.get(item["name"])
        installed_version = normalize_version(distribution.version) if distribution else ""

        if installed_version == item["version"]:
            continue

        updates.append({"name": item["name"], "installed": installed_version, "latest": item["version"], "listed": item["name"] in listed_names})

    updates.sort(key=lambda update: (not update["listed"], update["name"]))
    log(f"{len(updates)} {'update' if len(updates) == 1 else 'updates'} found.")

    # The installed versions and dependencies are read again as well, so a check also refreshes what the list shows
    return {
        "ok": not failures,
        "failures": failures,
        "updates": updates,
        "installed": get_listed_versions(requirements),
        "dependencies": get_listed_dependencies(requirements)
    }

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Requirements
# ────────────────────────────────────────────────────────────────────────────────────────────────────

# Lines of the requirements file pip cannot parse (e.g. requests==abc), main() reports each as a failure
invalid_requirements = []

def read_requirements(path):
    """Reads the requirements file written by the PHP side, one requirement per line, base packages added.

    A line pip cannot parse is left out and remembered in invalid_requirements, the other packages still run.
    """
    requirements = []

    with open(path, encoding="utf-8") as handle:
        for line in handle:
            line = line.strip()

            if not line or line.startswith("#"):
                continue

            try:
                Requirement(line)
                requirements.append(line)
            except InvalidRequirement:
                if line not in invalid_requirements:
                    invalid_requirements.append(line)

    listed_names = {canonicalize_name(Requirement(line).name) for line in requirements}

    # The base packages are only added when the list does not hold them already, e.g. with a pinned pip version
    return requirements + [name for name in base_requirements if name not in listed_names]

def get_requirement_name(requirement):
    """Returns the normalized package name of a requirement string."""
    return canonicalize_name(Requirement(requirement).name)

def write_requirements_file(requirements):
    """Writes requirements into a temporary file for pip and returns its path, the caller removes it."""
    handle, path = tempfile.mkstemp(prefix="python_toolkit_", suffix=".txt")

    with os.fdopen(handle, "w", encoding="utf-8") as requirements_file:
        requirements_file.write("\n".join(requirements))

    return path

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Resolving
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def resolve_with_isolation(requirements, cache_dir, upgrade_strategy, failures):
    """Resolves the requirements, a requirement that breaks the resolution is found, recorded and left out.

    Returns (usable requirements, items). One package without a release for this Python version must never stop
    every other package from being installed or updated.
    """
    success, items, output = resolve(requirements, cache_dir, upgrade_strategy)

    if success:
        return requirements, items

    if classify_failure(output) == "network":
        raise ConnectionError(get_last_error_line(output))

    log("Resolving all packages together failed, checking them one by one...")
    usable = []

    for requirement in requirements:
        single_success, _, single_output = resolve([requirement], cache_dir, upgrade_strategy)

        if single_success:
            usable.append(requirement)
            continue

        failures.append({
            "name": get_requirement_name(requirement),
            "requirement": requirement,
            "reason": classify_failure(single_output),
            "detail": get_last_error_line(single_output)
        })

    if not usable:
        return [], []

    success, items, output = resolve(usable, cache_dir, upgrade_strategy)

    # The usable packages work alone but not together, their versions conflict with each other
    if not success:
        for requirement in usable:
            failures.append({
                "name": get_requirement_name(requirement),
                "requirement": requirement,
                "reason": "conflict",
                "detail": get_last_error_line(output)
            })

        return [], []

    return usable, items

def resolve(requirements, cache_dir, upgrade_strategy):
    """Asks pip which distributions it would install for the requirements, without installing anything.

    Returns (success, items, output), items is a list of {name, version, url, requires} (requires as Requires-Dist lines). Without an upgrade strategy, packages
    that are installed and still fit are kept, so only new or changed distributions are listed. "eager" updates every
    dependency as well, "only-if-needed" only the requirements themselves.
    """
    report_handle, report_path = tempfile.mkstemp(prefix="python_toolkit_report_", suffix=".json")
    os.close(report_handle)
    requirements_path = write_requirements_file(requirements)

    arguments = ["install", "--dry-run", "--quiet", "--report", report_path, "--find-links", cache_dir, "-r", requirements_path]

    if upgrade_strategy:
        arguments += ["--upgrade", "--upgrade-strategy", upgrade_strategy]

    try:
        success, output = run_pip(arguments, quiet=True)

        if not success:
            return False, [], output

        with open(report_path, encoding="utf-8") as report_file:
            report = json.load(report_file)

        items = [
            {
                "name": canonicalize_name(item["metadata"]["name"]),
                "version": normalize_version(item["metadata"]["version"]),
                "url": (item.get("download_info") or {}).get("url", ""),
                "requires": item["metadata"].get("requires_dist") or []
            }
            for item in report.get("install", [])
        ]

        return True, items, output
    finally:
        os.remove(requirements_path)
        os.remove(report_path)

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Downloading and installing
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def fetch_wheels(pins, staging_dir, cache_dir, failures, source_only=frozenset()):
    """Downloads (or builds, for pure Python source packages) the wheels of exact versions into the staging folder.

    All pins are tried in one pip call first, when that fails every pin is tried alone so the failing ones can be
    named. A failed pin in source_only had no wheel for this Python version and could not be built, that counts as
    "no_wheel" even when the build error is not one of the known compiler messages. Returns the names that could not
    be fetched.
    """
    if not pins:
        return set()

    log(f"Downloading {len(pins)} package {'file' if len(pins) == 1 else 'files'}...")
    base_arguments = ["wheel", "--no-deps", "--wheel-dir", staging_dir, "--find-links", cache_dir]
    success, _ = run_pip([*base_arguments, *pins])

    if success:
        return set()

    failed_names = set()

    for pin in pins:
        single_success, single_output = run_pip([*base_arguments, pin])

        if single_success:
            continue

        name = get_requirement_name(pin)
        reason = classify_failure(single_output)
        failed_names.add(name)

        if reason == "error" and name in source_only:
            reason = "no_wheel"

        failures.append({"name": name, "requirement": pin, "reason": reason, "detail": get_last_error_line(single_output)})

    return failed_names

def install_from_folders(requirements, folders, upgrade_strategy, failures):
    """Installs the requirements without any network access from the given wheel folders.

    All requirements are installed in one pip call, when that fails every requirement is installed alone so one
    missing wheel does not stop the others. Returns the requirements that could be installed.
    """
    if not requirements:
        return []

    base_arguments = ["install", "--no-index"]

    for folder in folders:
        base_arguments += ["--find-links", folder]

    if upgrade_strategy:
        base_arguments += ["--upgrade", "--upgrade-strategy", upgrade_strategy]

    requirements_path = write_requirements_file(requirements)

    try:
        success, _ = run_pip([*base_arguments, "-r", requirements_path])
    finally:
        os.remove(requirements_path)

    if success:
        return list(requirements)

    log("Installing all packages together failed, installing them one by one...")
    installed = []

    for requirement in requirements:
        single_success, single_output = run_pip([*base_arguments, requirement])

        if single_success:
            installed.append(requirement)
            continue

        reason = classify_failure(single_output)
        failures.append({
            "name": get_requirement_name(requirement),
            "requirement": requirement,
            "reason": "missing_wheel" if reason == "not_found" else reason,
            "detail": get_last_error_line(single_output)
        })

    return installed

def uninstall_distributions(names):
    """Removes installed distributions that are no longer needed by any package of the list."""
    if not names:
        return

    log(f"Removing {len(names)} {'package' if len(names) == 1 else 'packages'} that {'is' if len(names) == 1 else 'are'} no longer needed: {', '.join(sorted(names))}")
    run_pip(["uninstall", "--yes", *sorted(names)])

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Failures
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def find_failed_dependency(install_detail, fetch_failures):
    """Returns the fetch failure of the dependency an offline install missed, or None.

    pip names the missing distribution as "No matching distribution found for pyppmd>=1.3.1 (from py7zr)", only the
    leading project name is taken and looked up among the distributions that could not be fetched in this run.
    """
    match = re.search(r"No matching distribution found for ([A-Za-z0-9][A-Za-z0-9._-]*)", install_detail)

    if not match:
        return None

    return fetch_failures.get(canonicalize_name(match.group(1)))

def find_failed_dependencies(name, items, fetch_failures):
    """Returns the fetch failures of every dependency of a package among the resolved items, directly or through others.

    Dependencies of optional extras are left out, the package needs them only when such an extra is asked for.
    """
    requires_by_name = {item["name"]: item["requires"] for item in items}
    visited = {name}
    queue = [name]
    found = []

    while queue:
        for requirement_text in requires_by_name.get(queue.pop(), []):
            try:
                requirement = Requirement(requirement_text)
            except InvalidRequirement:
                continue

            if requirement.marker and not requirement.marker.evaluate({"extra": ""}):
                continue

            dependency = canonicalize_name(requirement.name)

            if dependency in visited:
                continue

            visited.add(dependency)
            queue.append(dependency)

            if dependency in fetch_failures:
                found.append(fetch_failures[dependency])

    return sorted(found, key=lambda failure: failure["name"])

def classify_failure(output):
    """Turns the pip output of a failed call into a short reason the GUI can explain."""
    if any(marker in output for marker in compiler_error_markers):
        return "no_wheel"

    if any(marker in output for marker in network_error_markers):
        return "network"

    if any(marker in output for marker in not_found_markers):
        return "not_found"

    return "error"

def get_last_error_line(output):
    """Returns the last line of the pip output that looks like an error, as short detail for the GUI."""
    lines = [line.strip() for line in output.splitlines() if line.strip()]
    error_lines = [line for line in lines if line.startswith("ERROR") or "error" in line.lower()]

    if error_lines:
        return error_lines[-1][:300]

    return lines[-1][:300] if lines else ""

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Installed packages
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def compute_closure(requirements):
    """Returns every installed distribution the requirements need, the packages themselves and all their dependencies.

    The result maps the normalized name to the installed version. Requirements whose package is not installed are
    skipped, they show up as failures of the install step instead.
    """
    installed = get_installed_distributions()
    closure = {}
    visited = set()
    queue = []

    for requirement_text in requirements:
        requirement = Requirement(requirement_text)
        queue.append((requirement, {""}))

    while queue:
        requirement, parent_extras = queue.pop()

        if not evaluate_marker(requirement, parent_extras):
            continue

        name = canonicalize_name(requirement.name)
        distribution = installed.get(name)

        if distribution is None:
            continue

        # The same package may be needed with different extras, each combination is followed once
        extras = frozenset({""} | set(requirement.extras))
        visit_key = (name, extras)

        if visit_key in visited:
            continue

        visited.add(visit_key)
        closure[name] = distribution.version

        for dependency_text in distribution.requires or []:
            try:
                dependency = Requirement(dependency_text)
            except InvalidRequirement:
                continue

            queue.append((dependency, set(extras)))

    return closure

def get_installed_distributions():
    """Returns every installed distribution as {normalized name: distribution}, the first one found wins."""
    distributions = {}

    for distribution in importlib_metadata.distributions():
        name = distribution.metadata["Name"]

        if name:
            distributions.setdefault(canonicalize_name(name), distribution)

    return distributions

def evaluate_marker(requirement, extras):
    """Tells whether a requirement applies on this system for any of the requested extras of its parent."""
    if requirement.marker is None:
        return True

    # A dependency that only belongs to an extra has a marker like extra == "socks", the empty extra covers the rest
    return any(requirement.marker.evaluate({"extra": extra}) for extra in (extras or {""}))

def normalize_version(version_text):
    """Brings a version into its normalized form, so 1.0 and 1.0.0 compare equal, the raw text when it is invalid."""
    try:
        return str(Version(version_text))
    except InvalidVersion:
        return version_text

def get_listed_versions(requirements):
    """Returns the installed version of every package on the list, an empty text for packages that are not installed."""
    installed = get_installed_distributions()
    versions = {}

    for requirement in requirements:
        name = get_requirement_name(requirement)
        distribution = installed.get(name)
        versions[name] = distribution.version if distribution else ""

    return versions

def get_listed_dependencies(requirements):
    """Returns for every package on the list the installed packages it pulls in, directly or through others, as
    {name: {dependency name: version}}. The page shows them below the package."""
    dependencies = {}

    for requirement in requirements:
        name = get_requirement_name(requirement)
        # The closure of a single requirement holds the package itself, only what it needs remains
        dependencies[name] = {dependency: version for dependency, version in sorted(compute_closure([requirement]).items()) if dependency != name}

    return dependencies

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Wheel cache
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def list_cache_wheels(*folders):
    """Lists every wheel of the given folders as {(name, version): [paths]}, files that are no wheel are skipped."""
    wheels = {}

    for folder in folders:
        if not folder or not os.path.isdir(folder):
            continue

        for file_name in sorted(os.listdir(folder)):
            if not file_name.endswith(".whl"):
                continue

            try:
                name, version, _, _ = parse_wheel_filename(file_name)
            except (InvalidWheelFilename, InvalidVersion):
                continue

            wheels.setdefault((canonicalize_name(name), str(version)), []).append(os.path.join(folder, file_name))

    return wheels

def rebuild_cache(cache_dir, closure, source_folders):
    """Builds the new wheel cache from the closure and swaps it in, returns the names whose wheel is missing.

    The new cache is filled in a sibling folder, only when it is complete the old one is replaced. Wheels of
    versions or packages no longer needed are not copied, that is how the cache cleans itself up.
    """
    available = list_cache_wheels(*source_folders)
    new_dir = f"{cache_dir}.new"
    old_dir = f"{cache_dir}.old"
    missing = []

    shutil.rmtree(new_dir, ignore_errors=True)
    os.makedirs(new_dir)

    for name, version in sorted(closure.items()):
        paths = available.get((name, normalize_version(version)))

        if not paths:
            missing.append(name)
            continue

        for path in paths:
            shutil.copy2(path, os.path.join(new_dir, os.path.basename(path)))

    # The swap is two renames, the old cache stays complete until the new one is in place
    shutil.rmtree(old_dir, ignore_errors=True)

    if os.path.isdir(cache_dir):
        os.rename(cache_dir, old_dir)

    os.rename(new_dir, cache_dir)
    shutil.rmtree(old_dir, ignore_errors=True)

    return missing

def get_cache_info(cache_dir):
    """Counts the wheels of the cache and their total size."""
    files = [os.path.join(cache_dir, name) for name in os.listdir(cache_dir) if name.endswith(".whl")] if os.path.isdir(cache_dir) else []
    return {"files": len(files), "size": sum(os.path.getsize(path) for path in files)}

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# pip
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def run_pip(arguments, quiet=False):
    """Runs pip of this interpreter with the given arguments and returns (success, combined output).

    The output is printed as well, so the log shows what pip did, unless quiet is set for calls whose output only
    matters when they fail.
    """
    command = [sys.executable, "-m", "pip", *arguments]
    completed = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, universal_newlines=True)
    output = completed.stdout or ""

    if output.strip() and (not quiet or completed.returncode != 0):
        print(output.rstrip(), flush=True)

    return completed.returncode == 0, output

def log(text):
    """Prints a line of progress for the log of the instance right away."""
    print(f"[worker] {text}", flush=True)

# ────────────────────────────────────────────────────────────────────────────────────────────────────
# Main
# ────────────────────────────────────────────────────────────────────────────────────────────────────

def main():
    """Reads the arguments of the PHP side, runs the action and always writes a JSON result file."""
    parser = argparse.ArgumentParser(description="Package worker of Python Toolkit")
    parser.add_argument("action", choices=["restore", "apply", "upgrade", "check"])
    parser.add_argument("--requirements", required=True, help="File with one requirement per line")
    parser.add_argument("--cache", required=True, help="Wheel cache folder of the instance")
    parser.add_argument("--result", required=True, help="File the JSON result is written to")
    parser.add_argument("--online", action="store_true", help="The package index is reachable")
    parser.add_argument("--only-names", default="", help="Comma separated packages to install, every other package is left as it is")
    parser.add_argument("--upgrade-names", default="", help="Comma separated packages to update, every other package is kept")
    arguments = parser.parse_args()

    actions = {
        "restore": run_restore,
        "apply": lambda parsed: run_apply(parsed, False),
        "upgrade": lambda parsed: run_apply(parsed, True),
        "check": run_check
    }

    try:
        result = actions[arguments.action](arguments)
    except Exception as error:
        # Any unexpected error still produces a result, the PHP side never has to guess what happened
        log(f"Unexpected error: {error}")
        result = {"ok": False, "failures": [{"name": "", "requirement": "", "reason": "error", "detail": str(error)}]}

    # Every unparsable line is a failure of its package, the name is what comes before the version rule
    for line in invalid_requirements:
        name = re.split(r"[=<>!~\[ ;]", line, maxsplit=1)[0]
        detail = f"\"{line}\" is not a valid requirement, check the fixed version of the package."
        result.setdefault("failures", []).append({"name": name, "requirement": line, "reason": "error", "detail": detail})
        result["ok"] = False

    with open(arguments.result, "w", encoding="utf-8") as result_file:
        json.dump(result, result_file)

    return 0 if result.get("ok") else 1

if __name__ == "__main__":
    sys.exit(main())