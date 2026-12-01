// Instance list: every instance is one item that opens on click. Inside, three tabs hold its packages, its
// settings and its scripts. Unsaved changes are kept in drafts, so a reload of the item (e.g. when a job of it
// finished) never throws away what was typed

// The instances of the last load by id, the page renders from them
let instances_by_id = {};

// Unsaved settings by instance id and field key, written on every input
const settings_drafts = {};

// The revision every unsaved draft started from, by "<instance id>|settings" and "<instance id>|packages". A draft
// is saved with this revision and not with the one of a later reload, so a change another tab made in between is
// reported as a conflict instead of being overwritten by a draft that never showed it
const draft_revisions = {};

// The open tab of every instance, the open items and the general names the default instance can take
const active_tabs = {};
const expanded_items = new Set();
const alias_names = ['python3', 'python', 'py', 'pip3', 'pip'];

// With the setting Remember Open Instances (remember_open_instances) this browser keeps the open instances across reloads
// of the page. The sorting of the package lists starts from the setting Default Package Sorting instead (package_list.js)
const remembers_open_instances = cfg_pt.remember_open_instances !== 'no';
const list_view_storage_key = `${plugin}.list_view`;

restore_list_view();

// Restores the open instances of the last visit. With the setting off the stored view is removed. Browser storage can
// be blocked (e.g. private windows), the page then simply starts with everything closed
function restore_list_view() {
    try {
        if (!remembers_open_instances) {
            localStorage.removeItem(list_view_storage_key);
            return;
        }

        const stored = JSON.parse(localStorage.getItem(list_view_storage_key) || '{}');

        for (const id of stored.expanded_items || [])
            expanded_items.add(String(id));
    } catch (error) {
        // Unreadable or blocked storage, the page works the same without it
    }
}

// Stores the open instances for the next visit, called after every change of them when the setting is on
function save_list_view() {
    if (!remembers_open_instances) return;

    try {
        localStorage.setItem(list_view_storage_key, JSON.stringify({ expanded_items: [...expanded_items] }));
    } catch (error) {
        // Blocked or full storage, the view is then only kept until the page is left
    }
}

// Labels of the update settings and schedules, the same values as update_modes and schedule_frequencies in php
const update_mode_labels = {
    disabled: 'Disabled',
    notify: 'Notify only',
    install: 'Install and notify',
    install_silent: 'Install silently'
};
const schedule_labels = {
    disabled: 'Schedule Disabled',
    hourly: 'Scheduled Hourly',
    daily: 'Scheduled Daily',
    weekly: 'Scheduled Weekly',
    monthly: 'Scheduled Monthly',
    custom: 'Custom'
};

// Counts every started list load, only the newest one may render
let instance_list_request_id = 0;

// Whether the list was loaded once, the job monitor only compares revisions after that
let instance_list_loaded = false;

// Loads and renders every instance
async function load_instance_list() {
    const list_el = document.getElementById('instance-list');
    if (!list_el) return;

    const request_id = ++instance_list_request_id;
    show_list_loading(list_el, 'Loading instances...');

    try {
        const data = await post_action('web_instance_actions', { action: 'get_list' });

        if (request_id !== instance_list_request_id) return;

        if (!data.success) {
            replace_html(list_el, `<div class="no-entries">Error: ${escape_html(data.error)}</div>`);
            return;
        }

        instance_script_info = data.script_info;
        instances_by_id = Object.fromEntries(data.instances.map(instance => [instance.id, instance]));
        instance_list_loaded = true;
        render_instance_list(sort_instance_list(data.instances));

        // The dropdown of the Logs tab follows added, renamed and removed instances.
        // When the chosen view belonged to a removed instance, the view chosen instead is loaded
        if (!(await load_log_sources()))
            load_log();
    } catch (error) {
        if (request_id !== instance_list_request_id) return;

        console.error(`[${plugin_name}] Error loading instances:`, error);
        replace_html(list_el, `<div class="no-entries">Error: ${escape_html(get_error_message(error))}</div>`);
    }
}

