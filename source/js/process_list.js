// Processes tab: every Python program that runs right now, grouped by instance and loaded again every few seconds while
// "Refresh automatically" is ticked, the setting Refresh Processes Automatically decides how it starts. Stop sends
// SIGTERM, Kill sends SIGKILL, both only to processes of an instance. The header of every instance tells how many processes it runs, the job monitor brings the counts with every poll

// The setting Processes Refresh Interval, whole seconds from 1 to 60
const process_refresh_ms = Math.min(60, Math.max(1, Number(cfg_pt.processes_refresh_interval) || 10)) * 1000;
let process_refresh_timer = null;

// The processes of the last load by PID, the confirmation of Stop and Kill names the command
let shown_processes = {};

// The number of running processes of every instance from the last poll of the job monitor, by instance id, used
// whenever the header of an instance is drawn again
let process_counts = {};

// Loads and renders every running Python process, then schedules the next load while the refresh is ticked
async function load_process_list() {
    const list_el = document.getElementById('process-list');
    if (!list_el) return;

    clearTimeout(process_refresh_timer);

    try {
        const data = await post_action('web_process_actions', { action: 'get_list' });

        if (data.success) {
            shown_processes = Object.fromEntries(data.processes.map(process => [process.pid, process]));
            replace_html(list_el, build_process_list_html(data.processes, data.instances));
        } else
            replace_html(list_el, `<div class="no-entries">Error: ${escape_html(data.error)}</div>`);
    } catch (error) {
        console.error(`[${plugin_name}] Error loading processes:`, error);
    }

    if (document.getElementById('process-follow')?.checked)
        process_refresh_timer = setTimeout(load_process_list, process_refresh_ms);
}

// Starts or stops the automatic refresh
function toggle_process_follow() {
    clearTimeout(process_refresh_timer);

    if (document.getElementById('process-follow').checked)
        load_process_list();
}

// Builds the list: one grid for all groups, so the columns of every instance line up below one header. Every instance
// that runs something gets a group title in the order of the instance list, foreign Pythons and processes of instances
// that no longer exist come last
function build_process_list_html(processes, instances) {
    if (processes.length === 0)
        return '<div class="no-entries">No Python program runs right now.</div>';

    const instance_ids = new Set(instances.map(instance => instance.id));

    // One group per instance, a last one for every Python that belongs to none of them
    const groups = instances.map(instance => ({
        id: instance.id,
        title: instance.name,
        processes: processes.filter(process => process.instance === instance.id)
    }));

    groups.push({
        id: '',
        title: `Other Python (not from ${plugin_name})`,
        processes: processes.filter(process => !instance_ids.has(process.instance))
    });

    const groups_html = groups.filter(group => group.processes.length > 0).map(group => `
        <div class="process-group-title">
            <span class="process-group-name">${escape_html(group.title)} <span class="process-group-count">${group.processes.length} ${group.processes.length === 1 ? 'process' : 'processes'}</span></span>
            ${build_group_buttons_html(group)}
        </div>
        ${group.processes.map(process => build_process_row_html(process)).join('')}`).join('');

    return `
        <div class="process-list">
            <div class="process-row process-header">
                <div>PID</div><div>Command</div><div>Type</div><div>Running</div><div>Memory</div><div>User</div><div>Actions</div>
            </div>
            ${groups_html}
        </div>`;
}

// Builds Restart All, Stop All and Kill All for the group of an instance, only when it runs at least two processes
// that can be stopped, for a single one its own buttons do the same. Restart All needs a background program
function build_group_buttons_html(group) {
    const stoppable_count = group.processes.filter(process => process.type !== 'plugin').length;
    const has_background = group.processes.some(process => process.type === 'background');

    if (group.id === '' || stoppable_count < 2)
        return '';

    const safe_id = escape_js_string(group.id);
    const restart_html = has_background
        ? `<input type="button" value="Restart All" title="Stops every background program of this instance and starts it again the same way" onclick="signal_process('${safe_id}', null, 'restart')">`
        : '';

    return `
        <span class="process-group-buttons">
            ${restart_html}
            <input type="button" value="Stop All" title="Asks every program of this instance to end (SIGTERM)" onclick="signal_process('${safe_id}', null, 'stop')">
            <input type="button" value="Kill All" title="Ends every program of this instance at once (SIGKILL)" onclick="signal_process('${safe_id}', null, 'kill')">
        </span>`;
}

