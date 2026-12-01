// The Help dialog and the help window: the tree of topics, the search and the jumps between topics.
// Every plugin ships this exact file.
// The topics themselves (help_blocks) and the note above the search (help_intro) are in js/help_content.js.
// Opening and closing a topic uses the collapsible elements of js/defaults/collapsible.js.

// Finds a block anywhere in the tree by its id, null when there is none
function find_help_block(id, blocks = help_blocks) {
    for (const block of blocks) {
        if (block.id === id)
            return block;

        const child = find_help_block(id, block.children || []);
        if (child)
            return child;
    }

    return null;
}

// Builds and shows the Help dialog, every block starts collapsed and expands on click
// open_id opens the block of that id right away and scrolls to it, used by the help icons next to the settings.
// A help window that is open already shows that topic instead, the dialog then stays closed.
async function open_help(open_id = null) {
    // window.open() without an address only hands back the open window, the click of the page may bring it to the front
    if (open_id && await show_topic_in_help_window(open_id)) {
        window.open('', `${plugin}_help`)?.focus();
        return;
    }

    // The button to the help window goes into the title, the content area fades out at its edges and would hide it
    const window_button_html = `<span class="help-window-button" title="Opens the help in a window of its own, which can stay open next to the page" onclick="open_help_window()"><i class="fa fa-external-link"></i> Open in Window</span>`;

    // The help holds long texts and lists, it gets more room than the other dialogs
    swal2.fire({
        title: `Help / Manual${window_button_html}`,
        width: 760,
        html: build_help_view_html(),
        confirmButtonText: "Close",
        // Opened without a topic the search field gets the focus, so typing searches right away
        focusConfirm: open_id !== null,
        didOpen: () => {
            if (open_id)
                open_help_block(open_id);
            else
                swal2.getHtmlContainer().querySelector('.help-search')?.focus();
        }
    });
}

// Asks an open help window to show a topic, resolves with whether one answered.
// Page and window talk through a BroadcastChannel, which also finds a window opened before the page was reloaded.
// Without an answer within a moment no window is open.
function show_topic_in_help_window(topic) {
    return new Promise(resolve => {
        if (typeof BroadcastChannel === 'undefined') {
            resolve(false);
            return;
        }

        const channel = new BroadcastChannel(`${plugin}_help`);

        const timer = setTimeout(() => {
            channel.close();
            resolve(false);
        }, 200);

        channel.onmessage = event => {
            if (event.data.type !== 'shown')
                return;

            clearTimeout(timer);
            channel.close();
            resolve(true);
        };

        channel.postMessage({ type: 'show', topic: topic });
    });
}

// Builds the help as one part: the note, the search and the tree of topics.
// The dialog and the help window show the same.
function build_help_view_html() {
    const blocks_html = help_blocks.map(block => build_help_block_html(block, 1)).join('');

    // Keys typed into the search stay in the field, the dialog would otherwise take Enter as a click on Close.
    // Only Escape still reaches the dialog and closes it.
    return `
            <div class="help-view">
                <p class="help-intro"><i class="fa fa-info-circle"></i> ${help_intro}</p>
                <div class="search-wrapper help-search-wrapper">
                    <b class="icon-u-search system search-icon"></b>
                    <input type="text" class="help-search" placeholder="Search the help..." oninput="filter_help(this.value)" onkeydown="if (event.key !== 'Escape') event.stopPropagation();">
                </div>
                <div class="help-no-result" style="display: none;">Nothing found.</div>
                <div class="help-tree" onclick="follow_help_link(event)">${blocks_html}</div>
            </div>
        `;
}

// Opens the help in a small window without tabs and toolbars and closes the dialog.
// The topic opened last goes along in the address, the window opens at the same place.
// A window that is already open is reused, it jumps to the topic and comes to the front.
function open_help_window() {
    const open_blocks = document.querySelectorAll('.help-view .help-block.expanded');
    const last_block = open_blocks[open_blocks.length - 1];
    const topic = last_block ? `#${encodeURIComponent(last_block.dataset.helpId)}` : '';

    // A window that is open already only gets the new address, focus() brings it to the front as well
    const window_url = `/plugins/${plugin}/php/web_help_window.php${topic}`;
    window.open(window_url, `${plugin}_help`, 'popup,width=800,height=800')?.focus();
    swal2.close();
}

