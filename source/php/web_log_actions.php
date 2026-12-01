<?
// Web endpoint of log_viewer.js: which logs exist, the content of a view, downloading and deleting logs.
// A view is the Python Versions log, everything, everything of an instance or one part of an instance log.
// Views of several logs are merged by time. Logs live in RAM and cover the current boot only

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_python_versions.php';

// The largest part of a view that is sent to the page, the newest lines are what matters
const max_log_view_size = 524288;

// The view of every log together
const all_logs_source = 'all';

// The download is a plain GET request with the chosen logs as a comma list.
// One log is saved as a text file, several as a zip with one text file per log
if (get_query_text('action') === 'download_logs') {
    $labels = get_view_labels(all_logs_source, all_logs_source);
    $log_ids = [];

    // Only known logs with content are downloaded
    foreach (explode(',', get_query_text('logs')) as $log_id)
        if (isset($labels[$log_id]) && !is_log_empty($log_id))
            $log_ids[] = $log_id;

    // Nothing left to download (deleted meanwhile in another tab). 204 sends no page, the browser stays where it is
    if (empty($log_ids)) {
        http_response_code(204);
        exit;
    }

    // The plugin name with underscores, e.g. python_toolkit, starts the name of the downloaded file
    $file_prefix = str_replace('.', '_', plugin_name);
    $date = date('Y-m-d_H-i');

    if (count($log_ids) === 1) {
        $file_name = preg_replace('/[^A-Za-z0-9.\-]+/', '_', $labels[$log_ids[0]]);
        header('Content-Type: text/plain; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"{$file_prefix}_{$file_name}_{$date}.txt\"");
        echo build_view_text([$log_ids[0] => ''], null, $truncated);
        exit;
    }

    // The zip is built in the RAM folder of the plugin and deleted right after it was sent
    $zip_path = work_dir . '/.logs_' . bin2hex(random_bytes(8)) . '.zip';
    $zip = new ZipArchive();

    if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        http_response_code(500);
        exit;
    }

    // Only letters, numbers, dots and hyphens stay in the names of the files inside.
    // The log id makes each name unique, two instances may have the same name or one that cleans up the same
    foreach ($log_ids as $log_id) {
        $entry_name = preg_replace('/[^A-Za-z0-9.\-]+/', '_', "{$labels[$log_id]}_{$log_id}");
        $zip->addFromString("{$entry_name}.txt", build_view_text([$log_id => ''], null, $truncated));
    }

    $zip->close();
    header('Content-Type: application/zip');
    header("Content-Disposition: attachment; filename=\"{$file_prefix}_logs_{$date}.zip\"");
    header('Content-Length: ' . filesize($zip_path));
    readfile($zip_path);
    @unlink($zip_path);
    exit;
}

switch (get_post_text('action')) {
    case 'get_sources':
        send_json(handle_get_sources());
        break;

    case 'get_log':
        $text = build_view_text(require_posted_view(), max_log_view_size, $truncated);
        send_json(['success' => true, 'content' => $text, 'truncated' => $truncated]);
        break;

    case 'delete_logs':
        send_json(handle_delete_logs());
        break;

    default:
        send_error('Unknown action.');
}

// Returns the views of the dropdown in sections: Python Versions and everything, then every instance with its parts.
// A view without any content is marked as empty. A view of a single log carries its log id for Log Actions
function handle_get_sources() {
    $sections = [];
    $is_versions_empty = is_log_empty(python_versions_log_id);
    $is_everything_empty = $is_versions_empty;

    foreach (sort_instances(load_instances()) as $id => $instance) {
        $version = parse_runtime_file_name($instance['runtime'] ?? '')['version'] ?? '?';
        $entries = [];
        $is_instance_empty = true;

        foreach (get_instance_log_ids($id) as $log_id => $label) {
            $is_empty = is_log_empty($log_id);
            $is_instance_empty = $is_instance_empty && $is_empty;

            // The part follows the instance id in the log id, the log of the instance itself is the part instance
            $part = $log_id === $id ? 'instance' : substr($log_id, strlen($id) + 1);
            $entry = ['source' => $id, 'part' => $part, 'name' => $label];
            $entries[] = $entry + ['empty' => $is_empty, 'log_id' => $log_id];
        }

        // Everything of the instance comes first in its section
        $everything = ['source' => $id, 'part' => all_logs_source, 'name' => 'Everything'];
        array_unshift($entries, $everything + ['empty' => $is_instance_empty]);

        $is_everything_empty = $is_everything_empty && $is_instance_empty;
        $sections[] = ['label' => "{$instance['name']} (Python {$version})", 'entries' => $entries];
    }

    $versions = ['source' => python_versions_log_id, 'part' => all_logs_source, 'name' => 'Python Versions'];
    $versions += ['empty' => $is_versions_empty, 'log_id' => python_versions_log_id];
    $everything = ['source' => all_logs_source, 'part' => all_logs_source, 'name' => 'Everything'];
    $general_entries = [$versions, $everything + ['empty' => $is_everything_empty]];
    array_unshift($sections, ['label' => 'General', 'entries' => $general_entries]);

    return ['success' => true, 'sections' => $sections];
}