// Renders every instance, an empty list explains how to start
function render_instance_list(instances) {
    const list_el = document.getElementById('instance-list');

    if (instances.length === 0) {
        replace_html(list_el, `
            <div class="no-entries">
                No instance yet. Click <strong>Add Instance</strong>, choose a Python version and you are ready to go.
                The first instance becomes the default one and gets the usual commands <strong>python3</strong> and <strong>pip3</strong>.
            </div>`);
        return;
    }

    // Without an enabled default instance the general commands python3, pip3 and the others do not exist
    const default_instance = instances.find(instance => instance.is_default);
    let no_default_html = '';

    if (!default_instance)
        no_default_html = `
        <div class="status-message status-warning">
            <i class="fa fa-info-circle"></i>
            <span class="status-text">No instance is the default one, so <strong>python3</strong>, <strong>pip3</strong> and the other general commands are not available.
            Open an instance and set <strong>Default Instance</strong> to Yes in its Settings tab.</span>
        </div>`;
    else if (!default_instance.enabled)
        no_default_html = `
        <div class="status-message status-warning">
            <i class="fa fa-info-circle"></i>
            <span class="status-text">The default instance "${escape_html(default_instance.name)}" is disabled, so <strong>python3</strong>, <strong>pip3</strong> and the other general commands are not available.
            Enable it, or make another instance the default in its Settings tab.</span>
        </div>`;

    replace_html(list_el, `${no_default_html}${instances.map(instance => build_instance_item_html(instance)).join('')}`);

    for (const instance of instances)
        after_item_rendered(instance.id);
}

// The settings Instance Sorting and Separate Disabled Instances: the field and direction the instances are sorted by
// after the default instance, and whether disabled instances follow after all enabled ones
const [instance_sort_field, instance_sort_direction] = String(cfg_pt.instance_sorting || 'version:desc').split(':');
const separates_disabled_instances = cfg_pt.separate_disabled_instances !== 'no';

// Returns the instances in the order of the list: the default instance first, then with Separate Disabled Instances
// the enabled ones before the disabled ones, each group by the setting Instance Sorting. Equal entries keep the order
// they were added in
function sort_instance_list(instances) {
    const direction = instance_sort_direction === 'desc' ? -1 : 1;

    const compare_field = (first, second) => {
        if (instance_sort_field === 'name')
            return first.name.localeCompare(second.name, undefined, { numeric: true, sensitivity: 'base' });

        if (instance_sort_field === 'version')
            return compare_python_versions(first.version, second.version);

        return first.timestamp_added - second.timestamp_added;
    };

    return [...instances].sort((first, second) =>
        Number(second.is_default) - Number(first.is_default) ||
        (separates_disabled_instances ? Number(second.enabled) - Number(first.enabled) : 0) ||
        direction * compare_field(first, second) ||
        first.timestamp_added - second.timestamp_added);
}

// Compares two Python versions like 3.15.2 and 3.16.0a2: by minor version and patch level, a pre-release (a, b, rc)
// comes before its final release. An unknown version ("?") comes before every other one
function compare_python_versions(first, second) {
    const pre_release_ranks = { a: 0, b: 1, rc: 2, '': 3 };

    // Splits a version into [major, minor, patch, pre-release rank, pre-release number], null when it is no version
    const parse = version => {
        const match = /^(\d+)\.(\d+)\.(\d+)(a|b|rc)?(\d*)$/.exec(version);

        if (!match)
            return null;

        const pre_release_rank = pre_release_ranks[match[4] || ''];
        return [Number(match[1]), Number(match[2]), Number(match[3]), pre_release_rank, Number(match[5] || 0)];
    };

    const first_parts = parse(first);
    const second_parts = parse(second);

    if (!first_parts || !second_parts)
        return Number(Boolean(first_parts)) - Number(Boolean(second_parts));

    for (let index = 0; index < first_parts.length; index++)
        if (first_parts[index] !== second_parts[index])
            return first_parts[index] - second_parts[index];

    return 0;
}

// Moves the item of an instance to its place in the sorted list, its name, version or state may have changed
function place_instance_item(id) {
    const item = find_instance_item(id);
    if (!item) return;

    const sorted_ids = sort_instance_list(Object.values(instances_by_id)).map(instance => instance.id);
    const next_id = sorted_ids[sorted_ids.indexOf(id) + 1];
    const next_item = next_id ? find_instance_item(next_id) : null;

    if (next_item && next_item.previousElementSibling !== item)
        next_item.before(item);
    else if (!next_item && item.parentElement.lastElementChild !== item)
        item.parentElement.append(item);
}