// Fills the help window (php/web_help_window.php) and opens the topic its address names.
// A later jump from the page only changes that part of the address, the window then shows the new topic.
// The help icons of the page reach the window through a BroadcastChannel, see show_topic_in_help_window().
function show_help_window(container) {
    replace_html(container, build_help_view_html());

    const show_topic_of_address = () => {
        const topic = decodeURIComponent(location.hash.slice(1));

        if (topic !== '')
            show_help_topic(topic);
    };

    show_topic_of_address();

    // Opened without a topic the search field gets the focus, so typing searches right away
    if (location.hash.length <= 1)
        container.querySelector('.help-search')?.focus();
    window.addEventListener('hashchange', show_topic_of_address);

    // A help icon on the page sends its topic here instead of opening the dialog, the answer tells it so
    if (typeof BroadcastChannel === 'undefined')
        return;

    const channel = new BroadcastChannel(`${plugin}_help`);

    channel.onmessage = event => {
        if (event.data.type !== 'show')
            return;

        show_help_topic(event.data.topic);
        window.focus();
        channel.postMessage({ type: 'shown' });
    };
}

// Builds the html of one block and, inside its content, the blocks below it
function build_help_block_html(block, depth) {
    const children_html = (block.children || []).map(child => build_help_block_html(child, depth + 1)).join('');

    // The search looks at the block's own title and content as plain lower case text without html
    const entities = { '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#39;': "'" };
    const content_text = (block.content || '')
        .replace(/<[^>]*>/g, ' ')
        .replace(/&(amp|lt|gt|quot|#39);/g, entity => entities[entity]);
    const search_text = `${block.title} ${content_text}`.replace(/\s+/g, ' ').trim().toLowerCase();

    return `
            <div class="collapsible help-block help-depth-${depth}" data-help-id="${escape_html(block.id)}" data-search="${escape_html(search_text)}">
                <div class="collapsible-header help-block-header" onclick="toggle_collapsible(this)">
                    <i class="fa fa-chevron-right collapsible-arrow"></i>
                    <span>${block.title}</span>
                    <span class="help-show-all" title="Show in context: ends the search and shows every topic again, this one stays open" onclick="event.stopPropagation(); show_help_topic('${escape_js_string(block.id)}')"><i class="fa fa-map-marker"></i></span>
                </div>
                <div class="collapsible-body">
                    <div class="collapsible-content">
                        <div class="help-block-content">${block.content || ''}${children_html}</div>
                    </div>
                </div>
            </div>`;
}

// Live search of the Help dialog, only the topics containing the typed text stay, opened to the result
function filter_help(query) {
    const term = query.trim().toLowerCase();
    let has_result = false;

    document.querySelectorAll('.help-view .help-tree > .help-block').forEach(block => {
        if (apply_help_search(block, term))
            has_result = true;
    });

    const no_result_el = document.querySelector('.help-view .help-no-result');
    if (no_result_el)
        no_result_el.style.display = has_result ? 'none' : '';

    // The marker in the header of a found topic is only offered while a search runs
    document.querySelector('.help-view .help-tree')?.classList.toggle('help-searching', term !== '');
}

// Applies the search to one block and everything below it: a block stays visible when its own text or one of its
// descendants matches, visible blocks are opened, everything else is hidden. An empty search shows every block closed
// Returns whether the block stays visible
function apply_help_search(block, term) {
    const content_selector = ':scope > .collapsible-body > .collapsible-content > .help-block-content';
    const content_element = block.querySelector(content_selector);
    let has_matching_child = false;

    // Every child is filtered, the result of one must never stop the others from being handled
    content_element.querySelectorAll(':scope > .help-block').forEach(child => {
        if (apply_help_search(child, term))
            has_matching_child = true;
    });

    if (term === '') {
        block.style.display = '';
        set_collapsible_open(block, false, false);
        return true;
    }

    const is_visible = has_matching_child || block.dataset.search.includes(term);

    block.style.display = is_visible ? '' : 'none';
    set_collapsible_open(block, is_visible, false);

    return is_visible;
}

// Opens a block and every block above it, then scrolls it into view once the dialog has settled
function open_help_block(id) {
    const block = document.querySelector(`.help-view .help-block[data-help-id="${CSS.escape(id)}"]`);
    if (!block) return;

    for (let current = block; current; current = current.parentElement.closest('.help-block'))
        set_collapsible_open(current, true, false);

    setTimeout(() => block.scrollIntoView({ behavior: 'smooth', block: 'start' }), 150);
}

// Jumps to the topic a clicked reference inside a block points to, one handler on the tree serves every reference
function follow_help_link(event) {
    const link = event.target.closest('.help-link');
    if (!link) return;

    show_help_topic(link.dataset.helpLink);
}

// Shows a topic among all others: a running search is cleared first, it could have hidden the topic.
// Used by the references inside a topic and by the marker in the header of a found topic.
function show_help_topic(id) {
    const search_input = document.querySelector('.help-view .help-search');

    if (search_input && search_input.value !== '') {
        search_input.value = '';
        filter_help('');
    }

    open_help_block(id);
}