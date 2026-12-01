<?
// Persistent pip in the terminal, started by the pip command of an instance for "pip install" and "pip uninstall".
// CLI only.
// A package installed this way is put on the package list of the instance and installed through its wheel cache.
// So it survives a reboot and works without internet, just like a package added in the GUI.
// "pip uninstall" takes it off the list again.
// Calls this cannot keep (a URL, a local folder, -e, --user, --target, unknown options) are handed to pip
// unchanged, with a note that the result is gone after a reboot.
// Every other pip command never comes here, the wrapper starts pip directly for it
//
// run_pip_from_terminal.php <instance id> [pip options] install|uninstall [pip arguments]

if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_commands.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_packages.php';
require_once __DIR__ . '/helper_python_versions.php';

// Options of "pip install" that change nothing about what ends up installed, they are accepted and left out
const ignored_flags = [
    '-q', '-qq', '-qqq', '--quiet', '-v', '-vv', '-vvv', '--verbose', '--no-cache-dir',
    '--disable-pip-version-check', '--break-system-packages', '--no-input', '--no-color', '-y', '--yes'
];

// Options of that kind that take a value, either as the next word or behind an equals sign
const ignored_value_options = ['--root-user-action', '--progress-bar', '--upgrade-strategy', '--timeout', '--retries'];

// Options pip takes in front of its command that need a value, so the value is not taken for the command itself
const global_value_options = [
    '--log', '--proxy', '--retries', '--timeout', '--exists-action', '--trusted-host', '--cert',
    '--client-cert', '--cache-dir', '--python', '--use-feature', '--use-deprecated', '--keyring-provider',
    '--resume-retries', '--progress-bar', '--root-user-action'
];

// Explanations of the reasons the package worker reports, for the terminal.
// The page has its own longer texts in package_failure_texts of js/package_list.js
const failure_texts = [
    'no_wheel' => 'no build for this Python version yet',
    'not_found' => 'not found for this Python version, check the name',
    'missing_wheel' => 'not in the local cache, it is downloaded as soon as the server has internet',
    'network' => 'the package index could not be reached',
    'conflict' => 'conflicts with another package of the list',
    'error' => 'could not be installed, see the Logs tab of ' . plugin_title
];

$id = $argv[1] ?? '';
$all_arguments = array_slice($argv, 2);

// The wrapper hands over every call that holds the word install or uninstall.
// The command may come after options like -q. So the arguments are split into the pip options
// in front of the command, the command and everything after it
$global_options = $all_arguments;
$subcommand = '';
$pip_arguments = [];

for ($index = 0; $index < count($all_arguments); $index++) {
    $word = $all_arguments[$index];

    if (!text_starts_with($word, '-')) {
        $global_options = array_slice($all_arguments, 0, $index);
        $subcommand = $word;
        $pip_arguments = array_slice($all_arguments, $index + 1);
        break;
    }

    // An option with a separate value takes the next word with it
    if (in_array($word, global_value_options, true))
        $index++;
}

$instance = get_instance($id);

if (!is_instance_usable($id, $instance))
    exit_not_usable($instance);

ignore_user_abort(true);
set_time_limit(0);

// Options in front of the command are handled like the same options behind it (e.g. pip -q install requests)
$pip_arguments = array_merge($global_options, $pip_arguments);