// Builds the line of one process. Only processes of an instance get Stop and Kill, tasks of the plugin end by
// themselves. The short values name their column (data-label), a card on a narrow screen shows these names
function build_process_row_html(process) {
    const type_labels = { terminal: `Terminal (${process.terminal})`, background: 'Background', plugin: `${plugin_name} task` };
    const can_signal = process.instance !== '' && process.type !== 'plugin';
    const safe_id = escape_js_string(process.instance);

    const outdated_badge = process.outdated
        ? ' <span class="badge badge-warning" title="Started before a Python update of this instance, it still runs the previous build. Restart it to use the new one.">Previous build</span>'
        : '';

    // A program in a terminal cannot be started again, its terminal is not there for a new start
    const restart_html = can_signal && process.type === 'background'
        ? `<input type="button" value="Restart" title="Stops the program, kills it after 10 seconds if needed, and starts it again the same way" onclick="signal_process('${safe_id}', ${process.pid}, 'restart')">`
        : '';

    const buttons_html = can_signal ? `
        ${restart_html}
        <input type="button" value="Stop" title="Asks the program to end, it can clean up first (SIGTERM)" onclick="signal_process('${safe_id}', ${process.pid}, 'stop')">
        <input type="button" value="Kill" title="Ends the program at once (SIGKILL)" onclick="signal_process('${safe_id}', ${process.pid}, 'kill')">` : '';

    return `
        <div class="process-row">
            <div class="process-cell-pid" data-label="PID">${process.pid}</div>
            <div class="process-cell-command" title="${escape_html(process.program)}"><span class="process-command-text">${escape_html(process.command)}</span>${outdated_badge}</div>
            <div class="process-cell-type" data-label="Type">${escape_html(type_labels[process.type] || process.type)}</div>
            <div class="process-cell-running" data-label="Running">${format_duration(process.seconds)}</div>
            <div class="process-cell-memory" data-label="Memory">${format_file_size(process.memory)}</div>
            <div class="process-cell-user" data-label="User">${escape_html(process.user)}</div>
            <div class="process-cell-actions">${buttons_html}</div>
        </div>`;
}

// Formats a number of seconds with its two largest units, e.g. 2 d 4 h, 5 min 10 s or 40 s
function format_duration(seconds) {
    const units = [['d', 86400], ['h', 3600], ['min', 60], ['s', 1]];
    const parts = [];
    let rest = Math.max(0, Math.floor(seconds));

    for (const [label, size] of units) {
        // Seconds are always shown when nothing larger was, so a fresh process reads "0 s"
        if (rest >= size || (label === 's' && parts.length === 0)) {
            parts.push(`${Math.floor(rest / size)} ${label}`);
            rest %= size;
        }

        if (parts.length === 2) break;
    }

    return parts.join(' ');
}

// Sends Stop or Kill to one process, or without a PID to every process of the instance.
// A confirmation names the commands first.
// The list is loaded again a moment later since a program may need a little time to end.
// Restart All only restarts the background programs, the confirmation lists only those
async function signal_process(id, pid, signal) {
    const target_types = signal === 'restart' ? ['background'] : ['background', 'terminal'];
    const targets = pid === null
        ? Object.values(shown_processes).filter(process => process.instance === id && target_types.includes(process.type))
        : [shown_processes[pid] || { command: `PID ${pid}` }];

    const commands = targets.map(process => process.command).join('\n');
    const is_single = targets.length === 1;
    const subject = is_single ? 'The program is' : `These ${targets.length} programs are`;
    const name = is_single ? 'Process' : 'Processes';

    const texts = {
        stop: { title: `Stop ${name}?`, text: `${commands}\n\n${subject} asked to end and can clean up first.`, button: is_single ? 'Stop' : 'Stop All' },
        kill: { title: `Kill ${name}?`, text: `${commands}\n\n${subject} ended at once, without a chance to clean up.\nUse it when Stop does not help.`, button: is_single ? 'Kill' : 'Kill All' },
        restart: { title: `Restart ${name}?`, text: `${commands}\n\n${subject} asked to end, killed after 10 seconds if still running, and started again the same way.`, button: is_single ? 'Restart' : 'Restart All' }
    };

    const answer = await swal2.fire({
        title: texts[signal].title,
        text: texts[signal].text,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: texts[signal].button
    });

    if (!answer.isConfirmed) return;

    // A restart may wait up to 10 seconds for a program to end, a waiting dialog shows that something happens
    if (signal === 'restart')
        swal2.fire({ title: "Restarting...", allowOutsideClick: false, didOpen: () => swal2.showLoading() });

    try {
        const action = signal === 'restart' ? 'restart' : 'signal';
        const request = { action, id, pid: pid === null ? '' : pid, signal };
        const data = await post_action('web_process_actions', request);

        if (signal === 'restart')
            swal2.close();

        if (!data.success) {
            swal2.fire({ title: "Not Possible", text: data.error, icon: "error" });
            return;
        }

        setTimeout(load_process_list, 1000);
    } catch (error) {
        if (signal === 'restart')
            swal2.close();

        show_request_error(error);
    }
}

// Builds the label in the header of an instance that tells how many processes it runs, nothing while it runs none
function build_process_badge_html(id) {
    const count = process_counts[id] || 0;

    if (count === 0)
        return '';

    return `<span class="badge badge-info" title="Python programs of this instance that run right now, the Processes tab lists them">${count} ${count === 1 ? 'process' : 'processes'}</span>`;
}

// Updates the process label of every instance header, called by the job monitor with the counts of its poll. Each
// header keeps an empty slot for it, so a label can appear and disappear
function update_process_badges(counts) {
    process_counts = counts;

    for (const item of document.querySelectorAll('.instance-item')) {
        const slot_el = item.querySelector('.process-badge-slot');

        if (slot_el)
            replace_html(slot_el, build_process_badge_html(item.dataset.id));
    }
}