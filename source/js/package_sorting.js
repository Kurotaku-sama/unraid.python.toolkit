// Sorting and rearranging the package list of an instance.
// Loaded after package_list.js, which holds the state (package_sorts, package_rearranging, package_sortables)

// Returns why Rearrange cannot be used right now, an empty text when it can. The order only makes sense on the list
// order itself, and it is saved on its own, so unsaved changes have to be saved or discarded first
function get_rearrange_block_reason(id, package_count, sort) {
    if (sort)
        return 'Rearrange works on the list order only. Click the sorted column title until both arrows are faded, or choose List order.';

    if (package_drafts[id])
        return 'Save or discard your changes to the list first.';

    if (package_count < 2)
        return 'There is nothing to rearrange yet, the list needs at least two packages.';

    return '';
}

// Updates Rearrange after the sorting or the draft changed without drawing the list again
function update_rearrange_button(id) {
    const item = find_instance_item(id);
    const button_el = item?.querySelector('.btn-rearrange-packages');
    if (!button_el || package_rearranging[id]) return;

    const package_count = get_package_rows(instances_by_id[id]).length;
    const reason = get_rearrange_block_reason(id, package_count, get_package_sort(id));

    button_el.disabled = reason !== '';
    button_el.parentElement.title = reason || 'Drag the packages into the order you like';
}

// Starts rearranging the stored list: every package gets a handle and can be dragged, every other button of the
// instance waits until the order is saved
function start_package_rearrange(id) {
    const instance = instances_by_id[id];
    if (!instance || package_drafts[id] || get_package_sort(id)) return;

    package_rearranging[id] = {
        keys: instance.packages.map(package_entry => get_package_key(package_entry.name)),
        revision: instance.revision
    };

    rerender_package_panel(id);
}

// Makes the list of an instance that is being rearranged draggable and disables every other control of the instance.
// Called after every drawing of the list, a reload of the item (e.g. after a job finished) keeps the dragged order
function start_package_sortable(id) {
    const item = find_instance_item(id);
    const list_el = item?.querySelector('.package-list');
    if (!list_el) return;

    package_sortables[id]?.destroy();

    package_sortables[id] = new Sortable(list_el, {
        draggable: '.package-entry[data-key]',
        animation: 150,
        // The dragged copy stays inside the list, so the styles of the list still apply to it
        forceFallback: true,
        ghostClass: 'package-entry-dragging',
        // The order is read from the page after every move, so a later drawing of the list keeps it
        onEnd: () => {
            if (!package_rearranging[id])
                return;

            const entry_els = [...list_el.querySelectorAll('.package-entry[data-key]')];
            package_rearranging[id].keys = entry_els.map(entry_el => entry_el.dataset.key);
        }
    });

    // Every field and button of the instance except Save Order, the tabs included. Drawing the item again (after the
    // order was saved) brings them back
    item.querySelectorAll('input, select, textarea, button').forEach(element => {
        if (!element.classList.contains('btn-rearrange-packages'))
            element.disabled = true;
    });
}

// Saves the dragged order. Nothing is installed, only the order of the list changes.
// Save Order is disabled until the answer arrives, so a second click cannot send the order again
async function save_package_order(id) {
    const rearrange = package_rearranging[id];
    if (!rearrange) return;

    // While rearranging, the item and its Save Order button are always shown
    const button = find_instance_item(id).querySelector('.btn-rearrange-packages');
    if (button.disabled) return;

    const current_drafts = list_current_drafts();

    // Gives the button back after a failed save, a successful one draws the item again
    const restore_button = () => {
        button.disabled = false;
        button.value = 'Save Order';
    };

    button.disabled = true;
    button.value = 'Saving...';

    try {
        const data = await post_action('web_package_actions', {
            action: 'save_package_order',
            id,
            revision: rearrange.revision,
            keys: JSON.stringify(rearrange.keys)
        });

        if (!data.success) {
            // A list changed elsewhere cannot take this order, rearranging ends and the current list is shown
            if (data.conflict)
                end_package_rearrange(id);
            else
                restore_button();

            show_action_error(data, "Save Failed");

            if (data.conflict)
                await reload_instance_item(id);

            return;
        }

        end_package_rearrange(id);
        await reload_instance_item(id);
        carry_draft_revisions(current_drafts);
    } catch (error) {
        restore_button();
        show_request_error(error);
    }
}

// Ends rearranging an instance, its next drawing shows the normal list and buttons again
function end_package_rearrange(id) {
    package_sortables[id]?.destroy();
    delete package_sortables[id];
    delete package_rearranging[id];
}

