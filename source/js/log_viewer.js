// Logs tab: one dropdown in sections. General holds the Python Versions log and everything together,
// every instance has a section with everything of it, the instance itself, pip and each script.
// Log Actions downloads or deletes single logs, it is only enabled while a log has content

// The sections of the last load, Log Actions builds its list from them
let log_sections = [];

// Loads the list and the chosen log again, the Refresh button and the start of the tab
async function refresh_logs() {
    await load_log_sources();
    await load_log();
}

// Loads the views into the dropdown, empty ones are marked. The chosen view stays chosen.
// Returns false when the chosen view is gone, e.g. its instance was removed, and another one is chosen now
async function load_log_sources() {
    const select_el = document.getElementById('log-source');
    if (!select_el) return true;

    try {
        const data = await post_action('web_log_actions', { action: 'get_sources' });

        if (!data.success) return true;

        const chosen = select_el.value;
        let html = '';

        for (const section of data.sections) {
            let options = '';

            for (const entry of section.entries) {
                const empty_note = entry.empty ? ' (empty)' : '';
                options += `<option value="${escape_html(`${entry.source}|${entry.part}`)}">${escape_html(entry.name)}${empty_note}</option>`;
            }

            html += `<optgroup label="${escape_html(section.label)}">${options}</optgroup>`;
        }

        replace_html(select_el, html);
        log_sections = data.sections;
        document.getElementById('log-actions-button').disabled = get_filled_logs().length === 0;

        if ([...select_el.options].some(option => option.value === chosen))
            select_el.value = chosen;

        return select_el.value === chosen;
    } catch (error) {
        show_request_error(error);
        return true;
    }
}

// Returns the chosen view: the log and its part, both are in the value of the option
function get_log_view() {
    const [source, part] = document.getElementById('log-source').value.split('|');
    return { source, part };
}

// Loads the chosen view and shows its end, the newest lines
async function load_log() {
    const content_el = document.getElementById('log-content');
    if (!content_el || !document.getElementById('log-source')?.value) return;

    const view = get_log_view();

    try {
        const data = await post_action('web_log_actions', { action: 'get_log', source: view.source, part: view.part });

        if (data.success) {
            const prefix = data.truncated ? '... (older lines are not shown)\n' : '';
            content_el.textContent = data.content ? `${prefix}${data.content}` : 'This log is empty, nothing happened since the boot.';
            content_el.scrollTop = content_el.scrollHeight;
        }
    } catch (error) {
        console.error(`[${plugin_name}] Error loading a log:`, error);
    }
}

// Returns every log with content as { log_id, name, section }, the views of several logs are left out
function get_filled_logs() {
    const logs = [];

    for (const section of log_sections)
        for (const entry of section.entries)
            if (entry.log_id && !entry.empty)
                logs.push({ log_id: entry.log_id, name: entry.name, section: section.label });

    return logs;
}

// Returns the log ids with content that make up a view: all of them, every log of an instance or a single one
function get_view_log_ids(view) {
    const log_ids = [];

    for (const section of log_sections)
        for (const entry of section.entries) {
            // The view of everything holds every log, the one of an instance every log of it
            const is_in_instance_view = entry.source === view.source && [entry.part, 'all'].includes(view.part);
            const is_in_view = view.source === 'all' || is_in_instance_view;

            if (entry.log_id && !entry.empty && is_in_view)
                log_ids.push(entry.log_id);
        }

    return log_ids;
}

