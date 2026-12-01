<?
// Array events of Unraid, called by the scripts in event/. CLI only
// start (disks_mounted): runs 2_array_started.sh of every enabled instance that is ready. An instance that is still
// starting or waiting for its turn after the boot runs it itself once it is ready
// stopping (stopping): runs 3_array_stopping.sh, everything of Unraid still runs
// unmounting (unmounting_disks): runs 4_array_unmounting.sh, Docker, VMs and shares are stopped, the disks are next
// stopped (stopped): runs 5_array_stopped.sh, the array is stopped
// Unraid waits for the three stop events, each script gets at most script_timeout seconds.
// They run without the lock of the instance, a running task (e.g. pip) must not hold up the array
//
// php /usr/local/emhttp/plugins/python.toolkit/php/run_on_array_event.php start|stopping|unmounting|stopped

if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_python_versions.php';

$event = $argv[1] ?? '';

ignore_user_abort(true);
set_time_limit(0);

// At the start an instance whose lock is free runs right away. One with a running task (e.g. a package update)
// is waited for afterwards, so it does not hold up the instances after it
if ($event === 'start') {
    $busy_ids = [];

    foreach (sort_instances(load_instances()) as $id => $instance) {
        if (!is_instance_enabled($instance))
            continue;

        $lock = acquire_job_lock((string)$id);

        if ($lock === null)
            $busy_ids[] = (string)$id;
        else
            run_array_started_with_lock((string)$id, $lock);
    }

    foreach ($busy_ids as $id)
        run_array_started_with_lock($id, acquire_job_lock_waiting($id));

    exit(0);
}

foreach (sort_instances(load_instances()) as $id => $instance) {
    if (!is_instance_enabled($instance))
        continue;

    if (!is_runtime_extracted($id, $instance))
        continue;

    if ($event === 'stopping')
        run_instance_script($id, '3_array_stopping.sh');
    elseif ($event === 'unmounting')
        run_instance_script($id, '4_array_unmounting.sh');
    elseif ($event === 'stopped') {
        run_instance_script($id, '5_array_stopped.sh');

        // The next array start runs 2_array_started.sh again
        set_status_fields($id, ['array_script_ran' => false]);
    }
}

// Runs 2_array_started.sh of an instance that is ready, under its lock, and releases the lock.
// After a boot an instance has its Python in RAM before its packages. Until start_instance() has set a state
// it is still waiting for its turn, it runs this script itself once it is ready
function run_array_started_with_lock($id, $lock) {
    // The instance is read again, it may have changed while the lock was waited for
    $current = get_instance($id);
    $is_ready = $current !== null && is_instance_enabled($current) && is_runtime_extracted($id, $current);
    $has_started = (read_status($id)['state'] ?? '') !== '';

    // The script runs as a job of the instance, the page shows it and knows why its buttons wait
    if ($is_ready && $has_started) {
        mark_job_started($id, 'script');
        run_array_started_script($id);
        mark_job_finished($id);
    }

    if ($lock !== null)
        release_lock($lock);
}