// Returns the sorting the list of an instance shows: the one chosen on the page, otherwise the setting Default Package Sorting
function get_package_sort(id) {
    return id in package_sorts ? package_sorts[id] : default_package_sort;
}

// Returns a sorting as the value of the sort dropdown, "column:direction" or empty for the list order
function get_sort_value(sort) {
    return sort ? `${sort.column}:${sort.direction}` : '';
}

// Returns the items in the order the sorting asks for, without sorting in the order of the list (their position in
// the draft, the entries on the page can be in the order of an earlier sorting). Packages without a value in the
// sorted column (e.g. not installed, no update yet) come last in both directions, equal values keep the order of the
// list. Versions and texts compare their numbers as numbers (2.10 after 2.9)
function sort_package_items(items, sort) {
    if (!sort || !package_sort_columns[sort.column])
        return [...items].sort((first, second) => first.index - second.index);

    const direction = sort.direction === 'desc' ? -1 : 1;

    return [...items].sort((first, second) => {
        const first_value = first.sort_values[sort.column];
        const second_value = second.sort_values[sort.column];

        if (first_value === '' || second_value === '')
            return (first_value === '') - (second_value === '') || first.index - second.index;

        const result = typeof first_value === 'number'
            ? first_value - second_value
            : String(first_value).localeCompare(String(second_value), undefined, { numeric: true, sensitivity: 'base' });

        return result * direction || first.index - second.index;
    });
}

// Builds a clickable header text with its sort arrow: both arrows faded while unsorted, one arrow up for ascending,
// turned around for descending
function build_sort_header_html(id, column, sort) {
    const is_active = !!sort && sort.column === column;
    return `<span class="package-sort ${is_active ? 'active' : ''}" data-column="${column}" title="Sort by ${package_sort_columns[column]}" onclick="sort_package_list('${escape_js_string(id)}', '${column}')">${package_sort_columns[column]} <i class="${get_sort_icon_class(column, sort)}"></i></span>`;
}

// Returns the classes of the sort arrow of a column
function get_sort_icon_class(column, sort) {
    if (!sort || sort.column !== column)
        return 'fa fa-sort package-sort-icon';

    return `fa fa-caret-up package-sort-icon ${sort.direction === 'desc' ? 'descending' : ''}`;
}

// Sorts by a column of the header: the first click ascending, the second descending, the third back to the list order
function sort_package_list(id, column) {
    if (package_rearranging[id]) return;

    const sort = get_package_sort(id);
    let next_sort = { column, direction: 'asc' };

    if (sort && sort.column === column)
        next_sort = sort.direction === 'asc' ? { column, direction: 'desc' } : null;

    apply_package_sort(id, next_sort);
}

// Sorts by the choice of the dropdown of small screens, "column:direction" or empty for the list order
function select_package_sort(id, value) {
    const [column, direction] = value.split(':');
    apply_package_sort(id, value === '' ? null : { column, direction });
}

// Stores the sorting until the page is reloaded and puts the packages into that order. null is stored as well, it
// stands for the list order even when the setting Default Package Sorting names a column. The entries are moved instead of
// drawn again, so typed text, opened dependencies and the turning arrow stay as they are
function apply_package_sort(id, sort) {
    package_sorts[id] = sort;

    const item = find_instance_item(id);
    const list_el = item?.querySelector('.package-list');
    if (!list_el) return;

    // The fields can hold unsaved text, the sorting looks at what is typed right now
    const items = [...list_el.querySelectorAll('.package-entry[data-sort]')].map(entry_el => {
        const sort_values = JSON.parse(entry_el.dataset.sort);
        sort_values.version = entry_el.querySelector('.package-version-input').value.trim();
        sort_values.notes = entry_el.querySelector('.package-notes-input').value.trim();

        return { element: entry_el, index: Number(entry_el.dataset.index), sort_values };
    });

    const add_entry_el = list_el.querySelector('.package-add-entry');

    for (const sorted_item of sort_package_items(items, sort))
        list_el.insertBefore(sorted_item.element, add_entry_el);

    // Only the classes change, so the arrow of a column that switches between ascending and descending turns around
    item.querySelectorAll('.package-sort[data-column]').forEach(header_el => {
        const column = header_el.dataset.column;
        header_el.classList.toggle('active', !!sort && sort.column === column);
        header_el.querySelector('i').className = get_sort_icon_class(column, sort);
    });

    const select_el = item.querySelector('.package-sort-select');

    if (select_el)
        select_el.value = get_sort_value(sort);

    update_rearrange_button(id);
}