// Builds the whole item of an instance: header and the details with job box, actions and tabs
function build_instance_item_html(instance) {
    const id = instance.id;
    const state = get_instance_state(instance);
    const counts = get_update_counts(instance);
    const tab = active_tabs[id] || 'packages';
    const is_expanded = expanded_items.has(id);

    const default_icon = instance.is_default
        ? '<i class="fa fa-star default-icon" title="Default instance: the general commands python3, pip3, python, pip and py start this one"></i>'
        : '';
    const update_icon = counts.python + counts.packages > 0
        ? '<i class="fa fa-arrow-circle-up update-available-icon" title="Updates available, open the instance to install them"></i>'
        : '';
    const badges = build_runtime_badges_html(instance);

    // A disabled instance has no running Python, its updates and package changes use Python for a moment only
    const can_use_python = !instance.enabled || instance.runtime_ready;
    const disabled_badge = instance.enabled ? '' : '<span class="badge badge-muted" title="This instance is disabled: no Python in RAM, no commands, its scripts do not run">Disabled</span>';

    return `
        <div class="instance-item ${is_expanded ? 'expanded' : ''}" data-id="${escape_html(id)}">
            <div class="instance-header" onclick="toggle_instance_item('${escape_js_string(id)}')">
                <i class="fa fa-chevron-right"></i>
                ${default_icon}
                <span class="instance-name state-${state}">${escape_html(instance.name)}</span>
                <span class="instance-version">Python ${escape_html(instance.version)}</span>
                ${badges}
                ${disabled_badge}
                <span class="process-badge-slot">${build_process_badge_html(id)}</span>
                ${update_icon}
                <i class="fa fa-circle-o-notch fa-spin header-spinner" style="${state === 'working' ? '' : 'display: none;'}"></i>
                <span class="instance-meta">${escape_html(instance.python_command)} | ${escape_html(instance.pip_command)}</span>
            </div>
            <div class="instance-details">
                <div class="instance-details-inner">
                    <div class="instance-job" style="display: none;"></div>
                    ${build_status_messages_html(instance)}
                    ${build_update_notice_html(instance)}
                    <div class="instance-actions">
                        <div class="button-pair">
                            <button type="button" class="job-sensitive" title="Looks for newer versions of the packages and of Python" onclick="check_instance_updates('${escape_js_string(id)}')" ${can_use_python ? '' : 'disabled'}><span class="button-text-start">Check for Updates</span></button>
                            <button type="button" class="job-sensitive" title="Updates every package that has no fixed version" onclick="update_instance_packages('${escape_js_string(id)}')" ${can_use_python ? '' : 'disabled'}><span class="button-text-start">Update Packages</span></button>
                        </div>
                        ${instance.is_default ? '' : `<input type="button" value="Make Default" class="btn-make-default" title="This instance takes over the general commands python3, pip3, python, pip and py" onclick="make_default_instance('${escape_js_string(id)}')">`}
                    </div>
                    <div class="instance-tabs">
                        ${build_tab_button_html(id, 'packages', 'fa-cubes', 'Packages', tab)}
                        ${build_tab_button_html(id, 'settings', 'fa-cogs', 'Settings', tab)}
                        ${build_tab_button_html(id, 'scripts', 'fa-terminal', 'Scripts', tab)}
                    </div>
                    <div class="instance-tab-panel" data-tab="packages" style="${tab === 'packages' ? '' : 'display: none;'}">
                        ${build_package_panel_html(instance)}
                    </div>
                    <div class="instance-tab-panel" data-tab="settings" style="${tab === 'settings' ? '' : 'display: none;'}">
                        ${build_settings_panel_html(instance)}
                    </div>
                    <div class="instance-tab-panel" data-tab="scripts" style="${tab === 'scripts' ? '' : 'display: none;'}">
                        ${build_scripts_panel_html(instance)}
                    </div>
                </div>
            </div>
        </div>`;
}

// Tells the state an instance is in: working, disabled, error, warning or ready
function get_instance_state(instance) {
    if (running_jobs[instance.id])
        return 'working';

    if (!instance.enabled)
        return 'disabled';

    if (!instance.runtime_ready)
        return 'error';

    return ['error', 'warning', 'ready'].includes(instance.status.state) ? instance.status.state : 'ready';
}

// Counts the updates the last check found: Python itself and the packages
function get_update_counts(instance) {
    const updates = instance.status.updates || {};
    return { python: updates.python ? 1 : 0, packages: (updates.packages || []).length };
}

// Builds the messages below the job box: why an instance does not work and the result of its last task
function build_status_messages_html(instance) {
    const messages = [];

    if (instance.enabled && !instance.runtime_ready && !running_jobs[instance.id]) {
        const reason = instance.runtime_downloaded
            ? 'Python of this instance is not running. Click Restore to set it up again.'
            : `Python ${escape_html(instance.version)} is missing on the boot drive. Restore downloads it again (needs internet).`;

        messages.push(`
            <div class="status-message status-error">
                <i class="fa fa-exclamation-triangle"></i> <span class="status-text">${reason}</span>
                <input type="button" value="Restore" class="job-sensitive" onclick="restore_instance('${escape_js_string(instance.id)}')">
            </div>`);
    }

    if (instance.status.message && (instance.runtime_ready || !instance.enabled)) {
        const state_class = instance.status.state === 'error' ? 'status-error' : 'status-warning';
        messages.push(`<div class="status-message ${state_class}"><i class="fa fa-exclamation-triangle"></i> <span class="status-text">${escape_html(instance.status.message)}</span></div>`);
    }

    for (const problem of instance.status.command_problems || [])
        messages.push(`<div class="status-message status-warning"><i class="fa fa-terminal"></i> <span class="status-text">Command ${escape_html(problem)}</span></div>`);

    return messages.join('');
}

