<?
// The packages of an instance: the package list, requirements.txt, the package worker and the package tasks.
// The tasks (apply_package_list) expect the caller to hold the job lock of the instance.
// Looking for updates is in helper_updates.php

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_commands.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_python_versions.php';

// ========================
// Checking the package list
// ========================

// Longest package note, counted in characters, and most packages on one list
const max_package_notes_length = 300;
const max_package_count = 500;

// The oldest pip the package worker works with.
// It asks pip what it would install (pip install --report), which pip can do since 22.2.
// Every Python version brings a newer one, only a fixed version on the list could go below it
const min_pip_version = '22.2';

// Checks a posted package list and brings it into the stored form, returns the list or an error text
function normalize_package_list($packages) {
    if (!is_array($packages))
        return 'Invalid package list.';

    if (count($packages) > max_package_count) {
        $max_count = max_package_count;
        return "Too many packages, {$max_count} are allowed.";
    }

    $normalized = [];

    foreach ($packages as $package) {
        $name = trim((string)($package['name'] ?? ''));
        $version = clean_package_version($package['version'] ?? '');
        $notes = trim((string)($package['notes'] ?? ''));

        if (!is_valid_package_name($name))
            return "\"{$name}\" is not a valid package name.";

        // A fixed version looks like 2.32.3, 1.0rc1 or 2.* for the newest 2.x
        if ($version !== '' && !is_valid_package_version($version))
            return "\"{$version}\" is not a valid version for {$name}.";

        // A note must be valid UTF-8 and may hold tabs and line breaks, but no other control characters
        $is_valid_utf8 = preg_match('//u', $notes) === 1;
        $has_control_characters = preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $notes) === 1;

        if (!$is_valid_utf8 || $has_control_characters)
            return "The note of {$name} contains invalid characters.";

        if (count_characters($notes) > max_package_notes_length) {
            $max_length = max_package_notes_length;
            return "The note of {$name} is too long, {$max_length} characters are allowed.";
        }

        $key = get_package_key($name);

        if (isset($normalized[$key]))
            return "{$name} is on the list twice.";

        $version_error = validate_package_version($key, $version);

        if ($version_error !== null)
            return $version_error;

        $normalized[$key] = ['name' => $name, 'version' => $version, 'notes' => $notes];
    }

    return $normalized;
}

// Returns a fixed version without surrounding spaces.
// "newest" and "latest" (in any case) mean no fixed version and become an empty text.
// The empty field of the list already stands for the newest one
function clean_package_version($version) {
    $version = trim((string)$version);
    return in_array(strtolower($version), ['newest', 'latest'], true) ? '' : $version;
}

// Accepts a fixed version pip understands (PEP 440), e.g. 2.32.3, 1.0rc1, 2.0.post1, 1!2.0 or 2.* for the newest 2.x.
// pip refuses anything else (requests==abc) and would stop the whole package run
function is_valid_package_version($version) {
    $release = '([0-9]+!)?[0-9]+(\.[0-9]+)*';
    $pre = '([-_.]?(a|b|c|rc|alpha|beta|pre|preview)[-_.]?[0-9]*)?';
    $post = '(-[0-9]+|[-_.]?(post|rev|r)[-_.]?[0-9]*)?';
    $dev = '([-_.]?dev[-_.]?[0-9]*)?';
    $local = '(\+[a-z0-9]+([-_.][a-z0-9]+)*)?';

    // A version with a wildcard only has its release part before .*
    $is_full_version = preg_match("/^v?{$release}{$pre}{$post}{$dev}{$local}$/iD", $version) === 1;
    $is_wildcard = preg_match("/^v?{$release}\.\*$/D", $version) === 1;

    return is_string($version) && strlen($version) <= 64 && ($is_full_version || $is_wildcard);
}

// Accepts a package name with optional extras, e.g. requests or requests[socks,security]
function is_valid_package_name($name) {
    // The name starts and ends with a letter or number, the extras follow in brackets, separated by commas
    $name_pattern = '[A-Za-z0-9]([A-Za-z0-9._\-]*[A-Za-z0-9])?';
    $extras_pattern = '(\[[A-Za-z0-9._\-]+(,[A-Za-z0-9._\-]+)*\])?';

    return is_string($name) && preg_match("/^{$name_pattern}{$extras_pattern}$/D", $name) === 1;
}