if ($subcommand === 'install') {
    // A dry run and the help install nothing, pip handles them without any note
    if (!empty(array_intersect($pip_arguments, ['--dry-run', '-h', '--help'])))
        exit(run_plain_pip($id, $all_arguments));

    $parsed = parse_install_arguments($pip_arguments, $reason);

    // A call the package list cannot keep goes to pip, with the reason why it is gone after a reboot
    if ($parsed === null) {
        $consequence = 'This is installed by pip directly and is gone after a reboot';
        print_note("{$reason} {$consequence}. Add it to the package list in the GUI to keep it.");
        exit(run_plain_pip($id, $all_arguments));
    }

    if (empty($parsed['packages']))
        exit(run_plain_pip($id, $all_arguments));

    // A version the package list refuses is refused here as well, nothing is changed
    foreach ($parsed['packages'] as $key => $package) {
        $version_error = validate_package_version((string)$key, $package['version']);

        if ($version_error !== null) {
            print_note($version_error);
            exit(1);
        }
    }

    // The list is read again under the lock, a task of the page may have changed it while the lock was waited for
    [$lock, $instance] = lock_current_instance($id);

    // Packages that were not on the list before leave it again when they could not be installed,
    // like a failed pip call
    $existing_keys = array_map('strval', array_keys($instance['packages'] ?? []));
    $new_keys = array_values(array_diff(array_keys($parsed['packages']), $existing_keys));

    // Ctrl+C stops pip and the worker, this script goes on and takes the new packages off the list again
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, fn() => print_note('Stopped, the package list is cleaned up...'));
    }

    $error = add_packages_to_list($id, $parsed['packages']);

    if ($error !== null) {
        unlock_instance($id, $lock);
        print_note($error);
        exit(1);
    }

    $online = is_index_reachable();

    if (!$online)
        print_note('The package index cannot be reached, only the local cache is used.');

    $package_names = implode(' ', array_keys($parsed['packages']));
    write_log("{$id}.pip", "pip install in a terminal: {$package_names}", true);
    // Only the named packages are installed, the rest of the list stays as it is
    $result = apply_from_terminal($id, $online, array_keys($parsed['packages']), $parsed['upgrade_names']);

    $failed = [];

    foreach ($result['failures'] ?? [] as $failure)
        if (isset($parsed['packages'][$failure['name']]) || $failure['name'] === '')
            $failed[$failure['name']] = $failure;

    // Requested packages that are not installed now are taken off the list again when they were new on it
    $installed = $result['installed'] ?? [];
    $removed = [];

    foreach ($new_keys as $key)
        if (($installed[$key] ?? '') === '')
            $removed[] = $key;

    if (!empty($removed))
        remove_packages_from_list($id, $removed);

    unlock_instance($id, $lock);

    foreach ($parsed['packages'] as $key => $package) {
        $version = $installed[$key] ?? '';

        if ($version !== '') {
            $kept = 'is installed and kept on the package list';
            print_note("{$package['name']} {$version} {$kept}, it stays after a reboot.");
            continue;
        }

        $failure = $failed[$key] ?? ['reason' => 'error'];
        $text = failure_texts[$failure['reason']] ?? failure_texts['error'];
        $cause = '';

        // Dependencies that could not be fetched are named (comma separated).
        // The reason belongs to them and not to the package itself
        if (isset($failure['dependency'])) {
            $dependency_word = strpos($failure['dependency'], ',') === false ? 'dependency' : 'dependencies';
            $cause = "its {$dependency_word} {$failure['dependency']} ";
        }

        print_note("{$package['name']} could not be installed, {$cause}{$text}.");
    }

    if (isset($failed['']))
        print_note(failure_texts[$failed['']['reason']] ?? failure_texts['error']);

    // Every requested package that failed counts, also one that stays on the list from before
    exit(empty($removed) && empty($failed) ? 0 : 1);
}

if ($subcommand === 'uninstall') {
    $parsed = parse_uninstall_arguments($pip_arguments, $reason);

    if ($parsed === null)
        exit(run_plain_pip($id, $all_arguments));

    $listed = [];
    $unlisted = [];

    foreach ($parsed['names'] as $name) {
        $key = get_package_key($name);

        if (isset($instance['packages'][$key]))
            $listed[$key] = $instance['packages'][$key]['name'];
        else
            $unlisted[] = $name;
    }

    // Nothing of it is on the list, pip handles it the usual way
    if (empty($listed))
        exit(run_plain_pip($id, $all_arguments));

    if (!$parsed['confirmed']) {
        $names = implode(', ', $listed);
        fwrite(STDOUT, "Remove {$names} from the package list of \"{$instance['name']}\" and uninstall it? [y/N] ");
        $answer = strtolower(trim((string)fgets(STDIN)));

        if (!in_array($answer, ['y', 'yes'], true))
            exit(0);
    }

    [$lock, $instance] = lock_current_instance($id);

    $error = remove_packages_from_list($id, array_keys($listed));

    if ($error !== null) {
        unlock_instance($id, $lock);
        print_note($error);
        exit(1);
    }

    // Removing needs no internet, the packages leave the instance and their files leave the cache
    $listed_names = implode(' ', $listed);
    write_log("{$id}.pip", "pip uninstall in a terminal: {$listed_names}", true);
    apply_from_terminal($id, false, [], []);

    unlock_instance($id, $lock);

    foreach ($listed as $name)
        print_note("{$name} was removed from the package list and uninstalled.");

    // Names that were never on the list (e.g. a package installed by hand) are uninstalled by pip as usual
    if (!empty($unlisted))
        exit(run_plain_pip($id, array_merge(['uninstall', '-y'], $unlisted)));

    exit(0);
}

// Any other command (the word install only appeared as a value, e.g. pip show install) is plain pip
exit(run_plain_pip($id, $all_arguments));

