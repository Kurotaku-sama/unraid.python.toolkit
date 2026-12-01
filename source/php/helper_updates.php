<?
// Updates: looking for newer versions of Python and the packages of an instance and installing them.
// Also the update runs of the schedules and of run_updates.php, the cron file of the schedules,
// and moving every instance of a Python archive to its newest build.
// Every function that works on one instance expects the caller to hold the job lock of that instance

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_commands.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_packages.php';
require_once __DIR__ . '/helper_python_versions.php';

// ========================
// Update runs
// ========================

// Runs one update pass of an instance, for the schedules and for run_updates.php (a terminal or User Scripts).
// The plan says what happens:
//   python, packages: 'install', 'install_silent' (installs, with notify only a failure is sent), 'report' (only shown,
//                     and sent as notification with notify) or 'skip'
//   retry_missing: packages of the list that are still missing (e.g. waiting for a build) are tried again even
//                  when there is no update
//   package_names: only these packages are updated, every other one is kept
//   notify: the outcome goes out as Unraid notification as well
// Returns ['ok' => whether everything worked, 'lines' => what happened, for the terminal]
function run_instance_updates($id, $plan) {
    $instance = get_instance($id);

    if ($instance === null)
        return ['ok' => false, 'lines' => ['This instance does not exist anymore.']];

    $name = $instance['name'];
    $plugin_title = plugin_title;
    $notify = !empty($plan['notify']);
    $lines = [];

    // "install_silent" installs like "install", only its success sends no notification
    $is_python_silent = $plan['python'] === 'install_silent';
    $is_packages_silent = $plan['packages'] === 'install_silent';
    $python_action = $is_python_silent ? 'install' : $plan['python'];
    $packages_action = $is_packages_silent ? 'install' : $plan['packages'];
    $is_ok = true;

    // package_failures.json before the package run, to tell which waiting packages the run installed
    $remembered = load_json(get_instance_package_failures_path($id));

    mark_job_started($id, 'check');
    $updates = check_instance_updates($id);
    mark_job_finished($id);

    if ($updates === null) {
        if ($notify)
            send_notification("{$name}: update check failed", "See the Logs tab of {$plugin_title}.", 'warning');

        return ['ok' => false, 'lines' => ['The update check failed, see the log of the instance.']];
    }

    // Python itself first, a new Python installs the packages again anyway
    $python_update = $updates['python'];

    $python_error = $updates['python_error'] ?? '';

    if ($python_action !== 'skip' && $python_error !== '') {
        $is_ok = false;
        $lines[] = "The Python versions could not be checked: {$python_error}";
    }
    elseif ($python_action !== 'skip' && $python_update === null)
        $lines[] = 'Python is up to date.';

    if ($python_action === 'report' && $python_update !== null) {
        $lines[] = "Python {$python_update['label']} is available.";

        if ($notify)
            send_notification(
                "{$name}: Python {$python_update['label']} available",
                "Open Settings > {$plugin_title} to update."
            );
    }

    // Without the list of releases an update found before is not installed, its download would fail the same way
    if ($python_action === 'install' && $python_update !== null && $python_error === '') {
        mark_job_started($id, 'update_python');
        $updated = update_instance_python($id);
        mark_job_finished($id);

        if ($updated !== null)
            $lines[] = "Python was updated to {$updated['label']}.";
        else {
            $is_ok = false;
            $lines[] = 'The Python update failed, see the log of the instance.';
        }

        if ($notify && $updated === null)
            send_notification("{$name}: Python update failed", "See the Logs tab of {$plugin_title}.", 'warning');
        elseif ($notify && !$is_python_silent)
            send_notification("{$name}: Python updated to {$updated['label']}", 'The packages were installed again.');
    }

    // With package_names only their updates count, the check found the updates of every package
    $package_names = $plan['package_names'] ?? [];
    $wanted_keys = array_map('get_package_key', $package_names);
    $update_texts = [];

    foreach ($updates['packages'] as $update)
        if (empty($package_names) || in_array($update['name'], $wanted_keys, true))
            $update_texts[] = "{$update['name']} {$update['installed']} > {$update['latest']}";

    $update_count = count($update_texts);
    $update_word = $update_count === 1 ? 'update' : 'updates';
    $update_text = implode(', ', $update_texts);

    $packages_error = $updates['packages_error'] ?? '';

    if ($packages_action !== 'skip' && $packages_error !== '') {
        $is_ok = false;
        $lines[] = "The packages could not be checked: {$packages_error}";
    } elseif ($packages_action !== 'skip' && $update_count === 0)
        $lines[] = 'Every package is up to date.';

    if ($packages_action === 'report' && $update_count > 0) {
        $lines[] = "{$update_count} package {$update_word}: {$update_text}";

        if ($notify)
            send_notification(
                "{$name}: {$update_count} package {$update_word} available",
                str_replace(', ', "\n", $update_text)
            );
    }

    $result = null;
    $status = read_status($id);
    $has_missing = !empty($status['failures']) || !empty($status['missing_wheels']);

    if ($packages_action === 'install' && $update_count > 0) {
        // Only an update of a package without a fixed version can happen, pinned packages never show up in the check.
        // A full update goes through the whole list online, packages still missing are tried again along the way
        mark_job_started($id, 'upgrade');

        if (empty($package_names))
            $result = apply_package_list($id, true);
        else
            $result = apply_package_list($id, false, ['upgrade_names' => $package_names]);

        mark_job_finished($id);

        // Packages that only wait for a build for this Python do not count as a problem of the update
        $is_updated = is_array($result) && get_waiting_package_names($result) !== null;
        $is_ok = $is_ok && $is_updated;

        if ($is_updated)
            $lines[] = "Updated: {$update_text}";
        else
            $lines[] = 'Some packages could not be updated, see the log of the instance.';

        if ($notify && !$is_updated)
            send_notification(
                "{$name}: package update with problems",
                "Not every package update could be installed.\nSee the Logs tab of {$plugin_title}.",
                'warning'
            );
        elseif ($notify && !$is_packages_silent)
            send_notification("{$name}: packages updated", str_replace(', ', "\n", $update_text));
    } elseif (!empty($plan['retry_missing']) && $has_missing) {
        // Without updates to install, packages of the list that are missing are tried again.
        // So a package that waited for a build for a new Python version arrives without anyone checking by hand
        mark_job_started($id, 'apply');
        $result = apply_package_list($id, false);
        mark_job_finished($id);

        $is_retried = is_array($result) && get_waiting_package_names($result) !== null;
        $is_ok = $is_ok && $is_retried;

        if ($is_retried)
            $lines[] = 'Missing packages were tried again.';
        else
            $lines[] = 'Missing packages were tried again, some failed, see the log of the instance.';
    }

    // A waiting package that finally got installed is good news, a silent run keeps it to itself as well
    if ($notify && !$is_packages_silent && is_array($result))
        notify_newly_installed($instance, $remembered, $result);

    return ['ok' => $is_ok, 'lines' => $lines];
}