// Returns the normalized name of a package without its extras, the way pip compares names.
// Requests, requests and requests[socks] are the same package
function get_package_key($name) {
    $base_name = preg_replace('/\[.*$/', '', $name);
    return strtolower(preg_replace('/[\-_.]+/', '-', $base_name));
}

// Returns why a fixed version cannot be stored for a package, null when it is fine. Only pip has a lower limit
function validate_package_version($key, $version) {
    if ($key !== 'pip' || $version === '')
        return null;

    // The leading numbers of the version decide (22.3 from 22.3.1, 21 from 21.*)
    $has_numbers = preg_match('/^[0-9]+(\.[0-9]+)*/', $version, $matches) === 1;

    if ($has_numbers && version_compare($matches[0], min_pip_version, '>='))
        return null;

    $min_version = min_pip_version;
    $plugin_title = plugin_title;
    $reason = "{$plugin_title} uses features of newer pip versions";
    return "pip needs at least version {$min_version}, {$reason}. Remove the fixed version or choose a newer one.";
}

// ========================
// requirements.txt
// ========================

// Builds the requirement of one package, a fixed version becomes name==version
function build_requirement($package) {
    $version = $package['version'] ?? '';
    return $version !== '' ? "{$package['name']}=={$version}" : $package['name'];
}

// Reads the packages of a requirements.txt: name, an exact version (==) and a comment behind it as the note.
// Lines with options (-r, -e, --index-url), URLs or other version rules are skipped and returned in $skipped
function parse_requirements_text($text, &$skipped) {
    $packages = [];
    $skipped = [];

    // Group 1 is the name with optional extras, group 3 the exact version behind ==
    $name_pattern = '([A-Za-z0-9][A-Za-z0-9._\-]*(\[[A-Za-z0-9._,\- ]+\])?)';
    $version_pattern = '(?:==\s*([A-Za-z0-9.+!*_\-]+))?';

    foreach (preg_split('/\r?\n/', (string)$text) as $line) {
        // Everything behind a # is the comment of the line
        $comment_position = strpos($line, '#');
        $requirement = trim($line);
        $notes = '';

        if ($comment_position !== false) {
            $requirement = trim(substr($line, 0, $comment_position));
            $notes = trim(substr($line, $comment_position + 1));
        }

        if ($requirement === '')
            continue;

        $is_package_line = preg_match("/^{$name_pattern}\s*{$version_pattern}$/D", $requirement, $matches) === 1;
        $name = $is_package_line ? str_replace(' ', '', $matches[1]) : '';

        if (!$is_package_line || !is_valid_package_name($name)) {
            $skipped[] = $requirement;
            continue;
        }

        // A note the package list cannot store (not valid UTF-8 or too long) is left out, the package itself is kept
        if (preg_match('//u', $notes) !== 1 || count_characters($notes) > max_package_notes_length)
            $notes = '';

        $version = clean_package_version($matches[3] ?? '');

        // A version pip does not understand would stop every package run, the line is skipped
        if ($version !== '' && !is_valid_package_version($version)) {
            $skipped[] = $requirement;
            continue;
        }

        $packages[get_package_key($name)] = ['name' => $name, 'version' => $version, 'notes' => $notes];
    }

    return array_values($packages);
}

// ========================
// Package tasks
// ========================

// Failure reasons that only say a package has no build for this Python (yet).
// They are no problem of the instance. The package waits on the list,
// every start, boot and package run tries it again.
// Example: a list moved to a new Python version before all of its packages support it
const waiting_failure_reasons = ['no_wheel', 'not_found'];

// Brings the packages of an instance in line with its list and returns the result of the worker, null on failure.
// With $upgrade every package without a fixed version is updated as well.
// Online, missing wheels are downloaded, offline only the cache is used.
// Works for disabled instances as well, their cache is then ready when they are enabled
function apply_package_list($id, $upgrade, $options = []) {
    $instance = get_instance($id);

    if ($instance === null)
        return null;

    $online = is_index_reachable();

    if ($upgrade && !$online) {
        $message = 'Updating needs a connection to the package index, it could not be reached.';
        write_log("{$id}.pip", $message, true);
        set_status_fields($id, ['state' => 'warning', 'message' => $message]);
        return null;
    }

    if (!$online)
        write_log("{$id}.pip", 'The package index cannot be reached, only the local cache is used.', true);

    if (!prepare_runtime_for_task($id, $instance))
        return null;

    $start_message = $upgrade ? 'Updating every package without a fixed version...' : 'Applying the package list...';
    write_log("{$id}.pip", $start_message, true);

    try {
        $result = run_package_worker($id, $instance, $upgrade ? 'upgrade' : 'apply', $online, $options);
    } finally {
        remove_temporary_runtime($id, $instance);
    }

    store_package_result($id, $result, $options['upgrade_names'] ?? []);
    sync_all_commands();
    summarize_failures($id, $result);

    // An update makes the result of the last update check outdated, an update of single packages only for them
    if ($upgrade)
        set_status_section_field($id, 'updates', 'packages', []);
    else
        remove_package_updates($id, $options['upgrade_names'] ?? []);

    if (!empty($result['ok']))
        write_log("{$id}.pip", 'Done, every package is installed and cached.', true);
    else
        write_log("{$id}.pip", 'Done with problems, see the package list.', true);

    set_package_result_state($id, $result, 'Some packages could not be installed or cached.');

    return $result;
}

