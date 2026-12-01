<?
// Settings, logs, notifications, status files and background jobs: what the plugin is set to, what it is doing
// and what it reports

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';

// parse_plugin_cfg() of Unraid reads the cfg file of a plugin with default.cfg filled in for every missing setting.
// The web pages already have it, the scripts started on the command line load it here
if (!function_exists('parse_plugin_cfg')) {
    $docroot = $docroot ?? '/usr/local/emhttp';
    require_once '/usr/local/emhttp/webGui/include/Wrappers.php';
}

// ========================
// Settings
// ========================

// Returns one setting of the Settings page, the default when it is missing.
// The cfg file is read once per process
function get_setting($key, $default = '') {
    static $settings = null;

    if ($settings === null)
        $settings = parse_plugin_cfg(plugin_name);

    return (string)($settings[$key] ?? $default);
}

// ========================
// Package indexes
// ========================

// Returns the main package index, PyPI unless another one is set on the Settings page
function get_index_url() {
    $url = trim(get_setting('index_url'));
    return is_valid_index_url($url) ? rtrim($url, '/') : 'https://pypi.org/simple';
}

// Tells whether the main package index answers, the same way pip would reach it.
// Pings say nothing about a blocked or broken index.
// So the index itself is asked for the page of pip, which every index holds
function is_index_reachable() {
    static $is_reachable = null;

    if ($is_reachable !== null)
        return $is_reachable;

    // curl only prints the HTTP status code of the answer
    $index_url = get_index_url();
    $curl_options = ['-s', '-o', '/dev/null', '-w', '%{http_code}', '--max-time', '10', '-L'];
    $exit_code = run_process(array_merge(['curl'], $curl_options, ["{$index_url}/pip/"]), $output);
    $is_reachable = $exit_code === 0 && trim($output) === '200';

    return $is_reachable;
}

// Returns the environment every pip call of the worker runs with: the package indexes of the Settings page,
// no questions, no version nag, no warning about running as root and no HTTP cache in RAM
function get_pip_environment() {
    $environment = getenv();
    $environment['HOME'] = '/root';
    $environment['PIP_INDEX_URL'] = get_index_url();
    $environment['PIP_DISABLE_PIP_VERSION_CHECK'] = '1';
    $environment['PIP_NO_INPUT'] = '1';
    $environment['PIP_NO_CACHE_DIR'] = '1';
    $environment['PIP_PROGRESS_BAR'] = 'off';
    $environment['PIP_ROOT_USER_ACTION'] = 'ignore';
    $environment['PIP_BREAK_SYSTEM_PACKAGES'] = '1';
    $environment['PYTHONIOENCODING'] = 'utf-8';

    // The additional package indexes of the Settings page, invalid entries are left out
    $extra_urls = preg_split('/\s+/', trim(get_setting('extra_index_urls')), -1, PREG_SPLIT_NO_EMPTY);
    $extra_urls = array_filter($extra_urls, 'is_valid_index_url');

    if (!empty($extra_urls))
        $environment['PIP_EXTRA_INDEX_URL'] = implode(' ', $extra_urls);
    else
        unset($environment['PIP_EXTRA_INDEX_URL']);

    // The certificate bundle of the system, the bundled OpenSSL of a standalone build looks for it elsewhere
    $needs_certificates = !isset($environment['SSL_CERT_FILE']) && !file_exists('/etc/ssl/cert.pem');

    if ($needs_certificates && file_exists('/etc/ssl/certs/ca-certificates.crt'))
        $environment['SSL_CERT_FILE'] = '/etc/ssl/certs/ca-certificates.crt';

    return $environment;
}

// ========================
// Logs
// ========================

// Every instance has several logs, each one a file of its own: the instance itself (its id),
// its packages (id.pip) and each of its scripts (id.<script name>). The plugin has one log of its own

// The largest size of a log file, so RAM never fills up with logs
const max_log_size = 5 * 1024 * 1024;

// Returns the log file of a log id
function get_log_path($log_id) {
    return logs_dir . "/{$log_id}.log";
}

// Returns the log ids of an instance with the name of each part, in the order the Logs tab lists them
function get_instance_log_ids($id) {
    $log_ids = [$id => 'Instance', "{$id}.pip" => 'pip'];

    foreach (array_keys(instance_scripts) as $name)
        $log_ids["{$id}.{$name}"] = $name;

    return $log_ids;
}

