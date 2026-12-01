// Settings tab of an instance: its fields, the drafts of unsaved changes and saving them.
// Loaded after instance_list.js, which holds the state both share (instances_by_id, settings_drafts, draft_revisions)

// Builds the settings tab: name, commands, default instance, updates and the facts about the instance
function build_settings_panel_html(instance) {
    const id = instance.id;
    const value = key => get_setting_value(instance, key);
    const is_default = value('is_default');
    const is_enabled = value('enabled');
    const aliases = value('aliases') || {};
    const has_draft = Object.keys(settings_drafts[id] || {}).length > 0;

    const alias_checkboxes = alias_names.map(alias => `
        <label class="alias-option"><input type="checkbox" class="alias-checkbox" value="${alias}" ${aliases[alias] === true ? 'checked' : ''} onchange="record_alias_draft('${escape_js_string(id)}')"> ${alias}</label>`
    ).join('');

    // The build date sits between the + and the next - of the archive name, e.g. cpython-3.14.10+20261026-x86_64...
    const build_date = instance.runtime.match(/\+([0-9]{8})-/)?.[1] || '?';

    // Each package command is colored by who holds its name, the tooltip names the holder
    const command_state_titles = {
        active: () => 'Runs this instance',
        instance: holder => `Taken by the instance "${holder}"`,
        foreign: holder => `Taken by ${holder}`,
        inactive: () => 'Not created'
    };
    let package_command_names = 'none yet';

    if (instance.package_command_states.length > 0) {
        const name_spans = [];

        for (const command of instance.package_command_states) {
            const title = command_state_titles[command.state](command.holder);
            name_spans.push(`<span class="package-command-${command.state}" title="${escape_html(title)}">${escape_html(command.name)}</span>`);
        }

        package_command_names = name_spans.join(', ');
    }

    return `
        <div class="setting-row">
            <div class="setting-label">Enabled: ${build_help_icon_html('Yes: Python runs, the commands exist and the scripts run. No: Python is removed from RAM and the commands go, its 6_instance_stopping.sh runs first. Packages, cache and scripts are kept, enabling brings everything back.', 'enabled')}</div>
            <div class="setting-value">
                <select class="setting-input" data-key="enabled" onchange="record_setting_draft(this)">
                    <option value="yes" ${is_enabled ? 'selected' : ''}>Yes</option>
                    <option value="no" ${is_enabled ? '' : 'selected'}>No</option>
                </select>
            </div>
        </div>

        <div class="setting-row">
            <div class="setting-label">Name: ${build_help_icon_html('A name for this instance, only used in the plugin, e.g. "Media scripts".', 'instance_settings')}</div>
            <div class="setting-value"><input type="text" class="setting-input" data-key="name" maxlength="60" value="${escape_html(value('name'))}" oninput="record_setting_draft(this)"></div>
        </div>

        <div class="setting-row">
            <div class="setting-label">Python Command: ${build_help_icon_html('The command that starts the Python of this instance, e.g. python-media. Scripts choose this instance with the line #!/usr/bin/env python-media.', 'commands')}</div>
            <div class="setting-value"><input type="text" class="setting-input" data-key="python_command" maxlength="64" value="${escape_html(value('python_command'))}" oninput="filter_command_input(this); record_setting_draft(this)"></div>
        </div>

        <div class="setting-row">
            <div class="setting-label">pip Command: ${build_help_icon_html('The command that starts pip of this instance, e.g. pip-media.', 'commands')}</div>
            <div class="setting-value"><input type="text" class="setting-input" data-key="pip_command" maxlength="64" value="${escape_html(value('pip_command'))}" oninput="filter_command_input(this); record_setting_draft(this)"></div>
        </div>

        <div class="setting-row">
            <div class="setting-label">Default Instance: ${build_help_icon_html('The default instance also gets the general commands python3, python, py, pip3 and pip. Only one instance can be the default, choosing another one moves them.', 'default_instance')}</div>
            <div class="setting-value">
                <select class="setting-input" data-key="is_default" onchange="record_setting_draft(this); toggle_alias_row(this)">
                    <option value="yes" ${is_default ? 'selected' : ''}>Yes</option>
                    <option value="no" ${is_default ? '' : 'selected'}>No</option>
                </select>
            </div>
        </div>

        <div class="setting-row alias-row" style="${is_default ? '' : 'display: none;'}">
            <div class="setting-label">General Commands:</div>
            <div class="setting-value">${alias_checkboxes}</div>
        </div>

        <div class="setting-row">
            <div class="setting-label">Package Commands: ${build_help_icon_html('Commands that packages bring along (e.g. yt-dlp or pyinstaller) become system commands as well. When two instances bring the same command, the default instance keeps it.', 'commands')}</div>
            <div class="setting-value">
                <select class="setting-input" data-key="package_commands" onchange="record_setting_draft(this)">
                    <option value="yes" ${value('package_commands') ? 'selected' : ''}>Yes</option>
                    <option value="no" ${value('package_commands') ? '' : 'selected'}>No</option>
                </select>
                <span class="setting-hint">Currently: ${package_command_names}</span>
            </div>
        </div>

        <div class="setting-row">
            <div class="setting-label">Automatic Python Updates: ${build_help_icon_html('What the update schedule does when a newer build of this Python version exists (e.g. 3.14.3 for 3.14.2). Notify only sends an Unraid notification. Install and notify updates and sends the result. Install silently updates and only sends a notification when it fails.', 'updates')}</div>
            <div class="setting-value"><select class="setting-input" data-key="python_updates" onchange="record_setting_draft(this)">${build_options_html(update_mode_labels, value('python_updates'))}</select></div>
        </div>

        <div class="setting-row">
            <div class="setting-label">Automatic Package Updates: ${build_help_icon_html('What the update schedule does when packages without a fixed version have updates. Notify only sends an Unraid notification. Install and notify updates and sends the result. Install silently updates and only sends a notification when it fails.', 'updates')}</div>
            <div class="setting-value"><select class="setting-input" data-key="package_updates" onchange="record_setting_draft(this)">${build_options_html(update_mode_labels, value('package_updates'))}</select></div>
        </div>

        <div class="setting-row">
            <div class="setting-label">Update Schedule: ${build_help_icon_html('When the update check runs by itself. It only does something when Automatic Python Updates or Automatic Package Updates is not Disabled. Custom takes a cron time, e.g. 0 4 * * * for every day at 4:00.', 'updates')}</div>
            <div class="setting-value">
                <select class="setting-input" data-key="schedule" onchange="record_setting_draft(this); toggle_schedule_custom(this)">${build_options_html(schedule_labels, value('schedule'))}</select>
                <input type="text" class="setting-input schedule-custom-input" data-key="schedule_custom" placeholder="e.g. 0 4 * * *" value="${escape_html(value('schedule_custom'))}" oninput="record_setting_draft(this)" style="${value('schedule') === 'custom' ? '' : 'display: none;'}">
            </div>
        </div>

        <div class="instance-facts">
            <div>Python ${escape_html(instance.version)}, build ${escape_html(build_date)}</div>
            <div>${instance.runtime_ready ? `In RAM: ${escape_html(format_file_size(instance.ram_size))} in /opt/${plugin}/${escape_html(instance.id)}` : 'In RAM: nothing, Python is not running'}</div>
            <div>ID: ${escape_html(instance.id)}</div>
            <div>On the boot drive: ${escape_html(format_file_size(instance.boot_size))} (wheels and scripts)</div>
            <div>Added: ${escape_html(format_timestamp(instance.timestamp_added))}</div>
        </div>

        <div class="instance-buttons">
            <input type="button" value="Save Settings" class="btn-save-settings" ${has_draft ? '' : 'disabled'} onclick="save_instance_settings('${escape_js_string(id)}')">
            <input type="button" value="Remove Instance" class="job-sensitive" onclick="remove_instance('${escape_js_string(id)}')">
        </div>`;
}

