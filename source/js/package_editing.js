// Editing the package list of an instance: the draft of unsaved changes, adding and removing rows,
// Save & Apply, and the requirements.txt import and export.
// Loaded after package_list.js, which holds the state (package_drafts)

// Stores an edited field of a row in the draft
function update_package_draft(id, index, key, value) {
    const draft = ensure_package_draft(id);

    if (!draft[index]) return;

    draft[index][key] = value;
    mark_package_list_dirty(id);
}

// Starts a draft of the package list from the stored list, when there is none yet
function ensure_package_draft(id) {
    if (!package_drafts[id]) {
        start_draft_revision(id, 'packages', true);
        package_drafts[id] = get_package_rows(instances_by_id[id]);
    }

    return package_drafts[id];
}

// Enables the buttons that only make sense with unsaved changes
function mark_package_list_dirty(id) {
    const item = find_instance_item(id);
    if (!item) return;

    const panel = item.querySelector('.instance-tab-panel[data-tab="packages"]');
    const apply_button = panel.querySelector('.btn-apply-packages');

    // While a job runs the button stays disabled and is enabled again by the job monitor once it finished
    apply_button.disabled = !!running_jobs[id];

    if (running_jobs[id])
        apply_button.dataset.job_disabled = 'true';

    panel.querySelector('input[value="Discard Changes"]').disabled = false;
    update_rearrange_button(id);
}

// A name typed into the last row already counts as a change, so Save & Apply can be used without pressing + first
function mark_new_package_typed(id, value) {
    if (value.trim() === '') return;

    ensure_package_draft(id);
    mark_package_list_dirty(id);
}

// Adds the package typed into the last row to the draft
function add_package_row(id) {
    const name = take_new_package_row(id);

    if (name === null) return;

    if (name === '') {
        find_instance_item(id).querySelector('.package-new-name').focus();
        return;
    }

    rerender_package_panel(id);
    find_instance_item(id).querySelector('.package-new-name').focus();
}

// Moves the package typed into the last row into the draft. Returns its name, an empty text when the row is empty
// and null when the package is already on the list
function take_new_package_row(id) {
    const item = find_instance_item(id);
    const name = item?.querySelector('.package-new-name')?.value.trim() || '';

    if (name === '') return '';

    const draft = ensure_package_draft(id);

    if (draft.some(row => get_package_key(row.name) === get_package_key(name))) {
        swal2.fire({ title: "Already on the List", text: `${name} is already on the package list.`, icon: "info" });
        return null;
    }

    // Enter adds the package before the version field fires its change event, "newest" is cleared here as well
    const version_el = item.querySelector('.package-new-version');
    clear_newest_version(version_el);

    draft.push({
        name,
        version: version_el.value.trim(),
        notes: item.querySelector('.package-new-notes').value.trim()
    });

    return name;
}

// Draws the package tab of an instance again, e.g. after a row was added or removed
function rerender_package_panel(id) {
    const item = find_instance_item(id);
    const instance = instances_by_id[id];
    if (!item || !instance) return;

    const panel = item.querySelector('.instance-tab-panel[data-tab="packages"]');
    replace_html(panel, build_package_panel_html(instance));
    resize_notes_textareas(panel);

    if (running_jobs[id])
        show_instance_job(id, running_jobs[id]);

    if (package_rearranging[id])
        start_package_sortable(id);
}

// Removes a row from the draft
function remove_package_row(id, index) {
    ensure_package_draft(id).splice(index, 1);
    rerender_package_panel(id);
}

// Throws the draft away and shows the stored list again
function discard_package_changes(id) {
    delete package_drafts[id];
    delete draft_revisions[`${id}|packages`];
    rerender_package_panel(id);
}

// Saves the package list and applies it in the background: new packages are installed and cached, removed ones
// uninstalled, their files leave the cache
async function save_package_list(id) {
    // A package still in the last row is saved as well, as if + had been pressed. It moves into the list right away,
    // so a failed save does not leave it in the last row a second time
    const new_name = take_new_package_row(id);

    if (new_name === null) return;

    if (new_name !== '')
        rerender_package_panel(id);

    const instance = instances_by_id[id];
    const draft = package_drafts[id];
    if (!instance || !draft) return;

    // Rows whose name was cleared are dropped instead of being refused
    const packages = draft
        .filter(row => row.name.trim() !== '')
        .map(row => ({ name: row.name.trim(), version: row.version.trim(), notes: row.notes.trim() }));

    if (!await confirm_package_changes(instance, packages)) return;

    const current_drafts = list_current_drafts();

    try {
        const data = await post_action('web_package_actions', {
            action: 'save_packages',
            id,
            revision: get_draft_revision(id, 'packages'),
            packages: JSON.stringify(packages)
        });

        if (!data.success) {
            show_action_error(data, "Save Failed");
            return;
        }

        delete package_drafts[id];
        delete draft_revisions[`${id}|packages`];
        on_job_finished(id, () => show_job_result(id, "Packages Applied"));
        mark_job_pending(id);
        await reload_instance_item(id);
        carry_draft_revisions(current_drafts);
    } catch (error) {
        show_request_error(error);
    }
}

