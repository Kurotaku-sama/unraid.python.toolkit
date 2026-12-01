// The Add Instance dialog: choosing a Python version, suggested command names and creating the instance.
// Loaded after instance_list.js

// Opens the form of a new instance above the list: the Python versions on the boot drive first, then the supported
// final versions that can be downloaded. Older builds, versions at their end of life and pre-releases come with the
// checkboxes below the dropdown. Without internet only the downloaded ones are offered.
// Add Instance stays disabled while the versions load and while the form is open, so only one form exists at a time
async function open_add_instance_dialog() {
    const add_button = document.getElementById('add-instance-button');
    if (add_button.disabled || document.getElementById('add-instance-panel')) return;

    add_button.disabled = true;

    // The downloadable versions are loaded without an error dialog, null when they could not be loaded
    let available = null;

    try {
        const answer = await post_action('web_python_version_actions', { action: 'get_available', force: 'no' });
        available = answer.success ? answer.runtimes : null;
    } catch (error) {
        available = null;
    }

    const downloaded_files = new Set(downloaded_runtimes.map(runtime => runtime.file));

    const downloaded_options = build_runtime_options_html(downloaded_runtimes);

    // Offered for download: not on the boot drive yet, still supported and no pre-release
    const downloadable = (available || []).filter(runtime =>
        !downloaded_files.has(runtime.file) && !runtime.end_of_life && !runtime.prerelease
    );
    const download_options = build_runtime_options_html(downloadable);

    if (!downloaded_options && !download_options) {
        add_button.disabled = false;
        swal2.fire({
            title: "No Python Version",
            text: "No Python version is downloaded and the list of versions could not be loaded.\nConnect the server to the internet and try again.",
            icon: "error"
        });
        return;
    }

    const offline_hint = available === null ? '<div class="setting-hint">The list of downloadable versions could not be loaded, only versions on the boot drive are offered.</div>' : '';
    const is_first = Object.keys(instances_by_id).length === 0;

    // Every existing instance can be copied into the new one, with the Python version chosen on the left
    let migrate_options = '';

    for (const instance of Object.values(instances_by_id))
        migrate_options += `<option value="${escape_html(instance.id)}">${escape_html(instance.name)} (Python ${escape_html(instance.version)})</option>`;

    const migrate_html = is_first ? '' : `
            <div class="add-instance-column">
                <div class="setting-row">
                    <div class="setting-label">Migrate From: ${build_help_icon_html('Copies an existing instance into the new one, with the Python version chosen here. The existing instance stays as it is.', 'add_instance')}</div>
                    <div class="setting-value">
                        <select id="new-instance-migrate-from" onchange="toggle_migrate_options()">
                            <option value="">None</option>
                            ${migrate_options}
                        </select>
                    </div>
                </div>

                <div id="new-instance-migrate-options" hidden>
                    <div class="setting-row">
                        <div class="setting-label">Import:</div>
                        <div class="setting-value">
                            <label class="migrate-option"><input type="checkbox" id="new-instance-import-packages" checked> Packages</label>
                            <label class="migrate-option"><input type="checkbox" id="new-instance-import-settings" checked> Settings</label>
                            <label class="migrate-option"><input type="checkbox" id="new-instance-import-scripts" checked> Scripts</label>
                            <div class="setting-hint">The copied scripts run as soon as the new instance is set up. A program both instances start then runs twice.</div>
                        </div>
                    </div>
                </div>
            </div>`;

    const html = `
        <div id="add-instance-panel" class="add-instance-panel">
            <div class="add-instance-title"><i class="fa fa-plus-circle"></i> New Instance</div>
            <div class="add-instance-columns">
            <div class="add-instance-column">
            <div class="setting-row">
                <div class="setting-label">Name:</div>
                <div class="setting-value"><input type="text" id="new-instance-name" maxlength="60" placeholder="e.g. Media scripts"></div>
            </div>

            <div class="setting-row">
                <div class="setting-label">Python Version: ${build_help_icon_html('Versions on the boot drive work without internet. Others are downloaded first (about 35 MB).', 'python_versions')}</div>
                <div class="setting-value">
                    <select id="new-instance-runtime" onchange="suggest_new_commands()">
                        ${downloaded_options ? `<optgroup label="On the boot drive">${downloaded_options}</optgroup>` : ''}
                        ${download_options ? `<optgroup label="Download">${download_options}</optgroup>` : ''}
                    </select>
                    ${available === null ? '' : build_extra_builds_options_html('new-instance-runtime', false)}
                    ${offline_hint}
                </div>
            </div>

            <div class="setting-row">
                <div class="setting-label">Python Command: ${build_help_icon_html('The command of this instance, scripts use it in their first line, e.g. #!/usr/bin/env python3.14.', 'commands')}</div>
                <div class="setting-value"><input type="text" id="new-instance-python-command" maxlength="64" oninput="filter_command_input(this)"></div>
            </div>

            <div class="setting-row">
                <div class="setting-label">pip Command:</div>
                <div class="setting-value"><input type="text" id="new-instance-pip-command" maxlength="64" oninput="filter_command_input(this)"></div>
            </div>

            <div class="setting-row">
                <div class="setting-label">Default Instance: ${build_help_icon_html('The default instance also gets python3, python, py, pip3 and pip.', 'default_instance')}</div>
                <div class="setting-value">
                    <select id="new-instance-default">
                        <option value="yes" ${is_first ? 'selected' : ''}>Yes</option>
                        <option value="no" ${is_first ? '' : 'selected'}>No</option>
                    </select>
                </div>
            </div>
            </div>
            ${migrate_html}
            <div class="instance-buttons">
                <input type="button" value="Create" id="create-instance-button" onclick="create_instance()">
                <input type="button" value="Cancel" onclick="close_add_instance_dialog()">
            </div>
            </div>
        </div>`;

    document.getElementById('instance-list').insertAdjacentHTML('beforebegin', html.trim());
    select_newest_stable_runtime(available);
    suggest_new_commands();
}

