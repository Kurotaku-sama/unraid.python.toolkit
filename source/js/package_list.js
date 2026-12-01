// Package list of an instance: the packages it installs globally, each with an optional fixed version and a note.
// Changes are collected in a draft and applied together with Save & Apply, which installs and caches everything in
// the background

// Unsaved package lists by instance id
const package_drafts = {};

// Packages whose dependencies are shown, as "<instance id>:<package key>", the key "<instance id>:" is the overview
// of all dependencies below the list. Kept across reloads of the list
const expanded_dependencies = new Set();

// Packages whose card is open on small screens, as "<instance id>:<package key>". Kept across reloads of the list
const opened_package_cards = new Set();

// Search text typed into the package list of each instance, by instance id. Kept across reloads of the list
const package_searches = {};

// Columns the list can be sorted by, with their header text
const package_sort_columns = {
    name: 'Package',
    version: 'Fixed Version',
    installed: 'Installed',
    dependencies: 'Deps',
    installed_on: 'Installed On',
    updated_on: 'Updated On',
    notes: 'Notes'
};

// Sorting of the list of each instance as { column, direction } or null for the order of the list, by instance id.
// An instance without an entry uses the setting Default Package Sorting, a click on a column title lasts until the page reloads
const package_sorts = {};

// The setting Default Package Sorting as { column, direction }, null for the order of the list or an unknown value
const default_package_sort = (() => {
    const [column, direction] = String(cfg_pt.default_package_sorting || '').split(':');
    return package_sort_columns[column] && ['asc', 'desc'].includes(direction) ? { column, direction } : null;
})();

// Package lists that are being rearranged, by instance id: the keys of the packages in their current order and the
// revision the rearranging started from. While an instance is in here every other button of it is disabled
const package_rearranging = {};

// The Sortable of every list that is being rearranged, by instance id, destroyed before the list gets a new one
const package_sortables = {};

// Explanations of the reasons the package worker reports, by its reason key. {python} becomes the Python version
const package_failure_texts = {
    no_wheel: 'No build for Python {python} yet, every start, boot and package update tries again.',
    not_found: 'Not found for Python {python}, check the name. Every start, boot and package update tries again.',
    missing_wheel: 'Not in the local cache yet, it is downloaded at the next start, boot or package run with internet.',
    network: 'The package index could not be reached, is the server connected to the internet?',
    conflict: 'Conflicts with another package of the list, they need different versions of a shared dependency.',
    error: 'Could not be installed, the Logs tab shows the details.'
};

// Reasons that only say a package has no build for this Python yet, such a package waits instead of failing. Same
// list as waiting_failure_reasons in helper_packages.php
const waiting_failure_reasons = ['no_wheel', 'not_found'];

// Packages every instance manages on its own, they are shown below the list
const base_package_names = ['pip', 'setuptools'];

// The arrow behind a dependency count when the last update check found a newer version of one of them
const dependency_update_icon_html = ' <i class="fa fa-arrow-circle-up package-dependency-update-icon" title="Update available for a dependency, open to see which"></i>';

