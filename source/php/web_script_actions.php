<?
// Web endpoint of script_editor.js: loading and saving the scripts of an instance.
// Running a script is a job, it starts through web_instance_actions.php like every other job

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';

// Longest script that is accepted
const max_script_size = 65536;

switch (get_post_text('action')) {
    case 'get_script':
        send_json(handle_get_script());
        break;

    case 'save_script':
        send_json(handle_save_script());
        break;

    default:
        send_error('Unknown action.');
}

// Returns the content of a script and the hash of its stored version
function handle_get_script() {
    [$id, $instance] = require_posted_instance();
    $name = get_post_text('name');

    if (!is_valid_script_name($name))
        send_error('Unknown script.');

    // A missing script (e.g. deleted in a terminal) shows its starting content, saving creates it again
    $path = get_instance_script_path($id, $name);
    $content = is_file($path) ? (string)file_get_contents($path) : null;

    return [
        'success' => true,
        'content' => $content ?? script_template,
        'hash' => get_script_hash($content)
    ];
}

// Writes a script, unless its stored version is not the one the editor loaded
function handle_save_script() {
    [$id, $instance] = require_posted_instance();
    $name = get_post_text('name');

    if (!is_valid_script_name($name))
        send_error('Unknown script.');

    // Line breaks of Windows would break the shebang line and every command of the script
    $content = str_replace("\r", '', get_post_text('content'));

    if (strlen($content) > max_script_size)
        send_error('The script is too large, 64 KB are allowed.');

    // The empty pattern with the u modifier only matches valid UTF-8, anything else would break the editor
    if (preg_match('//u', $content) !== 1)
        send_error('The script contains invalid characters.');

    ensure_dir(get_instance_scripts_dir($id));
    $path = get_instance_script_path($id, $name);

    // The script lock keeps the comparison and the write together.
    // Two tabs saving at the same moment cannot both pass the check. The lock is released when the request ends
    ensure_dir(locks_dir);
    $script_lock = fopen(locks_dir . "/{$id}.scripts.lock", 'ce');

    if ($script_lock)
        flock($script_lock, LOCK_EX);

    // A script changed since the editor loaded it (another tab, a terminal) is not overwritten.
    // The page asks whether to overwrite it and then sends the hash of that newer version
    $stored_hash = get_script_hash(is_file($path) ? (string)file_get_contents($path) : null);

    if ($stored_hash !== get_post_text('hash'))
        return [
            'success' => false,
            'script_conflict' => true,
            'stored_hash' => $stored_hash,
            'error' => "{$name} was changed in another browser tab, window or terminal since it was loaded here."
        ];

    if (!write_file_atomic($path, $content))
        send_error('The script could not be written to the boot drive.');

    return [
        'success' => true,
        'has_commands' => script_has_commands($content),
        'hash' => get_script_hash($content)
    ];
}

// Returns the hash that names a stored version of a script, an empty text for a script that does not exist (yet)
function get_script_hash($content) {
    return $content === null ? '' : sha1($content);
}