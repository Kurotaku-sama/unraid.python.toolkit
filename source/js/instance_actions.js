// Actions of an instance: starting its jobs, the Updates dialog, Make Default, Restore and Remove.
// Loaded after instance_list.js

// Starts a job of an instance and shows its progress, the callback runs once the job finished. extra holds further
// fields of the request, e.g. the name of a script
async function start_instance_job(id, action, on_finished = null, extra = {}) {
    const instance = instances_by_id[id];

    try {
        const data = await post_action('web_instance_actions', { ...extra, action, id, revision: instance?.revision ?? '' });

        if (!data.success) {
            show_action_error(data);
            return;
        }

        if (on_finished)
            on_job_finished(id, on_finished);

        mark_job_pending(id);
    } catch (error) {
        show_request_error(error);
    }
}

// Looks for updates of Python and the packages, the result is shown in a dialog once the check finished
function check_instance_updates(id) {
    start_instance_job(id, 'check_updates', () => show_update_dialog(id, true));
}

// Shows what the last check found and installs everything after a confirmation. Right after a check, "up to date"
// and a failed check are reported as well
async function show_update_dialog(id, after_check = false) {
    const instance = instances_by_id[id];
    if (!instance) return;

    const updates = instance.status.updates;
    const counts = get_update_counts(instance);
    const network_failure = (instance.status.check_failures || []).find(failure => failure.reason === 'network');

    // A check that could not reach the package index says so, even when an older check found updates
    if (after_check && network_failure) {
        swal2.fire({
            title: "Check Failed",
            text: network_failure.detail || "The package index could not be reached.\nIs the server connected to the internet?",
            icon: "error"
        });
        return;
    }

    // A check that failed in another way names what it could not check, nothing counts as up to date then
    const check_errors = [updates.python_error, updates.packages_error].filter(error => error);

    if (after_check && check_errors.length > 0) {
        swal2.fire({ title: "Check Failed", text: check_errors.join('\n'), icon: "error" });
        return;
    }

    if (counts.python + counts.packages === 0) {
        if (after_check)
            toast2.fire({
                title: "Up to Date",
                text: "Python and every package of this instance are up to date.",
                icon: "success"
            });

        return;
    }

    const lines = [];

    if (updates.python)
        lines.push(`<li><strong>Python</strong> ${escape_html(instance.version)} &rarr; ${escape_html(updates.python.label || updates.python.version)}</li>`);

    for (const update of updates.packages) {
        const dependency_note = update.listed ? '' : ' <span class="setting-hint">(dependency)</span>';
        lines.push(`<li><strong>${escape_html(update.name)}</strong> ${escape_html(update.installed || 'not installed')} &rarr; ${escape_html(update.latest)}${dependency_note}</li>`);
    }

    const python_note = updates.python
        ? '<p class="swal-text-left">Python is replaced first, then every package is installed again from the cache and updated.<br>Scripts that run right now keep running but should be restarted afterwards.</p>'
        : '';

    const answer = await swal2.fire({
        title: "Install Updates?",
        html: `<ul class="update-list">${lines.join('')}</ul>${python_note}<p class="swal-text-left">Packages with a fixed version are never changed.</p>`,
        showCancelButton: true,
        confirmButtonText: "Install Updates"
    });

    if (answer.isConfirmed)
        start_instance_job(id, 'update_all', () => show_job_result(id, "Updates Installed"));
}

// Asks whether an instance should take over the general commands, resolves to the answer.
// Names the instance that has them now, scripts and terminals that call python3 or pip3 use the new one right away
async function confirm_make_default(instance) {
    const current_default = Object.values(instances_by_id).find(other => other.is_default);
    const from_text = current_default ? ` from "${current_default.name}" (Python ${current_default.version})` : '';

    const answer = await swal2.fire({
        title: "Make Default?",
        text: `"${instance.name}" (Python ${instance.version}) takes over python3, pip3, python, pip and py${from_text}.\nEverything that calls them, e.g. scripts with #!/usr/bin/env python3, uses this instance right away.`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Make Default",
        cancelButtonText: "Cancel"
    });

    return answer.isConfirmed;
}