// Builds the package tab: the list of packages, the entry to add one, problems, cache facts and the buttons
function build_package_panel_html(instance) {
    const id = instance.id;
    const rows = get_package_rows(instance);
    const status = instance.status;
    const installed = status.installed || {};
    const package_updates = (status.updates || {}).packages || [];
    const update_by_name = Object.fromEntries(package_updates.map(update => [update.name, update]));
    const failures = status.failures || [];
    // Failures of a single package by its name, failures of the whole run (no name) are shown above the list instead
    const named_failures = failures.filter(failure => failure.name);
    const failure_by_name = Object.fromEntries(named_failures.map(failure => [failure.name, failure]));
    const missing_wheels = new Set(status.missing_wheels || []);
    const is_dirty = !!package_drafts[id];
    const safe_id = escape_js_string(id);
    const dependencies = status.dependencies || {};
    // Keys of the packages on the stored list, their names are fixed, only entries added since the last save can be renamed
    const saved_keys = new Set(instance.packages.map(package_entry => get_package_key(package_entry.name)));
    const rearrange = package_rearranging[id];
    // While rearranging every package is shown, a hidden one could not be moved
    const search_term = rearrange ? '' : (package_searches[id] || '').trim().toLowerCase();
    const search_includes_dependencies = cfg_pt.package_search_includes_dependencies !== 'no';
    const search_includes_notes = cfg_pt.package_search_includes_notes !== 'no';
    const package_dates = instance.package_dates || {};
    const sort = get_package_sort(id);
    const disabled_attribute = rearrange ? 'disabled' : '';

    // Every package with its position in the draft (the edit handlers need it) and the values the sorting compares
    const items = rows.map((package_entry, index) => {
        const key = get_package_key(package_entry.name);
        const dates = package_dates[key] || {};

        return {
            package_entry,
            index,
            key,
            sort_values: {
                name: key,
                version: package_entry.version,
                installed: installed[key] || '',
                dependencies: Object.keys(dependencies[key] || {}).length,
                installed_on: dates.installed || '',
                updated_on: dates.updated || '',
                notes: package_entry.notes
            }
        };
    });

    let ordered_items = sort_package_items(items, sort);

    // While rearranging, the items follow the dragged order instead.
    // Packages its keys do not name (added elsewhere meanwhile) come last
    if (rearrange) {
        const keys = rearrange.keys;
        const key_positions = new Map(keys.map((key, position) => [key, position]));
        const position_of = item => key_positions.has(item.key) ? key_positions.get(item.key) : keys.length + item.index;

        ordered_items = [...items].sort((first, second) => position_of(first) - position_of(second));
    }

    const entries_html = ordered_items.map(({ package_entry, index, key, sort_values }) => {
        const installed_version = installed[key] || '';
        const update = update_by_name[key];
        const failure = failure_by_name[key];

        const installed_html = installed_version
            ? escape_html(installed_version)
            : '<span class="package-not-installed">not installed</span>';
        const update_html = update ? ` <span class="package-update" title="Update available">&rarr; ${escape_html(update.latest)}</span>` : '';
        const missing_html = missing_wheels.has(key) ? ' <i class="fa fa-exclamation-triangle package-warning-icon" title="No file in the local cache, this package is missing after a reboot without internet"></i>' : '';
        // The reason of a failure is a line of its own below the package across the whole width of the list, on small
        // screens it is part of the opened card
        const is_waiting = !!failure && waiting_failure_reasons.includes(failure.reason);
        const failure_class = is_waiting ? 'package-failure package-waiting' : 'package-failure';
        const failure_html = failure ? `<div class="${failure_class}">${escape_html(get_failure_text(failure, instance))}</div>` : '';
        const own_dependencies = Object.entries(dependencies[key] || {});
        const toggle_key = `${id}:${key}`;
        const expanded_class = expanded_dependencies.has(toggle_key) ? 'expanded' : '';

        // The search looks at the name, the note (setting Package Search Includes Notes)
        // and the dependency names (setting Package Search Includes Dependencies), so a dependency finds what needs it
        const searched_notes = search_includes_notes ? package_entry.notes : '';
        const dependency_names = search_includes_dependencies ? own_dependencies.map(([name]) => name) : [];
        const search_text = [package_entry.name, searched_notes, ...dependency_names].join(' ').toLowerCase();
        const search_hidden_class = search_term && !search_text.includes(search_term) ? 'package-search-hidden' : '';

        const has_dependencies = own_dependencies.length > 0;
        // An arrow behind the count tells that the last update check found a newer version of one of the dependencies
        const has_dependency_update = own_dependencies.some(([name]) => update_by_name[name]);
        const dependency_update_html = has_dependency_update ? dependency_update_icon_html : '';
        const dependency_toggle_html = has_dependencies
            ? `<span class="package-dependency-toggle ${expanded_class}" title="Show what this package pulls in" onclick="toggle_dependencies(this, '${escape_js_string(toggle_key)}')"><i class="fa fa-caret-right"></i> ${own_dependencies.length}<span class="package-dependency-word"> ${own_dependencies.length === 1 ? 'package' : 'packages'}</span></span>${dependency_update_html}`
            : '';
        // The small tags of the dependencies with their installed versions
        const dependency_chips_html = own_dependencies.map(([name, version]) => build_dependency_chip_html(name, version, update_by_name[name], '')).join('');

        // Below the package across the whole width, closed it has no height, see toggle_dependencies()
        const dependency_list_html = has_dependencies
            ? `<div class="slide-content package-dependency-list ${expanded_class}"><div class="package-dependency-chips">${dependency_chips_html}</div></div>`
            : '';

        const dates = package_dates[key] || {};

        // A stored package keeps its name, a different package is a new entry. Entries added since the last save stay editable
        const name_html = saved_keys.has(key)
            ? `<span class="package-name">${escape_html(package_entry.name)}</span>`
            : `<input type="text" class="package-name-input" value="${escape_html(package_entry.name)}" oninput="filter_package_name_input(this); update_package_draft('${safe_id}', ${index}, 'name', this.value)">`;
        // Two columns of three dots in front of the name while rearranging, the whole package can be dragged
        const handle_html = rearrange ? '<span class="package-drag-handle" title="Drag to move">⋮⋮</span>' : '';
        // On small screens every package is a card that opens on a click on its name or version, see toggle_package_card()
        const is_card_open = opened_package_cards.has(toggle_key);
        const card_open_class = is_card_open ? 'package-entry-open' : '';
        const card_toggle = `onclick="toggle_package_card(event, '${escape_js_string(toggle_key)}')"`;

        // Cells whose content can be empty are written without spaces inside, so :empty can hide their label on small
        // screens (data-label, shown there instead of the header). The body of the card holds every cell below the
        // header line of a card. In the wide list body and fields generate no box of their own (display: contents),
        // their cells take their columns in the grid of the row like the cells of the header line
        return `
            <div class="package-entry ${failure ? (is_waiting ? 'package-entry-waiting' : 'package-entry-failed') : ''} ${search_hidden_class} ${card_open_class}" data-search="${escape_html(search_text)}" data-index="${index}" data-key="${escape_html(key)}" data-sort="${escape_html(JSON.stringify(sort_values))}">
                <div class="package-grid">
                    <div class="package-cell-name" ${card_toggle}><i class="fa fa-chevron-right package-card-chevron"></i>${handle_html}${name_html}</div>
                    <div class="package-cell-installed" ${card_toggle}>${installed_html}${update_html}${missing_html}</div>
                    <div class="package-cell-remove"><i class="fa fa-times" title="Remove from the list" onclick="remove_package_row('${safe_id}', ${index})"></i></div>
                    <div class="package-card-body ${is_card_open ? 'expanded' : ''}">
                        <div class="package-card-fields">
                            <div class="package-cell-version" data-label="Fixed Version"><input type="text" class="package-version-input" value="${escape_html(package_entry.version)}" placeholder="newest" ${disabled_attribute} onchange="clear_newest_version(this)" oninput="filter_version_input(this); update_package_draft('${safe_id}', ${index}, 'version', this.value)"></div>
                            <div class="package-cell-notes" data-label="Notes"><input type="text" class="package-notes-input" maxlength="300" value="${escape_html(package_entry.notes)}" ${disabled_attribute} oninput="sync_notes_fields(this); update_package_draft('${safe_id}', ${index}, 'notes', this.value)"><textarea class="package-notes-textarea" rows="1" maxlength="300" ${disabled_attribute} onkeydown="if (event.key === 'Enter') event.preventDefault();" oninput="keep_single_line(this); sync_notes_fields(this); update_package_draft('${safe_id}', ${index}, 'notes', this.value)">${escape_html(package_entry.notes)}</textarea></div>
                            <div class="package-cell-dependencies" data-label="Dependencies">${dependency_toggle_html}</div>
                            <div class="package-cell-installed-on" data-label="Installed On">${build_package_date_html(dates.installed)}</div>
                            <div class="package-cell-updated-on" data-label="Updated On">${build_package_date_html(dates.updated)}</div>
                            ${failure_html}
                            ${dependency_list_html}
                        </div>
                    </div>
                </div>
            </div>`;
    }).join('');

    // Small screens have no header to click, a dropdown next to the search offers the same sortings there
    const sort_value = get_sort_value(sort);
    const sort_options_html = Object.entries(package_sort_columns).map(([column, label]) =>
        ['asc', 'desc'].map(direction =>
            `<option value="${column}:${direction}" ${sort_value === `${column}:${direction}` ? 'selected' : ''}>${label} (${direction === 'asc' ? 'ascending' : 'descending'})</option>`
        ).join('')
    ).join('');

    // The search and the sorting only appear once there is something to search or sort
    const search_html = rows.length > 0
        ? `<div class="package-search-row">
               <div class="search-wrapper package-search-wrapper">
                   <b class="icon-u-search system search-icon"></b>
                   <input type="text" class="package-search" placeholder="Search packages..." value="${escape_html(package_searches[id] || '')}" ${disabled_attribute} oninput="filter_package_list('${safe_id}', this.value)">
               </div>
               <select class="package-sort-select" ${disabled_attribute} onchange="select_package_sort('${safe_id}', this.value)">
                   <option value="">List order</option>
                   ${sort_options_html}
               </select>
           </div>`
        : '';
    const empty_html = rows.length === 0 ? '<div class="package-empty">No packages yet, add the first one below.</div>' : '';

    // Problems that belong to no single package, e.g. the package index could not be reached
    const general_failures_html = failures.filter(failure => !failure.name).map(failure =>
        `<div class="status-message status-warning"><i class="fa fa-exclamation-triangle"></i> <span class="status-text">${escape_html(get_failure_text(failure, instance))}</span></div>`
    ).join('');

    const base_versions = base_package_names
        .filter(name => !rows.some(row => get_package_key(row.name) === name))
        .map(name => `${name} ${installed[name] || '?'}`)
        .join(', ');

    const overview_html = build_dependency_overview_html(id, rows, dependencies, update_by_name);

    const cache = status.cache;
    const cache_html = cache ? `Local cache: ${cache.files} ${cache.files === 1 ? 'file' : 'files'}, ${format_file_size(cache.size)} on the boot drive.` : 'Local cache: not checked since the boot.';

    // The setting Limit Package List Height lets a long list scroll inside, header and the entry to add a package stay visible
    const list_classes = [
        cfg_pt.limit_package_list_height !== 'no' ? 'package-list-limited' : '',
        rearrange ? 'package-list-rearranging' : ''
    ].join(' ');

    // Rearrange is the only button that stays usable while rearranging, it then saves the new order
    const rearrange_block_reason = get_rearrange_block_reason(id, rows.length, sort);
    const rearrange_title = rearrange
        ? 'Saves the order you dragged the packages into'
        : rearrange_block_reason || 'Drag the packages into the order you like';
    const rearrange_disabled = !rearrange && rearrange_block_reason ? 'disabled' : '';

    // Every line of the list is a grid with the same named columns, so header, packages and the entry to add one line
    // up. On small screens the header goes and each package wraps into a small card, see the Responsive section
    return `
        ${general_failures_html}
        ${search_html}
        <div class="package-list ${list_classes}">
            <div class="package-grid package-header">
                <div class="package-cell-name">${build_sort_header_html(id, 'name', sort)} ${build_help_icon_html('The name on PyPI, e.g. requests. Extras go in brackets, e.g. requests[socks].', 'packages')}</div>
                <div class="package-cell-version">${build_sort_header_html(id, 'version', sort)} ${build_help_icon_html('Leave empty for the newest version. A version here (e.g. 2.32.3) is kept and never updated.', 'packages')}</div>
                <div class="package-cell-installed">${build_sort_header_html(id, 'installed', sort)}</div>
                <div class="package-cell-dependencies">${build_sort_header_html(id, 'dependencies', sort)}</div>
                <div class="package-cell-installed-on">${build_sort_header_html(id, 'installed_on', sort)}</div>
                <div class="package-cell-updated-on">${build_sort_header_html(id, 'updated_on', sort)}</div>
                <div class="package-cell-notes">${build_sort_header_html(id, 'notes', sort)}</div>
            </div>
            ${entries_html}
            ${empty_html}
            <div class="package-entry package-add-entry">
                <div class="package-grid">
                    <div class="package-cell-name"><input type="text" class="package-new-name" placeholder="Package name" onkeydown="if (event.key === 'Enter') add_package_row('${safe_id}')" oninput="filter_package_name_input(this); mark_new_package_typed('${safe_id}', this.value)"></div>
                    <div class="package-cell-version"><input type="text" class="package-new-version" placeholder="newest" onchange="clear_newest_version(this)" onkeydown="if (event.key === 'Enter') add_package_row('${safe_id}')" oninput="filter_version_input(this)"></div>
                    <div class="package-cell-notes"><input type="text" class="package-new-notes" maxlength="300" placeholder="Note (optional)" onkeydown="if (event.key === 'Enter') add_package_row('${safe_id}')"></div>
                    <div class="package-cell-remove"><i class="fa fa-plus" title="Add to the list" onclick="add_package_row('${safe_id}')"></i></div>
                </div>
            </div>
        </div>
        ${overview_html}
        <div class="package-facts">
            <div>Managed automatically: ${escape_html(base_versions || 'pip and setuptools are on your list')}. ${build_help_icon_html('Every instance needs pip and setuptools, they are installed, cached and updated with your packages without being on the list. Put one on the list to give it a fixed version.', 'base_packages')}</div>
            <div>${escape_html(cache_html)}</div>
        </div>
        <div class="instance-buttons">
            <input type="button" value="Save &amp; Apply" class="job-sensitive btn-apply-packages" ${is_dirty ? '' : 'disabled'} onclick="save_package_list('${safe_id}')">
            <input type="button" value="Discard Changes" ${is_dirty ? '' : 'disabled'} onclick="discard_package_changes('${safe_id}')">
            <span class="rearrange-button-wrapper" title="${escape_html(rearrange_title)}">
                <input type="button" value="${rearrange ? 'Save Order' : 'Rearrange'}" class="btn-rearrange-packages" ${rearrange_disabled} onclick="${rearrange ? 'save_package_order' : 'start_package_rearrange'}('${safe_id}')">
            </span>
            <div class="button-pair">
                <button type="button" class="job-sensitive" title="Import requirements.txt" onclick="this.nextElementSibling.click()"><span class="button-text-start">Import requirements</span><span>.txt</span></button>
                <input type="file" accept=".txt,text/plain" hidden onchange="import_requirements('${safe_id}', this)">
                <button type="button" title="Export requirements.txt" onclick="export_requirements('${safe_id}')"><span class="button-text-start">Export requirements</span><span>.txt</span></button>
            </div>
        </div>`;
}