// ========================
// Package worker
// ========================

// Runs the package worker with the Python of an instance, its output goes into the log of the instance.
// Returns the decoded result, a result with an error when the worker could not run. Options:
// - only_names: the only packages to resolve and install, every other one is left as it is
// - upgrade_names: packages to update while every other one is kept
// - echo: the output also goes to the terminal, for pip in a terminal
function run_package_worker($id, $instance, $action, $online, $options = []) {
    ensure_dir(work_dir);

    // A worker stopped between the two renames of its cache swap leaves only wheels.old, it becomes the cache again
    $wheels_dir = get_instance_wheels_dir($id);

    if (!is_dir($wheels_dir) && is_dir("{$wheels_dir}.old"))
        @rename("{$wheels_dir}.old", $wheels_dir);

    ensure_dir($wheels_dir);

    $requirements_file = work_dir . "/{$id}.requirements.txt";
    $result_file = work_dir . "/{$id}.result.json";
    @unlink($result_file);

    // The worker gets the package list as the requirement lines pip understands
    $requirements = array_map('build_requirement', array_values($instance['packages'] ?? []));
    file_put_contents($requirements_file, implode("\n", $requirements));

    $arguments = [get_instance_python_path($id), '-I', worker_script, $action];
    array_push($arguments, '--requirements', $requirements_file);
    array_push($arguments, '--cache', get_instance_wheels_dir($id));
    array_push($arguments, '--result', $result_file);

    if ($online)
        $arguments[] = '--online';

    if (!empty($options['only_names'])) {
        $arguments[] = '--only-names';
        $arguments[] = implode(',', $options['only_names']);
    }

    if (!empty($options['upgrade_names'])) {
        $arguments[] = '--upgrade-names';
        $arguments[] = implode(',', $options['upgrade_names']);
    }

    if (!empty($options['echo']))
        run_process_to_terminal($arguments, get_pip_environment(), get_log_path("{$id}.pip"));
    else
        run_process($arguments, $output, get_pip_environment(), get_log_path("{$id}.pip"));

    // The worker writes its outcome into the result file, no file means it ended before it got that far
    $result = json_decode((string)@file_get_contents($result_file), true);
    @unlink($requirements_file);
    @unlink($result_file);

    if (!is_array($result)) {
        $detail = 'The package worker did not finish, see the log.';
        $failure = ['name' => '', 'requirement' => '', 'reason' => 'error', 'detail' => $detail];
        return ['ok' => false, 'failures' => [$failure]];
    }

    // An update check installs nothing and only reports installed packages.
    // It says nothing about why a package is missing, the remembered reasons stay as they are
    if ($online && $action === 'check')
        return $result;

    if ($online) {
        // The packages this run handled, empty for the whole list
        $handled_names = array_merge($options['only_names'] ?? [], $options['upgrade_names'] ?? []);
        remember_package_failures($id, $instance, $result, $handled_names);
        return $result;
    }

    // Offline the worker only sees that a wheel is missing in the cache, not why.
    // The reason of the last online run tells whether it is merely not downloaded yet
    // or does not exist at all (e.g. no wheel for this Python version).
    // Such a failure gets that reason and is marked as remembered, it is no new problem
    $remembered = load_json(get_instance_package_failures_path($id));

    foreach ($result['failures'] ?? [] as $index => $failure) {
        if ($failure['reason'] !== 'missing_wheel' || !isset($remembered[$failure['name']]))
            continue;

        $result['failures'][$index]['reason'] = $remembered[$failure['name']];
        $result['failures'][$index]['remembered'] = true;
    }

    return $result;
}

