<?
// Web endpoint of the Processes tab: every running Python process, grouped by instance on the page, and stopping,
// killing or restarting one or all processes of an instance

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_commands.php';
require_once __DIR__ . '/helper_instances.php';

$action = get_post_text('action');

switch ($action) {
    case 'get_list':
        // The instances in the order of the list, so the page can name and order the groups
        $instances = [];

        foreach (sort_instances(load_instances()) as $id => $instance)
            $instances[] = [
                'id' => $id,
                'name' => (string)($instance['name'] ?? $id),
                'enabled' => is_instance_enabled($instance)
            ];

        send_json(['success' => true, 'processes' => list_python_processes(), 'instances' => $instances]);
        break;

    case 'signal':
    case 'restart':
        $id = get_post_text('id');
        $posted_pid = get_post_text('pid');

        if (!is_valid_instance_id($id))
            send_error('Invalid instance.');

        // Without a PID every process of the instance is meant (Stop All, Kill All, Restart All)
        $pid = $posted_pid === '' ? null : max(2, (int)$posted_pid);

        if ($action === 'restart')
            $error = restart_instance_processes($id, $pid);
        else
            $error = signal_instance_processes($id, get_post_text('signal'), $pid);

        if ($error !== null)
            send_error($error);

        send_json(['success' => true]);
        break;

    default:
        send_error('Unknown action.');
}