// Updates every package without a fixed version after a confirmation
async function update_instance_packages(id) {
    const answer = await swal2.fire({
        title: "Update Packages?",
        text: "Every package without a fixed version (and every dependency) is updated to its newest version and cached.\nPackages with a fixed version stay as they are.\nThis needs internet.",
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Update Packages"
    });

    if (answer.isConfirmed)
        start_instance_job(id, 'update_packages', () => show_job_result(id, "Packages Updated"));
}

// Makes an instance the default one, it takes over the general commands from the previous default right away
async function make_default_instance(id) {
    const instance = instances_by_id[id];
    if (!instance || !await confirm_make_default(instance)) return;

    const current_drafts = list_current_drafts();

    try {
        const data = await post_action('web_instance_actions', { action: 'make_default', id, revision: instance.revision });

        if (!data.success) {
            show_action_error(data, "Change Failed");
            return;
        }

        // An unsaved Default Instance choice in any settings tab is outdated now and must not be saved later
        for (const draft of Object.values(settings_drafts))
            delete draft.is_default;

        await load_instance_list();
        carry_draft_revisions(current_drafts);

        if ((data.command_problems || []).length > 0)
            swal2.fire({
                title: "Default Changed With Warnings",
                text: `These commands have problems:\n\n${data.command_problems.join("\n")}`,
                icon: "warning"
            });
    } catch (error) {
        show_request_error(error);
    }
}

// Reports the outcome of a finished package task: success, or the problems with a pointer to the package list
function show_job_result(id, success_title) {
    const instance = instances_by_id[id];
    if (!instance) return;

    const failures = instance.status.failures || [];
    const missing = instance.status.missing_wheels || [];
    // Packages waiting for a build for this Python do not count as a problem of the task
    const real_failures = failures.filter(failure =>
        !failure.name || !waiting_failure_reasons.includes(failure.reason)
    );
    const waiting_count = failures.length - real_failures.length;

    // A disabled instance stays disabled after a package task, only a message would tell about a problem
    const is_quietly_disabled = !instance.enabled && !instance.status.message;
    const is_state_fine = ['ready', 'waiting'].includes(instance.status.state) || is_quietly_disabled;

    if (is_state_fine && real_failures.length === 0 && missing.length === 0) {
        const text = waiting_count > 0
            ? `Everything available is installed and cached.\n${waiting_count} ${waiting_count === 1 ? 'package waits' : 'packages wait'} for a build for Python ${instance.minor}, every start, boot and package update tries again.`
            : "Everything is installed and cached.";
        // A plain success is a toast, a note about waiting packages stays open until it is read
        const notice = waiting_count > 0 ? swal2 : toast2;
        notice.fire({ title: success_title, text: text, icon: "success" });
        return;
    }

    swal2.fire({
        title: "Done With Problems",
        text: instance.status.message || "Some packages had problems, the package list shows what happened.",
        icon: "warning"
    });
}

// Sets an instance up again: Python into RAM (downloaded again when missing), the packages from the cache
function restore_instance(id) {
    start_instance_job(id, 'restore');
}

// Removes an instance with everything that belongs to it after a confirmation
async function remove_instance(id) {
    const instance = instances_by_id[id];
    if (!instance) return;

    const answer = await swal2.fire({
        title: `Remove "${instance.name}"?`,
        text: `Its 6_instance_stopping.sh runs first, then its commands, its packages, its wheel cache and its scripts are deleted.\nScripts that use ${instance.python_command} stop working.\nThe downloaded Python ${instance.version} stays on the Python Versions tab.\nThis cannot be undone.`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes, remove"
    });

    if (answer.isConfirmed)
        start_instance_job(id, 'remove');
}