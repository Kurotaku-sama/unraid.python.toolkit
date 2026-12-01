// Helpers of the Python Toolkit scripts: action errors, formatting and input filters.
// The helpers of every plugin are in js/defaults/helpers.js

// Shows the error of a failed action, a conflict with another tab gets the reload prompt instead
function show_action_error(data, title = "Error") {
    if (data.conflict) {
        show_conflict_dialog(data.error);
        return;
    }

    swal2.fire({ title: title, text: data.error || "Something went wrong.", icon: "error" });
}

// Formats a byte count into the smallest fitting unit
function format_file_size(bytes) {
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let size = Number(bytes) || 0;
    let unit_index = 0;

    while (size >= 1024 && unit_index < units.length - 1) {
        size /= 1024;
        unit_index++;
    }

    return unit_index === 0 ? `${Math.round(size)} ${units[unit_index]}` : `${size.toFixed(1)} ${units[unit_index]}`;
}

// Formats a unix timestamp into a readable local date and time
function format_timestamp(timestamp) {
    if (!timestamp)
        return 'Never';

    return new Date(timestamp * 1000).toLocaleString();
}

// Keeps a command name field to the characters a command may have: letters, numbers, dots, plus, underscores, hyphens
function filter_command_input(input_el) {
    strip_input_characters(input_el, /[^A-Za-z0-9._+\-]/g);
}

// Keeps a package name field to the characters a package name with extras may have
function filter_package_name_input(input_el) {
    strip_input_characters(input_el, /[^A-Za-z0-9._\-\[\],]/g);
}

// Keeps a version field to the characters a version may have
function filter_version_input(input_el) {
    strip_input_characters(input_el, /[^A-Za-z0-9.+!*_\-]/g);
}

// Empties a version field that says "newest" or "latest" once it is left, an empty field already means the newest
// version. The input event lets the field's own handler store the empty value in the draft
function clear_newest_version(input_el) {
    if (!['newest', 'latest'].includes(input_el.value.trim().toLowerCase())) return;

    input_el.value = '';
    input_el.dispatchEvent(new Event('input'));
}

// Builds the options of a dropdown from an object of value and label, the current value is selected
function build_options_html(options, current_value) {
    return Object.entries(options).map(([value, label]) =>
        `<option value="${escape_html(value)}" ${value === current_value ? 'selected' : ''}>${escape_html(label)}</option>`
    ).join('');
}