// Shows only the packages whose searched text contains the typed text (see build_package_panel_html()),
// the entry to add a package stays
function filter_package_list(id, query) {
    const item = find_instance_item(id);
    if (!item) return;

    package_searches[id] = query;
    const term = query.trim().toLowerCase();

    // A package hides with its failure and dependencies, whether its dependencies are opened stays as it is
    item.querySelectorAll('.package-list .package-entry[data-search]').forEach(entry =>
        entry.classList.toggle('package-search-hidden', term !== '' && !entry.dataset.search.includes(term))
    );
}

// Opens or closes the card of a package on small screens. Clicks into a field (the name of a new package) or on the
// handle while rearranging leave the card as it is, and the wide list has no cards to open
function toggle_package_card(event, toggle_key) {
    const entry_el = event.currentTarget.closest('.package-entry');

    // The chevron is only shown while the list is narrow enough for cards (container query in instance_list.css)
    const is_card_layout = getComputedStyle(entry_el.querySelector('.package-card-chevron')).display !== 'none';
    if (!is_card_layout || event.target.closest('input, .package-drag-handle')) return;

    const body_el = entry_el.querySelector('.package-card-body');
    if (body_el.dataset.animating) return;

    const is_open = entry_el.classList.toggle('package-entry-open');
    slide_content(body_el, is_open);

    if (is_open)
        opened_package_cards.add(toggle_key);
    else
        opened_package_cards.delete(toggle_key);
}

