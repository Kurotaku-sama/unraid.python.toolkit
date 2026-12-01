<?
// Commands of the instances and the running Python processes.
// A command is a small wrapper script in /usr/bin that starts the Python of an instance.
// Wrappers are never symlinks: a program writing to /usr/bin/<name> then replaces the wrapper
// instead of writing into Python itself.
// The line below the shebang marks a wrapper as one of this plugin.
// Anything without that marker belongs to the system or another plugin and is never removed or overwritten

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';

// The folder every wrapper of this plugin is written to
const command_target_dir = '/usr/bin';

// Every folder of the PATH a command can live in, a name is only free when none of them holds it
const command_search_dirs = ['/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/sbin', '/usr/bin', '/bin'];

// The general names the default instance can take, by name and what they start
const alias_commands = [
    'python3' => 'python',
    'python' => 'python',
    'py' => 'python',
    'pip3' => 'pip',
    'pip' => 'pip'
];

// Names a conflict warning is shown for when something else already provides them
const conflict_command_names = ['python', 'python3', 'pip', 'pip3'];

// Files in the bin folder of an instance that belong to Python itself and never become package commands
const python_own_bin_patterns = [
    '/^python/',
    '/^pip/',
    '/^idle/',
    '/^pydoc/',
    '/^2to3/',
    '/-config$/',
    '/^activate/',
    '/^Activate/'
];

// Longest command name that is accepted
const max_command_name_length = 64;

// Shell startup files of root, an alias defined in one of them hides a wrapper in every interactive terminal
const shell_startup_files = [
    '/etc/profile',
    '/etc/bash.bashrc',
    '/root/.bash_profile',
    '/root/.bashrc',
    '/root/.profile'
];

// ========================
// Finding commands
// ========================

// Lists the general Python commands provided by something else (another plugin, /boot/extra, a package).
// The page shows a warning for each of them
function find_foreign_python_commands() {
    $foreign = [];

    foreach (conflict_command_names as $name) {
        $path = find_foreign_command($name);

        if ($path !== null)
            $foreign[] = ['name' => $name, 'path' => $path];
    }

    return $foreign;
}

// Finds a command of that name that does not belong to this plugin, returns its path or null when the name is free
function find_foreign_command($name) {
    $checked_dirs = [];

    foreach (command_search_dirs as $dir) {
        // A folder that is only another name for one already checked (merged /usr layout) is skipped
        $real_dir = realpath($dir);

        if ($real_dir === false || in_array($real_dir, $checked_dirs, true))
            continue;

        $checked_dirs[] = $real_dir;
        $path = "{$dir}/{$name}";

        if ((file_exists($path) || is_link($path)) && get_wrapper_owner($path) === null)
            return $path;
    }

    return null;
}

// Collects the shell aliases root defines at login, by name: ['file' => ..., 'value' => ...].
// The wrapper of such a name is still created, but a terminal runs the alias instead.
// So the name is reported like a taken one
function find_shell_aliases() {
    $aliases = [];
    $files = array_merge(shell_startup_files, glob('/etc/profile.d/*.sh') ?: []);

    foreach ($files as $file) {
        $lines = is_file($file) ? @file($file, FILE_IGNORE_NEW_LINES) : false;

        if ($lines === false)
            continue;

        foreach ($lines as $line) {
            // Matches "alias name=value" with an optional quote around the value, a commented line does not match
            if (preg_match('/^\s*alias\s+([A-Za-z0-9._+\-]+)=([\'"]?)(.*?)\2\s*(#.*)?$/', $line, $match) !== 1)
                continue;

            // A later definition wins in the shell as well
            $aliases[$match[1]] = ['file' => $file, 'value' => trim($match[3])];
        }
    }

    return $aliases;
}