// Returns the value of a setting: the unsaved draft when there is one, the stored value otherwise
function get_setting_value(instance, key) {
    const draft = settings_drafts[instance.id] || {};
    return key in draft ? draft[key] : instance[key];
}

// Stores an edited setting in the draft of its instance and enables its Save Settings button
function record_setting_draft(input_el) {
    const id = input_el.closest('.instance-item').dataset.id;
    const key = input_el.dataset.key;
    // The switches are stored as true and false, like the instance itself has them
    const value = ['is_default', 'enabled', 'package_commands'].includes(key) ? input_el.value === 'yes' : input_el.value;

    start_draft_revision(id, 'settings', !settings_drafts[id]);
    settings_drafts[id] = { ...(settings_drafts[id] || {}), [key]: value };
    input_el.closest('.instance-tab-panel').querySelector('.btn-save-settings').disabled = false;
}

// Stores the ticked general commands in the draft of their instance
function record_alias_draft(id) {
    const item = find_instance_item(id);
    const aliases = {};

    // Every general command is stored as on or off
    for (const checkbox of item.querySelectorAll('.alias-checkbox'))
        aliases[checkbox.value] = checkbox.checked;

    start_draft_revision(id, 'settings', !settings_drafts[id]);
    settings_drafts[id] = { ...(settings_drafts[id] || {}), aliases };
    item.querySelector('.btn-save-settings').disabled = false;
}

