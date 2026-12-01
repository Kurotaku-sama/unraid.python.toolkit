<?
// Everything about a whole instance: its data, creating, starting, stopping and removing it, and its six scripts.
// An instance is one Python version with its own packages, wheel cache, commands and scripts, identified by its id.
// - instances.json holds the settings of every instance
// - the boot drive folder instances/<id>/ holds its wheels and scripts
// - the RAM folder /opt/python.toolkit/<id>/ holds the running Python of an enabled instance
// A disabled instance keeps everything on the boot drive but has no Python in RAM and no commands

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_commands.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_packages.php';
require_once __DIR__ . '/helper_python_versions.php';
require_once __DIR__ . '/helper_updates.php';

// Choices of the two update settings of an instance, everything is off for a new instance
const update_modes = [
    'disabled' => 'Disabled',
    'notify' => 'Notify only',
    'install' => 'Install and notify',
    'install_silent' => 'Install silently'
];

// Longest name that is accepted, counted in characters
const max_instance_name_length = 60;

// Every instance is identified by a random id of eight hex characters, it names its folders and its commands
function is_valid_instance_id($id) {
    return is_string($id) && preg_match('/^[a-f0-9]{8}$/D', $id) === 1;
}

// Tells whether an instance is enabled, an instance without the setting counts as enabled
function is_instance_enabled($instance) {
    return ($instance['enabled'] ?? true) !== false;
}

// ========================
// Folders of an instance
// ========================

// The boot drive folder of an instance with its wheel cache and scripts
function get_instance_data_dir($id) {
    return instances_dir . "/{$id}";
}

// The wheel cache of an instance, one file per package version it needs
function get_instance_wheels_dir($id) {
    return instances_dir . "/{$id}/wheels";
}

// When each package of an instance was installed and last updated, written by record_package_dates()
function get_instance_package_dates_path($id) {
    return instances_dir . "/{$id}/package_dates.json";
}

// Why packages of an instance failed in the last online run, written by remember_package_failures()
function get_instance_package_failures_path($id) {
    return instances_dir . "/{$id}/package_failures.json";
}

// The RAM folder the Python of an instance is extracted to
function get_instance_ram_dir($id) {
    return ram_dir . "/{$id}";
}

// The interpreter of an instance in RAM, every command and the package worker start this file
function get_instance_python_path($id) {
    return ram_dir . "/{$id}/bin/python3";
}

// ========================
// instances.json
// ========================

// Returns every instance by its id, entries with an invalid id or shape are left out
function load_instances() {
    $instances = [];

    foreach (load_json(instances_file) as $id => $instance)
        if (is_valid_instance_id((string)$id) && is_array($instance))
            $instances[(string)$id] = $instance;

    return $instances;
}

// Returns one instance, null when it does not exist
function get_instance($id) {
    return is_valid_instance_id($id) ? (load_instances()[$id] ?? null) : null;
}

// Returns the instances in the order the page shows them and the boot restores them.
// The default instance comes first, the others follow by the date they were added
function sort_instances($instances) {
    uasort($instances, function($first, $second) {
        $first_is_default = !empty($first['is_default']);
        $second_is_default = !empty($second['is_default']);

        if ($first_is_default !== $second_is_default)
            return $first_is_default ? -1 : 1;

        return (int)($first['timestamp_added'] ?? 0) - (int)($second['timestamp_added'] ?? 0);
    });

    return $instances;
}

// Opens instances.json for a change and returns every instance.
// The lock stays held on $handle until save_instances() or release_lock() is called.
// Returns null with $error when the change cannot start, nothing is locked then.
// With an id and a revision the change is refused with the error "conflict" when the instance was changed
// in the meantime (another browser tab)
function open_instances(&$handle, &$error, $id = null, $expected_revision = null) {
    $error = null;
    $data = open_locked_json(instances_file, $handle);

    if ($data === null) {
        $error = 'The settings file could not be opened.';
        return null;
    }

    $instances = [];

    foreach ($data as $key => $instance)
        if (is_valid_instance_id((string)$key) && is_array($instance))
            $instances[(string)$key] = $instance;

    if ($id !== null && !isset($instances[$id])) {
        release_lock($handle);
        $error = 'This instance does not exist anymore, please reload the page.';
        return null;
    }

    $is_revision_checked = $id !== null && $expected_revision !== null;

    if ($is_revision_checked && (int)($instances[$id]['revision'] ?? 0) !== (int)$expected_revision) {
        release_lock($handle);
        $error = 'conflict';
        return null;
    }

    return $instances;
}