// Builds the notice of the updates the last check found, with the button that installs all of them
function build_update_notice_html(instance) {
    const updates = instance.status.updates;
    const counts = get_update_counts(instance);

    if (!updates || counts.python + counts.packages === 0)
        return '';

    const parts = [];

    if (updates.python)
        parts.push(`Python ${escape_html(updates.python.label || updates.python.version)}`);

    if (counts.packages > 0)
        parts.push(`${counts.packages} package ${counts.packages === 1 ? 'update' : 'updates'}`);

    return `
        <div class="status-message status-update">
            <i class="fa fa-arrow-circle-up"></i> <span class="status-text">Available: ${parts.join(' and ')} (checked ${escape_html(format_timestamp(updates.checked))}).</span>
            <input type="button" value="Install Updates" class="job-sensitive" onclick="show_update_dialog('${escape_js_string(instance.id)}')">
        </div>`;
}

// Builds one button of the tab bar inside an instance
function build_tab_button_html(id, tab, icon, label, active_tab) {
    return `<button type="button" class="instance-tab-button ${tab === active_tab ? 'active' : ''}" data-tab="${tab}" onclick="switch_instance_tab('${escape_js_string(id)}', '${tab}')"><i class="fa ${icon}"></i> ${label}</button>`;
}

// Finishes a freshly rendered item: the editor of an open scripts tab, the state of a running job, a package list
// that is being rearranged and the height of the note textareas
function after_item_rendered(id) {
    if (active_tabs[id] === 'scripts' && expanded_items.has(id))
        open_script_editor(id);

    if (running_jobs[id])
        show_instance_job(id, running_jobs[id]);

    if (package_rearranging[id])
        start_package_sortable(id);

    const item = find_instance_item(id);

    if (item)
        resize_notes_textareas(item);
}

// Loads one instance again and replaces its item, a removed instance leaves the list
async function reload_instance_item(id) {
    try {
        const data = await post_action('web_instance_actions', { action: 'get_item', id });
        const item = find_instance_item(id);

        if (!data.success) {
            // The whole list is drawn again, a removed default instance changes the notice above the list
            delete instances_by_id[id];
            delete settings_drafts[id];
            delete package_drafts[id];
            delete draft_revisions[`${id}|settings`];
            delete draft_revisions[`${id}|packages`];
            end_package_rearrange(id);
            expanded_items.delete(id);
            save_list_view();
            await load_instance_list();
            load_runtime_list();
            return;
        }

        instances_by_id[id] = data.instance;

        // An item that is already shown is replaced by its new html, right where it stands
        if (item) {
            item.insertAdjacentHTML('afterend', build_instance_item_html(data.instance).trim());
            item.remove();
        } else
            await load_instance_list();

        place_instance_item(id);
        after_item_rendered(id);
        load_runtime_list();
    } catch (error) {
        console.error(`[${plugin_name}] Error reloading an instance:`, error);
    }
}

// Finds the item element of an instance
function find_instance_item(id) {
    return Array.from(document.querySelectorAll('.instance-item')).find(item => item.dataset.id === id) || null;
}

// Opens or closes an instance, the editor of its scripts tab is created when it opens there
function toggle_instance_item(id) {
    const item = find_instance_item(id);
    if (!item) return;

    const is_expanded = item.classList.toggle('expanded');

    if (is_expanded)
        expanded_items.add(id);
    else
        expanded_items.delete(id);

    save_list_view();

    if (is_expanded && active_tabs[id] === 'scripts')
        open_script_editor(id);
}

// Shows one tab of an instance and hides the others
function switch_instance_tab(id, tab) {
    const item = find_instance_item(id);
    if (!item) return;

    active_tabs[id] = tab;

    for (const button of item.querySelectorAll('.instance-tab-button'))
        button.classList.toggle('active', button.dataset.tab === tab);

    for (const panel of item.querySelectorAll('.instance-tab-panel'))
        panel.style.display = panel.dataset.tab === tab ? '' : 'none';

    if (tab === 'scripts')
        open_script_editor(id);
}