// ========================
// Checking and installing
// ========================

// Looks for newer versions of the packages and of Python itself and stores them in the status, nothing is changed
function check_instance_updates($id) {
    $instance = get_instance($id);

    if ($instance === null)
        return null;

    // A failed check is only remembered as the result of the check, it does not mark the instance itself
    if (!is_index_reachable()) {
        $message = 'Checking for updates needs a connection to the package index.';
        write_log("{$id}.pip", $message, true);

        $failure = ['name' => '', 'requirement' => '', 'reason' => 'network', 'detail' => $message];
        set_status_fields($id, ['check_failures' => [$failure]]);
        return null;
    }

    if (!prepare_runtime_for_task($id, $instance))
        return null;

    write_log("{$id}.pip", 'Checking for updates...');

    try {
        $result = run_package_worker($id, $instance, 'check', true);
    } finally {
        remove_temporary_runtime($id, $instance);
    }

    $python_update = find_runtime_update($instance, $python_error);

    if ($python_update !== null)
        write_log($id, "Python {$python_update['label']} is available.", true);

    // The status only keeps what the page shows of a Python update
    $python_fields = null;

    if ($python_update !== null)
        $python_fields = [
            'version' => $python_update['version'],
            'label' => $python_update['label'],
            'file' => $python_update['file']
        ];

    // Without the list of Python releases (GitHub not reachable) nothing is known about Python.
    // An update found before stays, the error is reported instead of "up to date"
    if ($python_error !== '') {
        $python_fields = read_status($id)['updates']['python'] ?? null;
        write_log($id, "The Python versions could not be checked: {$python_error}", true);
    }

    // The package check failed as a whole when the worker gave no updates or a failure without a package name
    // (no index, a broken run). Its updates are unknown then, not empty
    $packages_error = '';

    foreach ($result['failures'] ?? [] as $failure)
        if ($failure['name'] === '' && $packages_error === '')
            $packages_error = (string)($failure['detail'] ?? '');

    if (!isset($result['updates']) && $packages_error === '')
        $packages_error = 'The package check gave no result, see the pip log of the instance.';

    $updates = ['checked' => time(), 'packages' => $result['updates'] ?? [], 'python' => $python_fields];
    $updates['python_error'] = $python_error;
    $updates['packages_error'] = $packages_error;

    $fields = ['updates' => $updates, 'check_failures' => $result['failures'] ?? []];

    // A check reads the installed versions and dependencies again, without them (worker failed) the old ones stay
    foreach (['installed', 'dependencies'] as $key)
        if (isset($result[$key]))
            $fields[$key] = $result[$key];

    set_status_fields($id, $fields);
    return $updates;
}

