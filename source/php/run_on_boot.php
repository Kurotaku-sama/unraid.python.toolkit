<?
// Entry point of the plugin install script, runs at every install, update and boot. CLI only.
// The Python of every enabled instance is extracted into RAM and gets its commands right away.
// So Python is there early in the boot.
// Installing the packages from the cache and running 1_instance_started.sh happens in the background afterwards,
// the boot never waits for it. 2_array_started.sh follows once the array is started (event/disks_mounted).
// After a plugin update, instances that are already in RAM only get their commands refreshed.
// Their packages and scripts are left as they are. Disabled instances are skipped

if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_commands.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_python_versions.php';
require_once __DIR__ . '/helper_updates.php';

ensure_plugin_dirs();

// The background part: starts the given instances one after another, each under its own lock
if (($argv[1] ?? '') === '--restore') {
    ignore_user_abort(true);
    set_time_limit(0);

    foreach (array_slice($argv, 2) as $id) {
        if (!is_valid_instance_id($id))
            continue;

        $lock = acquire_job_lock_waiting($id);
        mark_job_started($id, 'restore');
        start_instance($id, true);
        mark_job_finished($id);

        if ($lock !== null)
            release_lock($lock);
    }

    exit(0);
}

$instances = sort_instances(load_instances());

if (empty($instances)) {
    $plugin_title = plugin_title;
    echo "No Python instances set up yet, open Settings > {$plugin_title} to add one.\n";
    apply_update_schedules([]);
    exit(0);
}

$to_restore = [];

foreach ($instances as $id => $instance) {
    $version = parse_runtime_file_name($instance['runtime'] ?? '')['version'] ?? '?';

    // A disabled instance has neither Python in RAM nor commands, leftovers of an interrupted task are cleared.
    // After a plugin update a task may be working with its Python right now (a package run of a disabled instance).
    // It is left alone then and removes that Python itself when it is done
    if (!is_instance_enabled($instance)) {
        $lock = acquire_job_lock($id);

        if ($lock !== null) {
            remove_plugin_folder(get_instance_ram_dir($id));
            sync_all_commands();
            set_status_fields($id, ['state' => 'disabled', 'message' => '']);
            release_lock($lock);
        }

        echo "{$instance['name']} (Python {$version}): disabled, skipped.\n";
        continue;
    }

    ensure_instance_scripts($id);

    if (is_runtime_extracted($id, $instance)) {
        sync_all_commands();
        echo "{$instance['name']} (Python {$version}): already running, commands refreshed.\n";
        continue;
    }

    // After a plugin update a task may be extracting or replacing this Python right now, it is left to that task
    $lock = acquire_job_lock($id);

    if ($lock === null) {
        echo "{$instance['name']} (Python {$version}): a task is working on it, skipped.\n";
        continue;
    }

    // An archive missing on the boot drive is downloaded again by the background part, it may need the network
    if (!is_runtime_downloaded($instance['runtime'] ?? '')) {
        release_lock($lock);
        $to_restore[] = $id;
        echo "{$instance['name']} (Python {$version}): archive missing, it is downloaded in the background.\n";
        continue;
    }

    write_log($id, "Starting Python {$version} after the boot...", true);
    $error = ensure_runtime_extracted($id, $instance);
    release_lock($lock);

    if ($error !== null) {
        echo "{$instance['name']} (Python {$version}): {$error}\n";
        report_instance_error($id, $error);
        send_event_notification('notify_boot_problems', "{$instance['name']}: Python could not be started", $error);
        continue;
    }

    // The background part marks each instance as busy once it gets to it.
    // A label set now would be taken for a dead job while the instance still waits for the ones before it
    sync_all_commands();
    $to_restore[] = $id;
    echo "{$instance['name']} (Python {$version}): ready, packages are installed in the background.\n";
}

if (!empty($to_restore)) {
    $script = quote_shell_arg(__FILE__);
    $ids = implode(' ', array_map('quote_shell_arg', $to_restore));
    exec("nohup /usr/bin/php {$script} --restore {$ids} > /dev/null 2>&1 &");
}

apply_update_schedules($instances);