// Reads the owner of a command file: ['id' => ..., 'kind' => ...] for a wrapper of this plugin.
// Returns null for anything else
function get_wrapper_owner($path) {
    if (is_link($path) || !is_file($path))
        return null;

    $handle = @fopen($path, 'r');

    if (!$handle)
        return null;

    fgets($handle);
    $marker_line = (string)fgets($handle);
    fclose($handle);

    // The marker line is "# <plugin_name>:<id>:<kind>", group 1 is the id, group 2 the kind
    $marker_pattern = '/^# ' . preg_quote(plugin_name, '/') . ':([a-f0-9]{8}):([a-z_]+)$/D';

    if (preg_match($marker_pattern, rtrim($marker_line, "\r\n"), $matches) !== 1)
        return null;

    return ['id' => $matches[1], 'kind' => $matches[2]];
}

// Checks the command names of an instance before they are saved, returns the error message or null.
// A name the instance already has is not checked for a foreign command again. Something that appeared later under
// that name would block every save otherwise, the status reports it as a command problem instead
function validate_command_names($id, $python_command, $pip_command, $instances) {
    $stored_names = [(string)($instances[$id]['python_command'] ?? ''), (string)($instances[$id]['pip_command'] ?? '')];

    foreach (['Python' => $python_command, 'pip' => $pip_command] as $label => $name) {
        if ($name === '')
            return "The {$label} command must not be empty.";

        if (!is_valid_command_name($name)) {
            $allowed = 'letters, numbers, dots, plus, underscores and hyphens';
            return "The {$label} command \"{$name}\" may only contain {$allowed}.";
        }

        if (array_key_exists($name, alias_commands)) {
            $reason = 'is one of the general names, they belong to the default instance';
            return "\"{$name}\" {$reason}. Choose another name, e.g. {$name}-media.";
        }

        $foreign_path = in_array($name, $stored_names, true) ? null : find_foreign_command($name);

        if ($foreign_path !== null)
            return "The command \"{$name}\" already exists on this server ({$foreign_path}).";
    }

    if ($python_command === $pip_command)
        return 'The Python and the pip command need different names.';

    foreach ($instances as $other_id => $other) {
        if ((string)$other_id === $id)
            continue;

        $other_names = [$other['python_command'] ?? '', $other['pip_command'] ?? ''];

        if (!empty(array_intersect([$python_command, $pip_command], $other_names))) {
            $other_name = $other['name'] ?? $other_id;
            return "One of the commands is already used by the instance \"{$other_name}\".";
        }
    }

    return null;
}

// Accepts command names made of letters, numbers, dots, plus, underscores and hyphens, e.g. python3.14 or pip-media
function is_valid_command_name($name) {
    return is_string($name)
        && strlen($name) <= max_command_name_length
        && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+\-]*$/D', $name) === 1;
}

// Suggests free command names for a new instance of a Python version, e.g. python3.14 and pip3.14.
// A number follows when that name is taken (python3.14-2)
function suggest_command_names($minor, $instances) {
    $used = [];

    foreach ($instances as $instance) {
        $used[] = $instance['python_command'] ?? '';
        $used[] = $instance['pip_command'] ?? '';
    }

    for ($number = 1; $number < 100; $number++) {
        $suffix = $number === 1 ? '' : "-{$number}";
        $python_command = "python{$minor}{$suffix}";
        $pip_command = "pip{$minor}{$suffix}";

        $is_unused = !in_array($python_command, $used, true) && !in_array($pip_command, $used, true);
        $is_free = find_foreign_command($python_command) === null && find_foreign_command($pip_command) === null;

        if ($is_unused && $is_free)
            return ['python_command' => $python_command, 'pip_command' => $pip_command];
    }

    return ['python_command' => '', 'pip_command' => ''];
}

// ========================
// Creating and removing wrappers
// ========================

// Takes the lock every change of the wrappers runs under and waits for it. Returns the handle or null.
// Requests of the page and jobs of different instances change /usr/bin at the same time,
// e.g. Make Default in one tab while a package run of another instance ends.
// Each of them looks at all wrappers and has to see them complete
function acquire_commands_lock() {
    ensure_dir(locks_dir);

    // Close on exec (e): nothing started while the lock is held may inherit it
    $handle = fopen(locks_dir . '/commands.lock', 'ce');

    if ($handle)
        flock($handle, LOCK_EX);

    return $handle ?: null;
}