// Writes the instances opened with open_instances() and releases the lock. Returns the error message or null.
// Every instance that differs from the stored one gets its revision raised by one, not only the one of the request.
// Example: making an instance the default also changes the previous default. A browser tab that still shows the
// old state of that one must get a conflict instead of silently writing it back
function save_instances($handle, $instances) {
    $stored = load_json(instances_file);

    foreach ($instances as $id => $instance) {
        $previous = $stored[$id] ?? null;

        // A new instance keeps the revision it was built with
        if (!is_array($previous))
            continue;

        // The revision itself does not count as a change. Both versions come from the same json file,
        // so an unchanged instance has its keys in the same order and the strict comparison holds
        $previous_revision = (int)($previous['revision'] ?? 0);
        unset($previous['revision'], $instance['revision']);

        if ($previous !== $instance)
            $instances[$id]['revision'] = $previous_revision + 1;
    }

    if (!write_locked_json($handle, instances_file, $instances))
        return 'The settings could not be written to the boot drive.';

    return null;
}

// Builds a new instance with every setting at its default.
// It is enabled, Python and the packages are kept up to date automatically once a month
function build_new_instance($name, $runtime_file, $python_command, $pip_command, $is_default) {
    return [
        'name' => $name,
        'enabled' => true,
        'runtime' => $runtime_file,
        'python_command' => $python_command,
        'pip_command' => $pip_command,
        'is_default' => $is_default,
        'aliases' => array_fill_keys(array_keys(alias_commands), true),
        'package_commands' => true,
        'python_updates' => 'install',
        'package_updates' => 'install',
        'schedule' => 'monthly',
        'schedule_custom' => '',
        'packages' => [],
        'timestamp_added' => time(),
        'revision' => 1
    ];
}

// Checks the name of an instance, returns the error message or null
function validate_instance_name($name) {
    // The name is a non empty text without control characters, in valid UTF-8.
    // The empty pattern with the u modifier only matches valid UTF-8, json_encode fails on anything else
    $is_text = is_string($name) && $name !== '';
    $is_safe = $is_text && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1 && preg_match('//u', $name) === 1;

    if (!$is_safe)
        return 'The name must not be empty or contain control characters.';

    if (count_characters($name) > max_instance_name_length) {
        $max_length = max_instance_name_length;
        return "The name is too long, {$max_length} characters are allowed.";
    }

    return null;
}

// ========================
// Creating, starting, stopping and removing
// ========================

// Every function here expects the caller to hold the job lock of the instance.
// A move to a newer Python is in helper_updates.php

// Sets up a new instance: downloads its Python version if needed, extracts it, creates its scripts, installs its
// packages (online), creates its commands and runs its start scripts.
// Whether the archive has to be downloaded is decided here and not when the instance was added.
// Another tab may have deleted or downloaded it in between
function create_instance($id) {
    $instance = get_instance($id);

    if ($instance === null)
        return;

    write_log($id, "Setting up the instance \"{$instance['name']}\"...", true);
    ensure_instance_scripts($id);

    $error = ensure_runtime_downloaded($id, $instance);

    if ($error === null)
        $error = ensure_runtime_extracted($id, $instance);

    if ($error !== null) {
        report_instance_error($id, $error);
        return;
    }

    // The commands exist first, so the package run below can add the commands of the packages to them
    sync_all_commands();
    apply_package_list($id, false);
    run_start_scripts($id);
}

