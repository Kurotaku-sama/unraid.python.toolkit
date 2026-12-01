<?
// Brings the saved cfg file in line with default.cfg, run by the install script of the .plg. CLI only.
// Keys no longer present in default.cfg are dropped, missing keys get their default value.
// Every key is put into the order default.cfg defines. Exits right away when the file already matches

if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';

$default_config_file = emhttp_dir . '/default.cfg';
$plugin_title = plugin_title;
$cfg_name = basename(cfg_file);

// Nothing to check if the plugin has never been configured yet.
// A fresh cfg is written from default.cfg on the first save
if (!file_exists(cfg_file))
    exit(0);

if (!file_exists($default_config_file)) {
    echo "{$plugin_title}: default.cfg not found, skipping config validation.\n";
    exit(1);
}

// Reads a cfg file with one key="value" per line into an array in the order of the file.
// Lines that do not match that format are ignored
function parse_cfg_file($path) {
    $values = [];

    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line)
        if (preg_match('/^([a-zA-Z0-9_]+)="(.*)"$/', $line, $matches) === 1)
            $values[$matches[1]] = $matches[2];

    return $values;
}

$default_values = parse_cfg_file($default_config_file);
$current_values = parse_cfg_file(cfg_file);

// The keys of both files in the same order means nothing has to change
if (array_keys($current_values) === array_keys($default_values))
    exit(0);

echo "{$plugin_title}: {$cfg_name} does not match default.cfg, repairing it...\n";

// The file is rebuilt in the order of default.cfg. Every existing value is kept,
// anything missing gets its default value. Keys default.cfg does not list are dropped by never being copied
$rebuilt_lines = [];

foreach ($default_values as $key => $default_value) {
    $value = array_key_exists($key, $current_values) ? $current_values[$key] : $default_value;
    $rebuilt_lines[] = "{$key}=\"{$value}\"";
}

$content = implode("\n", $rebuilt_lines);

if (file_put_contents(cfg_file, "{$content}\n") === false) {
    echo "{$plugin_title}: Failed to write the repaired {$cfg_name} file.\n";
    exit(1);
}

echo "{$plugin_title}: Config repair completed successfully.\n";