// Recreates the commands of every instance and stores their problems in each status, the page lists them.
// Every change runs it for all instances (a save, a package run, an update, a start, a stop and the boot),
// so a name always ends up with the instance it belongs to and moves on right away when that changes
function sync_all_commands() {
    $lock = acquire_commands_lock();

    // The instances are read under the lock, a change saved while it was waited for is already part of them
    $instances = sort_instances(load_instances());
    $claims = get_command_claims($instances);

    // Every wrapper that is no longer claimed by its instance goes before any is created.
    // So a name handed over (python3 to a new default, yt-dlp to the default instance) is free for its new owner.
    // Wrappers of a removed instance are claimed by nobody and go as well
    foreach (list_directory_entries(command_target_dir) as $file_name) {
        $owner = get_wrapper_owner(command_target_dir . "/{$file_name}");

        if ($owner !== null && !isset($claims[$owner['id']][$file_name]))
            @unlink(command_target_dir . "/{$file_name}");
    }

    // The problems are stored inside the lock as well, a sync that waited for this one can only store after it
    foreach ($instances as $id => $instance)
        store_command_problems($id, sync_instance_commands($id, $claims[$id]));

    if ($lock !== null)
        release_lock($lock);
}

// Decides which instance gets each name, returns [id => [name => target]] for every instance.
// The Python, pip and general commands come first, so a package command never takes one of them.
// The package commands follow, a name two instances bring goes to the first in the order of sort_instances():
// the default instance, then the older one
function get_command_claims($instances) {
    $planned_by_id = [];
    $claims = [];
    $claimed_names = [];

    foreach ($instances as $id => $instance) {
        $planned_by_id[$id] = get_planned_commands($id, $instance);
        $claims[$id] = [];
    }

    foreach ([false, true] as $is_package_pass)
        foreach ($planned_by_id as $id => $planned)
            foreach ($planned as $name => $target) {
                $is_package_command = get_command_kind($target) === 'package';

                if ($is_package_command !== $is_package_pass || isset($claimed_names[$name]))
                    continue;

                $claimed_names[$name] = true;
                $claims[$id][$name] = $target;
            }

    return $claims;
}

// Stores the command problems of an instance in its status.
// Only a problem that is new since the last sync is written into its log, every sync checks all instances
function store_command_problems($id, $problems) {
    $known_problems = read_status($id)['command_problems'] ?? [];
    set_status_fields($id, ['command_problems' => $problems]);

    foreach ($problems as $problem)
        if (!in_array($problem, $known_problems, true))
            write_log($id, "Command {$problem}");
}

// Creates the wrappers an instance claims, unclaimed ones were removed before.
// A name used by the system, another plugin or another instance is skipped.
// A name hidden by a shell alias is created and reported. Returns one problem text per affected name.
// The caller holds the lock of the wrappers
function sync_instance_commands($id, $planned) {
    $problems = [];
    $aliases = empty($planned) ? [] : find_shell_aliases();

    foreach ($planned as $name => $target) {
        $path = command_target_dir . "/{$name}";
        $foreign_path = find_foreign_command($name);
        $owner = get_wrapper_owner($path);

        // Package commands step aside quietly. Packages bring many small helpers (e.g. pygmentize)
        // that several instances share. Only the Python, pip and general commands are worth a warning
        $is_package_command = get_command_kind($target) === 'package';

        if ($foreign_path !== null) {
            if (!$is_package_command)
                $problems[] = "{$name}: not created, already provided by something else ({$foreign_path})";

            // A wrapper of this instance from before stays hidden behind the other command, it goes
            if ($owner !== null && $owner['id'] === $id)
                @unlink($path);

            continue;
        }

        if ($owner !== null && $owner['id'] !== $id) {
            if (!$is_package_command)
                $problems[] = "{$name}: not created, already used by another instance";

            continue;
        }

        // An alias that only calls the command of the same name (alias python='python -u') still runs the wrapper
        $alias = $aliases[$name] ?? null;
        $alias_command = $alias === null ? '' : strtok($alias['value'], " \t");
        $alias_runs_wrapper = $alias_command === $name || $alias_command === $path;

        if (!$is_package_command && $alias !== null && !$alias_runs_wrapper) {
            $alias_note = "the shell alias in {$alias['file']} runs \"{$alias['value']}\" instead";
            $problems[] = "{$name}: created, but {$alias_note}";
        }

        $content = build_wrapper_content($id, $target);

        // An unchanged wrapper is left as it is, the boot drive is not involved but /usr/bin is touched less
        if (is_file($path) && file_get_contents($path) === $content)
            continue;

        if (!write_file_atomic($path, $content, 0755))
            $problems[] = "{$name}: the command could not be created";
    }

    return $problems;
}

