// Python versions: the archives downloaded to the boot drive, downloading new ones and deleting unused ones

// The downloaded versions of the last load, the Add Instance form offers them first
let downloaded_runtimes = [];

// Loads and renders the downloaded Python versions together with the space they and the wheels take on the boot drive
async function load_runtime_list() {
    const list_el = document.getElementById('runtime-list');
    if (!list_el) return;

    show_list_loading(list_el, 'Loading Python versions...');

    try {
        const data = await post_action('web_python_version_actions', { action: 'get_downloaded' });

        if (!data.success) {
            replace_html(list_el, `<div class="no-entries">Error: ${escape_html(data.error)}</div>`);
            return;
        }

        downloaded_runtimes = data.runtimes;
        render_runtime_list(data.runtimes);

        const usage_el = document.getElementById('boot-usage');

        if (usage_el)
            replace_html(usage_el, `<i class="fa fa-hdd-o"></i> On the boot drive: Python versions ${format_file_size(data.total_size)}, instances (wheels and scripts) ${format_file_size(data.instances_size)}. Both are part of the Unraid flash backup (the backup of the boot drive).`);
    } catch (error) {
        replace_html(list_el, `<div class="no-entries">Error: ${escape_html(get_error_message(error))}</div>`);
    }
}

// Renders one row per downloaded Python version, a version still in use cannot be deleted
function render_runtime_list(runtimes) {
    const list_el = document.getElementById('runtime-list');

    if (runtimes.length === 0) {
        replace_html(list_el, '<div class="no-entries">No Python version downloaded yet. Use <strong>Download Python Version</strong> above, or simply add an instance, the version you choose is downloaded on the way.</div>');
        return;
    }

    const html = runtimes.map(runtime => {
        const users = runtime.used_by.map(user => escape_html(user.name)).join(', ');
        const usage_text = runtime.used_by.length > 0 ? `Used by: ${users}` : 'Not used by any instance';
        const delete_title = runtime.used_by.length > 0 ? 'Remove every instance that uses this version first' : 'Delete this version from the boot drive';
        const safe_file = escape_js_string(runtime.file);
        const safe_version = escape_js_string(runtime.version);

        // A newer build of the same version from the stored list, e.g. 3.14.9 next to 3.14.1, or a rebuild of 3.14.9
        // whose label names its build
        const newer = runtime.newer_build;
        const newer_label = newer ? newer.label || newer.version : '';
        const newer_html = newer
            ? `<span class="runtime-newer" title="A newer build of this version exists, Update replaces this one with it"><i class="fa fa-arrow-circle-up"></i> Newer build: ${escape_html(newer_label)}</span>`
            : '';
        const update_button = newer
            ? `<input type="button" value="Update to ${escape_html(newer_label)}" class="runtime-sensitive" onclick="update_runtime('${safe_file}', '${safe_version}', '${escape_js_string(newer_label)}', ${runtime.used_by.length})">`
            : '';

        return `
            <div class="runtime-item">
                <span class="runtime-version">Python ${escape_html(runtime.version)}</span>
                ${build_runtime_badges_html(runtime)}
                <span class="runtime-meta">${format_file_size(runtime.size)} | build ${escape_html(runtime.build)}</span>
                <span class="runtime-usage ${runtime.used_by.length > 0 ? '' : 'runtime-unused'}">${usage_text}</span>
                ${newer_html}
                <span class="runtime-buttons">
                    ${update_button}
                    <input type="button" value="Delete" class="runtime-sensitive" title="${delete_title}" ${runtime.used_by.length > 0 ? 'disabled' : ''} onclick="delete_runtime('${safe_file}', '${safe_version}')">
                </span>
            </div>`;
    }).join('');

    replace_html(list_el, html);

    // A download or update that is running keeps the buttons of the fresh rows disabled as well
    if (running_jobs[runtimes_job_key])
        show_runtime_job(running_jobs[runtimes_job_key]);
}

// Builds the small labels behind a Python version: end of life and pre-release
function build_runtime_badges_html(runtime) {
    const badges = [];

    if (runtime.end_of_life)
        badges.push('<span class="badge badge-warning" title="This Python version gets no more security fixes. It still works, but a newer version is recommended.">End of life</span>');

    if (runtime.prerelease)
        badges.push('<span class="badge badge-info" title="A test version of an upcoming Python release, not meant for everyday use.">Pre-release</span>');

    return badges.join(' ');
}

