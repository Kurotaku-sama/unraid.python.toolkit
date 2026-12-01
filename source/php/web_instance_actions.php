<?
// Web endpoint of instance_list.js: loading, creating, saving, enabling and disabling instances.
// It also starts every job of an instance (updates, restore, remove, running a script).
// A job runs in the background, job_monitor.js polls get_jobs for its progress

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_commands.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_python_versions.php';
require_once __DIR__ . '/helper_updates.php';

// Settings a migration copies from the instance it copies, everything the form of a new instance does not set itself
const migrated_setting_keys = [
    'aliases',
    'package_commands',
    'python_updates',
    'package_updates',
    'schedule',
    'schedule_custom'
];

// The job each action of the Updates dialog starts
const update_action_jobs = [
    'check_updates' => 'check',
    'update_packages' => 'upgrade',
    'update_all' => 'update_all'
];

$action = get_post_text('action');

switch ($action) {
    case 'get_list':
        send_json(handle_get_list());
        break;

    case 'get_item':
        [$id, $instance] = require_posted_instance();
        send_json(['success' => true, 'instance' => build_instance_view($id, $instance, load_instances())]);
        break;

    case 'get_jobs':
        send_json(handle_get_jobs());
        break;

    case 'suggest_commands':
        $minor = get_post_text('minor');

        // Only a minor version like 3.14 is accepted, it becomes part of the suggested command names
        if (preg_match('/^3\.[0-9]{1,2}$/D', $minor) !== 1)
            send_error('Invalid Python version.');

        send_json(array_merge(['success' => true], suggest_command_names($minor, load_instances())));
        break;

    case 'create':
        send_json(handle_create());
        break;

    case 'save_settings':
        send_json(handle_save_settings());
        break;

    case 'make_default':
        send_json(handle_make_default());
        break;

    case 'check_updates':
    case 'update_packages':
    case 'update_all':
        [$id, $instance] = require_posted_instance();
        stop_on_error(start_job(update_action_jobs[$action], $id));
        send_json(['success' => true]);
        break;

    case 'restore':
        [$id, $instance] = require_posted_instance();

        if (!is_instance_enabled($instance))
            send_error('This instance is disabled, enable it in its Settings tab to start it.');

        stop_on_error(start_job('restore', $id));
        send_json(['success' => true]);
        break;

    case 'remove':
        [$id, $instance] = require_posted_instance();

        if ((int)get_post_text('revision') !== (int)($instance['revision'] ?? 0))
            stop_on_error('conflict');

        stop_on_error(start_job('remove', $id));
        send_json(['success' => true]);
        break;

    case 'run_script':
        [$id, $instance] = require_posted_instance();
        $name = get_post_text('name');

        if (!is_valid_script_name($name))
            send_error('Unknown script.');

        if (!is_instance_enabled($instance) || !is_runtime_extracted($id, $instance))
            send_error('Scripts only run while the instance is enabled and its Python is running.');

        stop_on_error(start_job('script', $id, ['name' => $name]));
        send_json(['success' => true]);
        break;

    default:
        send_error('Unknown action.');
}

// Returns every instance in the order of the list, plus what the page needs once
function handle_get_list() {
    $views = [];
    $instances = sort_instances(load_instances());

    foreach ($instances as $id => $instance)
        $views[] = build_instance_view($id, $instance, $instances);

    return [
        'success' => true,
        'instances' => $views,
        'script_info' => instance_scripts
    ];
}