// Moves an instance to a newer build of the same Python version (e.g. 3.14.9 for 3.14.1).
// The packages stay compatible within the same Python version. Returns the update, null when nothing was updated.
// An enabled instance runs its stop scripts, gets the new Python extracted and swapped in,
// its packages installed again from the cache and its start scripts run.
// A disabled instance only gets the new archive, it is extracted when the instance is enabled
function update_instance_python($id) {
    $instance = get_instance($id);

    if ($instance === null)
        return null;

    $python_update = find_runtime_update($instance, $error);

    if ($python_update === null) {
        $message = $error !== '' ? $error : 'Python is already up to date.';
        write_log($id, $message, true);

        if ($error !== '')
            set_status_fields($id, ['state' => 'warning', 'message' => $error]);

        return null;
    }

    $old_runtime = $instance['runtime'];
    $ram_dir = get_instance_ram_dir($id);
    $is_enabled = is_instance_enabled($instance);
    write_log($id, "Updating Python to {$python_update['label']}...", true);

    // The new Python is prepared next to the running one, a failed download or extraction changes nothing
    $error = download_runtime($python_update, $id);

    if ($error === null && $is_enabled)
        $error = extract_runtime($python_update['file'], "{$ram_dir}.new", $id);

    if ($error !== null) {
        report_instance_error($id, $error);
        return null;
    }

    // Background scripts of the old Python end before it is replaced, the start scripts run with the new one
    $scripts_stopped = $is_enabled && is_runtime_extracted($id, $instance);

    if ($scripts_stopped)
        run_stop_scripts($id);

    $instances = open_instances($handle, $error, $id);

    if ($instances !== null) {
        $instances[$id]['runtime'] = $python_update['file'];
        $error = save_instances($handle, $instances);
    }

    // The old Python keeps running when the new version could not be stored, its scripts start again
    if ($error !== null) {
        remove_plugin_folder("{$ram_dir}.new");
        report_instance_error($id, $error);

        if ($scripts_stopped)
            run_start_scripts($id);

        return null;
    }

    $instance['runtime'] = $python_update['file'];
    $result = ['ok' => true];

    if ($is_enabled) {
        // The new folder takes the place of the old one before the packages are installed.
        // pip writes the path of the interpreter into the commands of the packages, it has to be the final one
        remove_plugin_folder("{$ram_dir}.old");

        if (is_dir($ram_dir))
            rename($ram_dir, "{$ram_dir}.old");

        rename("{$ram_dir}.new", $ram_dir);
        remove_plugin_folder("{$ram_dir}.old");

        // The packages come from the cache.
        // Anything still missing is downloaded right away when the package index is reachable
        write_log("{$id}.pip", 'Installing the packages again from the local cache...');
        $result = run_package_worker($id, $instance, 'restore', false);
        $result = retry_missing_packages($id, $instance, $result);
        store_package_result($id, $result);
        sync_all_commands();
        summarize_failures($id, $result);
    }

    set_status_section_field($id, 'updates', 'python', null);

    // The old archive goes when no instance uses it anymore, unless the Settings keep it.
    // delete_runtime() checks the users itself under the lock of instances.json, an archive still in use is kept
    if (get_setting('remove_unused_runtimes', 'yes') === 'yes' && delete_runtime($old_runtime) === null)
        write_log($id, "The previous Python archive {$old_runtime} is no longer used and was deleted.");

    write_log($id, "Python {$python_update['label']} is ready.", true);

    if (!$is_enabled) {
        set_status_fields($id, ['state' => 'disabled', 'message' => '']);
        return $python_update;
    }

    set_package_result_state($id, $result, 'Some packages could not be installed again.');
    run_start_scripts($id);

    return $python_update;
}

