<?
// Called by the remove script of the .plg before the plugin package is removed. CLI only.
// 6_instance_stopping.sh of every running instance runs first.
// Every program still running with the Python of an instance is ended then, pip calls of a stopped job included.
// Then everything in RAM goes: the commands, every Python and the logs.
// The data on the boot drive (settings, Python archives, wheels, scripts) stays,
// so a later install picks up where this one ended.
// Only the cron file goes, Unraid would otherwise keep running the schedules of a removed plugin

if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_commands.php';
require_once __DIR__ . '/helper_instances.php';
require_once __DIR__ . '/helper_python_versions.php';

// Running jobs and their pip calls are stopped first.
// They would otherwise write into folders that are being removed.
// The pattern names the job scripts only, this script itself must not match
$plugin_pattern = preg_quote(plugin_name);
$job_scripts = 'php/run_(background_job|on_boot|updates|pip_from_terminal|on_array_event)\.php';
$job_pattern = quote_shell_arg("{$plugin_pattern}/({$job_scripts}|scripts/package_worker\\.py)");
exec("pkill -f {$job_pattern} > /dev/null 2>&1");

// Background scripts of the instances end while their Python is still there
foreach (sort_instances(load_instances()) as $id => $instance)
    if (is_instance_enabled($instance) && is_runtime_extracted($id, $instance))
        run_stop_scripts($id);

echo "6_instance_stopping.sh of every running instance done.\n";

// Every program of an instance gets the stop signal, one still running after a few seconds is killed.
// Only programs of an instance are hit, the instance of any other Python (system, other plugins) is empty.
// A pip call of a job stopped above has lost its worker but runs on, a background program would keep its deleted
// files open until the next reboot. Both would otherwise write into folders that are being removed
$wait_seconds = 5;

foreach (['TERM', 'KILL'] as $signal_name) {
    $pids = [];

    foreach (list_python_processes() as $process)
        if ($process['instance'] !== '')
            $pids[] = (string)$process['pid'];

    if (empty($pids))
        break;

    run_process(array_merge(['kill', "-{$signal_name}"], $pids));

    // Only the stop signal is waited for, a killed program ends right away
    for ($second = 0; $signal_name === 'TERM' && $second < $wait_seconds; $second++) {
        $is_any_running = false;

        foreach (list_python_processes() as $process)
            if ($process['instance'] !== '')
                $is_any_running = true;

        if (!$is_any_running)
            break;

        sleep(1);
    }
}

echo "Programs of the instances ended.\n";

remove_instance_commands();
echo "Commands removed.\n";

$quoted_ram_dir = quote_shell_arg(ram_dir);
$quoted_temp_dir = quote_shell_arg(temp_dir);
exec("rm -rf {$quoted_ram_dir} {$quoted_temp_dir}");
echo "Python instances removed from RAM.\n";

@unlink(cron_file);

if (is_executable('/usr/local/sbin/update_cron'))
    exec('/usr/local/sbin/update_cron 2>&1');