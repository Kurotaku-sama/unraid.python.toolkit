<?
// Python versions (runtimes): the ready built Python archives of the python-build-standalone project.
// They need no compiler and run on every x86_64 Linux, Unraid included.
// Each archive is downloaded once into runtimes/ on the boot drive.
// It is extracted into RAM for every instance that uses it, so a boot needs no internet

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';

// Where the tag of the newest release is published and where the files of every release are downloaded from
const runtime_release_info_url = 'https://raw.githubusercontent.com/astral-sh/python-build-standalone'
    . '/latest-release/latest-release.json';
const runtime_download_base_url = 'https://github.com/astral-sh/python-build-standalone/releases/download';

// The variant of the builds this plugin uses: the plain x86_64 build that runs on every CPU, without debug symbols
const runtime_file_suffix = 'x86_64-unknown-linux-gnu-install_only_stripped.tar.gz';

// The newest release only holds the newest build of every supported version.
// A version at its end of life and every older build disappear from it.
// So the plugin keeps every build it ever saw as file name => SHA256 on the boot drive (known_builds_file)
// and adds the builds of the newest release at every online check.
// The list shipped with the plugin holds every build that existed when it was made.
// It fills the file on the first check and on a server that is never online.
// A build stays usable for good, the releases of python-build-standalone are never removed
const shipped_known_builds_file = emhttp_dir . '/default_known_builds.json';

// The list of available versions is kept for a week, new builds only appear a few times a month.
// Refresh List on the page and every update check fetch it right away.
// It lives in RAM, so a reboot fetches it again as well
const runtime_list_cache_file = temp_dir . '/available_runtimes.json';
const runtime_list_cache_seconds = 604800;

// ========================
// File names
// ========================

// Builds the entry of an available runtime from its file name and checksum.
// The release a build belongs to is named after its build date, so the download link follows from the file name
function build_runtime_entry($file_name, $sha256) {
    $entry = parse_runtime_file_name($file_name);

    if ($entry === null)
        return null;

    $entry['sha256'] = $sha256;
    $base_url = runtime_download_base_url;
    $encoded_name = rawurlencode($file_name);
    $entry['url'] = "{$base_url}/{$entry['build']}/{$encoded_name}";
    $entry['end_of_life'] = is_minor_end_of_life($entry['minor']);

    return $entry;
}

// Splits the file name of a runtime archive into its parts, null for anything that is not one.
// Example: cpython-3.14.10+20261026-... gives version 3.14.10, minor 3.14, build 20261026
function parse_runtime_file_name($file_name) {
    // Group 1 is the whole version, group 2 the minor version, group 3 the patch level,
    // group 4 an optional pre-release tag (a1, b2, rc1), group 5 the build date
    $version_pattern = '((3\.[0-9]{1,2})\.([0-9]{1,3})((?:a|b|rc)[0-9]{1,2})?)';
    $build_pattern = '([0-9]{8})';
    $suffix = preg_quote(runtime_file_suffix, '/');
    $pattern = "/^cpython-{$version_pattern}\\+{$build_pattern}-{$suffix}$/D";

    if (!is_string($file_name) || preg_match($pattern, $file_name, $matches) !== 1)
        return null;

    return [
        'file' => $file_name,
        'version' => $matches[1],
        'minor' => $matches[2],
        'prerelease' => $matches[4] !== '',
        'build' => $matches[5]
    ];
}

// Tells whether a Python version reached its end of life.
// A version is supported for five years after its release in October.
// 3.8 came in 2019 and ended in October 2024, every later version one year after the one before
function is_minor_end_of_life($minor) {
    $minor_number = (int)explode('.', $minor)[1];
    $end_of_life = mktime(0, 0, 0, 10, 31, 2016 + $minor_number);

    return time() > $end_of_life;
}

// ========================
// Versions that can be downloaded
// ========================