// ========================
// Python archives
// ========================

// Replaces a downloaded Python archive with the newest build of its version (Update on the Python Versions tab).
// The new build is downloaded, then every instance that uses the old archive moves over to it.
// Their packages are installed again from the cache, each instance is updated under its own lock.
// The old archive is deleted once nothing uses it anymore. Returns the error message or null
function update_runtime_archive($file_name) {
    if (!is_runtime_downloaded($file_name))
        return 'This Python version is not downloaded.';

    $available = get_available_runtimes(true, $error);

    if ($available === null)
        return $error;

    $newer = find_newer_build($file_name, $available);
    $old = parse_runtime_file_name($file_name);

    if ($newer === null)
        return "Python {$old['version']} is already the newest build of its version.";

    // A rebuild of the same version names the build of the old archive as well, otherwise both would read the same
    $old_version = $old['version'];

    if ($newer['version'] === $old['version'])
        $old_version = "{$old['version']} (build {$old['build']})";

    write_log(python_versions_log_id, "Updating Python {$old_version} to {$newer['label']}...", true);
    $error = download_runtime($newer, python_versions_log_id);

    if ($error !== null)
        return $error;

    foreach (get_runtime_users($file_name, load_instances()) as $user) {
        write_log(python_versions_log_id, "Moving the instance \"{$user['name']}\" to Python {$newer['label']}...", true);

        $lock = acquire_job_lock_waiting($user['id']);
        mark_job_started($user['id'], 'update_python');
        update_instance_python($user['id']);
        mark_job_finished($user['id']);

        if ($lock !== null)
            release_lock($lock);
    }

    // An instance that could not be moved keeps the old archive, it is only deleted once nothing uses it
    $remaining = get_runtime_users($file_name, load_instances());

    if (!empty($remaining)) {
        $names = implode(', ', array_column($remaining, 'name'));
        $problem = "these instances could not be moved and still use {$old_version}: {$names}";
        return "Python {$newer['label']} is downloaded, but {$problem}. See their logs.";
    }

    // Moving the last instance may have deleted the old archive already (setting Remove Unused Python Versions).
    // Update always removes it, also when that setting keeps unused archives
    $error = is_runtime_downloaded($file_name) ? delete_runtime($file_name) : null;

    if ($error !== null)
        return "Python {$newer['label']} is ready, but Python {$old_version} could not be deleted: {$error}";

    write_log(python_versions_log_id, "Python {$old_version} was replaced by {$newer['label']}.", true);
    return null;
}

// ========================
// Update schedules
// ========================

// Each instance can check for (and install) updates of Python and its packages on its own schedule.
// The schedules become a cron file on the boot drive, which Unraid's update_cron merges into its own cron table

// The script every cron line of the schedules starts
const update_script = emhttp_dir . '/php/run_updates.php';

// Every schedule a person can choose, by its stored name and the label of the dropdown
const schedule_frequencies = [
    'disabled' => 'Schedule Disabled',
    'hourly' => 'Scheduled Hourly',
    'daily' => 'Scheduled Daily',
    'weekly' => 'Scheduled Weekly',
    'monthly' => 'Scheduled Monthly',
    'custom' => 'Custom'
];

// Cron times of the fixed schedules, without the minute, which is set per instance.
// Daily, weekly and monthly runs happen at night (5 o'clock), weekly on Sunday, monthly on the first of the month
const schedule_cron_times = [
    'hourly' => '* * * *',
    'daily' => '5 * * *',
    'weekly' => '5 * * 0',
    'monthly' => '5 1 * *'
];

// The five fields of a cron time in their order, with the values each one accepts.
// Day of week takes 0 and 7 for Sunday.
const cron_field_limits = [
    ['name' => 'minute', 'min' => 0, 'max' => 59],
    ['name' => 'hour', 'min' => 0, 'max' => 23],
    ['name' => 'day of month', 'min' => 1, 'max' => 31],
    ['name' => 'month', 'min' => 1, 'max' => 12],
    ['name' => 'day of week', 'min' => 0, 'max' => 7]
];