// Removes every wrapper of an instance, or of every instance when the id is null, under the lock of the wrappers
function remove_instance_commands($id = null) {
    $lock = acquire_commands_lock();
    remove_wrappers_of($id);

    if ($lock !== null)
        release_lock($lock);
}

// Removes every wrapper of an instance, or of every instance when the id is null.
// The caller holds the lock of the wrappers
function remove_wrappers_of($id) {
    foreach (list_directory_entries(command_target_dir) as $file_name) {
        $path = command_target_dir . "/{$file_name}";
        $owner = get_wrapper_owner($path);

        if ($owner !== null && ($id === null || $owner['id'] === $id))
            @unlink($path);
    }
}

// ========================
// Building wrappers
// ========================

// Returns every command an instance should have as [name => target]: its own Python and pip command,
// the general names when it is the default instance and the commands of its packages when they are switched on.
// A disabled instance (once its stop job is done), or one whose Python is not in RAM, has no commands at all
function get_planned_commands($id, $instance) {
    $planned = [];

    // A disabled instance keeps its commands while its stop job runs, its 6_instance_stopping.sh may call them
    $is_stopping = (read_status($id)['job']['type'] ?? '') === 'stop';

    if ((!is_instance_enabled($instance) && !$is_stopping) || !is_file(get_instance_python_path($id)))
        return $planned;

    if (($instance['python_command'] ?? '') !== '')
        $planned[$instance['python_command']] = 'python';

    if (($instance['pip_command'] ?? '') !== '')
        $planned[$instance['pip_command']] = 'pip';

    if (!empty($instance['is_default']))
        foreach (alias_commands as $alias => $target)
            if (($instance['aliases'][$alias] ?? false) === true && !isset($planned[$alias]))
                $planned[$alias] = $target;

    if ($instance['package_commands'] ?? true)
        foreach (list_package_commands($id) as $name)
            if (!isset($planned[$name]))
                $planned[$name] = $name;

    return $planned;
}

// Lists the commands that packages of an instance brought along (e.g. yt-dlp, pyinstaller).
// The files of Python itself are left out
function list_package_commands($id) {
    $bin_dir = get_instance_bin_dir($id);
    $commands = [];

    foreach (list_directory_entries($bin_dir) as $file_name) {
        $path = "{$bin_dir}/{$file_name}";

        if (!is_file($path) || !is_executable($path) || !is_valid_command_name($file_name))
            continue;

        $is_python_own = false;

        foreach (python_own_bin_patterns as $pattern)
            if (preg_match($pattern, $file_name) === 1)
                $is_python_own = true;

        if (!$is_python_own)
            $commands[] = $file_name;
    }

    sort($commands);
    return $commands;
}