// Remembers why packages of the list failed in an online run, as { key: reason } on the boot drive.
// Packages that worked lose their entry.
// With handled names only those packages were handled, the others keep theirs.
// A run that failed as a whole (e.g. the index went away) says nothing about single packages and changes nothing.
// The file is only written when something changes
function remember_package_failures($id, $instance, $result, $handled_names) {
    $failures = $result['failures'] ?? [];

    foreach ($failures as $failure)
        if ($failure['name'] === '')
            return;

    $listed_keys = array_keys($instance['packages'] ?? []);
    $handled_keys = empty($handled_names) ? $listed_keys : array_map('get_package_key', $handled_names);
    $remembered = open_locked_json(get_instance_package_failures_path($id), $handle);

    if ($remembered === null)
        return;

    // Only entries of packages still on the list that this run did not handle are kept.
    // The failures of this run are added again
    $kept_keys = array_diff($listed_keys, $handled_keys);
    $updated = array_intersect_key($remembered, array_flip($kept_keys));

    // A missing wheel or a lost connection is no lasting reason.
    // Only reasons like "no wheel for this Python" are kept
    foreach ($failures as $failure) {
        $is_handled = in_array($failure['name'], $handled_keys, true);
        $is_lasting = !in_array($failure['reason'], ['missing_wheel', 'network'], true);

        if ($is_handled && $is_lasting)
            $updated[$failure['name']] = $failure['reason'];
    }

    ksort($updated);
    ksort($remembered);

    if ($updated !== $remembered)
        write_locked_json($handle, get_instance_package_failures_path($id), $updated, false);
    else
        release_lock($handle);
}

// Stores the outcome of a package run in the status of the instance, the page shows it below the package list.
// A run with handled names only touched those packages.
// The stored failures of every other package still on the list stay, so they are still shown and tried again.
// The caller holds the lock of the instance
function store_package_result($id, $result, $handled_names = []) {
    $failures = $result['failures'] ?? [];

    if (!empty($handled_names)) {
        $handled_keys = array_flip(array_map('get_package_key', $handled_names));
        $listed_packages = get_instance($id)['packages'] ?? [];

        foreach (read_status($id)['failures'] ?? [] as $failure) {
            $key = get_package_key($failure['name'] ?? '');

            // Failures without a package (a lost connection) and of handled or removed packages are dropped
            if ($key === '' || isset($handled_keys[$key]) || !isset($listed_packages[$key]))
                continue;

            $failures[] = $failure;
        }
    }

    $fields = [
        'failures' => $failures,
        'missing_wheels' => $result['missing_wheels'] ?? [],
        'packages_checked' => time()
    ];

    if (isset($result['installed'])) {
        $fields['installed'] = $result['installed'];
        record_package_dates($id, $result['installed']);
    }

    if (isset($result['dependencies']))
        $fields['dependencies'] = $result['dependencies'];

    if (isset($result['cache']))
        $fields['cache'] = $result['cache'];

    set_status_fields($id, $fields);
}

// Takes updated packages out of the result of the last update check, the page no longer offers them.
// The caller holds the job lock of the instance
function remove_package_updates($id, $names) {
    if (empty($names))
        return;

    $updated_keys = array_flip(array_map('get_package_key', $names));
    $remaining = [];

    foreach (read_status($id)['updates']['packages'] ?? [] as $update)
        if (!isset($updated_keys[get_package_key($update['name'])]))
            $remaining[] = $update;

    set_status_section_field($id, 'updates', 'packages', $remaining);
}

// Remembers for every package of the list when it was installed and when its version last changed.
// Stored as { key: { installed, updated, version } } with Unix timestamps, updated is 0 until the first change.
// $installed holds the installed versions of a package run.
// The file on the boot drive is only written when a date changes.
// So a boot that installs the same versions from the cache writes nothing
function record_package_dates($id, $installed) {
    $instance = get_instance($id);

    if ($instance === null)
        return;

    $listed_keys = array_flip(array_keys($instance['packages'] ?? []));
    $dates = open_locked_json(get_instance_package_dates_path($id), $handle);

    if ($dates === null)
        return;

    $now = time();
    $is_changed = false;

    // A package that left the list loses its dates, added again later it counts as newly installed
    foreach (array_keys($dates) as $key) {
        if (isset($listed_keys[$key]))
            continue;

        unset($dates[$key]);
        $is_changed = true;
    }

    // Packages that are not installed (failed or missing in the cache) keep the dates they have
    foreach ($installed as $key => $version) {
        if ($version === '' || !isset($listed_keys[$key]))
            continue;

        if (!isset($dates[$key])) {
            $dates[$key] = ['installed' => $now, 'updated' => 0, 'version' => $version];
            $is_changed = true;
        } elseif ($dates[$key]['version'] !== $version) {
            $dates[$key]['updated'] = $now;
            $dates[$key]['version'] = $version;
            $is_changed = true;
        }
    }

    if ($is_changed)
        write_locked_json($handle, get_instance_package_dates_path($id), $dates);
    else
        release_lock($handle);
}