// Checks a cron time, returns why it is not valid or null when it is.
// It needs exactly five fields separated by one space, the cron of Unraid knows no seconds or years.
// A field is a comma list of parts. A part is "*", a number or a range "a-b".
// "*" and a range may end with a step "/n". Names (MON, JAN) and shortcuts (@daily) are not accepted.
// The same function exists in JS under the same name, both give the same answers.
function validate_cron_expression($expression) {
    if (!is_string($expression) || preg_match('/^\S+( \S+){4}$/D', $expression) !== 1)
        return 'A cron time needs exactly five fields separated by a space, e.g. 0 4 * * *.';

    foreach (explode(' ', $expression) as $index => $field) {
        $limits = cron_field_limits[$index];
        $position = $index + 1;
        $field_error = "Field {$position} ({$limits['name']}) must be *, a number from {$limits['min']} to {$limits['max']}, a range like 1-5, a list like 1,15 or a step like */15.";

        foreach (explode(',', $field) as $part) {
            // Group 1 is "*", groups 2 and 3 are a number or a range, group 4 is the step
            if (preg_match('#^(?:(\*)|(\d+)(?:-(\d+))?)(?:/(\d+))?$#D', $part, $match) !== 1)
                return $field_error;

            $is_star = ($match[1] ?? '') === '*';
            $has_range = ($match[3] ?? '') !== '';
            $step = ($match[4] ?? '') !== '' ? (int)$match[4] : null;

            // A step only follows "*" or a range and lies between 1 and the largest value of the field
            if ($step !== null && (!($is_star || $has_range) || $step < 1 || $step > $limits['max']))
                return $field_error;

            if ($is_star)
                continue;

            // A range runs forward and stays inside the values of the field
            $start = (int)$match[2];
            $end = $has_range ? (int)$match[3] : $start;

            if ($start < $limits['min'] || $end > $limits['max'] || $start > $end)
                return $field_error;
        }
    }

    return null;
}

// Writes the cron file of the schedules and lets Unraid reload its cron table, returns the error message or null.
// The file is removed when no instance runs on a schedule
function apply_update_schedules($instances) {
    $lines = [];
    $index = 0;
    $script = update_script;

    foreach ($instances as $id => $instance) {
        $checks_python = ($instance['python_updates'] ?? 'disabled') !== 'disabled';
        $checks_packages = ($instance['package_updates'] ?? 'disabled') !== 'disabled';

        if ((!$checks_python && !$checks_packages) || !is_valid_instance_id((string)$id))
            continue;

        // Each instance starts at another minute.
        // So several instances on the same schedule never run pip at the same moment
        $minute = (15 + $index * 7) % 60;
        $index++;

        // A fixed schedule gets its minute, a custom one is used as typed. Anything else has no cron line
        $frequency = (string)($instance['schedule'] ?? 'disabled');
        $custom_time = $instance['schedule_custom'] ?? '';
        $cron_time = '';

        if ($frequency === 'custom' && validate_cron_expression($custom_time) === null)
            $cron_time = $custom_time;
        elseif (array_key_exists($frequency, schedule_cron_times)) {
            $fixed_time = schedule_cron_times[$frequency];
            $cron_time = "{$minute} {$fixed_time}";
        }

        if ($cron_time !== '')
            $lines[] = "{$cron_time} /usr/bin/php {$script} --scheduled {$id} > /dev/null 2>&1";
    }

    if (empty($lines))
        @unlink(cron_file);
    else {
        // The last line needs its line break. Unraid joins the cron files of every plugin,
        // a line without one would run into the first line of the next file.
        // This is the one file that ends with a line break on purpose
        $plugin_name = plugin_name;
        $cron_lines = implode("\n", $lines);

        if (file_put_contents(cron_file, "# Generated cron schedule for {$plugin_name}\n{$cron_lines}\n") === false)
            return 'Could not write the cron schedule.';
    }

    // update_cron collects the cron files of every plugin on the boot drive into the cron table of the system
    if (is_executable('/usr/local/sbin/update_cron'))
        exec('/usr/local/sbin/update_cron 2>&1');

    return null;
}