// Tells for every package command of an instance who holds its name, the settings tab colors the names by it.
// active: this instance. instance: another instance, holder is its name.
// foreign: the system or another plugin, holder is the plugin or the path. inactive: nobody holds it.
// Only RAM is read, a few stat calls per name and the marker line of a wrapper
function get_package_command_states($id, $instances) {
    $states = [];

    foreach (list_package_commands($id) as $name) {
        $owner = get_wrapper_owner(command_target_dir . "/{$name}");

        if ($owner !== null) {
            $is_own = $owner['id'] === $id;
            $holder = $is_own ? '' : (string)($instances[$owner['id']]['name'] ?? $owner['id']);
            $states[] = ['name' => $name, 'state' => $is_own ? 'active' : 'instance', 'holder' => $holder];
            continue;
        }

        $foreign_path = find_foreign_command($name);

        if ($foreign_path === null) {
            $states[] = ['name' => $name, 'state' => 'inactive', 'holder' => ''];
            continue;
        }

        // A wrapper of Custom CLI Tools carries that plugin name in the line below the shebang.
        // Only the first two lines are read, a foreign program can be large
        $marker_line = '';
        $handle = is_file($foreign_path) ? @fopen($foreign_path, 'r') : false;

        if ($handle) {
            fgets($handle, 256);
            $marker_line = (string)fgets($handle, 256);
            fclose($handle);
        }

        $is_custom_cli_tool = strpos($marker_line, '# custom.cli.tools') === 0;
        $holder = $is_custom_cli_tool ? 'Custom CLI Tools' : $foreign_path;
        $states[] = ['name' => $name, 'state' => 'foreign', 'holder' => $holder];
    }

    return $states;
}

// The bin folder of an instance in RAM
function get_instance_bin_dir($id) {
    return ram_dir . "/{$id}/bin";
}

// Returns the kind stored in the marker of a wrapper for what it starts
function get_command_kind($target) {
    return in_array($target, ['python', 'pip'], true) ? $target : 'package';
}

// Builds the content of a wrapper: shebang, marker, the certificate fallback and the lines that start the program.
// The target is python, pip or the name of a package command
function build_wrapper_content($id, $target) {
    $bin_dir = get_instance_bin_dir($id);
    $plugin_name = plugin_name;
    $kind = get_command_kind($target);

    // The marker names the instance of the wrapper and what kind of command it is.
    // The bundled OpenSSL of a standalone build looks for /etc/ssl/cert.pem,
    // the certificate bundle of the system is used when that file is missing
    $lines = [
        '#!/bin/sh',
        "# {$plugin_name}:{$id}:{$kind}",
        'if [ -z "$SSL_CERT_FILE" ] && [ ! -e /etc/ssl/cert.pem ] && [ -e /etc/ssl/certs/ca-certificates.crt ]; then',
        '    export SSL_CERT_FILE=/etc/ssl/certs/ca-certificates.crt',
        'fi'
    ];

    if ($kind === 'python')
        $lines[] = "exec {$bin_dir}/python3 \"\$@\"";

    // pip install and pip uninstall go through the package list, so what they install survives a reboot.
    // The command may come after options (pip -q install), so every word is looked at.
    // The bridge finds the real command. Every other pip command is plain pip,
    // and so is every call with PYTHON_TOOLKIT_PLAIN_PIP set
    if ($kind === 'pip') {
        $bridge = emhttp_dir . '/php/run_pip_from_terminal.php';
        $lines[] = 'if [ -z "$PYTHON_TOOLKIT_PLAIN_PIP" ]; then';
        $lines[] = '    for argument in "$@"; do';
        $lines[] = '        case "$argument" in';
        $lines[] = "            install|uninstall) exec /usr/bin/php {$bridge} {$id} \"\$@\" ;;";
        $lines[] = '        esac';
        $lines[] = '    done';
        $lines[] = 'fi';
        $lines[] = "exec {$bin_dir}/python3 -m pip \"\$@\"";
    }

    // A package command starts the script pip placed in the bin folder, its shebang points to this instance
    if ($kind === 'package')
        $lines[] = "exec {$bin_dir}/{$target} \"\$@\"";

    $content = implode("\n", $lines);
    return "{$content}\n";
}

// ========================
// Running Python processes
// ========================

// The running Python processes for the Processes tab. Everything is read from /proc, no tool is needed.
// A process whose program lies in the RAM folder of an instance belongs to that instance.
// Any other program named python is a foreign Python (another plugin, /boot/extra).
// Processes inside Docker containers or VMs are left out, they run in a mount namespace of their own.
// The processes of an instance can be stopped from the page.
// The tasks of the plugin itself (the package worker and the pip runs it starts) cannot

