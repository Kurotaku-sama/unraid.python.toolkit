<?
// Updates from the command line. CLI only, exits with 1 when something failed.
// Used by the schedules of the page (cron) and by anyone who runs updates on their own, e.g. through User Scripts.
// Each instance is handled under its own job lock. A job started from the page finishes first,
// and the page shows the progress of this run.
// Without targets nothing happens, the usage is printed.
// The automatic update settings of an instance only count for --scheduled, any other call does what it asks for.
// Disabled instances are only updated with the setting Update Inactive Instances or with --force

if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_jobs.php';
require_once __DIR__ . '/helper_packages.php';
require_once __DIR__ . '/helper_updates.php';

// Printed when the call names no target, every option this script knows
const update_usage = <<<'TEXT'
Usage: php run_updates.php (--all | <name or ID> ...) [options]

Targets:
  --all                  every instance
  <name or ID>           only these instances, a name used by several instances needs the ID

Options:
  --check                only look for updates, nothing is installed
  --python               only Python (a newer build of the same version)
  --packages             only the packages, missing packages are tried again
  --package <name>       only this package of one named instance, can be repeated
  --notify               also send the result as an Unraid notification
  --force                also update disabled instances, even when Update Inactive Instances is off

Disabled instances are skipped unless Update Inactive Instances is switched on in the Settings or --force is given.
The automatic update settings of the instances do not matter here, they only control the built-in schedule.
TEXT;

// The arguments: names or IDs of instances, the switches and the packages behind --package
$usage = update_usage;
$known_flags = ['--all', '--check', '--python', '--packages', '--notify', '--force', '--scheduled'];
$targets = [];
$flags = [];
$package_names = [];

for ($index = 1; $index < count($argv); $index++) {
    $argument = $argv[$index];

    if ($argument === '--package') {
        $index++;
        $package_names[] = (string)($argv[$index] ?? '');
        continue;
    }

    if (!text_starts_with($argument, '--')) {
        $targets[] = $argument;
        continue;
    }

    if (!in_array($argument, $known_flags, true))
        exit_with_error("Unknown option {$argument}.\n\n{$usage}");

    $flags[$argument] = true;
}

$is_all = isset($flags['--all']);
$is_scheduled = isset($flags['--scheduled']);
$is_forced = isset($flags['--force']);

// Without a target nothing is updated by mistake, the call only shows what it can do
if (!$is_all && empty($targets)) {
    echo "{$usage}\n";
    exit(0);
}

if ($is_all && !empty($targets))
    exit_with_error('Use either --all or names of instances, not both.');

if ($is_scheduled && ($is_all || $is_forced || count($targets) !== 1))
    exit_with_error('--scheduled needs exactly one instance ID and no --all or --force.');

if (!empty($package_names) && count($targets) !== 1)
    exit_with_error('--package needs exactly one named instance.');

$instances = sort_instances(load_instances());
$ids = $is_all ? array_keys($instances) : [];

// A target is the ID of an instance or its name, names are compared without regard to case (umlauts included)
foreach ($targets as $target) {
    $matches = isset($instances[$target]) ? [$target] : [];

    if (empty($matches))
        foreach ($instances as $id => $instance)
            if (mb_strtolower($instance['name']) === mb_strtolower($target))
                $matches[] = $id;

    if (empty($matches))
        exit_with_error("No instance is named \"{$target}\".");

    if (count($matches) > 1)
        exit_with_error("Several instances are named \"{$target}\", use the ID instead.");

    $ids[] = $matches[0];
}

$ids = array_values(array_unique($ids));

// A disabled instance is only updated when the Settings allow it or the call forces it
$includes_disabled = $is_forced || get_setting('update_inactive_instances', 'no') === 'yes';

// Every package of --package has to be on the list of the instance, an update of anything else would add it
foreach ($package_names as $package_name) {
    $listed_keys = array_keys($instances[$ids[0]]['packages'] ?? []);

    if ($package_name === '' || !in_array(get_package_key($package_name), $listed_keys, true))
        exit_with_error("\"{$package_name}\" is not on the package list of this instance.");
}

// The plan of a call from a terminal, see run_instance_updates().
// Everything is updated, or only what the switches ask for. With --check the updates are only shown
$is_check = isset($flags['--check']);
$action = $is_check ? 'report' : 'install';
$only_python = isset($flags['--python']) && !isset($flags['--packages']) && empty($package_names);
$only_packages = !empty($package_names) || (isset($flags['--packages']) && !isset($flags['--python']));

$manual_plan = [
    'python' => $only_packages ? 'skip' : $action,
    'packages' => $only_python ? 'skip' : $action,
    'retry_missing' => !$is_check && !$only_python && empty($package_names),
    'package_names' => $package_names,
    'notify' => isset($flags['--notify'])
];

$has_failed = false;

foreach ($ids as $id) {
    $instance = $instances[$id];
    $plan = $manual_plan;

    // A schedule does what the two update settings of the instance say:
    // "Notify only" reports, "Install and notify" installs, "Install silently" installs and only reports failures.
    // Missing packages are tried again whenever package updates are on.
    // Notifications are the only way a schedule reports
    if ($is_scheduled) {
        $actions = ['disabled' => 'skip', 'notify' => 'report', 'install' => 'install', 'install_silent' => 'install_silent'];
        $python = $actions[$instance['python_updates'] ?? 'disabled'] ?? 'skip';
        $packages = $actions[$instance['package_updates'] ?? 'disabled'] ?? 'skip';

        $plan = [
            'python' => $python,
            'packages' => $packages,
            'retry_missing' => $packages !== 'skip',
            'package_names' => [],
            'notify' => true
        ];
    }

    if (!is_instance_enabled($instance) && !$includes_disabled) {
        // A schedule of a disabled instance ends quietly, a call from a terminal says why nothing happened
        if (!$is_scheduled) {
            echo "=== {$instance['name']} ({$id})\n";
            echo "Skipped, the instance is disabled. ";
            echo "Switch on Update Inactive Instances in the Settings or add --force.\n";
        }

        continue;
    }

    // A schedule with both update settings disabled has nothing to do
    if ($plan['python'] === 'skip' && $plan['packages'] === 'skip')
        continue;

    echo "=== {$instance['name']} ({$id})\n";
    $lock = acquire_job_lock_waiting($id);

    if ($lock === null) {
        echo "The lock of the instance could not be opened.\n";
        $has_failed = true;
        continue;
    }

    $result = run_instance_updates($id, $plan);
    release_lock($lock);

    foreach ($result['lines'] as $line)
        echo "{$line}\n";

    if (!$result['ok'])
        $has_failed = true;
}

exit($has_failed ? 1 : 0);

// Ends with an error message for the terminal
function exit_with_error($text) {
    fwrite(STDERR, "{$text}\n");
    exit(1);
}