// The note of a package has two fields with the same value: a single line input for the wide list and a textarea for
// the cards of small screens, which wraps a long note onto further lines instead of hiding it. CSS shows one of them,
// whatever is typed into one is copied into the other, so switching the width never loses text
function sync_notes_fields(field_el) {
    const cell_el = field_el.closest('.package-cell-notes');
    const other_el = cell_el.querySelector(field_el.tagName === 'TEXTAREA' ? '.package-notes-input' : '.package-notes-textarea');

    other_el.value = field_el.value;
    resize_notes_textarea(cell_el.querySelector('.package-notes-textarea'));
}

// A note stays one line: line breaks, e.g. from pasted text, become spaces. Enter itself is blocked by the field
function keep_single_line(textarea_el) {
    if (/[\r\n]/.test(textarea_el.value))
        textarea_el.value = textarea_el.value.replace(/[\r\n]+/g, ' ');
}

// Grows or shrinks a note textarea to its text. A hidden one (the wide list) keeps its size, it has none to measure
function resize_notes_textarea(textarea_el) {
    if (!textarea_el || textarea_el.offsetParent === null) return;

    textarea_el.style.height = 'auto';
    textarea_el.style.height = `${textarea_el.scrollHeight}px`;
}

// Sizes every note textarea inside an element, after the list was drawn or the width of the window changed
function resize_notes_textareas(root_el = document) {
    root_el.querySelectorAll('.package-notes-textarea').forEach(resize_notes_textarea);
}