// The signals the page may send: stop asks the program to end and lets it clean up, kill ends it at once
const process_signals = ['stop' => 'TERM', 'kill' => 'KILL'];

// Linux on x86_64 counts the start time of a process in ticks of a hundredth second (CLK_TCK)
const process_ticks_per_second = 100;

// Seconds a restart waits for a program to end after the stop signal, a program still running then is killed
const process_restart_wait_seconds = 10;

// Returns every running Python process, sorted by PID. The fields of a process are listed in read_python_process()
function list_python_processes() {
    // The system start time from /proc/stat, the start of every process is counted from it
    $stat = (string)@file_get_contents('/proc/stat');
    $boot_time = preg_match('/^btime\s+(\d+)$/m', $stat, $matches) === 1 ? (int)$matches[1] : 0;

    $own_pid = getmypid();
    $host_namespace = (string)@readlink('/proc/1/ns/mnt');
    $processes = [];

    foreach (scandir('/proc') ?: [] as $entry) {
        if (!ctype_digit($entry) || (int)$entry === $own_pid)
            continue;

        // A container sees a file system of its own, its processes are not Pythons of this server
        if ((string)@readlink("/proc/{$entry}/ns/mnt") !== $host_namespace)
            continue;

        $process = read_python_process((int)$entry, $boot_time);

        if ($process !== null)
            $processes[$process['pid']] = $process;
    }

    // The tasks of the plugin itself are the package worker and everything it started (pip, the builds pip runs).
    // They end by themselves and are never stopped from the page
    $worker_name = basename(worker_script);

    foreach ($processes as $pid => $process)
        if (strpos($process['command'], $worker_name) !== false)
            $processes[$pid]['type'] = 'plugin';

    // A child of a plugin task is a plugin task as well, each pass reaches one level deeper
    do {
        $changed = false;

        foreach ($processes as $pid => $process) {
            $parent = $processes[$process['parent']] ?? null;

            if ($process['type'] !== 'plugin' && $parent !== null && $parent['type'] === 'plugin') {
                $processes[$pid]['type'] = 'plugin';
                $changed = true;
            }
        }
    } while ($changed);

    ksort($processes);
    return array_values($processes);
}

// Reads one process, null when it is no Python process or ended while it was read. Its fields:
// pid, parent, instance (the id, empty for a foreign Python), command (the command line),
// type (terminal or background), terminal, user, seconds (how long it runs), memory, program,
// outdated (the program was replaced by a Python update since the process started)
function read_python_process($pid, $boot_time) {
    // The program a process runs tells who it belongs to
    $program = @readlink("/proc/{$pid}/exe");

    if (!is_string($program) || $program === '')
        return null;

    // After a Python update the old folder of an instance is renamed and deleted.
    // A process started before still runs its program, which /proc then names "<id>.old/... (deleted)"
    $is_deleted = substr($program, -10) === ' (deleted)';

    if ($is_deleted)
        $program = substr($program, 0, -10);

    // Group 1 is the id of the instance, a folder of an update in progress ends with .old or .new (group 2)
    $ram_pattern = preg_quote(ram_dir, '#');
    $is_of_instance = preg_match("#^{$ram_pattern}/([a-f0-9]{8})(\\.old|\\.new)?/#", $program, $matches) === 1;
    $is_foreign_python = !$is_of_instance && preg_match('/^python[0-9.]*$/D', basename($program)) === 1;

    if (!$is_of_instance && !$is_foreign_python)
        return null;

    $instance_id = $is_of_instance ? $matches[1] : '';
    $is_outdated = $is_of_instance && ($is_deleted || ($matches[2] ?? '') !== '');

    $stat = (string)@file_get_contents("/proc/{$pid}/stat");
    $status = (string)@file_get_contents("/proc/{$pid}/status");
    $arguments = explode("\0", trim((string)@file_get_contents("/proc/{$pid}/cmdline"), "\0"));

    // The interpreter of an instance is named by its file only.
    // Its full path is the program and would repeat in every line
    if (text_starts_with($arguments[0], ram_dir . '/'))
        $arguments[0] = basename($arguments[0]);

    $command_line = trim(implode(' ', $arguments));

    // The name in brackets may contain spaces, the fields after it are fixed: 4 is the parent, 22 the start time
    $fields = explode(' ', trim(substr($stat, (int)strrpos($stat, ')') + 2)));

    if (count($fields) < 20)
        return null;

    $started = $boot_time + intdiv((int)$fields[19], process_ticks_per_second);
    $memory_kb = preg_match('/^VmRSS:\s+(\d+)/m', $status, $matches) === 1 ? (int)$matches[1] : 0;
    $uid = preg_match('/^Uid:\s+(\d+)/m', $status, $matches) === 1 ? (int)$matches[1] : 0;

    // The name of the user, its number when the name cannot be looked up
    $user = (string)$uid;

    if (function_exists('posix_getpwuid'))
        $user = posix_getpwuid($uid)['name'] ?? $user;

    // Standard input on a terminal means someone works with it right now, everything else runs in the background
    $input = (string)@readlink("/proc/{$pid}/fd/0");
    $is_terminal = text_starts_with($input, '/dev/pts/') || text_starts_with($input, '/dev/tty');
    $terminal = $is_terminal ? substr($input, 5) : '';

    return [
        'pid' => $pid,
        'parent' => (int)$fields[1],
        'instance' => $instance_id,
        'command' => $command_line !== '' ? $command_line : $program,
        'type' => $is_terminal ? 'terminal' : 'background',
        'terminal' => $terminal,
        'user' => $user,
        'seconds' => max(0, time() - $started),
        'memory' => $memory_kb * 1024,
        'program' => $program,
        'outdated' => $is_outdated
    ];
}