// Writes a short summary of the failures of a package run into the log, returns it for notifications
function summarize_failures($id, $result) {
    $lines = [];

    foreach ($result['failures'] ?? [] as $failure) {
        $name = $failure['name'] !== '' ? $failure['name'] : 'Package index';
        $dependency = '';

        // Several dependencies that could not be fetched are separated by commas
        if (isset($failure['dependency'])) {
            $dependency_word = strpos($failure['dependency'], ',') === false ? 'dependency' : 'dependencies';
            $dependency = " ({$dependency_word} {$failure['dependency']})";
        }

        $lines[] = "{$name}: {$failure['reason']}{$dependency}";
    }

    foreach ($result['missing_wheels'] ?? [] as $name)
        $lines[] = "{$name}: no wheel in the cache";

    $problem_text = implode(', ', $lines);

    if (!empty($lines))
        write_log("{$id}.pip", "Problems: {$problem_text}", true);

    return implode("\n", $lines);
}

// Sets the state of an instance after a package run:
// - ready when everything worked
// - waiting when the only problems are packages without a build for this Python yet.
//   It gets no message, the package list shows the reason at each package
// - warning with the given message when something else failed
// A disabled instance stays disabled, only the message tells about a real problem
function set_package_result_state($id, $result, $problem_message) {
    $instance = get_instance($id);

    if (!empty($result['ok']))
        $state = 'ready';
    elseif (get_waiting_package_names($result) !== null)
        $state = 'waiting';
    else
        $state = 'warning';

    $message = $state === 'warning' ? $problem_message : '';

    if ($instance !== null && !is_instance_enabled($instance))
        set_status_fields($id, ['state' => 'disabled', 'message' => $message]);
    else
        set_status_fields($id, ['state' => $state, 'message' => $message]);
}

// Returns the names of the packages a run left waiting for a build, an empty list for a run without problems.
// Returns null when anything else went wrong as well
function get_waiting_package_names($result) {
    if (!empty($result['missing_wheels']))
        return null;

    $names = [];

    foreach ($result['failures'] ?? [] as $failure) {
        if ($failure['name'] === '' || !in_array($failure['reason'], waiting_failure_reasons, true))
            return null;

        $names[] = $failure['name'];
    }

    return $names;
}

// Tries online right away what a run from the cache could not install: packages waiting for a build
// of this Python, wheels not downloaded yet or a cache of the previous Python after a Python update.
// Without a connection the result of the cache stays, the next start or package run tries again.
// A failure with the same reason as before the retry is marked as remembered, it is no new problem.
// The caller holds the lock and has Python in RAM
function retry_missing_packages($id, $instance, $result) {
    if (!empty($result['ok']) || !is_index_reachable())
        return $result;

    $remembered = load_json(get_instance_package_failures_path($id));
    write_log("{$id}.pip", 'Some packages are missing, trying to download them...', true);
    $retried = run_package_worker($id, $instance, 'apply', true);

    foreach ($retried['failures'] as $index => $failure)
        if ($failure['name'] !== '' && ($remembered[$failure['name']] ?? '') === $failure['reason'])
            $retried['failures'][$index]['remembered'] = true;

    notify_newly_installed($instance, $remembered, $retried);

    return $retried;
}

// Sends a notification about packages that failed in an earlier online run and are installed now,
// e.g. the first build of a package for a new Python version.
// $remembered is package_failures.json from before the run
function notify_newly_installed($instance, $remembered, $result) {
    $lines = [];

    // Remembered packages that have an installed version now
    foreach ($result['installed'] ?? [] as $key => $version)
        if (isset($remembered[$key]) && $version !== '')
            $lines[] = "{$key} {$version}";

    if (!empty($lines))
        send_notification("{$instance['name']}: waiting packages installed", implode("\n", $lines));
}