// Runs pip of the instance unchanged, the terminal is handed over so prompts, colors and progress work as usual
function run_plain_pip($id, $arguments) {
    $command = array_merge([get_instance_python_path($id), '-m', 'pip'], $arguments);
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);

    return is_resource($process) ? proc_close($process) : 1;
}

// Reads the arguments of "pip install" into the packages to put on the list and the names to update.
// Returns null with a reason when the call cannot be kept
function parse_install_arguments($arguments, &$reason) {
    $packages = [];
    $upgrade_all = false;
    $upgrade_names = [];

    for ($index = 0; $index < count($arguments); $index++) {
        $word = $arguments[$index];

        if ($word === '-U' || $word === '--upgrade') {
            $upgrade_all = true;
            continue;
        }

        $handled = read_shared_option($arguments, $index, $file_packages, $reason);

        if ($handled === null)
            return null;

        foreach ($file_packages as $package)
            $packages[get_package_key($package['name'])] = $package;

        if ($handled)
            continue;

        if (text_starts_with($word, '-')) {
            $reason = "The option {$word} cannot be kept on the package list.";
            return null;
        }

        // Group 1 is the name with optional extras, group 4 an exact version behind ==,
        // group 5 any other version rule
        $name_pattern = '([A-Za-z0-9][A-Za-z0-9._\-]*(\[[A-Za-z0-9._,\-]+\])?)';
        $exact_pattern = '==([A-Za-z0-9.+!*_\-]+)';
        $rule_pattern = '((?:>=|<=|~=|!=|>|<)[A-Za-z0-9.+!*_\-,<>=!~]+)';
        $is_package = preg_match("/^{$name_pattern}({$exact_pattern}|{$rule_pattern})?$/D", $word, $matches) === 1;

        if (!$is_package || !is_valid_package_name($matches[1])) {
            $reason = "\"{$word}\" is no plain package name (e.g. a URL or a folder).";
            return null;
        }

        $name = $matches[1];
        $key = get_package_key($name);
        $version = clean_package_version($matches[4] ?? '');

        if ($version !== '' && !is_valid_package_version($version)) {
            $reason = "\"{$version}\" is not a valid version for {$name}.";
            return null;
        }

        $packages[$key] = ['name' => $name, 'version' => $version, 'notes' => ''];

        // A version rule other than == cannot be stored, the package is kept without a fixed version and updated
        if (($matches[5] ?? '') !== '') {
            $kept_as = 'it is kept without a fixed version and updated to the newest one';
            print_note("{$name}: only exact versions (==) can be stored, {$kept_as}.");
            $upgrade_names[] = $key;
        }
    }

    if ($upgrade_all)
        $upgrade_names = array_merge($upgrade_names, array_keys($packages));

    return ['packages' => $packages, 'upgrade_names' => array_values(array_unique($upgrade_names))];
}

// Handles the options "pip install" and "pip uninstall" share, at the word of the given index.
// Options that change nothing are skipped (with their value), -r reads a requirements file into $file_packages.
// The index moves past a value that was used.
// Returns true when the word was handled and false when it is something else.
// Returns null with a reason when the requirements file cannot be used
function read_shared_option($arguments, &$index, &$file_packages, &$reason) {
    $word = $arguments[$index];
    $file_packages = [];

    // An option written as --name=value is split into its two parts, the value is null for an option without one
    $equals_position = strpos($word, '=');
    $option = $equals_position === false ? $word : substr($word, 0, $equals_position);
    $value = $equals_position === false ? null : substr($word, $equals_position + 1);

    if (in_array($word, ignored_flags, true))
        return true;

    if (in_array($option, ignored_value_options, true)) {
        // The value is the next word unless it was given behind an equals sign
        if ($value === null)
            $index++;

        return true;
    }

    if ($word !== '-r' && $option !== '--requirement')
        return false;

    // The requirements file is the next word unless it was given behind an equals sign
    if ($value === null) {
        $index++;
        $value = $arguments[$index] ?? '';
    }

    $real_path = realpath($value);

    if ($real_path === false || !is_file($real_path) || !is_readable($real_path)) {
        $reason = "The requirements file \"{$value}\" could not be read.";
        return null;
    }

    $packages = parse_requirements_text((string)file_get_contents($real_path), $skipped);

    if (!empty($skipped)) {
        $lines = implode(', ', $skipped);
        $reason = "The requirements file holds lines the package list cannot keep ({$lines}).";
        return null;
    }

    $file_packages = $packages;
    return true;
}

// Prints a line of the plugin itself, set apart from the output of pip
function print_note($text) {
    $plugin_title = plugin_title;
    fwrite(STDERR, "{$plugin_title}: {$text}\n");
}