// Starts an instance: Python into RAM, the packages from the cache, the commands and its start scripts ($run_scripts).
// Used at boot, when an instance is enabled and by Restore on the page.
// Works without internet, only a Python archive missing on the boot drive is downloaded again first
function start_instance($id, $run_scripts) {
    $instance = get_instance($id);

    if ($instance === null || !is_instance_enabled($instance))
        return;

    ensure_instance_scripts($id);

    // Without its archive on the boot drive nothing else can happen, so that comes first
    $error = ensure_runtime_downloaded($id, $instance);

    if ($error === null)
        $error = ensure_runtime_extracted($id, $instance);

    if ($error !== null) {
        report_instance_error($id, $error);
        send_event_notification('notify_boot_problems', "{$instance['name']}: Python could not be started", $error);
        return;
    }

    sync_all_commands();
    write_log("{$id}.pip", 'Installing the packages from the local cache...', true);
    $result = run_package_worker($id, $instance, 'restore', false);
    $result = retry_missing_packages($id, $instance, $result);
    store_package_result($id, $result);

    // Package commands only exist once the packages are installed
    sync_all_commands();
    $summary = summarize_failures($id, $result);
    set_package_result_state($id, $result, 'Some packages could not be installed.');

    if (!empty($result['ok']))
        write_log($id, 'Python and every package are ready.', true);
    else {
        // Only problems the boot itself brought are worth a notification.
        // A package that already failed for the same reason before was not installed before the boot either.
        // A package waiting for a build for this Python version is no problem of the instance.
        // A wheel missing in the cache has a notification setting of its own, anything else is a boot problem
        $has_new_failure = false;
        $event_key = 'notify_boot_problems';

        foreach ($result['failures'] ?? [] as $failure) {
            if (!empty($failure['remembered']) || in_array($failure['reason'], waiting_failure_reasons, true))
                continue;

            $has_new_failure = true;

            if ($failure['reason'] === 'missing_wheel')
                $event_key = 'notify_missing_wheels';
        }

        if ($has_new_failure)
            send_event_notification($event_key, "{$instance['name']}: packages missing", $summary);
    }

    if ($run_scripts)
        run_start_scripts($id);
}

// Stops an instance: its stop scripts run, its commands and its Python in RAM are removed.
// Its settings, packages, cache and scripts stay on the boot drive
function stop_instance($id) {
    $instance = get_instance($id);

    if ($instance === null)
        return;

    write_log($id, 'Stopping the instance...', true);

    // The stop scripts only run while Python is there, the instance may already be saved as disabled at this point
    if (is_runtime_extracted($id, $instance))
        run_stop_scripts($id, true);

    remove_instance_commands($id);
    remove_plugin_folder(get_instance_ram_dir($id));

    // Without its Python the instance claims no name anymore, another instance takes over its package commands
    sync_all_commands();

    set_status_fields($id, [
        'array_script_ran' => false,
        'command_problems' => [],
        'state' => 'disabled',
        'message' => ''
    ]);
    write_log($id, 'The instance is stopped, Python was removed from RAM.', true);
}

// Removes an instance completely. Its stop scripts run, then its commands, its Python in RAM, its wheels and
// scripts on the boot drive and its settings are deleted. Returns the error message or null.
// The downloaded Python archive stays, it can be deleted under Python Versions
function remove_instance($id) {
    $instance = get_instance($id);

    if ($instance === null)
        return 'This instance does not exist anymore.';

    write_log($id, "Removing the instance \"{$instance['name']}\"...", true);

    if (is_instance_enabled($instance) && is_runtime_extracted($id, $instance))
        run_stop_scripts($id);

    remove_instance_commands($id);
    remove_plugin_folder(get_instance_ram_dir($id));
    remove_plugin_folder(get_instance_data_dir($id));

    $instances = open_instances($handle, $error);

    if ($instances === null)
        return $error;

    unset($instances[$id]);
    $error = save_instances($handle, $instances);

    if ($error !== null)
        return $error;

    @unlink(get_status_path($id));

    // The logs of the instance go with it, the Python Versions log keeps the line about its removal
    foreach (array_keys(get_instance_log_ids($id)) as $log_id)
        @unlink(get_log_path($log_id));

    // Another instance takes over the package commands the removed one had
    sync_all_commands();

    write_log(python_versions_log_id, "The instance \"{$instance['name']}\" was removed.", true);
    apply_update_schedules(load_instances());

    return null;
}

// ========================
// The six scripts
// ========================

// The files on the boot drive and running them at the right moment.
// Every script runs at its own moment only, whether the others ran or not