// Appends a line with time stamp to a log, important lines additionally go to the syslog
function write_log($log_id, $text, $to_syslog = false) {
    ensure_dir(logs_dir);
    $path = get_log_path($log_id);
    clearstatcache(true, $path);

    // A log past its largest size drops its oldest half first
    if (is_file($path) && filesize($path) > max_log_size) {
        $kept = substr((string)file_get_contents($path), -intdiv(max_log_size, 2));

        // The kept part starts at the next full line
        $line_start = strpos($kept, "\n");

        if ($line_start !== false)
            $kept = substr($kept, $line_start + 1);

        file_put_contents($path, $kept, LOCK_EX);
    }

    $time = date('Y-m-d H:i:s');
    file_put_contents($path, "[{$time}] {$text}\n", FILE_APPEND | LOCK_EX);

    if ($to_syslog) {
        // The syslog names the instance, not the part of its log
        $instance_id = explode('.', $log_id)[0];

        openlog(plugin_name, LOG_PID, LOG_USER);
        syslog(LOG_INFO, $log_id === python_versions_log_id ? $text : "[{$instance_id}] {$text}");
        closelog();
    }
}

// ========================
// Notifications
// ========================

// Sends an Unraid notification (the bell, and mail or Discord when set up in Unraid)
function send_notification($subject, $description, $importance = 'normal') {
    $notify_script = '/usr/local/emhttp/webGui/scripts/notify';

    if (!is_executable($notify_script))
        return;

    run_process([$notify_script, '-e', plugin_title, '-s', $subject, '-d', $description, '-i', $importance], $output);
}

// Sends a notification only when its event is switched on in the Settings, every event is off by default
function send_event_notification($setting_key, $subject, $description, $importance = 'warning') {
    if (get_setting($setting_key, 'no') === 'yes')
        send_notification($subject, $description, $importance);
}

// ========================
// Background jobs
// ========================

// Everything that takes longer than a moment (downloads, pip, extracting Python) runs as a job:
// its own php process started by run_background_job.php, so the page never waits for it.
// Each instance has one lock, only one job can work on it at a time.
// What a job is doing and what came out of it is kept in a status file in RAM.
// The page reads it to show progress and results

// The script start_job() starts in the background
const job_script = emhttp_dir . '/php/run_background_job.php';

// The lock and status key of everything that belongs to no single instance (downloading Python versions)
const runtimes_job_key = 'runtimes';

// Seconds a job file may wait for its lock, an older one is left over from a process that died
const job_file_max_age = 21600;

// The text the page shows while a job runs, by job type
const job_labels = [
    'download_runtime' => 'Downloading Python...',
    'update_runtime' => 'Updating the Python version...',
    'create' => 'Setting up the instance...',
    'restore' => 'Starting Python and installing the packages...',
    'start' => 'Starting the instance...',
    'stop' => 'Stopping the instance...',
    'apply' => 'Applying the package list...',
    'upgrade' => 'Updating packages...',
    'check' => 'Checking for updates...',
    'update_python' => 'Updating Python...',
    'update_all' => 'Installing updates...',
    'script' => 'Running a script...',
    'remove' => 'Removing the instance...'
];

// Accepts the key of a lock or status file: an instance id or the runtimes key
function is_valid_job_key($key) {
    return $key === runtimes_job_key || is_valid_instance_id($key);
}

// ========================
// Status files
// ========================

// Returns the status file of an instance or of the runtimes
function get_status_path($key) {
    return status_dir . "/{$key}.json";
}

// Reads the status of an instance, empty when nothing happened since the boot
function read_status($key) {
    return load_json(get_status_path($key));
}

// Sets fields of the status under its lock, every other field stays as it is
function set_status_fields($key, $fields) {
    ensure_dir(status_dir);
    $path = get_status_path($key);
    $status = open_locked_json($path, $handle);

    if ($status === null)
        return;

    foreach ($fields as $field => $value)
        $status[$field] = $value;

    write_locked_json($handle, $path, $status, false);
}

// Sets one field inside a section of the status under its lock, e.g. the packages inside updates
function set_status_section_field($key, $section, $field, $value) {
    ensure_dir(status_dir);
    $path = get_status_path($key);
    $status = open_locked_json($path, $handle);

    if ($status === null)
        return;

    $status[$section][$field] = $value;
    write_locked_json($handle, $path, $status, false);
}

// Writes an error into the log of an instance (and the syslog) and shows it as the state of the instance
function report_instance_error($id, $error) {
    write_log($id, $error, true);
    set_status_fields($id, ['state' => 'error', 'message' => $error]);
}

// ========================
// Jobs and locks
// ========================

// Seconds a job counts as starting after start_job() marked it.
// Its background process has not taken the lock yet, but the instance is already taken.
// A job that never got that far (e.g. php-fpm restarted) is given up after that
const job_start_grace_seconds = 10;