// Opens Log Actions: a list of every log with content to download or delete.
// The logs of the chosen view are checked. The dialog stays open after each action,
// it closes once no log has content anymore.
// SweetAlert enables every button again after preConfirm or preDeny, the state of the choice is set right after it
async function open_log_actions() {
    const checked_ids = get_view_log_ids(get_log_view());

    await swal2.fire({
        title: "Log Actions",
        html: `
            <div class="log-actions-view">
                <label class="log-actions-all"><input type="checkbox" id="log-actions-all" onchange="toggle_all_log_checkboxes(this.checked)"> Select All</label>
                <div class="log-actions-list" id="log-actions-list"></div>
            </div>`,
        showDenyButton: true,
        showCancelButton: true,
        confirmButtonText: "Download",
        denyButtonText: "Delete",
        didOpen: () => render_log_checkboxes(checked_ids),
        preConfirm: () => {
            const query = `action=download_logs&logs=${encodeURIComponent(get_checked_log_ids().join(','))}`;
            window.location.href = `/plugins/${plugin}/php/web_log_actions.php?${query}`;
            setTimeout(update_log_action_buttons);
            return false;
        },
        preDeny: async () => {
            await delete_checked_logs();
            setTimeout(update_log_action_buttons);
            return false;
        }
    });
}

// Builds the checkboxes of every log with content, grouped by section, and checks the given ones
function render_log_checkboxes(checked_ids) {
    let html = '';
    let section_label = null;

    for (const log of get_filled_logs()) {
        // A section heading starts the logs of each section
        if (log.section !== section_label) {
            section_label = log.section;
            html += `<div class="log-actions-section">${escape_html(section_label)}</div>`;
        }

        const checked = checked_ids.includes(log.log_id) ? 'checked' : '';
        html += `<label class="log-actions-item"><input type="checkbox" value="${escape_html(log.log_id)}" ${checked} onchange="reset_log_delete(); update_log_action_buttons()"> ${escape_html(log.name)}</label>`;
    }

    replace_html(document.getElementById('log-actions-list'), html);
    reset_log_delete();
    update_log_action_buttons();
}

// Returns the log ids checked in Log Actions
function get_checked_log_ids() {
    const checkboxes = document.querySelectorAll('#log-actions-list input:checked');
    return [...checkboxes].map(checkbox => checkbox.value);
}

// Checks or unchecks every log in Log Actions, the Select All checkbox
function toggle_all_log_checkboxes(is_checked) {
    for (const checkbox of document.querySelectorAll('#log-actions-list input'))
        checkbox.checked = is_checked;

    reset_log_delete();
    update_log_action_buttons();
}

// Download and Delete need a checked log. Select All shows whether all, some or none are checked.
// Nothing happens once the dialog is closed
function update_log_action_buttons() {
    const select_all_el = document.getElementById('log-actions-all');
    if (!select_all_el) return;

    const total = document.querySelectorAll('#log-actions-list input').length;
    const checked = get_checked_log_ids().length;

    select_all_el.checked = total > 0 && checked === total;
    select_all_el.indeterminate = checked > 0 && checked < total;
    swal2.getConfirmButton().disabled = checked === 0;
    swal2.getDenyButton().disabled = checked === 0;
}

// Takes back a Delete that waits for its second click, a changed choice needs a new confirmation
function reset_log_delete() {
    const deny_button = swal2.getDenyButton();
    deny_button.textContent = "Delete";
    delete deny_button.dataset.confirming;
}

// Deletes the checked logs on the second click of Delete, the first one asks for it on the button itself.
// The dropdown and the shown log are loaded again. The dialog closes when no log has content anymore,
// otherwise only the deleted logs leave the list
async function delete_checked_logs() {
    const deny_button = swal2.getDenyButton();
    const log_ids = get_checked_log_ids();

    if (!deny_button.dataset.confirming) {
        deny_button.dataset.confirming = 'true';
        deny_button.textContent = `Delete ${log_ids.length} ${log_ids.length === 1 ? 'Log' : 'Logs'}?`;
        return;
    }

    try {
        await post_action('web_log_actions', { action: 'delete_logs', log_ids: JSON.stringify(log_ids) });
    } catch (error) {
        show_request_error(error);
        return;
    }

    await refresh_logs();

    if (get_filled_logs().length === 0)
        swal2.close();
    else
        render_log_checkboxes([]);
}