// Returns every Python version that can be downloaded, newest first.
// There is one entry per minor version, the newest known build of each.
// The list of the last week is used unless $force is set.
// Otherwise the newest release is fetched and its builds are added to the known builds first.
// Returns null with $error when the newest release could not be fetched
function get_available_runtimes($force, &$error) {
    $error = '';
    $cache_file = runtime_list_cache_file;
    $is_cache_fresh = is_file($cache_file) && time() - filemtime($cache_file) < runtime_list_cache_seconds;

    if (!$force && $is_cache_fresh) {
        $cached = json_decode((string)file_get_contents($cache_file), true);

        if (is_array($cached))
            return $cached;
    }

    $release_info = json_decode((string)fetch_text(runtime_release_info_url), true);
    $tag = is_array($release_info) ? (string)($release_info['tag'] ?? '') : '';

    // A release tag of python-build-standalone is its date, e.g. 20261026, anything else means the request failed
    if (preg_match('/^[0-9]{8}$/D', $tag) !== 1) {
        $error = 'The list of Python versions could not be loaded. Is the server connected to the internet?';
        return null;
    }

    $base_url = runtime_download_base_url;
    $checksums = fetch_text("{$base_url}/{$tag}/SHA256SUMS");

    if ($checksums === null) {
        $error = 'The checksums of the Python versions could not be loaded, please try again later.';
        return null;
    }

    $release_builds = [];

    // Every line is "<sha256>  <file name>", only the builds of the variant this plugin uses are kept
    foreach (preg_split('/\r?\n/', $checksums) as $line) {
        $is_checksum_line = preg_match('/^([a-f0-9]{64})\s+(\S+)$/D', trim($line), $matches) === 1;

        if ($is_checksum_line && parse_runtime_file_name($matches[2]) !== null)
            $release_builds[$matches[2]] = $matches[1];
    }

    // The builds of the newest release are added to the known builds on the boot drive.
    // The file starts as a copy of the list shipped with the plugin and is only written when something changed.
    // It is changed under its lock, so two requests never drop the builds of each other
    $stored = open_locked_json(known_builds_file, $handle);

    if ($stored !== null) {
        $known = prune_known_builds(array_merge(read_shipped_known_builds(), $stored, $release_builds));

        if ($known !== $stored)
            write_locked_json($handle, known_builds_file, $known, false);
        else
            release_lock($handle);
    }

    $entries = split_known_builds($older);

    ensure_dir(temp_dir);
    write_file_atomic(runtime_list_cache_file, json_encode($entries));

    return $entries;
}

// Downloads a small text file and returns its content, null when it failed
function fetch_text($url) {
    $exit_code = run_process(['curl', '-sSfL', '--max-time', '30', $url], $output);
    return $exit_code === 0 ? $output : null;
}

// Reads the list of builds shipped with the plugin, file name => SHA256
function read_shipped_known_builds() {
    $shipped = json_decode((string)@file_get_contents(shipped_known_builds_file), true);
    return is_array($shipped) ? $shipped : [];
}

// Keeps the builds worth offering, newest version first.
// Of a version built several times only its newest build is kept.
// Pre-releases are only kept as long as their minor version has no final release.
// Anything that is no build of the variant this plugin uses or has no valid checksum is dropped
function prune_known_builds($builds) {
    $newest_of_version = [];
    $minors_with_final = [];

    foreach ($builds as $file_name => $sha256) {
        $entry = parse_runtime_file_name($file_name);

        if ($entry === null || preg_match('/^[a-f0-9]{64}$/D', (string)$sha256) !== 1)
            continue;

        $entry['sha256'] = $sha256;

        if (!$entry['prerelease'])
            $minors_with_final[$entry['minor']] = true;

        // The same version can come in several builds (a rebuild with fixes of the build itself).
        // The newest one wins
        $previous = $newest_of_version[$entry['version']] ?? null;

        if ($previous === null || $entry['build'] > $previous['build'])
            $newest_of_version[$entry['version']] = $entry;
    }

    // A pre-release (e.g. 3.16.0a2) is dropped as soon as its minor version has a final release (3.16.0)
    $kept = [];

    foreach ($newest_of_version as $entry)
        if (!$entry['prerelease'] || !isset($minors_with_final[$entry['minor']]))
            $kept[] = $entry;

    // version_compare() knows the pre-release tags, a, b and rc come before the final release
    usort($kept, fn($first, $second) => version_compare($second['version'], $first['version']));

    return array_column($kept, 'sha256', 'file');
}

