<?
// The Help in a window of its own, opened by the button in the Help dialog (open_help_window() in
// js/defaults/swal_help.js). It loads Unraid's styles of the chosen theme, but none of its menus.

require_once __DIR__ . '/helper_basics.php';

// The theme comes from Unraid's display settings, the defaults of the dynamix plugin fill in what is not set
$dynamix_defaults = @parse_ini_file('/usr/local/emhttp/plugins/dynamix/default.cfg', true) ?: [];
$dynamix_settings = @parse_ini_file('/boot/config/plugins/dynamix/dynamix.cfg', true) ?: [];
$display = array_merge($dynamix_defaults['display'] ?? [], $dynamix_settings['display'] ?? []);
$theme = strtok((string)($display['theme'] ?? 'black'), '-');

// White and azure are the light themes of Unraid
$is_dark_theme = !in_array($theme, ['white', 'azure'], true);

// Unraid 7 keeps every theme in one set of styles, Unraid 6 has one file per theme
$unraid_styles = ['default-fonts.css', 'font-awesome.css', "default-{$theme}.css", "dynamix-{$theme}.css"];

if (file_exists('/usr/local/emhttp/webGui/styles/default-base.css'))
    $unraid_styles = [
        'default-fonts.css', 'font-awesome.css', 'default-color-palette.css', 'default-base.css',
        'default-dynamix.css', "themes/{$theme}.css"
    ];

// The parts of the plugin the help needs, below its folder on the web server
$plugin_dir = '/plugins/' . plugin_name;
$plugin_styles = [
    'styles/defaults/unraid_overrides.css', 'styles/defaults/collapsible.css', 'styles/defaults/swal_help.css'
];
$plugin_scripts = [
    'js/defaults/helpers.js', 'js/defaults/collapsible.js', 'js/defaults/swal_help.js', 'js/help_content.js'
];

// Address of a file of the web server with its change time.
// Unraid lets the browser keep such a file until it changes, like the files of every page.
function versioned_url($path) {
    $change_time = (int)@filemtime("/usr/local/emhttp{$path}");
    return "{$path}?v={$change_time}";
}
?>
<!DOCTYPE html>
<html lang="en" class="Theme--<?=htmlspecialchars($theme, ENT_QUOTES)?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?=plugin_title?> [Help / Manual]</title>
<? foreach ($unraid_styles as $style): ?>
    <link type="text/css" rel="stylesheet" href="<?=versioned_url("/webGui/styles/{$style}")?>">
<? endforeach; ?>
<? foreach ($plugin_styles as $style): ?>
    <link type="text/css" rel="stylesheet" href="<?=versioned_url("{$plugin_dir}/{$style}")?>">
<? endforeach; ?>
    <script>
    const plugin = "<?=plugin_name?>";
    const plugin_name = "<?=plugin_title?>";
    const is_dark_theme = <?=json_encode($is_dark_theme)?>;
    </script>
<? foreach ($plugin_scripts as $script): ?>
    <script src="<?=versioned_url("{$plugin_dir}/{$script}")?>"></script>
<? endforeach; ?>
</head>
<body class="help-window">
    <h2 class="help-window-title"><?=plugin_title?> [Help / Manual]</h2>
    <div id="help-window-content"></div>
    <script>show_help_window(document.getElementById('help-window-content'));</script>
</body>
</html>