// Returns what the page polls: the progress of the running jobs and what changed elsewhere
function handle_get_jobs() {
    $instances = load_instances();
    $jobs = [];

    // Per instance, and for the Python downloads: whether a job runs, its label and the last log lines
    foreach (array_merge([runtimes_job_key], array_keys($instances)) as $key) {
        $job = read_status($key)['job'] ?? null;
        $job_age = time() - (int)($job['started'] ?? 0);

        // A job that died without cleaning up (e.g. a restart of php-fpm) leaves its label behind.
        // The free lock tells. The first seconds are left out:
        // a job marks itself as started before its process has taken the lock
        if ($job !== null && !is_job_running($key) && $job_age > job_start_grace_seconds) {
            mark_job_finished($key);
            $job = null;
        }

        if ($job === null) {
            $jobs[$key] = ['running' => false, 'label' => '', 'type' => '', 'log_tail' => []];
            continue;
        }

        // The last log lines are the progress shown below a running job, taken from the log written last.
        // A script job writes into the logs of the scripts, every other job into the instance and pip log
        $log_ids = [python_versions_log_id];

        if ($key !== runtimes_job_key) {
            $instance_log_ids = array_keys(get_instance_log_ids($key));
            $is_script_job = ($job['type'] ?? '') === 'script';
            $log_ids = $is_script_job ? array_slice($instance_log_ids, 2) : array_slice($instance_log_ids, 0, 2);
        }

        $log_path = '';
        $newest_time = 0;

        foreach ($log_ids as $log_id) {
            $path = get_log_path($log_id);
            $time = is_file($path) ? filemtime($path) : 0;

            if ($time > $newest_time) {
                $newest_time = $time;
                $log_path = $path;
            }
        }

        // Only the end of the file is read, a log can be large. Its first line may be cut, only the last ones count
        $log_tail = [];

        // The log can be deleted between finding and opening it (Log Actions), then there is no tail
        $handle = $log_path === '' ? false : @fopen($log_path, 'r');

        if ($handle) {
            fseek($handle, max(0, (int)@filesize($log_path) - 8192));
            $content = (string)stream_get_contents($handle);
            fclose($handle);

            foreach (explode("\n", $content) as $line)
                if (rtrim($line) !== '')
                    $log_tail[] = rtrim($line);

            $log_tail = array_slice($log_tail, -6);
        }

        $jobs[$key] = [
            'running' => true,
            'label' => $job['label'] ?? '',
            'type' => $job['type'] ?? '',
            'log_tail' => $log_tail
        ];
    }

    // The running processes of every instance by its id, without the tasks of the plugin
    $process_counts = [];

    foreach (list_python_processes() as $process)
        if ($process['instance'] !== '' && $process['type'] !== 'plugin')
            $process_counts[$process['instance']] = ($process_counts[$process['instance']] ?? 0) + 1;

    // The revisions let the page notice changes of another tab, a terminal or a schedule.
    // Their ids show which instances were added or removed elsewhere
    $revisions = [];

    foreach ($instances as $id => $instance)
        $revisions[$id] = (int)($instance['revision'] ?? 0);

    return [
        'success' => true,
        'jobs' => $jobs,
        'revisions' => (object)$revisions,
        'process_counts' => (object)$process_counts,
        'runtimes_message' => (string)(read_status(runtimes_job_key)['message'] ?? '')
    ];
}

// Adds a new instance and starts the job that downloads and installs its Python
function handle_create() {
    $name = trim(get_post_text('name'));
    $runtime_file = get_post_text('runtime');
    $python_command = trim(get_post_text('python_command'));
    $pip_command = trim(get_post_text('pip_command'));
    $make_default = get_posted_yes_no('make_default', 'no') === 'yes';

    stop_on_error(validate_instance_name($name));

    if (parse_runtime_file_name($runtime_file) === null)
        send_error('Choose a Python version.');

    // A version that is not on the boot drive yet is downloaded by the job first, it has to be in the list
    if (!is_runtime_downloaded($runtime_file) && find_available_runtime($runtime_file, $error) === null)
        send_error($error);

    $instances = open_instances($handle, $error);
    stop_on_error($error);
    stop_on_error(validate_command_names('', $python_command, $pip_command, $instances));

    // A migration copies an existing instance, with the Python version chosen in the form
    $migrate_from = get_post_text('migrate_from');
    $source = $migrate_from === '' ? null : ($instances[$migrate_from] ?? null);

    if ($migrate_from !== '' && $source === null)
        send_error('The instance to migrate from does not exist anymore.');

    // The very first instance is the default one, the general names python3, pip3 etc. belong to it
    $is_default = $make_default || empty($instances);

    if ($is_default)
        foreach ($instances as $other_id => $other)
            $instances[$other_id]['is_default'] = false;

    // The id is random and not used yet. An id of digits only is never used:
    // PHP would turn it into a number as an array key and it would no longer pass as an id
    do
        $new_id = bin2hex(random_bytes(4));
    while (isset($instances[$new_id]) || ctype_digit($new_id));

    $new_instance = build_new_instance($name, $runtime_file, $python_command, $pip_command, $is_default);

    if ($source !== null && get_posted_yes_no('import_packages', 'no') === 'yes')
        $new_instance['packages'] = $source['packages'] ?? [];

    if ($source !== null && get_posted_yes_no('import_settings', 'no') === 'yes')
        foreach (migrated_setting_keys as $key)
            if (array_key_exists($key, $source))
                $new_instance[$key] = $source[$key];

    $instances[$new_id] = $new_instance;
    stop_on_error(save_instances($handle, $instances));

    ensure_dir(get_instance_data_dir($new_id));

    // The scripts of the copied instance are in place before the setup job, which only adds missing ones
    if ($source !== null && get_posted_yes_no('import_scripts', 'no') === 'yes') {
        ensure_dir(get_instance_scripts_dir($new_id));

        foreach (array_keys(instance_scripts) as $script_name) {
            $source_script = get_instance_script_path($migrate_from, $script_name);

            if (is_file($source_script))
                @copy($source_script, get_instance_script_path($new_id, $script_name));
        }
    }

    // With the same Python version the wheel cache of the copied instance fits as it is.
    // The packages are then installed without internet as well, another version downloads its own.
    // The setup job copies it, a large cache on the boot drive would take too long for this request
    $source_minor = parse_runtime_file_name($source['runtime'] ?? '')['minor'] ?? null;
    $is_same_minor = $source_minor !== null && $source_minor === parse_runtime_file_name($runtime_file)['minor'];
    $job_params = [];

    if ($source !== null && get_posted_yes_no('import_packages', 'no') === 'yes' && $is_same_minor)
        $job_params['copy_wheels_from'] = (string)$migrate_from;

    // A new instance starts with a monthly update schedule, it needs its cron line right away
    apply_update_schedules(load_instances());

    // The general names move away from the previous default instance right away
    if ($make_default)
        sync_all_commands();

    stop_on_error(start_job('create', $new_id, $job_params));
    return ['success' => true, 'id' => $new_id];
}