// Splits the known builds into the newest build of every minor version (the main list, returned)
// and every other build ($older, for Show older builds), both newest first
function split_known_builds(&$older) {
    $newest = [];
    $older = [];

    // The known builds come newest first, so the first build of a minor version is its newest
    foreach (load_known_builds() as $file_name => $sha256) {
        $entry = build_runtime_entry($file_name, $sha256);

        if (isset($newest[$entry['minor']]))
            $older[] = $entry;
        else
            $newest[$entry['minor']] = $entry;
    }

    return array_values($newest);
}

// Returns every known build as file name => SHA256, newest version first.
// The builds on the boot drive are merged with the list shipped with the plugin.
// A plugin update may have extended that list while the server was offline
function load_known_builds() {
    return prune_known_builds(array_merge(read_shipped_known_builds(), load_json(known_builds_file)));
}

// Finds the entry of a file name in the known builds, null with $error when it is none of them.
// Needs no internet, only the download itself does
function find_available_runtime($file_name, &$error) {
    $error = '';
    $known = load_known_builds();

    if (isset($known[$file_name]))
        return build_runtime_entry($file_name, $known[$file_name]);

    $error = 'This Python version is not available for download.';
    return null;
}

// Finds a newer build of the same Python version (e.g. 3.14.10 for an instance on 3.14.2).
// Returns null when the instance is up to date. A stable instance is never offered a pre-release
function find_runtime_update($instance, &$error) {
    $error = '';

    if (parse_runtime_file_name($instance['runtime'] ?? '') === null)
        return null;

    $available = get_available_runtimes(true, $error);

    return $available === null ? null : find_newer_build($instance['runtime'], $available);
}

// Finds the newest build of the same Python version in a list of available runtimes
// that is newer than the given archive (e.g. 3.14.9 for 3.14.1), null when there is none.
// A rebuild of the same version counts as newer as well.
// python-build-standalone rebuilds a version with newer bundled libraries (e.g. OpenSSL).
// The entry gets a label for the messages, a rebuild names its build there.
// A stable build is never offered a pre-release
function find_newer_build($file_name, $available) {
    $current = parse_runtime_file_name($file_name);

    if ($current === null)
        return null;

    foreach ($available as $entry) {
        $is_same_minor = $entry['minor'] === $current['minor'];
        $is_unwanted_prerelease = $entry['prerelease'] && !$current['prerelease'];

        if (!$is_same_minor || $is_unwanted_prerelease)
            continue;

        // version_compare() knows the pre-release tags, a, b and rc come before the final release
        $comparison = version_compare($entry['version'], $current['version']);

        $is_rebuild = $comparison === 0 && $entry['build'] > $current['build'];

        if ($comparison > 0 || $is_rebuild) {
            $entry['label'] = $is_rebuild ? "{$entry['version']} (build {$entry['build']})" : $entry['version'];
            return $entry;
        }
    }

    return null;
}

// ========================
// Archives on the boot drive
// ========================

// Lists every downloaded runtime archive with its size and the instances that use it, newest version first
function list_downloaded_runtimes($instances) {
    $runtimes = [];

    foreach (list_directory_entries(runtimes_dir) as $file_name) {
        $entry = parse_runtime_file_name($file_name);

        if ($entry === null || !is_file(runtimes_dir . "/{$file_name}"))
            continue;

        $entry['size'] = filesize(runtimes_dir . "/{$file_name}");
        $entry['end_of_life'] = is_minor_end_of_life($entry['minor']);
        $entry['used_by'] = get_runtime_users($file_name, $instances);
        $runtimes[] = $entry;
    }

    // Newer builds are only looked up in the list the last fetch stored, this never goes online.
    // So the page shows them without waiting when the server is offline.
    // The list is filled by Refresh List, the dialogs and the update checks
    $available = [];

    if (is_file(runtime_list_cache_file))
        $available = json_decode((string)file_get_contents(runtime_list_cache_file), true);

    if (!is_array($available))
        $available = [];

    foreach ($runtimes as $index => $runtime) {
        $newer = find_newer_build($runtime['file'], $available);
        $runtimes[$index]['newer_build'] = null;

        if ($newer !== null)
            $runtimes[$index]['newer_build'] = [
                'version' => $newer['version'],
                'label' => $newer['label'],
                'file' => $newer['file'],
                'downloaded' => is_runtime_downloaded($newer['file'])
            ];
    }

    usort($runtimes, fn($first, $second) => version_compare($second['version'], $first['version']));
    return $runtimes;
}