// Remembers the revision a new draft starts from, kind is "settings" or "packages"
function start_draft_revision(id, kind, is_new_draft) {
    if (is_new_draft)
        draft_revisions[`${id}|${kind}`] = instances_by_id[id]?.revision ?? 0;
}

// Returns the revision a draft is saved with: the one it started from, the current one when there is no draft
function get_draft_revision(id, kind) {
    return draft_revisions[`${id}|${kind}`] ?? instances_by_id[id]?.revision ?? '';
}

// Lists the drafts that still start from the current revision of their instance, as "<id>|<kind>". Called before a
// change of this page, see carry_draft_revisions()
function list_current_drafts() {
    return Object.entries(draft_revisions)
        .filter(([draft_key, revision]) => instances_by_id[draft_key.split('|')[0]]?.revision === revision)
        .map(([draft_key]) => draft_key);
}

// Moves the drafts that were current before a change of this page to the revision the change produced. Saving settings,
// packages or Make Default raise the revision of instances whose drafts hold other fields (the package list of an
// instance whose settings were saved, the previous default), those drafts must not conflict with this page itself
function carry_draft_revisions(draft_keys) {
    for (const draft_key of draft_keys) {
        const instance = instances_by_id[draft_key.split('|')[0]];

        if (instance && draft_key in draft_revisions)
            draft_revisions[draft_key] = instance.revision;
    }
}

// Shows the checkboxes of the general commands only for the default instance
function toggle_alias_row(select_el) {
    const panel = select_el.closest('.instance-tab-panel');
    panel.querySelectorAll('.alias-row').forEach(row => row.style.display = select_el.value === 'yes' ? '' : 'none');
}

// Shows the cron field only for the custom schedule
function toggle_schedule_custom(select_el) {
    const custom_input = select_el.parentElement.querySelector('.schedule-custom-input');
    custom_input.style.display = select_el.value === 'custom' ? '' : 'none';
}

// Saves the settings of an instance. A change of the default instance moves the general commands, so the
// whole list is loaded again afterwards
async function save_instance_settings(id) {
    const instance = instances_by_id[id];
    const item = find_instance_item(id);
    if (!instance || !item) return;

    const value = key => get_setting_value(instance, key);
    const save_button = item.querySelector('.btn-save-settings');
    const current_drafts = list_current_drafts();
    const aliases = value('aliases') || {};
    const posted_aliases = {};

    // The custom cron time is checked here as the server stores it: trimmed, runs of spaces as one
    const schedule_custom = String(value('schedule_custom') || '').trim().replace(/\s+/g, ' ');
    const schedule_custom_error = value('schedule') === 'custom' ? validate_cron_expression(schedule_custom) : null;

    if (schedule_custom_error !== null) {
        swal2.fire({ title: "Invalid Schedule", text: schedule_custom_error, icon: "error" });
        return;
    }

    save_button.disabled = true;

    // Every general command is sent as yes or no, like the other switches
    for (const alias of alias_names)
        posted_aliases[alias] = aliases[alias] === true ? 'yes' : 'no';

    try {
        const data = await post_action('web_instance_actions', {
            action: 'save_settings',
            id,
            revision: get_draft_revision(id, 'settings'),
            name: value('name'),
            python_command: value('python_command'),
            pip_command: value('pip_command'),
            enabled: value('enabled') ? 'yes' : 'no',
            is_default: value('is_default') ? 'yes' : 'no',
            aliases: posted_aliases,
            package_commands: value('package_commands') ? 'yes' : 'no',
            python_updates: value('python_updates'),
            package_updates: value('package_updates'),
            schedule: value('schedule'),
            schedule_custom: value('schedule_custom')
        });

        if (!data.success) {
            save_button.disabled = false;
            show_action_error(data, "Save Failed");
            return;
        }

        delete settings_drafts[id];
        delete draft_revisions[`${id}|settings`];

        // Enabling or disabling runs as a task, its progress shows in the instance like every other task
        if (data.job_started)
            mark_job_pending(id);

        await load_instance_list();
        carry_draft_revisions(current_drafts);

        if ((data.command_problems || []).length > 0)
            swal2.fire({
                title: "Saved With Warnings",
                text: `These commands have problems:\n\n${data.command_problems.join("\n")}`,
                icon: "warning"
            });
    } catch (error) {
        save_button.disabled = false;
        show_request_error(error);
    }
}