// Sends a signal (stop or kill) to one process of an instance. Returns the error message or null.
// Without a PID every process of the instance gets it, except the tasks of the plugin.
// The processes are checked right before.
// So a PID that ended and was given to another program in the meantime is never hit
function signal_instance_processes($id, $signal, $pid = null) {
    if (!isset(process_signals[$signal]))
        return 'Unknown signal.';

    // The whole list is read, whether a process is a task of the plugin also depends on its parent
    $has_match = false;
    $pids = [];

    foreach (list_python_processes() as $process) {
        if ($process['instance'] !== $id || ($pid !== null && $process['pid'] !== $pid))
            continue;

        $has_match = true;

        if ($process['type'] !== 'plugin')
            $pids[] = (string)$process['pid'];
    }

    if (!$has_match)
        return $pid === null ? 'This instance runs no process.' : 'This process is no longer running.';

    if (empty($pids))
        return 'This is a task of the plugin itself, it ends by itself.';

    $signal_name = process_signals[$signal];
    $exit_code = run_process(array_merge(['kill', "-{$signal_name}"], $pids), $output);

    return $exit_code === 0 ? null : "The signal could not be sent: {$output}";
}

// Restarts one background process of an instance, without a PID every one of them. Returns the error message or null.
// Every program gets the stop signal and is killed when it still runs after process_restart_wait_seconds.
// Then it starts again exactly like before: same command line, working folder, environment and user.
// Its output goes to the file it wrote to before (e.g. the log of a script), otherwise nowhere.
// Programs in a terminal and the tasks of the plugin are never restarted
function restart_instance_processes($id, $pid = null) {
    $has_match = false;
    $launches = [];

    foreach (list_python_processes() as $process) {
        if ($process['instance'] !== $id || ($pid !== null && $process['pid'] !== $pid))
            continue;

        $has_match = true;

        if ($process['type'] !== 'background')
            continue;

        // Everything the new start needs is read now, the process is gone afterwards
        $launch = read_process_launch($process['pid']);

        if ($launch !== null)
            $launches[$process['pid']] = $launch;
    }

    if (!$has_match)
        return $pid === null ? 'This instance runs no process.' : 'This process is no longer running.';

    if (empty($launches))
        return 'Only programs that run in the background can be restarted.';

    $running = array_keys($launches);
    run_process(array_merge(['kill', '-TERM'], array_map('strval', $running)), $output);

    // Every program gets the same time to end, the check runs four times a second
    $deadline = microtime(true) + process_restart_wait_seconds;

    while (!empty($running) && microtime(true) < $deadline) {
        usleep(250000);
        $still_running = [];

        foreach ($running as $running_pid)
            if (file_exists("/proc/{$running_pid}"))
                $still_running[] = $running_pid;

        $running = $still_running;
    }

    // Programs that ignored the stop signal are killed, they are gone a moment later
    if (!empty($running)) {
        run_process(array_merge(['kill', '-KILL'], array_map('strval', $running)), $output);
        usleep(250000);
    }

    $failed = [];

    foreach ($launches as $launch) {
        $command_line = implode(' ', $launch['arguments']);

        // setsid starts the program in a session of its own, so it keeps running after this request.
        // A program of another user than root runs as that user and group again
        $command = ['/usr/bin/setsid', '-f'];

        if ($launch['uid'] !== 0) {
            $user_arguments = ["--reuid={$launch['uid']}", "--regid={$launch['gid']}", '--init-groups'];
            $command = array_merge($command, ['/usr/bin/setpriv'], $user_arguments);
        }

        $command = array_merge($command, $launch['arguments']);
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $launch['outputs'][1], 'a'],
            2 => ['file', $launch['outputs'][2], 'a']
        ];
        $handle = @proc_open($command, $descriptors, $pipes, $launch['cwd'], $launch['environment']);

        if (!is_resource($handle)) {
            $failed[] = $command_line;
            continue;
        }

        proc_close($handle);
        write_log($id, "Restarted: {$command_line}");
    }

    if (!empty($failed)) {
        $failed_lines = implode("\n", $failed);
        return "Could not be started again:\n{$failed_lines}";
    }

    return null;
}

