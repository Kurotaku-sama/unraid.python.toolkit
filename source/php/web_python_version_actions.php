<?
// Web endpoint of runtime_list.js: the Python versions that can be downloaded, the downloaded ones,
// download, update and delete

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_python_versions.php';

$action = get_post_text('action');

switch ($action) {
    case 'get_available':
        $force = get_post_text('force') === 'yes';
        // A build missing from the known builds before a refresh was found by that refresh
        $known_before = $force ? load_known_builds() : [];
        $available = get_available_runtimes($force, $error);

        if ($available === null)
            send_error($error);

        $added = [];

        foreach ($available as $index => $entry) {
            $available[$index]['downloaded'] = is_runtime_downloaded($entry['file']);

            if ($force && !isset($known_before[$entry['file']]))
                $added[] = $entry['version'];
        }

        send_json(['success' => true, 'runtimes' => $available, 'added' => $added]);
        break;

    // Every build the dialogs leave out of their main list, newest first:
    // the older builds of every Python version (e.g. 3.15.1 next to 3.15.2)
    // and the newest builds of the versions at their end of life and of pre-releases.
    // The page shows them with Show older builds and Show pre-releases.
    // Needs no internet, the known builds are on the boot drive
    case 'get_extra':
        $extra = [];

        foreach (split_known_builds($older) as $entry)
            if ($entry['end_of_life'] || $entry['prerelease'])
                $extra[] = $entry;

        $extra = array_merge($older, $extra);
        usort($extra, fn($first, $second) => version_compare($second['version'], $first['version']));

        foreach ($extra as $index => $entry)
            $extra[$index]['downloaded'] = is_runtime_downloaded($entry['file']);

        send_json(['success' => true, 'runtimes' => $extra]);
        break;

    case 'get_downloaded':
        $instances = load_instances();
        $runtimes = list_downloaded_runtimes($instances);

        send_json([
            'success' => true,
            'runtimes' => $runtimes,
            'total_size' => array_sum(array_column($runtimes, 'size')),
            'instances_size' => get_folder_size(instances_dir)
        ]);
        break;

    case 'download':
        $file_name = get_post_text('file');

        if (find_available_runtime($file_name, $error) === null)
            send_error($error);

        if (is_runtime_downloaded($file_name))
            send_error('This Python version is already downloaded.');

        stop_on_error(start_job('download_runtime', runtimes_job_key, ['file' => $file_name]));
        send_json(['success' => true]);
        break;

    case 'update':
        $file_name = get_post_text('file');

        if (!is_runtime_downloaded($file_name))
            send_error('This Python version is not downloaded.');

        stop_on_error(start_job('update_runtime', runtimes_job_key, ['file' => $file_name]));
        send_json(['success' => true]);
        break;

    case 'delete':
        if (is_job_running(runtimes_job_key))
            send_error('A download is still running, please wait until it is finished.');

        stop_on_error(delete_runtime(get_post_text('file')));
        send_json(['success' => true]);
        break;

    default:
        send_error('Unknown action.');
}