// Seconds every script may take, each one on its own. A script that takes longer is stopped,
// so it can neither block the instance nor an array stop or shutdown.
// The second line of a script can set its own limit, e.g. "# timeout=600", "# timeout=0" means no limit
const script_timeout = 180;

// The scripts of every instance in the order they run, by file name and what starts them.
// The number in front keeps them in that order in the folder as well.
// The page shows these texts below the editor, the files themselves only hold the shebang
const instance_scripts = [
    '1_instance_started.sh' => 'Runs when this instance has started, e.g. at boot or when it is enabled.',
    '2_array_started.sh' => 'Runs when the array has started and /mnt/user can be used.',
    '3_array_stopping.sh' => 'Runs when the array is told to stop, also before every shutdown and reboot. Everything still runs.',
    '4_array_unmounting.sh' => 'Runs right before the disks are unmounted. Docker, VMs and shares are already stopped, /mnt/user is still there.',
    '5_array_stopped.sh' => 'Runs when the array is stopped and /mnt/user is gone.',
    '6_instance_stopping.sh' => 'Runs when this instance stops, e.g. when it is disabled, removed or updated. Not at shutdown.'
];

// The content every new script starts with, only the shebang. When a script runs is shown below the editor
const script_template = '#!/bin/bash';

// Creates the scripts of an instance that do not exist yet, an existing script is never touched
function ensure_instance_scripts($id) {
    ensure_dir(get_instance_scripts_dir($id));

    foreach (array_keys(instance_scripts) as $name) {
        $path = get_instance_script_path($id, $name);

        if (!is_file($path))
            file_put_contents($path, script_template);
    }
}

// The folder of the scripts of an instance
function get_instance_scripts_dir($id) {
    return instances_dir . "/{$id}/scripts";
}

// The path of one script of an instance
function get_instance_script_path($id, $name) {
    return instances_dir . "/{$id}/scripts/{$name}";
}

// Tells whether a name is one of the scripts of an instance
function is_valid_script_name($name) {
    return is_string($name) && array_key_exists($name, instance_scripts);
}

// ========================
// Running the scripts
// ========================

// Runs the start scripts of an instance that just became ready: 1_instance_started.sh, and 2_array_started.sh
// as well when the array is already running
function run_start_scripts($id) {
    run_instance_script($id, '1_instance_started.sh');

    // Unraid keeps the state of the array in var.ini
    $state_file = '/var/local/emhttp/var.ini';
    $state = is_file($state_file) ? parse_ini_file($state_file, false, INI_SCANNER_RAW) : false;

    if (is_array($state) && ($state['mdState'] ?? '') === 'STARTED')
        run_array_started_script($id);
}