// Reads what starting a process again exactly like it runs now needs, null when it ended in the meantime:
// arguments, working folder, environment, user and group, and the files its output and errors go to
function read_process_launch($pid) {
    $arguments = explode("\0", rtrim((string)@file_get_contents("/proc/{$pid}/cmdline"), "\0"));
    $cwd = @readlink("/proc/{$pid}/cwd");
    $status = (string)@file_get_contents("/proc/{$pid}/status");

    if ($arguments[0] === '' || !is_string($cwd) || $status === '')
        return null;

    // A working folder that is gone by now is replaced by the root folder
    if (!is_dir($cwd))
        $cwd = '/';

    // The environment is one NAME=value per entry, separated by zero bytes
    $environment = [];

    foreach (explode("\0", (string)@file_get_contents("/proc/{$pid}/environ")) as $entry) {
        $separator = strpos($entry, '=');

        if ($separator !== false && $separator > 0)
            $environment[substr($entry, 0, $separator)] = substr($entry, $separator + 1);
    }

    // A program called by its name alone is looked up in the PATH it was started with
    if (strpos($arguments[0], '/') === false) {
        foreach (explode(':', $environment['PATH'] ?? '') as $dir) {
            if ($dir === '' || !is_executable("{$dir}/{$arguments[0]}"))
                continue;

            $arguments[0] = "{$dir}/{$arguments[0]}";
            break;
        }
    }

    // Output that went into a file goes there again, a pipe or a terminal ended with the process
    $outputs = [];

    foreach ([1, 2] as $descriptor) {
        $target = (string)@readlink("/proc/{$pid}/fd/{$descriptor}");
        $is_file_target = text_starts_with($target, '/') && is_file($target);
        $outputs[$descriptor] = $is_file_target ? $target : '/dev/null';
    }

    $uid = preg_match('/^Uid:\s+(\d+)/m', $status, $matches) === 1 ? (int)$matches[1] : 0;
    $gid = preg_match('/^Gid:\s+(\d+)/m', $status, $matches) === 1 ? (int)$matches[1] : 0;

    return [
        'arguments' => $arguments,
        'cwd' => $cwd,
        'environment' => $environment,
        'outputs' => $outputs,
        'uid' => $uid,
        'gid' => $gid
    ];
}