// Reserves an instance for a job that is about to start, returns the held lock or null with $error.
// A request that changes instances.json and then starts a job reserves first and passes the lock to start_job().
// So nothing (another tab, a schedule, pip in a terminal) can slip in between the change and its job.
// A job that start_job() just started holds no lock yet for a moment, its mark in the status counts as taken as well
function reserve_job($key, &$error) {
    $error = null;
    $lock = null;

    // The page polls is_job_running(), which holds the free lock for an instant, a few short tries ride that out
    for ($attempt = 0; $attempt < 5 && $lock === null; $attempt++) {
        $lock = acquire_job_lock($key);

        if ($lock === null)
            usleep(20000);
    }

    if ($lock === null) {
        $error = get_job_busy_message($key);
        return null;
    }

    $job = read_status($key)['job'] ?? null;

    if ($job !== null && time() - (int)($job['started'] ?? 0) <= job_start_grace_seconds) {
        release_lock($lock);
        $error = get_job_busy_message($key);
        return null;
    }

    return $lock;
}

// Returns the text of a refusal because a job of that key still runs
function get_job_busy_message($key) {
    if ($key === runtimes_job_key)
        return 'A download or update of a Python version is still running, please wait until it is finished.';

    return 'Another task is still running for this instance, please wait until it is finished.';
}

// Starts a job in the background, returns the error message or null.
// The parameters reach run_background_job.php through a job file.
// A lock from reserve_job() is used and released here, without one the instance is reserved first.
// The background process waits for the lock, so it always runs after the request that reserved it is done
function start_job($type, $key, $params = [], $lock = null) {
    if (!array_key_exists($type, job_labels) || !is_valid_job_key($key)) {
        if ($lock !== null)
            release_lock($lock);

        return 'Unknown job.';
    }

    if ($lock === null)
        $lock = reserve_job($key, $error);

    if ($lock === null)
        return $error;

    ensure_dir(jobs_dir);
    $job_id = bin2hex(random_bytes(8));
    $job_file = jobs_dir . "/{$job_id}.json";

    $job = json_encode(['type' => $type, 'key' => $key, 'params' => $params]);

    if (file_put_contents($job_file, $job) === false) {
        release_lock($lock);
        return 'The task could not be started.';
    }

    // The label is set while the instance is still reserved, so the next reservation sees it right away
    mark_job_started($key, $type);

    $script = quote_shell_arg(job_script);
    $file = quote_shell_arg($job_file);
    exec("nohup /usr/bin/php {$script} {$file} > /dev/null 2>&1 &");

    release_lock($lock);
    return null;
}

// Tells whether a job works on an instance right now
function is_job_running($key) {
    $handle = acquire_job_lock($key);

    if ($handle === null)
        return true;

    release_lock($handle);
    return false;
}

// Takes the lock of an instance without waiting, returns the handle or null when another job holds it.
// The lock file is opened with close on exec (e). A program a job starts (e.g. a Python service started by
// a script) would otherwise inherit the file and hold the lock for as long as it runs
function acquire_job_lock($key) {
    ensure_dir(locks_dir);
    $handle = fopen(locks_dir . "/{$key}.lock", 'ce');

    if (!$handle)
        return null;

    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return null;
    }

    return $handle;
}

// Takes the lock of an instance and waits for a running job to finish, used by the boot and scheduled updates
function acquire_job_lock_waiting($key) {
    ensure_dir(locks_dir);
    $handle = fopen(locks_dir . "/{$key}.lock", 'ce');

    if ($handle)
        flock($handle, LOCK_EX);

    return $handle ?: null;
}

// Marks the status as busy with a job, the page shows its label and disables the buttons of the instance
function mark_job_started($key, $type) {
    $label = array_key_exists($type, job_labels) ? job_labels[$type] : 'Working...';
    set_status_fields($key, ['job' => ['type' => $type, 'label' => $label, 'started' => time()]]);
}

// Marks the job of an instance as finished. A job that was started meanwhile and still waits for the lock
// (its job file is still there) keeps its label, the page would take it for finished otherwise.
// A job file older than job_file_max_age is a leftover of a process that died and does not count
function mark_job_finished($key) {
    foreach (glob(jobs_dir . '/*.json') ?: [] as $job_file) {
        $job = json_decode((string)@file_get_contents($job_file), true);
        $is_waiting = time() - (int)@filemtime($job_file) < job_file_max_age;

        if (is_array($job) && ($job['key'] ?? '') === $key && $is_waiting && isset(job_labels[$job['type'] ?? ''])) {
            mark_job_started($key, $job['type']);
            return;
        }
    }

    set_status_fields($key, ['job' => null]);
}