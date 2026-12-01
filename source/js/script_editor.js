// Scripts of an instance: six shell scripts that run on their own at fixed moments, e.g. to start and stop Python
// services that run in the background. One editor (CodeMirror) per instance shows the script chosen in the dropdown,
// it is only created when the tab is opened. Unsaved text of every script survives a switch and a reload of the item

// The scripts in the order they run and what starts them, filled from instance_scripts in helper_instances.php when
// the instance list is loaded, so the texts exist in one place only
let instance_script_info = {};

// The editor of every instance, the script it shows and the unsaved text by "id|script"
const script_editors = {};
const active_scripts = {};
const script_drafts = {};

// The hash of the stored version every script was loaded in, by "id|script". Saving sends it back, the server refuses
// to overwrite a version this page never showed (changed in another tab or a terminal)
const script_hashes = {};

// Builds the scripts tab: the dropdown of the scripts, the editor area, the facts and the buttons
function build_scripts_panel_html(instance) {
    const id = escape_js_string(instance.id);
    const active = get_active_script(instance.id);
    const options = Object.keys(instance_script_info).map(name =>
        `<option value="${name}" ${name === active ? 'selected' : ''}>${escape_html(build_script_option_label(instance, name))}</option>`
    ).join('');
    const disabled_note = instance.enabled
        ? ''
        : '<div class="status-message status-warning"><i class="fa fa-info-circle"></i> <span class="status-text">This instance is disabled, its scripts do not run until it is enabled again. They can be edited anyway.</span></div>';

    return `
        ${disabled_note}
        <p class="section-info-hint">
            <i class="fa fa-info-circle"></i>
            By default every script is stopped after 3 minutes. A second line "# timeout=600" sets another limit in seconds, "# timeout=0" means no limit.
            <i class="fa fa-question-circle title-help-icon" title="More about this in Help" onclick="open_help('scripts')"></i>
        </p>
        <div class="script-chooser">
            <select class="script-select" onchange="switch_script('${id}', this.value)">${options}</select>
        </div>
        <div class="script-editor-area"><textarea class="script-textarea"></textarea></div>
        <div class="script-facts">${build_script_facts_html(instance, active)}</div>
        <div class="instance-buttons">
            <input type="button" value="Save Script" class="btn-save-script" disabled onclick="save_script('${id}')">
            <input type="button" value="Run Script" class="job-sensitive" title="Saves the script and runs it right away, the output goes to the Logs tab" onclick="run_script_now('${id}')" ${instance.enabled && instance.runtime_ready ? '' : 'disabled'}>
        </div>`;
}

// Returns the script an instance shows, the first one until another is chosen
function get_active_script(id) {
    return active_scripts[id] || Object.keys(instance_script_info)[0];
}

// Builds the label of a script in the dropdown, a script of only comments is marked as empty
function build_script_option_label(instance, name) {
    return instance.scripts?.[name] ? name : `${name} (empty)`;
}

// Builds the facts below the editor: what starts the script, its last run and where the file is
function build_script_facts_html(instance, name) {
    const last_run = (instance.status.script_runs || {})[name];
    const run_text = last_run
        ? `Last run: ${format_timestamp(last_run.ran)}, exit code ${last_run.exit_code}${last_run.exit_code === 0 ? '' : ' (see the Logs tab)'}`
        : 'Not run since the boot.';

    return `
        <div>${escape_html(instance_script_info[name])} ${build_help_icon_html('When this script runs and what it is for.', 'scripts_overview')}</div>
        <div class="${last_run && last_run.exit_code !== 0 ? 'state-error' : ''}">${escape_html(run_text)}</div>
        <div>File: /boot/config/plugins/${plugin}/instances/${escape_html(instance.id)}/scripts/${escape_html(name)}</div>`;
}

// Creates the editor of an instance inside its tab and shows the chosen script, an unsaved draft is shown instead
async function open_script_editor(id) {
    const item = find_instance_item(id);
    const textarea = item?.querySelector('.script-textarea');

    // The tab already holds a working editor
    if (!textarea || item.querySelector('.script-editor-area .CodeMirror'))
        return;

    const editor = CodeMirror.fromTextArea(textarea, {
        lineNumbers: true,
        mode: 'shell',
        theme: is_dark_theme ? 'dracula' : 'default',
        indentUnit: 4
    });

    editor.setSize(null, 320);
    script_editors[id] = editor;

    // The editor can be made taller or smaller with the handle in its lower right corner (CSS resize), CodeMirror has
    // to measure itself again whenever its box changes
    new ResizeObserver(() => editor.refresh()).observe(editor.getWrapperElement());

    // Every edit is kept as the draft of the script shown right now, loading a script sets a flag so it does not count
    editor.on('change', () => {
        if (editor.is_loading) return;

        script_drafts[`${id}|${get_active_script(id)}`] = editor.getValue();
        find_instance_item(id)?.querySelector('.btn-save-script')?.removeAttribute('disabled');
    });

    await load_script_into_editor(id);
}

