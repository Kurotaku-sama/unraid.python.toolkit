<?
// Web endpoint of package_editing.js and package_sorting.js: saving the package list and its order, requirements.txt import and export

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_packages.php';
require_once __DIR__ . '/helper_python_versions.php';

// The export is a plain download, it is the one action reached through GET
if (get_query_text('action') === 'export') {
    $instance = get_instance(get_query_text('id'));

    if ($instance === null) {
        http_response_code(404);
        exit;
    }

    $version = parse_runtime_file_name($instance['runtime'] ?? '')['version'] ?? '';
    $plugin_title = plugin_title;
    $lines = ["# Exported from {$plugin_title}, instance \"{$instance['name']}\" (Python {$version})"];

    // One line per package, its note becomes a comment behind it
    foreach ($instance['packages'] ?? [] as $package) {
        $requirement = build_requirement($package);
        $notes = str_replace(["\r", "\n"], ' ', (string)($package['notes'] ?? ''));
        $lines[] = $notes !== '' ? "{$requirement}  # {$notes}" : $requirement;
    }

    // Only letters, numbers, dots and hyphens stay in the file name
    $file_name = preg_replace('/[^A-Za-z0-9.\-]+/', '_', $instance['name']);
    header('Content-Type: text/plain; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"requirements_{$file_name}.txt\"");
    echo implode("\n", $lines);
    exit;
}

switch (get_post_text('action')) {
    case 'parse_requirements':
        $text = get_post_text('text');

        // A requirements.txt of the largest allowed package list stays far below this size
        if (strlen($text) > 262144)
            send_error('The file is too large for a requirements.txt.');

        $packages = parse_requirements_text($text, $skipped);
        send_json(['success' => true, 'packages' => $packages, 'skipped' => $skipped]);
        break;

    case 'save_packages':
        send_json(handle_save_packages());
        break;

    case 'save_package_order':
        send_json(handle_save_package_order());
        break;

    default:
        send_error('Unknown action.');
}

// Saves the package list of an instance and starts the job that installs it
function handle_save_packages() {
    [$id, $instance] = require_posted_instance();

    // A text instead of a list is the error of the first invalid package
    $packages = normalize_package_list(json_decode(get_post_text('packages'), true));

    if (is_string($packages))
        send_error($packages);

    // The instance is reserved before the list is saved, so the apply job is the next task on it.
    // Without the reservation a schedule or pip in a terminal could take the instance in between
    $job_lock = reserve_job($id, $error);
    stop_on_error($error);

    $instances = open_instances($handle, $error, $id, get_post_text('revision'));
    stop_on_error($error);

    $instances[$id]['packages'] = $packages;
    stop_on_error(save_instances($handle, $instances));

    stop_on_error(start_job('apply', $id, [], $job_lock));
    return ['success' => true];
}

// Saves a new order of the package list, nothing is installed
function handle_save_package_order() {
    [$id, $instance] = require_posted_instance();
    $keys = json_decode(get_post_text('keys'), true);

    // A plain list of package keys, every one of them a text
    $is_key_list = is_array($keys) && $keys === array_values($keys);

    if (!$is_key_list || count(array_filter($keys, 'is_string')) !== count($keys))
        send_error('Invalid package order.');

    $instances = open_instances($handle, $error, $id, get_post_text('revision'));
    stop_on_error($error);

    // The order only moves packages, it must name exactly the packages of the stored list, each one once.
    // A list that differs was changed elsewhere since the page started rearranging it
    $packages = $instances[$id]['packages'] ?? [];
    $stored_keys = array_map('strval', array_keys($packages));
    $has_same_count = count($keys) === count($stored_keys);
    $has_every_key = array_diff($stored_keys, $keys) === [];
    $has_no_duplicate = count(array_unique($keys)) === count($keys);

    if (!$has_same_count || !$has_every_key || !$has_no_duplicate)
        stop_on_error('conflict');

    $ordered = [];

    foreach ($keys as $key)
        $ordered[$key] = $packages[$key];

    $instances[$id]['packages'] = $ordered;
    stop_on_error(save_instances($handle, $instances));

    return ['success' => true];
}