window.addEventListener('resize', () => resize_notes_textareas());

// Builds the date of a package for its cell, the day only with the exact time as tooltip, empty when there is none
function build_package_date_html(timestamp) {
    if (!timestamp) return '';

    const date = new Date(timestamp * 1000);
    return `<span title="${escape_html(date.toLocaleString())}">${escape_html(date.toLocaleDateString())}</span>`;
}

// Builds the overview of every package that is only installed as a dependency, each with the listed packages that
// need it. Hidden behind a toggle, it is only of interest now and then
function build_dependency_overview_html(id, rows, dependencies, update_by_name) {
    // The names as written on the list by their normalized key, "needed by" shows them the way the person typed them
    const listed_names = new Map(rows.map(row => [get_package_key(row.name), row.name]));
    const needed_by = {};

    // Collects for every dependency the listed packages that pull it in, packages on the list themselves are left out
    for (const [package_key, package_dependencies] of Object.entries(dependencies)) {
        if (!listed_names.has(package_key)) continue;

        for (const [name, version] of Object.entries(package_dependencies)) {
            if (listed_names.has(name)) continue;

            needed_by[name] = needed_by[name] || { version, packages: [] };
            needed_by[name].packages.push(listed_names.get(package_key));
        }
    }

    const names = Object.keys(needed_by).sort();
    if (names.length === 0) return '';

    const toggle_key = `${id}:`;
    const is_expanded = expanded_dependencies.has(toggle_key);

    // The packages needing a dependency are its tooltip, as a line of its own they made the overview hard to read
    const chips_html = names.map(name => build_dependency_chip_html(name, needed_by[name].version, update_by_name[name], needed_by[name].packages.join(', '))).join('');
    const expanded_class = is_expanded ? 'expanded' : '';
    const has_update = names.some(name => update_by_name[name]);
    const update_html = has_update ? dependency_update_icon_html : '';

    return `
        <div class="dependency-overview">
            <span class="package-dependency-toggle ${expanded_class}" onclick="toggle_dependencies(this, '${escape_js_string(toggle_key)}')"><i class="fa fa-caret-right"></i> ${names.length} more ${names.length === 1 ? 'package is' : 'packages are'} installed as dependencies</span>${update_html}
            <div class="slide-content ${expanded_class}">
                <div class="dependency-overview-hint">Hover a package to see which of your packages need it.</div>
                <div class="package-dependency-chips">${chips_html}</div>
            </div>
        </div>`;
}