// Shows what Save & Apply would change and asks for a go, resolves to the answer.
// The changes are listed in a scrollable box, a list without changes only says that whatever is missing gets installed
async function confirm_package_changes(instance, packages) {
    const lines = list_package_changes(instance.packages, packages).map(line => `<li>${line}</li>`);

    const changes_html = lines.length > 0
        ? `<ul class="update-list package-change-list">${lines.join('')}</ul>`
        : '<p class="swal-text-left">The list has no changes. Packages that are missing are installed and the local cache is checked.</p>';

    const answer = await swal2.fire({
        title: "Save & Apply?",
        html: `${changes_html}<p class="swal-text-left">New packages are installed and cached, removed ones are uninstalled and leave the cache.</p>`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Save & Apply",
        cancelButtonText: "Cancel"
    });

    return answer.isConfirmed;
}

// Compares the stored list with the one about to be saved and returns one html line per change: added, removed,
// a changed fixed version or note. Packages are matched by their normalized name
function list_package_changes(stored_packages, packages) {
    const stored_by_key = new Map();

    for (const package_entry of stored_packages)
        stored_by_key.set(get_package_key(package_entry.name), package_entry);

    const new_keys = new Set(packages.map(package_entry => get_package_key(package_entry.name)));
    const version_text = version => version === '' ? 'newest' : version;
    const lines = [];

    for (const package_entry of packages) {
        const name_html = `<strong>${escape_html(package_entry.name)}</strong>`;
        const stored = stored_by_key.get(get_package_key(package_entry.name));

        if (!stored) {
            lines.push(`<i class="fa fa-plus"></i> ${name_html} ${escape_html(version_text(package_entry.version))}`);
            continue;
        }

        if (stored.version !== package_entry.version)
            lines.push(`<i class="fa fa-exchange"></i> ${name_html} ${escape_html(version_text(stored.version))} &rarr; ${escape_html(version_text(package_entry.version))}`);

        if (stored.notes !== package_entry.notes)
            lines.push(`<i class="fa fa-pencil"></i> ${name_html} note changed`);
    }

    for (const [key, stored] of stored_by_key)
        if (!new_keys.has(key))
            lines.push(`<i class="fa fa-minus"></i> <strong>${escape_html(stored.name)}</strong> removed`);

    return lines;
}

// Reads a requirements.txt into the draft of the package list: new packages are added, packages already on the list
// take over the fixed version and note of the file. Nothing is installed before Save & Apply
async function import_requirements(id, file_input) {
    const file = file_input.files[0];
    // The same file can be chosen again later, e.g. after it was edited
    file_input.value = '';

    if (!file) return;

    try {
        const data = await post_action('web_package_actions', { action: 'parse_requirements', text: await file.text() });

        if (!data.success) {
            show_action_error(data, "Import Failed");
            return;
        }

        const draft = ensure_package_draft(id);
        let added = 0;
        let updated = 0;

        for (const imported of data.packages) {
            const existing = draft.find(row => get_package_key(row.name) === get_package_key(imported.name));

            if (!existing) {
                draft.push({ ...imported });
                added++;
                continue;
            }

            // A line without version or comment leaves the existing entry as it is
            existing.version = imported.version || existing.version;
            existing.notes = imported.notes || existing.notes;
            updated++;
        }

        rerender_package_panel(id);

        const skipped_text = data.skipped.length > 0
            ? `\n\nSkipped, the package list only takes names with an optional exact version (==):\n${data.skipped.join("\n")}`
            : '';

        // A plain import is a toast, skipped lines stay open until they are read
        const notice = data.skipped.length > 0 ? swal2 : toast2;
        notice.fire({
            title: "Imported",
            text: `${added} ${added === 1 ? 'package' : 'packages'} added, ${updated} already on the list.\nCheck the list and click Save & Apply to install them.${skipped_text}`,
            icon: data.skipped.length > 0 ? "warning" : "success"
        });
    } catch (error) {
        show_request_error(error);
    }
}

// Downloads the stored package list as requirements.txt, notes become comments
function export_requirements(id) {
    if (package_drafts[id])
        swal2.fire({
            title: "Unsaved Changes",
            text: "The export contains the saved list.\nYour unsaved changes are not part of it.",
            icon: "info"
        });

    window.location.href = `/plugins/${plugin}/php/web_package_actions.php?action=export&id=${encodeURIComponent(id)}`;
}