// Tells whether pip can work with an instance: it exists, is enabled and its Python is in RAM
function is_instance_usable($id, $instance) {
    return $instance !== null && is_instance_enabled($instance) && is_runtime_extracted($id, $instance);
}

// Ends with the reason why pip cannot work with an instance
function exit_not_usable($instance) {
    $is_disabled = $instance !== null && !is_instance_enabled($instance);
    $reason = $is_disabled ? 'this instance is disabled' : 'this instance is not ready';
    $plugin_title = plugin_title;
    print_note("{$reason}, see Settings > {$plugin_title}.");
    exit(1);
}

// Takes the lock of the instance and reads the instance again.
// The page may have changed, disabled or removed it while the lock was waited for.
// Ends when pip cannot work with it anymore, returns the lock and the current instance otherwise
function lock_current_instance($id) {
    // A task started in the GUI finishes first. A task the page just started counts as running
    // before its process holds the lock (reserve_job()), so it is waited for as well instead of being overtaken
    $lock = reserve_job($id, $error);

    if ($lock === null)
        print_note('Another task of this instance is running, waiting until it is finished...');

    while ($lock === null) {
        sleep(1);
        $lock = reserve_job($id, $error);
    }

    $instance = get_instance($id);

    if (!is_instance_usable($id, $instance)) {
        release_lock($lock);
        exit_not_usable($instance);
    }

    mark_job_started($id, 'apply');
    return [$lock, $instance];
}

// Puts packages on the list of an instance, returns the error message or null.
// A package already on the list keeps its note, an exact version given now replaces the stored one
function add_packages_to_list($id, $packages) {
    $instances = open_instances($handle, $error, $id);

    if ($instances === null)
        return $error;

    foreach ($packages as $key => $package) {
        $existing = $instances[$id]['packages'][$key] ?? null;
        $version = $package['version'];
        $notes = $package['notes'];

        if ($existing !== null) {
            $stored_version = (string)($existing['version'] ?? '');
            $notes = (string)($existing['notes'] ?? '');

            if ($version === '' && $stored_version !== '') {
                $fixed = "has the fixed version {$stored_version} on the package list";
                print_note("{$existing['name']} {$fixed}, it stays on that version.");
                $version = $stored_version;
            }
        }

        $instances[$id]['packages'][$key] = ['name' => $package['name'], 'version' => $version, 'notes' => $notes];
    }

    return save_instances($handle, $instances);
}

// Ends the task of the instance and releases its lock
function unlock_instance($id, $lock) {
    mark_job_finished($id);
    release_lock($lock);
}

// Runs the package worker for the instance with its output in the terminal and stores the result for the page.
// With only_names just those packages are installed, without them the whole list is applied.
// The commands are recreated, packages may have brought new ones
function apply_from_terminal($id, $online, $only_names, $upgrade_names) {
    $instance = get_instance($id);
    $options = ['only_names' => $only_names, 'upgrade_names' => $upgrade_names, 'echo' => true];
    $result = run_package_worker($id, $instance, 'apply', $online, $options);

    store_package_result($id, $result, array_merge($only_names, $upgrade_names));
    remove_package_updates($id, $upgrade_names);
    sync_all_commands();
    summarize_failures($id, $result);
    set_package_result_state($id, $result, 'Some packages could not be installed or cached.');

    return $result;
}

// Takes packages off the list of an instance, returns the error message or null
function remove_packages_from_list($id, $keys) {
    $instances = open_instances($handle, $error, $id);

    if ($instances === null)
        return $error;

    foreach ($keys as $key)
        unset($instances[$id]['packages'][$key]);

    return save_instances($handle, $instances);
}

// Reads the arguments of "pip uninstall" into the package names and whether it was confirmed with -y.
// Returns null with a reason when the call cannot be handled
function parse_uninstall_arguments($arguments, &$reason) {
    $names = [];
    $confirmed = false;

    for ($index = 0; $index < count($arguments); $index++) {
        $word = $arguments[$index];

        // -y is one of the shared options that change nothing for install, for uninstall it skips the question
        if ($word === '-y' || $word === '--yes') {
            $confirmed = true;
            continue;
        }

        $handled = read_shared_option($arguments, $index, $file_packages, $reason);

        if ($handled === null)
            return null;

        foreach ($file_packages as $package)
            $names[] = $package['name'];

        if ($handled)
            continue;

        if (text_starts_with($word, '-') || !is_valid_package_name($word)) {
            $reason = "\"{$word}\" cannot be handled here.";
            return null;
        }

        $names[] = $word;
    }

    return ['names' => $names, 'confirmed' => $confirmed];
}