// Saves the Settings tab of an instance. Changing Enabled also starts the job that starts or stops it
function handle_save_settings() {
    [$id, $instance] = require_posted_instance();

    $name = trim(get_post_text('name'));
    $python_command = trim(get_post_text('python_command'));
    $pip_command = trim(get_post_text('pip_command'));
    $is_default = get_posted_yes_no('is_default', 'no') === 'yes';
    $is_enabled = get_posted_yes_no('enabled', 'yes') === 'yes';
    $enabled_changed = $is_enabled !== is_instance_enabled($instance);
    $python_updates = get_post_text('python_updates');
    $package_updates = get_post_text('package_updates');
    $schedule = get_post_text('schedule');

    // A typed cron expression is stored without surrounding space, runs of spaces become one
    $schedule_custom = trim((string)preg_replace('/\s+/', ' ', get_post_text('schedule_custom')));
    $schedule_custom_error = validate_cron_expression($schedule_custom);
    $has_valid_schedule_custom = $schedule_custom_error === null;

    // Every known alias name is stored as on or off, a name the page did not send is off
    $posted_aliases = is_array($_POST['aliases'] ?? null) ? $_POST['aliases'] : [];
    $aliases = [];

    foreach (array_keys(alias_commands) as $alias)
        $aliases[$alias] = ($posted_aliases[$alias] ?? '') === 'yes';

    stop_on_error(validate_instance_name($name));

    if (!array_key_exists($python_updates, update_modes) || !array_key_exists($package_updates, update_modes))
        send_error('Invalid update setting.');

    if (!array_key_exists($schedule, schedule_frequencies))
        send_error('Invalid update setting.');

    if ($schedule === 'custom' && !$has_valid_schedule_custom)
        send_error($schedule_custom_error);

    // Starting or stopping is a task of its own, it cannot run next to another one.
    // The instance is reserved before the change is saved, so no other task can start in between
    $job_lock = null;

    if ($enabled_changed) {
        $job_lock = reserve_job($id, $error);
        stop_on_error($error);
    }

    // The revision the page sends back refuses the change when another browser tab saved in the meantime
    $instances = open_instances($handle, $error, $id, get_post_text('revision'));
    stop_on_error($error);
    stop_on_error(validate_command_names($id, $python_command, $pip_command, $instances));

    if ($is_default)
        foreach ($instances as $other_id => $other)
            $instances[$other_id]['is_default'] = false;

    $instances[$id] = array_merge($instances[$id], [
        'name' => $name,
        'enabled' => $is_enabled,
        'python_command' => $python_command,
        'pip_command' => $pip_command,
        'is_default' => $is_default,
        'aliases' => $aliases,
        'package_commands' => get_posted_yes_no('package_commands', 'yes') === 'yes',
        'python_updates' => $python_updates,
        'package_updates' => $package_updates,
        'schedule' => $schedule,
        'schedule_custom' => $has_valid_schedule_custom ? $schedule_custom : ''
    ]);

    stop_on_error(save_instances($handle, $instances));
    apply_update_schedules(load_instances());

    if ($enabled_changed)
        stop_on_error(start_job($is_enabled ? 'start' : 'stop', $id, [], $job_lock));

    // The default instance may have changed, every instance gets its commands checked again.
    // An instance that was just disabled keeps them until its stop job ran its 6_instance_stopping.sh
    sync_all_commands();

    return [
        'success' => true,
        'command_problems' => read_status($id)['command_problems'] ?? [],
        'job_started' => $enabled_changed
    ];
}