// Shows the chosen script in the editor: its unsaved draft, or the file as stored on the boot drive
async function load_script_into_editor(id) {
    const editor = script_editors[id];
    const name = get_active_script(id);
    const draft_key = `${id}|${name}`;
    const save_button = find_instance_item(id)?.querySelector('.btn-save-script');
    if (!editor) return;

    let content = script_drafts[draft_key];

    if (content === undefined) {
        try {
            const data = await post_action('web_script_actions', { action: 'get_script', id, name });
            content = data.success ? data.content : '';

            // The hash belongs to the script that was asked for, even when another one was chosen meanwhile
            if (data.success)
                script_hashes[draft_key] = data.hash;
        } catch (error) {
            show_request_error(error);
            content = '';
        }

        // Another script was chosen while this one was loading, it must not end up in the editor of the other one
        if (get_active_script(id) !== name) return;
    }

    editor.is_loading = true;
    editor.setValue(content);
    editor.is_loading = false;
    editor.refresh();

    if (save_button)
        save_button.disabled = !(draft_key in script_drafts);
}

// Switches the editor to another script, the unsaved text of the previous one stays as its draft
function switch_script(id, name) {
    active_scripts[id] = name;

    const instance = instances_by_id[id];
    const facts_el = find_instance_item(id)?.querySelector('.script-facts');

    if (instance && facts_el)
        replace_html(facts_el, build_script_facts_html(instance, name));

    load_script_into_editor(id);
}

// Saves the script shown in the editor, returns whether it worked.
// A script that was changed elsewhere since it was loaded is only overwritten after the person agreed to it
async function save_script(id, show_success = true) {
    const editor = script_editors[id];
    const name = get_active_script(id);
    const draft_key = `${id}|${name}`;
    if (!editor) return false;

    try {
        const request = { action: 'save_script', id, name, content: editor.getValue() };
        let data = await post_action('web_script_actions', { ...request, hash: script_hashes[draft_key] ?? '' });

        if (!data.success && data.script_conflict) {
            const answer = await swal2.fire({
                title: "Script Changed Elsewhere",
                text: `${data.error}\n\nOverwrite it with the text of this editor?\nCancel keeps your text here unsaved, reload the page to see the other version.`,
                icon: "warning",
                showCancelButton: true,
                confirmButtonText: "Overwrite",
                cancelButtonText: "Cancel"
            });

            if (!answer.isConfirmed)
                return false;

            // The hash of the version that is on the boot drive now allows to replace exactly that version
            script_hashes[draft_key] = data.stored_hash;
            data = await post_action('web_script_actions', { ...request, hash: data.stored_hash });
        }

        if (!data.success) {
            const title = data.script_conflict ? "Changed Again" : "Save Failed";
            swal2.fire({ title, text: data.error, icon: "error" });
            return false;
        }

        script_hashes[draft_key] = data.hash;
        delete script_drafts[draft_key];
        find_instance_item(id)?.querySelector('.btn-save-script')?.setAttribute('disabled', '');

        // The dropdown marks scripts of only comments as empty
        const instance = instances_by_id[id];

        if (instance) {
            instance.scripts = { ...(instance.scripts || {}), [name]: data.has_commands };
            const option = find_instance_item(id)?.querySelector(`.script-select option[value="${name}"]`);

            if (option)
                option.textContent = build_script_option_label(instance, name);
        }

        if (show_success)
            toast2.fire({ title: `${name} was saved.`, icon: "success" });

        return true;
    } catch (error) {
        show_request_error(error);
        return false;
    }
}

// Saves the script shown in the editor and runs it right away in the background
async function run_script_now(id) {
    const name = get_active_script(id);

    if (script_editors[id] && !(await save_script(id, false)))
        return;

    if (!instances_by_id[id]?.scripts?.[name]) {
        swal2.fire({
            title: "Nothing to Run",
            text: `${name} holds no command yet.\nWrite one into the editor first.`,
            icon: "info"
        });
        return;
    }

    start_instance_job(id, 'run_script', () => {
        const last_run = (instances_by_id[id]?.status.script_runs || {})[name];

        if (last_run && last_run.exit_code !== 0)
            swal2.fire({
                title: "Script Failed",
                text: `${name} ended with exit code ${last_run.exit_code}.\nThe Logs tab shows its output.`,
                icon: "warning"
            });
        else
            toast2.fire({ title: "Done", text: `${name} finished.\nThe Logs tab shows its output.`, icon: "success" });
    }, { name });
}