// Returns the logs of the posted view, ends the request when it is not a known view
function require_posted_view() {
    $labels = get_view_labels(get_post_text('source'), get_post_text('part'));

    if ($labels === null)
        send_error('Unknown log.');

    return $labels;
}

// Deletes the posted logs, a JSON list of log ids. Unknown ids are skipped, only known logs become paths
function handle_delete_logs() {
    $log_ids = json_decode(get_post_text('log_ids'), true);

    if (!is_array($log_ids))
        return ['success' => false, 'error' => 'No logs chosen.'];

    $labels = get_view_labels(all_logs_source, all_logs_source);

    foreach ($log_ids as $log_id)
        if (is_string($log_id) && isset($labels[$log_id]))
            @unlink(get_log_path($log_id));

    return ['success' => true];
}

// Returns the logs a view is made of as log id => label, null for an unknown view.
// Only Python Versions, existing instances and their known parts become paths.
// The label marks each block of a merged view with the log it comes from, a single log needs none
function get_view_labels($source, $part) {
    if ($source === python_versions_log_id)
        return [python_versions_log_id => ''];

    if ($source === all_logs_source) {
        $labels = [python_versions_log_id => 'Python Versions'];

        foreach (sort_instances(load_instances()) as $id => $instance)
            foreach (get_instance_log_ids($id) as $log_id => $label)
                $labels[$log_id] = "{$instance['name']}, {$label}";

        return $labels;
    }

    if (get_instance($source) === null)
        return null;

    if ($part === all_logs_source)
        return get_instance_log_ids($source);

    if ($part === 'instance')
        return [$source => ''];

    if ($part === 'pip' || is_valid_script_name($part))
        return ["{$source}.{$part}" => ''];

    return null;
}

// Tells whether a log has no content, a log that was never written counts as empty
function is_log_empty($log_id) {
    $path = get_log_path($log_id);
    return !is_file($path) || filesize($path) === 0;
}

// Returns the text of a view, only its newest $max_size bytes when given.
// $truncated tells whether older lines were left out.
// A block is a line with time stamp and the output below it. The blocks of every log are sorted by their time,
// lines before the first time stamp of a log are its oldest
function build_view_text($labels, $max_size, &$truncated) {
    $truncated = false;
    $blocks = [];

    foreach ($labels as $log_id => $label) {
        $path = get_log_path($log_id);
        $size = is_file($path) ? filesize($path) : 0;

        if ($size === 0)
            continue;

        // Only the newest part of each log is read, the newest part of the view lies within it.
        // A log deleted in the meantime (Log Actions) is skipped
        $handle = @fopen($path, 'r');

        if (!$handle)
            continue;

        $is_cut = $max_size !== null && $size > $max_size;

        if ($is_cut)
            fseek($handle, $size - $max_size);

        $content = (string)stream_get_contents($handle);
        fclose($handle);

        // A cut content starts at its next full line
        if ($is_cut) {
            $truncated = true;
            $content = substr($content, strpos($content, "\n") + 1);
        }

        // A line that starts with a time stamp starts a new block
        foreach (preg_split('/^(?=\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\] )/m', $content) as $block) {
            if ($block === '')
                continue;

            $time = preg_match('/^\[([\d\- :]{19})\] /', $block, $match) === 1 ? $match[1] : '';

            // The label goes behind the time stamp of the block
            if ($label !== '' && $time !== '')
                $block = substr_replace($block, "[{$label}] ", 22, 0);

            $blocks[] = ['time' => $time, 'order' => count($blocks), 'text' => rtrim($block, "\n")];
        }
    }

    // Blocks of the same second keep the order of the logs and of their lines
    usort($blocks, fn($first, $second) => [$first['time'], $first['order']] <=> [$second['time'], $second['order']]);

    $text = implode("\n", array_column($blocks, 'text'));

    // The merged view itself is cut to its newest part as well, again at a full line
    if ($max_size !== null && strlen($text) > $max_size) {
        $truncated = true;
        $text = substr($text, -$max_size);
        $text = substr($text, strpos($text, "\n") + 1);
    }

    return $text;
}