// Runs one script of an instance and returns its exit code, null when nothing ran.
// The bin folder of the instance comes first in the PATH, so python3 and pip3 inside the script are its own,
// also in a shebang like #!/usr/bin/env python3.
// The output goes into the log of the script. A missing script and a script of only comments are skipped.
// Every script is ended after script_timeout seconds, unless its second line sets another limit.
// Scripts only run for enabled instances. The stop script of an instance that is being disabled right now
// passes $even_if_disabled
function run_instance_script($id, $name, $even_if_disabled = false) {
    $instance = get_instance($id);
    $script_path = get_instance_script_path($id, $name);

    if ($instance === null)
        return null;

    $may_run = $even_if_disabled || is_instance_enabled($instance);

    if (!$may_run || !is_runtime_extracted($id, $instance))
        return null;

    $content = is_file($script_path) ? (string)file_get_contents($script_path) : '';

    if (!script_has_commands($content))
        return null;

    // The second line may set the limit of this script in seconds, 0 means no limit
    $lines = preg_split('/\r?\n/', $content);
    $is_custom_timeout = preg_match('/^#\s*timeout\s*=\s*([0-9]{1,7})\s*$/i', $lines[1] ?? '', $match) === 1;
    $timeout = $is_custom_timeout ? (int)$match[1] : script_timeout;

    // A USB boot drive (FAT32) cannot execute files, the script always runs from a copy in RAM.
    // The copy is named after this process as well. The array events run scripts without the lock of the
    // instance and may run one that a job runs at the same moment
    ensure_dir(work_dir);
    $process_id = getmypid();
    $copy_path = work_dir . "/{$id}.{$process_id}.{$name}";
    copy($script_path, $copy_path);
    chmod($copy_path, 0755);

    $bin_dir = get_instance_bin_dir($id);
    $environment = getenv();
    $environment['HOME'] = '/root';
    $environment['SHELL'] = '/bin/bash';
    $system_path = $environment['PATH'] ?? '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin';
    $environment['PATH'] = "{$bin_dir}:{$system_path}";

    // pip inside a script is plain pip. A script runs while the instance is locked,
    // pip from a terminal would wait for that lock forever. Packages belong on the package list anyway
    $environment['PYTHON_TOOLKIT_PLAIN_PIP'] = '1';

    // A script with a shebang (#!) runs with the program it names, e.g. #!/usr/bin/env python3 or #!/usr/bin/php.
    // The copy is executable, so the system reads that line itself. Without a shebang the script runs with bash
    $arguments = text_starts_with($content, '#!') ? [$copy_path] : ['/bin/bash', $copy_path];

    if ($timeout > 0)
        $arguments = array_merge(['timeout', (string)$timeout], $arguments);

    write_log("{$id}.{$name}", "Running {$name}...", true);
    $exit_code = run_process($arguments, $output, $environment, get_log_path("{$id}.{$name}"));
    @unlink($copy_path);

    // timeout ends with exit code 124 when the script took too long
    $timeout_note = $timeout > 0 && $exit_code === 124 ? " (stopped after {$timeout} seconds)" : '';
    write_log("{$id}.{$name}", "{$name} finished with exit code {$exit_code}{$timeout_note}.", true);

    set_status_section_field($id, 'scripts', $name, ['ran' => time(), 'exit_code' => $exit_code]);

    if ($exit_code !== 0) {
        $message = "The script ended with exit code {$exit_code}{$timeout_note}, see the Logs tab.";
        send_event_notification('notify_script_errors', "{$instance['name']}: {$name} failed", $message);
    }

    return $exit_code;
}

// Tells whether a script holds at least one command.
// A script of only comments (the shebang included) and empty lines does nothing
function script_has_commands($content) {
    foreach (preg_split('/\r?\n/', (string)$content) as $line)
        if (trim($line) !== '' && !text_starts_with(ltrim($line), '#'))
            return true;

    return false;
}

// Runs 2_array_started.sh once per array start, called when the instance became ready and when the array started.
// The status remembers that it ran, so an instance that became ready during the array start does not run it twice
function run_array_started_script($id) {
    if (!empty(read_status($id)['array_script_ran']))
        return;

    set_status_fields($id, ['array_script_ran' => true]);
    run_instance_script($id, '2_array_started.sh');
}

// Runs the stop script of an instance that is about to stop, 6_instance_stopping.sh
function run_stop_scripts($id, $even_if_disabled = false) {
    run_instance_script($id, '6_instance_stopping.sh', $even_if_disabled);

    // A new start of the instance runs 2_array_started.sh again
    set_status_fields($id, ['array_script_ran' => false]);
}

// ========================
// Requests of the web endpoints
// ========================

// What the web endpoints share: reading the posted instance and ending a request early with an error.
// Only the web_* files call these three functions, no other helper function ends a request

// Returns the instance of the posted id, ends the request when it does not exist
function require_posted_instance() {
    $id = get_post_text('id');
    $instance = get_instance($id);

    if ($instance === null)
        send_error('This instance does not exist anymore, please reload the page.');

    return [$id, $instance];
}

// Reads a posted yes or no value, anything else counts as the default
function get_posted_yes_no($key, $default) {
    $value = get_post_text($key, $default);
    return in_array($value, ['yes', 'no'], true) ? $value : $default;
}

// Ends the request when $error holds an error, does nothing for null.
// The error "conflict" (see open_instances()) asks the page to reload.
// Ending the request also releases every lock it still holds, so no caller has to release one first
function stop_on_error($error) {
    if ($error === null)
        return;

    if ($error !== 'conflict')
        send_error($error);

    send_json([
        'success' => false,
        'conflict' => true,
        'error' => 'This instance was changed in another browser tab or window, please reload the page.'
    ]);
}