// Builds the tag of one dependency with its installed version. With an update found by the last check the tag is
// green and shows the step from the installed to the newer version. The title is the tooltip, empty for none
function build_dependency_chip_html(name, version, update, title) {
    const title_html = title ? ` title="${escape_html(title)}"` : '';

    if (!update)
        return `<span class="package-dependency-chip"${title_html}>${escape_html(name)} <span class="package-dependency-version">${escape_html(version)}</span></span>`;

    const step = `${escape_html(version)} &rarr; ${escape_html(update.latest)}`;
    return `<span class="package-dependency-chip package-dependency-chip-update"${title_html}>${escape_html(name)} <span class="package-dependency-version">${step}</span></span>`;
}

// Slides the dependencies of a package (below it) or the overview (below the toggle) open or closed
function toggle_dependencies(toggle_el, toggle_key) {
    const entry_el = toggle_el.closest('.package-entry');
    // The overview has an update icon between toggle and content, so its content is looked up by class
    const overview_content_el = toggle_el.closest('.dependency-overview')?.querySelector(':scope > .slide-content');
    const content_el = entry_el ? entry_el.querySelector('.package-dependency-list') : overview_content_el;
    if (!content_el || content_el.dataset.animating) return;

    const is_opening = !content_el.classList.contains('expanded');
    toggle_el.classList.toggle('expanded', is_opening);
    slide_content(content_el, is_opening);

    if (is_opening)
        expanded_dependencies.add(toggle_key);
    else
        expanded_dependencies.delete(toggle_key);
}