// Replaces a downloaded Python version with the newest build of the same version after a confirmation.
// Every instance that uses it is moved over, its packages are installed again from the cache
async function update_runtime(file, version, newer_version, user_count) {
    const users_text = user_count > 0 ? `\n${user_count} ${user_count === 1 ? 'instance moves to it, its' : 'instances move to it, their'} packages come from the local cache.` : '';

    const answer = await swal2.fire({
        title: `Update Python ${version}?`,
        text: `Python ${newer_version} is downloaded (about 35 MB) and replaces this build.${users_text}`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Update"
    });

    if (!answer.isConfirmed) return;

    try {
        const data = await post_action('web_python_version_actions', { action: 'update', file });

        if (!data.success) {
            swal2.fire({ title: "Update Failed", text: data.error, icon: "error" });
            return;
        }

        // Every instance that uses the old version shows its own progress while it is moved
        on_job_finished(runtimes_job_key, () => load_instance_list());
        mark_job_pending(runtimes_job_key);
    } catch (error) {
        show_request_error(error);
    }
}

// Deletes a downloaded Python version that no instance uses, after a confirmation
async function delete_runtime(file, version) {
    const answer = await swal2.fire({
        title: `Delete Python ${version}?`,
        text: "The archive is removed from the boot drive.\nYou can download it again at any time while the server is online.",
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes, delete"
    });

    if (!answer.isConfirmed) return;

    try {
        const data = await post_action('web_python_version_actions', { action: 'delete', file });

        if (!data.success) {
            swal2.fire({ title: "Delete Failed", text: data.error, icon: "error" });
            return;
        }

        toast2.fire({ title: "Deleted", text: `Python ${version} was removed from the boot drive.`, icon: "success" });
        load_runtime_list();
    } catch (error) {
        show_request_error(error);
    }
}

// Opens the dialog to download a Python version, only supported final versions not downloaded yet are offered. Older
// builds, versions at their end of life and pre-releases can be added with the checkboxes below the dropdown
async function open_download_runtime_dialog() {
    const data = await fetch_available_runtimes();
    if (data === null) return;

    const not_downloaded = data.runtimes.filter(runtime => !runtime.downloaded && !runtime.end_of_life && !runtime.prerelease);

    // The list is sorted newest first, so the newest stable version is preselected
    const newest_options = not_downloaded.length > 0
        ? `<optgroup label="Newest builds">${build_runtime_options_html(not_downloaded, not_downloaded[0])}</optgroup>`
        : '<option value="" disabled selected>The newest build of every version is downloaded</option>';

    // The chosen version is read while the dialog is still there, it is gone once the answer arrives
    const answer = await swal2.fire({
        title: "Download Python Version",
        html: `
            <p class="swal-text-left">Each version is stored on the boot drive (about 35 MB) and can be used by any number of instances, also without internet.</p>
            <select id="download-runtime-select" class="swal-select">${newest_options}</select>
            ${build_extra_builds_options_html('download-runtime-select', true)}`,
        showCancelButton: true,
        confirmButtonText: "Download",
        preConfirm: () => document.getElementById('download-runtime-select').value
    });

    if (answer.isConfirmed && answer.value)
        start_runtime_download(answer.value);
}

// Loads the Python versions that can be downloaded (runtimes) and, after a refresh, the versions it found (added).
// Null with an error dialog when the list could not be fetched
async function fetch_available_runtimes(force = false) {
    try {
        const data = await post_action('web_python_version_actions', { action: 'get_available', force: force ? 'yes' : 'no' });

        if (!data.success) {
            swal2.fire({ title: "No Connection", text: data.error, icon: "error" });
            return null;
        }

        return data;
    } catch (error) {
        show_request_error(error);
        return null;
    }
}

// Builds the options of Python versions for a dropdown, data-minor lets the Add Instance form suggest commands
function build_runtime_options_html(runtimes, preselected = null) {
    return runtimes.map(runtime => {
        // The label names the version and what is special about it
        const notes = [
            runtime.end_of_life ? 'end of life' : '',
            runtime.prerelease ? 'pre-release' : '',
            runtime.downloaded ? 'downloaded' : ''
        ].filter(Boolean).join(', ');

        const label = notes ? `Python ${runtime.version} (${notes})` : `Python ${runtime.version}`;

        return `<option value="${escape_html(runtime.file)}" data-minor="${escape_html(runtime.minor)}" ${runtime === preselected ? 'selected' : ''}>${escape_html(label)}</option>`;
    }).join('');
}