// Makes an instance the default one, the general names python3, pip3 etc. move to it
function handle_make_default() {
    [$id] = require_posted_instance();

    $instances = open_instances($handle, $error, $id, get_post_text('revision'));
    stop_on_error($error);

    // Exactly one instance is the default, every other one loses the flag
    foreach ($instances as $other_id => $other)
        $instances[$other_id]['is_default'] = (string)$other_id === $id;

    stop_on_error(save_instances($handle, $instances));
    sync_all_commands();

    return ['success' => true, 'command_problems' => read_status($id)['command_problems'] ?? []];
}

// Brings an instance into the shape the page renders: its settings plus what is known about it right now.
// Every instance is needed for the names of the instances that hold one of its package commands
function build_instance_view($id, $instance, $instances) {
    $status = read_status($id);
    $is_ready = is_runtime_extracted($id, $instance);

    // An archive name that cannot be read (a damaged entry) shows question marks instead of a version
    $runtime = parse_runtime_file_name($instance['runtime'] ?? '');

    if ($runtime === null)
        $runtime = ['version' => '?', 'minor' => '?', 'prerelease' => false];

    // A disabled instance is always shown as disabled.
    // An enabled one shows its last state, or whether its Python runs when nothing happened since the boot
    $state = 'disabled';

    if (is_instance_enabled($instance))
        $state = (string)($status['state'] ?? ($is_ready ? 'ready' : 'not_ready'));

    // Whether each script holds a command, the Scripts tab marks the ones that do something
    $scripts = [];

    foreach (array_keys(instance_scripts) as $name) {
        $path = get_instance_script_path($id, $name);
        $scripts[$name] = is_file($path) && script_has_commands((string)file_get_contents($path));
    }

    return [
        'id' => $id,
        'name' => (string)($instance['name'] ?? $id),
        'runtime' => (string)($instance['runtime'] ?? ''),
        'version' => $runtime['version'],
        'minor' => $runtime['minor'],
        'prerelease' => $runtime['prerelease'],
        'end_of_life' => $runtime['minor'] !== '?' && is_minor_end_of_life($runtime['minor']),
        'python_command' => (string)($instance['python_command'] ?? ''),
        'pip_command' => (string)($instance['pip_command'] ?? ''),
        'is_default' => !empty($instance['is_default']),
        'aliases' => (object)($instance['aliases'] ?? []),
        'package_commands' => (bool)($instance['package_commands'] ?? true),
        'enabled' => is_instance_enabled($instance),
        'python_updates' => (string)($instance['python_updates'] ?? 'disabled'),
        'package_updates' => (string)($instance['package_updates'] ?? 'disabled'),
        'schedule' => (string)($instance['schedule'] ?? 'disabled'),
        'schedule_custom' => (string)($instance['schedule_custom'] ?? ''),
        'packages' => array_values($instance['packages'] ?? []),
        'package_dates' => (object)load_json(get_instance_package_dates_path($id)),
        'revision' => (int)($instance['revision'] ?? 0),
        'timestamp_added' => (int)($instance['timestamp_added'] ?? 0),
        'runtime_ready' => $is_ready,
        'runtime_downloaded' => is_runtime_downloaded($instance['runtime'] ?? ''),
        'scripts' => $scripts,
        'ram_size' => $is_ready ? get_folder_size(get_instance_ram_dir($id)) : 0,
        'boot_size' => get_folder_size(get_instance_data_dir($id)),
        'package_command_states' => $is_ready ? get_package_command_states($id, $instances) : [],
        'status' => [
            'state' => $state,
            'message' => (string)($status['message'] ?? ''),
            'failures' => $status['failures'] ?? [],
            'missing_wheels' => $status['missing_wheels'] ?? [],
            'installed' => (object)($status['installed'] ?? []),
            'dependencies' => (object)($status['dependencies'] ?? []),
            'cache' => $status['cache'] ?? null,
            'updates' => $status['updates'] ?? null,
            'check_failures' => $status['check_failures'] ?? [],
            'command_problems' => $status['command_problems'] ?? [],
            'script_runs' => (object)($status['scripts'] ?? [])
        ]
    ];
}