// Animates the height of a .slide-content between 0 and its content. CSS cannot animate to an unset height, so the
// real height is measured and set for the time of the transition only
function slide_content(content_el, is_opening) {
    content_el.dataset.animating = 'true';
    setTimeout(() => delete content_el.dataset.animating, 300);

    // The height is measured and set before the class, the class alone means no limit (none), and reading the height
    // after it would apply that at once, a jump from 0 to none cannot be animated
    if (is_opening) {
        content_el.style.maxHeight = `${content_el.scrollHeight}px`;
        content_el.classList.add('expanded');
        // Once open the explicit height is dropped again, so later content changes are never clipped
        setTimeout(() => content_el.style.maxHeight = null, 300);
        return;
    }

    content_el.style.maxHeight = `${content_el.scrollHeight}px`;
    // Reading offsetHeight applies the pixel height right now, the height of 0 follows on the next frame
    void content_el.offsetHeight;
    requestAnimationFrame(() => {
        content_el.classList.remove('expanded');
        content_el.style.maxHeight = '0';
    });
}

// Returns the package list shown for an instance: the unsaved draft when there is one, the stored list otherwise
function get_package_rows(instance) {
    return package_drafts[instance.id] || instance.packages.map(package_entry => ({ ...package_entry }));
}

// Returns the normalized name of a package the way pip compares names, without extras (Requests, requests[socks] and
// requests are the same package)
function get_package_key(name) {
    return String(name).replace(/\[.*$/, '').toLowerCase().replace(/[-_.]+/g, '-');
}

// Returns the text of a failure reason for an instance
function get_failure_text(failure, instance) {
    const text = (package_failure_texts[failure.reason] || package_failure_texts.error).replaceAll('{python}', instance.minor);
    // A package that failed because of dependencies names them (comma separated), the reason belongs to the first
    if (!failure.dependency) return text;

    const label = failure.dependency.includes(',') ? 'Dependencies' : 'Dependency';
    return `${label} ${failure.dependency}: ${text}`;
}