// Returns the ids and names of every instance that uses a runtime archive
function get_runtime_users($file_name, $instances) {
    $users = [];

    foreach ($instances as $id => $instance)
        if (($instance['runtime'] ?? '') === $file_name)
            $users[] = ['id' => (string)$id, 'name' => (string)($instance['name'] ?? $id)];

    return $users;
}

// Tells whether a runtime archive is downloaded and complete
function is_runtime_downloaded($file_name) {
    $path = get_runtime_path($file_name);
    return $path !== null && is_file($path);
}

// Returns the path of a downloaded runtime archive, null when the name is no runtime archive
function get_runtime_path($file_name) {
    return parse_runtime_file_name($file_name) === null ? null : runtimes_dir . "/{$file_name}";
}

// Downloads the Python archive of an instance again when it is missing on the boot drive, returns the error or null
function ensure_runtime_downloaded($id, $instance) {
    if (is_runtime_downloaded($instance['runtime'] ?? ''))
        return null;

    $entry = find_available_runtime($instance['runtime'] ?? '', $error);

    if ($entry === null)
        return "{$error} The Python archive of this instance is missing and could not be downloaded again.";

    return download_runtime($entry, $id);
}

// Downloads a runtime archive into runtimes/. Returns the error message or null.
// Downloads are started by the Python Versions tab and by the jobs of instances
// (setting one up, restoring it, a Python update), which hold different locks.
// One download lock lets them run one after another.
// A job that waited finds the archive another one just downloaded and is done
function download_runtime($entry, $log_id) {
    ensure_plugin_dirs();
    $target_path = get_runtime_path($entry['file']);

    if ($target_path === null)
        return 'Invalid Python version.';

    if (is_file($target_path))
        return null;

    // Close on exec (e): curl must not inherit the lock file
    $download_lock = fopen(locks_dir . '/runtime_download.lock', 'ce');

    if ($download_lock)
        flock($download_lock, LOCK_EX);

    $error = download_runtime_locked($entry, $target_path, $log_id);

    if ($download_lock)
        release_lock($download_lock);

    return $error;
}

// The download itself, called by download_runtime() while it holds the download lock.
// The file is checked against its checksum and only then gets its final name.
// So a broken or half downloaded file can never be used. Returns the error message or null
function download_runtime_locked($entry, $target_path, $log_id) {
    if (is_file($target_path))
        return null;

    $part_path = "{$target_path}.part";
    @unlink($part_path);

    write_log($log_id, "Downloading Python {$entry['version']} ({$entry['file']})...", true);
    $curl_options = ['-sSfL', '--retry', '2', '--max-time', '1800', '-o', $part_path];
    $exit_code = run_process(array_merge(['curl'], $curl_options, [$entry['url']]), $output);

    if ($exit_code !== 0 || !is_file($part_path)) {
        @unlink($part_path);
        $detail = trim($output);
        write_log($log_id, "Download of Python {$entry['version']} failed: {$detail}", true);
        return "The download of Python {$entry['version']} failed. Is the server connected to the internet?";
    }

    if (hash_file('sha256', $part_path) !== $entry['sha256']) {
        @unlink($part_path);
        write_log($log_id, "The checksum of Python {$entry['version']} does not match, the file was deleted.", true);
        return "The downloaded file of Python {$entry['version']} is damaged (checksum mismatch), please try again.";
    }

    if (!rename($part_path, $target_path)) {
        @unlink($part_path);
        return 'The downloaded file could not be stored on the boot drive.';
    }

    $megabytes = number_format(filesize($target_path) / 1048576, 1);
    write_log($log_id, "Python {$entry['version']} downloaded ({$megabytes} MB).", true);

    return null;
}

