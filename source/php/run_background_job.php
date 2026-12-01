<?
// Runs one background job, started by start_job() with the path of its job file. CLI only

if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_packages.php';
require_once __DIR__ . '/helper_python_versions.php';
require_once __DIR__ . '/helper_updates.php';

$job_file = $argv[1] ?? '';

// Only job files of this plugin are accepted, the file is removed right after it was read
if (!text_starts_with((string)realpath($job_file), jobs_dir . '/'))
    exit(1);

$job = json_decode((string)file_get_contents($job_file), true);
$is_valid_job = is_array($job) && is_valid_job_key($job['key'] ?? '');

if (!$is_valid_job || !array_key_exists((string)($job['type'] ?? ''), job_labels)) {
    @unlink($job_file);
    exit(1);
}

$type = $job['type'];
$key = $job['key'];
$params = is_array($job['params'] ?? null) ? $job['params'] : [];

// start_job() reserved the instance for this job and released the lock right after starting it.
// So the lock is free in a moment. Waiting also covers a schedule or pip in a terminal that took the lock
// in between, this job then runs after it instead of being lost
$lock = acquire_job_lock_waiting($key);

// The job file stays until the lock is taken, mark_job_finished() of a task before keeps the label of this job then
@unlink($job_file);

if ($lock === null)
    exit(1);

mark_job_started($key, $type);

// Jobs of the Python versions belong to no instance and write into the log of the plugin
$log_id = $key === runtimes_job_key ? python_versions_log_id : $key;

// The job runs to its end even when the page that started it is closed
ignore_user_abort(true);
set_time_limit(0);

try {
    switch ($type) {
        case 'download_runtime':
            $entry = find_available_runtime((string)($params['file'] ?? ''), $error);
            $error = $entry === null ? $error : download_runtime($entry, python_versions_log_id);

            set_status_fields(runtimes_job_key, ['message' => $error ?? '']);
            break;

        case 'update_runtime':
            $error = update_runtime_archive((string)($params['file'] ?? ''));

            set_status_fields(runtimes_job_key, ['message' => $error ?? '']);
            break;

        // A migration with the same Python version copies the wheel cache of the copied instance first
        case 'create':
            $wheels_source = (string)($params['copy_wheels_from'] ?? '');

            if (is_valid_instance_id($wheels_source) && get_instance($wheels_source) !== null) {
                $source_wheels = get_instance_wheels_dir($wheels_source);
                $new_wheels = get_instance_wheels_dir($key);
                ensure_dir($new_wheels);

                foreach (list_directory_entries($source_wheels) as $wheel)
                    @copy("{$source_wheels}/{$wheel}", "{$new_wheels}/{$wheel}");
            }

            create_instance($key);
            break;

        // Restore on the page sets up a running instance again, its start scripts run as after a boot
        case 'restore':
        case 'start':
            start_instance($key, true);
            break;

        case 'stop':
            stop_instance($key);
            break;

        case 'apply':
            apply_package_list($key, false);
            break;

        case 'upgrade':
            apply_package_list($key, true);
            break;

        case 'check':
            check_instance_updates($key);
            break;

        // Installs what the last check found. The newer Python comes first,
        // it installs the packages again from the cache. The package update follows on top
        case 'update_all':
            if ((read_status($key)['updates']['python'] ?? null) !== null)
                update_instance_python($key);

            apply_package_list($key, true);
            break;

        case 'script':
            if (is_valid_script_name($params['name'] ?? ''))
                run_instance_script($key, $params['name']);
            break;

        case 'remove':
            $error = remove_instance($key);

            if ($error !== null)
                report_instance_error($key, $error);
            break;
    }
} catch (Throwable $error) {
    write_log($log_id, "Unexpected error: {$error->getMessage()}", true);

    if (is_valid_instance_id($key))
        set_status_fields($key, ['state' => 'error', 'message' => 'An unexpected error happened, see the log.']);
}

// A removed instance has no status left to clear (removed by this job, or by one this job waited for).
// Writing it would only create the status file again
if ($key === runtimes_job_key || get_instance($key) !== null)
    mark_job_finished($key);

release_lock($lock);