// Preselects the newest stable Python version, the downloaded build of it when there is one
function select_newest_stable_runtime(available) {
    const select_el = document.getElementById('new-instance-runtime');
    const known_runtimes = [...downloaded_runtimes, ...(available || [])];
    const candidates = known_runtimes.filter(runtime => !runtime.prerelease && !runtime.end_of_life);

    if (candidates.length === 0) return;

    // Both lists are sorted newest first, the highest minor wins and a downloaded build of it comes first
    const minor_number = minor => Number(minor.split('.')[1]);
    const minors = candidates.map(runtime => runtime.minor);
    const newest_minor = minors.sort((first, second) => minor_number(second) - minor_number(first))[0];
    const best = candidates.find(runtime => runtime.minor === newest_minor);

    select_el.value = best.file;
}

// Fills in free command names for the chosen Python version, e.g. python3.14 and pip3.14
async function suggest_new_commands() {
    const select_el = document.getElementById('new-instance-runtime');
    const minor = select_el?.selectedOptions[0]?.dataset.minor;
    if (!minor) return;

    // The name follows the chosen version (e.g. Python 3.15) until the person types a name of their own
    const name_el = document.getElementById('new-instance-name');
    const suggested_name = `Python ${minor}`;

    if (name_el.value === '' || name_el.value === name_el.dataset.suggested) {
        name_el.value = suggested_name;
        name_el.dataset.suggested = suggested_name;
    }

    try {
        const data = await post_action('web_instance_actions', { action: 'suggest_commands', minor });

        if (!data.success) return;

        document.getElementById('new-instance-python-command').value = data.python_command;
        document.getElementById('new-instance-pip-command').value = data.pip_command;
    } catch (error) {
        console.error(`[${plugin_name}] Error suggesting commands:`, error);
    }
}

// Shows what a migration imports once an instance to copy from is chosen
function toggle_migrate_options() {
    const is_migrating = document.getElementById('new-instance-migrate-from').value !== '';
    document.getElementById('new-instance-migrate-options').hidden = !is_migrating;
}

// Creates the instance, the setup (download, extracting, pip and setuptools) runs in the background
async function create_instance() {
    const button = document.getElementById('create-instance-button');
    button.disabled = true;

    try {
        const data = await post_action('web_instance_actions', {
            action: 'create',
            name: document.getElementById('new-instance-name').value,
            runtime: document.getElementById('new-instance-runtime').value,
            python_command: document.getElementById('new-instance-python-command').value,
            pip_command: document.getElementById('new-instance-pip-command').value,
            make_default: document.getElementById('new-instance-default').value,
            migrate_from: document.getElementById('new-instance-migrate-from')?.value || '',
            import_packages: document.getElementById('new-instance-import-packages')?.checked ? 'yes' : 'no',
            import_settings: document.getElementById('new-instance-import-settings')?.checked ? 'yes' : 'no',
            import_scripts: document.getElementById('new-instance-import-scripts')?.checked ? 'yes' : 'no'
        });

        if (!data.success) {
            button.disabled = false;
            swal2.fire({ title: "Could Not Create", text: data.error, icon: "error" });
            return;
        }

        close_add_instance_dialog();
        expanded_items.add(data.id);
        save_list_view();
        mark_job_pending(data.id);
        await load_instance_list();
    } catch (error) {
        button.disabled = false;
        show_request_error(error);
    }
}

// Closes the form of a new instance
function close_add_instance_dialog() {
    document.getElementById('add-instance-panel')?.remove();
    document.getElementById('add-instance-button').disabled = false;
}