// Builds the two checkboxes below a dropdown of Python versions that add what its main list leaves out: the older
// builds together with the versions at their end of life, and the pre-releases. Each has a line for its hint or error
function build_extra_builds_options_html(select_id, skip_downloaded) {
    const build_option_html = (kind, label) => `
            <div class="extra-builds-option">
                <label><input type="checkbox" onchange="toggle_extra_builds(this, '${select_id}', ${skip_downloaded}, '${kind}')"> ${label}</label>
                <div class="extra-builds-hint setting-hint"></div>
            </div>`;

    return `
        <div class="extra-builds-options">
            ${build_option_html('older', 'Show older builds')}
            ${build_option_html('prerelease', 'Show pre-releases')}
        </div>`;
}

// The texts of the two kinds of extra builds: the label of their group in the dropdown, the line while they load,
// the hint when something was added and the line when there is nothing to add
const extra_build_texts = {
    older: {
        group: 'Older builds',
        loading: 'Loading older builds...',
        hint: 'Older builds have known bugs fixed in the newest build of their version, versions at their end of life get no security fixes anymore. Only use them when you need that exact version.',
        empty: 'There are no older builds that are not already in the list.'
    },
    prerelease: {
        group: 'Pre-releases',
        loading: 'Loading pre-releases...',
        hint: 'Pre-releases are test versions of an upcoming Python, many packages have no build for them yet. Not meant for everyday use.',
        empty: 'There is no pre-release right now.'
    }
};

// Adds the older builds or the pre-releases to a dropdown as a group of their own, or removes them again when the
// checkbox is unticked. Builds already in the dropdown and, with skip_downloaded, builds on the boot drive are left
// out. The pre-releases always stay the last group
async function toggle_extra_builds(checkbox, select_id, skip_downloaded, kind) {
    const select_el = document.getElementById(select_id);
    const hint_el = checkbox.closest('.extra-builds-option').querySelector('.extra-builds-hint');
    const texts = extra_build_texts[kind];

    select_el.querySelector(`.extra-builds-group-${kind}`)?.remove();
    hint_el.textContent = '';

    if (!checkbox.checked) return;

    checkbox.disabled = true;
    hint_el.textContent = texts.loading;
    const extra = await fetch_extra_runtimes(error => hint_el.textContent = error);
    checkbox.disabled = false;

    if (extra === null) {
        checkbox.checked = false;
        return;
    }

    const present = new Set(Array.from(select_el.options, option => option.value));
    const wants_prerelease = kind === 'prerelease';
    const offered = extra.filter(runtime => {
        const is_wanted_kind = runtime.prerelease === wants_prerelease;
        const is_skipped = skip_downloaded && runtime.downloaded;

        return is_wanted_kind && !present.has(runtime.file) && !is_skipped;
    });

    hint_el.textContent = offered.length > 0 ? texts.hint : texts.empty;

    if (offered.length === 0) return;

    const group_html = `<optgroup class="extra-builds-group-${kind}" label="${texts.group}">${build_runtime_options_html(offered)}</optgroup>`;
    const prerelease_group = select_el.querySelector('.extra-builds-group-prerelease');

    if (prerelease_group)
        prerelease_group.insertAdjacentHTML('beforebegin', group_html);
    else
        select_el.insertAdjacentHTML('beforeend', group_html);
}

// Loads every build the main lists leave out: older builds, versions at their end of life and pre-releases, null when
// they could not be loaded. The error is returned through the callback instead of a dialog, the caller usually is a
// dialog itself
async function fetch_extra_runtimes(on_error) {
    try {
        const data = await post_action('web_python_version_actions', { action: 'get_extra' });

        if (!data.success) {
            on_error(data.error);
            return null;
        }

        return data.runtimes;
    } catch (error) {
        on_error(get_error_message(error));
        return null;
    }
}

// Starts the download of a Python version in the background, the progress shows above the list
async function start_runtime_download(file) {
    try {
        const data = await post_action('web_python_version_actions', { action: 'download', file });

        if (!data.success) {
            swal2.fire({ title: "Download Failed", text: data.error, icon: "error" });
            return;
        }

        mark_job_pending(runtimes_job_key);
    } catch (error) {
        show_request_error(error);
    }
}

// Fetches the list of downloadable Python versions right away instead of using the one of the last week
async function refresh_available_runtimes(button) {
    button.disabled = true;
    const data = await fetch_available_runtimes(true);
    button.disabled = false;

    if (data === null) return;

    // The refreshed list may show newer builds of the downloaded versions
    load_runtime_list();
    toast2.fire({
        title: "List Refreshed",
        text: data.added.length > 0 ? `New: Python ${data.added.join(', ')}` : '',
        icon: "success"
    });
}