// Deletes a downloaded runtime archive that no instance uses, returns the error message or null.
// The users are checked while instances.json stays locked until the file is gone.
// An instance created at the same moment in another tab either is seen as a user,
// or is saved afterwards and downloads the archive again when it is set up
function delete_runtime($file_name) {
    $path = get_runtime_path($file_name);

    if ($path === null || !is_file($path))
        return 'This Python version is not downloaded.';

    $instances = open_instances($handle, $error);

    if ($instances === null)
        return $error;

    $users = get_runtime_users($file_name, $instances);

    if (!empty($users)) {
        release_lock($handle);
        $names = implode(', ', array_column($users, 'name'));
        return "This Python version is still used by: {$names}.\nRemove these instances first.";
    }

    $is_deleted = @unlink($path);
    release_lock($handle);

    if (!$is_deleted)
        return 'The file could not be deleted.';

    $version = parse_runtime_file_name($file_name)['version'];
    write_log(python_versions_log_id, "Python {$version} deleted from the boot drive.", true);

    return null;
}

// ========================
// Python in RAM
// ========================

// Extracts the Python of an instance into RAM unless the right one is already there
function ensure_runtime_extracted($id, $instance) {
    if (is_runtime_extracted($id, $instance))
        return null;

    write_log($id, 'Extracting Python into RAM...');
    return extract_runtime($instance['runtime'], get_instance_ram_dir($id), $id);
}

// Tells whether the Python of an instance is extracted in RAM from the runtime archive it is set to.
// A small marker file in the RAM folder names the archive it was extracted from
function is_runtime_extracted($id, $instance) {
    $ram_dir = get_instance_ram_dir($id);
    $marker_path = "{$ram_dir}/.python_toolkit_runtime";

    return is_file(get_instance_python_path($id))
        && is_file($marker_path)
        && trim((string)file_get_contents($marker_path)) === ($instance['runtime'] ?? '');
}

// Extracts a runtime archive into a RAM folder: into a .part folder first, renamed when complete.
// The marker file names the archive.
// The marker of an externally managed Python is removed, so the global pip of the plugin works
function extract_runtime($runtime_file, $target_dir, $log_id) {
    $archive_path = get_runtime_path($runtime_file);

    if ($archive_path === null || !is_file($archive_path)) {
        $version = parse_runtime_file_name($runtime_file)['version'] ?? $runtime_file;
        return "Python {$version} is missing on the boot drive, download it again under Python Versions.";
    }

    ensure_dir(ram_dir);
    $part_dir = "{$target_dir}.part";
    remove_plugin_folder($part_dir);
    ensure_dir($part_dir);

    // Every archive holds a single folder named python, its content becomes the RAM folder
    $tar_options = ['-xzf', $archive_path, '-C', $part_dir, '--strip-components=1', '--no-same-owner'];
    $exit_code = run_process(array_merge(['tar'], $tar_options), $output);

    if ($exit_code !== 0 || !is_file("{$part_dir}/bin/python3")) {
        remove_plugin_folder($part_dir);
        write_log($log_id, "Extracting {$runtime_file} failed: {$output}", true);

        $advice = 'Delete it and download it again.';
        return "Python could not be extracted, the file on the boot drive may be damaged. {$advice}";
    }

    foreach (glob("{$part_dir}/lib/python3*/EXTERNALLY-MANAGED") ?: [] as $marker)
        @unlink($marker);

    file_put_contents("{$part_dir}/.python_toolkit_runtime", $runtime_file);

    remove_plugin_folder($target_dir);

    if (!rename($part_dir, $target_dir)) {
        remove_plugin_folder($part_dir);
        return 'Python could not be moved into place.';
    }

    return null;
}

// Gets the Python of an instance ready for a package task. An enabled instance uses its running Python.
// A disabled instance gets its Python extracted into RAM only for the task, without commands and scripts.
// So its packages and cache can be kept up to date while it is off.
// Returns false with the error in the status when that failed
function prepare_runtime_for_task($id, $instance) {
    $error = ensure_runtime_extracted($id, $instance);

    if ($error === null)
        return true;

    report_instance_error($id, $error);
    return false;
}

// Removes the Python that prepare_runtime_for_task() extracted for a disabled instance
function remove_temporary_runtime($id, $instance) {
    if (!is_instance_enabled($instance))
        remove_plugin_folder(get_instance_ram_dir($id));
}