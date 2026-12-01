<?
// Basics used by every file of the plugin: paths, text, answers to the page, files and running programs.
// It must not declare write_log(): web_pre_save_hook.php loads this file inside Unraid's /update.php,
// which has its own write_log().

// Locks, writing a file in one piece and JSON files, the same file in every plugin of the author.
// Every file of the plugin requires helper_basics.php and gets these functions with it.
require_once __DIR__ . '/defaults/helper_files.php';

// ========================
// Paths
// ========================

// The name of the plugin as Unraid knows it and the name shown to people. Every path below is built from plugin_name.
// PHP cannot interpolate constants into strings, constant expressions join them with a dot instead
const plugin_name = 'python.toolkit';
const plugin_title = 'Python Toolkit';

// Everything on the boot drive survives a reboot, the json file, the cfg file, the downloaded Python versions, the
// list of every known Python build and the data of every instance (wheel cache, scripts)
const config_dir = '/boot/config/plugins/' . plugin_name;
const instances_file = config_dir . '/instances.json';
const cfg_file = config_dir . '/' . plugin_name . '.cfg';
const cron_file = config_dir . '/update_schedule.cron';
const known_builds_file = config_dir . '/known_builds.json';
const runtimes_dir = config_dir . '/runtimes';
const instances_dir = config_dir . '/instances';

// The plugin itself and everything that runs lives in RAM and is rebuilt at every boot. On a USB flash drive the
// boot drive is FAT32 and cannot execute anything, so every instance is extracted into its own folder below ram_dir.
// An internal boot drive is handled the same way, nothing ever runs from /boot
const emhttp_dir = '/usr/local/emhttp/plugins/' . plugin_name;
const worker_script = emhttp_dir . '/scripts/package_worker.py';
const ram_dir = '/opt/' . plugin_name;

// Logs, status files, job files and locks only matter for the current boot
const temp_dir = '/tmp/' . plugin_name;
const logs_dir = temp_dir . '/logs';
const status_dir = temp_dir . '/status';
const jobs_dir = temp_dir . '/jobs';
const locks_dir = temp_dir . '/locks';
const work_dir = temp_dir . '/work';

// The log of the Python versions: downloads, updates and deletions of archives.
// It also keeps the line about a removed instance, whose own logs are deleted with it
const python_versions_log_id = 'python_versions';

// Jobs are started from php-fpm, which may run without a PATH.
// Every program the plugin starts (curl, tar, rm) and every script of an instance needs the usual search path
if ((string)getenv('PATH') === '')
    putenv('PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin');

// Creates a folder with all its parents when it does not exist yet, true when it exists afterwards
function ensure_dir($path, $mode = 0755) {
    if (is_dir($path))
        return true;

    return @mkdir($path, $mode, true) || is_dir($path);
}

// Creates every folder of the RAM and boot drive layout, called before anything is written
function ensure_plugin_dirs() {
    $boot_drive_dirs = [config_dir, runtimes_dir, instances_dir];
    $ram_dirs = [ram_dir, temp_dir, logs_dir, status_dir, jobs_dir, locks_dir, work_dir];

    foreach (array_merge($boot_drive_dirs, $ram_dirs) as $dir)
        ensure_dir($dir);
}

// ========================
// Text
// ========================

// Counts the characters (not bytes) of a valid UTF-8 string, works without the mbstring extension
function count_characters($value) {
    return preg_match_all('/./us', $value);
}

// Accepts the URL of a package index: http or https, a host and a path without spaces, quotes or shell characters
function is_valid_index_url($url) {
    $pattern = '#^https?://[A-Za-z0-9.\-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~%/+\-]*)?$#D';
    return is_string($url) && preg_match($pattern, $url) === 1;
}

// True if the text starts with the given prefix.
// str_starts_with() only exists from PHP 8 on and Unraid 6.9 runs PHP 7.4
function text_starts_with($text, $prefix) {
    return strncmp((string)$text, $prefix, strlen($prefix)) === 0;
}

// Wraps a value in single quotes for a shell command, so it reaches the command as one literal word.
// escapeshellarg() is not used, under the default "C" locale of PHP 8 it drops every non ASCII character
function quote_shell_arg($value) {
    $escaped_value = str_replace("'", "'\\''", (string)$value);
    return "'{$escaped_value}'";
}

// ========================
// Requests of the page
// ========================

// Reads a posted value as text.
// Anything that is not a plain value (an array from a crafted request) counts as missing
function get_post_text($key, $default = '') {
    $value = $_POST[$key] ?? $default;
    return is_scalar($value) ? (string)$value : $default;
}

// Reads a query value as text, the GET counterpart of get_post_text()
function get_query_text($key, $default = '') {
    $value = $_GET[$key] ?? $default;
    return is_scalar($value) ? (string)$value : $default;
}

// Sends a JSON answer to the browser and ends the request
function send_json($data) {
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// Sends the standard error answer of every handler
function send_error($message) {
    send_json(['success' => false, 'error' => $message]);
}

// ========================
// Files and folders
// ========================

// Size of everything below a folder in bytes. du is far faster than PHP for the ~15,000 files of an instance
function get_folder_size($path) {
    if (!is_dir($path))
        return 0;

    run_process(['du', '-sb', $path], $output);
    return preg_match('/^(\d+)\t/m', $output, $matches) === 1 ? (int)$matches[1] : 0;
}

// Lists a directory's entries without . and .., empty when it cannot be read
function list_directory_entries($directory) {
    $entries = is_dir($directory) ? @scandir($directory) : false;

    if ($entries === false)
        return [];

    return array_values(array_diff($entries, ['.', '..']));
}

// Removes a folder with everything inside, only below the folders of this plugin, anything else is refused
function remove_plugin_folder($path) {
    $real_path = realpath($path);

    if ($real_path === false)
        return true;

    $allowed_roots = [config_dir, ram_dir, temp_dir];
    $is_allowed = false;

    foreach ($allowed_roots as $root)
        if (text_starts_with($real_path, "{$root}/"))
            $is_allowed = true;

    if (!$is_allowed)
        return false;

    return run_process(['rm', '-rf', $real_path], $output) === 0;
}

// ========================
// Running programs
// ========================

// Runs a program with an argument list (never through a shell) and returns its exit code.
// The output goes into $output. With a log file the output is appended to that file instead, while the program runs
function run_process($arguments, &$output = null, $environment = null, $log_file = null) {
    $output = '';

    // 0 is the input of the program (nothing), 1 its output and 2 its errors, which go where the output goes
    $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]];

    if ($log_file !== null)
        $descriptors[1] = ['file', $log_file, 'a'];

    $process = proc_open($arguments, $descriptors, $pipes, null, $environment);

    if (!is_resource($process))
        return -1;

    if ($log_file === null) {
        $output = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
    }

    return proc_close($process);
}

// Runs a program with an argument list and returns its exit code, used when pip runs from a terminal.
// Its output is shown in the terminal while it runs, the same output is appended to a log file
function run_process_to_terminal($arguments, $environment, $log_file) {
    $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]];
    $process = proc_open($arguments, $descriptors, $pipes, null, $environment);

    if (!is_resource($process))
        return -1;

    $log_handle = fopen($log_file, 'a');

    while (!feof($pipes[1])) {
        $chunk = fread($pipes[1], 8192);

        if ($chunk === false || $chunk === '')
            continue;

        fwrite(STDOUT, $chunk);

        if ($log_handle)
            fwrite($log_handle, $chunk);
    }

    fclose($pipes[1]);

    if ($log_handle)
        fclose($log_handle);

    return proc_close($process);
}