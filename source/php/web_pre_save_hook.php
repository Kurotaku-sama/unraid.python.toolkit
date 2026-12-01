<?
// Runs inside Unraid's /update.php right before the Settings form is written to the cfg file
// The package index URLs are checked here, an invalid entry is dropped instead of reaching pip. Everything else of
// the form only holds values of dropdowns
// Only helper_basics.php may be loaded here: /update.php declares its own write_log(), a helper that declares one as
// well (helper_jobs.php) ends the request with a fatal error before anything is saved

require_once __DIR__ . '/helper_basics.php';

if (isset($_POST['index_url'])) {
    // A space copied along with the URL is written as %20, as the browser sends it
    $index_url = str_replace(' ', '%20', trim((string)$_POST['index_url']));
    $_POST['index_url'] = is_valid_index_url($index_url) ? rtrim($index_url, '/') : '';
}

if (isset($_POST['extra_index_urls'])) {
    // Every line of the editor is one URL, a space inside a line is written as %20.
    // The cfg file keeps the URLs on one line separated by a space, which no URL contains after that.
    // Invalid ones are dropped and a / at the end is removed
    $lines = preg_split('/\r?\n/', (string)$_POST['extra_index_urls']);
    $valid_urls = [];

    foreach ($lines as $line) {
        $url = str_replace(' ', '%20', trim($line));

        if (is_valid_index_url($url))
            $valid_urls[] = rtrim($url, '/');
    }

    $_POST['extra_index_urls'] = implode(' ', array_unique($valid_urls));
}

// Unraid writes every field with a value into the cfg file, these select boxes only know yes and no
$yes_no_keys = [
    'remove_unused_runtimes',
    'update_inactive_instances',
    'remember_open_instances',
    'separate_disabled_instances',
    'package_search_includes_dependencies',
    'package_search_includes_notes',
    'limit_package_list_height',
    'refresh_processes_automatically',
    'notify_boot_problems',
    'notify_missing_wheels',
    'notify_script_errors'
];

foreach ($yes_no_keys as $key)
    if (isset($_POST[$key]) && !in_array($_POST[$key], ['yes', 'no'], true))
        $_POST[$key] = 'no';

// The instance sorting is a field with a direction, anything else falls back to the default, newest Python first
$instance_sort_pattern = '/^(created|name|version):(asc|desc)$/D';

if (isset($_POST['instance_sorting']) && preg_match($instance_sort_pattern, (string)$_POST['instance_sorting']) !== 1)
    $_POST['instance_sorting'] = 'version:desc';

// The refresh interval is whole seconds from 1 to 60, anything else becomes the nearest allowed value
if (isset($_POST['processes_refresh_interval']))
    $_POST['processes_refresh_interval'] = (string)min(60, max(1, (int)$_POST['processes_refresh_interval']));

// The default package sorting is a column of the package list with a direction, or empty for the order of the list
$package_sort_pattern = '/^(name|version|installed|dependencies|installed_on|updated_on|notes):(asc|desc)$/D';
$package_sorting = (string)($_POST['default_package_sorting'] ?? '');

if ($package_sorting !== '' && preg_match($package_sort_pattern, $package_sorting) !== 1)
    $_POST['default_package_sorting'] = '';