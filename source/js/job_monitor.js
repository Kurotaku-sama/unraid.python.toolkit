// Watches the background jobs: while one runs, its label and the newest log lines are shown and the buttons of its
// instance are disabled. When it finishes, the instance (or the list of Python versions) is loaded again.
// Jobs started elsewhere (the boot, a schedule, another tab) are noticed the same way, and so are instances that were
// changed, added or removed elsewhere (another tab, pip in a terminal), by the revisions every poll brings along

// Milliseconds between two polls while a job runs, and while nothing runs
const job_poll_fast_ms = 1500;
const job_poll_idle_ms = 6000;

// Key of the jobs that belong to no instance, the same as runtimes_job_key in helper_jobs.php
const runtimes_job_key = 'runtimes';

// The jobs that ran at the last poll, by key, so the end of a job can be noticed
let running_jobs = {};
let job_poll_timer = null;

// Counts the polls sent. A job marked as started after a poll was sent is not judged by that poll's answer,
// the server may not have marked the job yet when it answered
let job_poll_count = 0;

// Callbacks for the end of a job of one key, used e.g. to show the result of an update check started on this page
const job_finish_callbacks = {};

// Asks the server which jobs run, updates their display and schedules the next poll
async function poll_jobs() {
    clearTimeout(job_poll_timer);
    let any_running = false;
    const poll_number = ++job_poll_count;

    try {
        const data = await post_action('web_instance_actions', { action: 'get_jobs' });

        if (data.success) {
            any_running = Object.values(data.jobs).some(job => job.running);
            handle_job_overview(data.jobs, data.runtimes_message || '', poll_number);
            handle_instance_revisions(data.revisions || {});
            update_process_badges(data.process_counts || {});
        }
    } catch (error) {
        console.error(`[${plugin_name}] Error polling jobs:`, error);
    }

    // poll_jobs_soon() may have started a second poll while this one waited for its answer, the timer of the other one
    // is replaced, so there is never more than one chain of polls
    clearTimeout(job_poll_timer);
    job_poll_timer = setTimeout(poll_jobs, any_running ? job_poll_fast_ms : job_poll_idle_ms);
}

// Shows running jobs and reacts to the ones that finished since the last poll.
// A job marked as started after this poll was sent stays as it is, the answer is older than the start
function handle_job_overview(jobs, runtimes_message, poll_number) {
    const pending_jobs = {};

    for (const [key, job] of Object.entries(running_jobs))
        if ((job.pending_after_poll ?? 0) >= poll_number)
            pending_jobs[key] = job;

    for (const [key, job] of Object.entries(jobs)) {
        if (key in pending_jobs && !job.running)
            continue;

        const was_running = !!running_jobs[key];

        if (key === runtimes_job_key)
            show_runtime_job(job);
        else
            show_instance_job(key, job);

        if (was_running && !job.running)
            finish_job(key, runtimes_message);
    }

    // A job missing from the answer has finished as well: one of a removed instance,
    // or one that ended before the first poll, a Python download carries its message then
    for (const key of Object.keys(running_jobs))
        if (!(key in jobs) && !(key in pending_jobs))
            finish_job(key, key === runtimes_job_key ? runtimes_message : '');

    const still_running = Object.fromEntries(Object.entries(jobs).filter(([, job]) => job.running));
    running_jobs = { ...pending_jobs, ...still_running };
}

// Loads what changed elsewhere since the page last loaded it: the whole list when instances were added or removed, a
// single item when its revision went up. Instances with a running job are left out, they are loaded once it finished.
// Whatever the person is typing into right now is never drawn again under their hands, the next poll tries again.
// Unsaved drafts survive the reload and keep the revision they started from, saving them still reports a conflict
function handle_instance_revisions(revisions) {
    const list_el = document.getElementById('instance-list');
    if (!list_el || !instance_list_loaded) return;

    const known_ids = Object.keys(instances_by_id).sort().join(',');
    const current_ids = Object.keys(revisions).sort().join(',');

    if (known_ids !== current_ids) {
        if (!is_editing_inside(list_el)) {
            load_instance_list();
            load_runtime_list();
        }

        return;
    }

    for (const [id, revision] of Object.entries(revisions)) {
        const instance = instances_by_id[id];
        const item = find_instance_item(id);

        if (!instance || instance.revision === revision || running_jobs[id] || !item || is_editing_inside(item))
            continue;

        reload_instance_item(id);
    }
}

// Tells whether the focus is in a field inside an element, the editor of the scripts counts as such a field as well
function is_editing_inside(element) {
    const active = document.activeElement;
    return !!active && element.contains(active) && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName);
}

// Shows or hides the progress box of a Python download
function show_runtime_job(job) {
    const job_box = document.getElementById('runtime-job');
    if (!job_box) return;

    job_box.style.display = job.running ? '' : 'none';
    set_job_disabled(document.querySelectorAll('.runtime-sensitive'), job.running);

    if (job.running)
        replace_html(job_box, build_job_box_html(job));
}

// Shows or hides the progress box of an instance and disables its buttons while a job runs
function show_instance_job(id, job) {
    const item = find_instance_item(id);
    if (!item) return;

    item.classList.toggle('is-busy', job.running);
    set_job_disabled(item.querySelectorAll('.job-sensitive'), job.running);

    const job_box = item.querySelector('.instance-job');
    const header_spinner = item.querySelector('.header-spinner');

    if (header_spinner)
        header_spinner.style.display = job.running ? '' : 'none';

    if (!job_box) return;

    job_box.style.display = job.running ? '' : 'none';

    if (job.running)
        replace_html(job_box, build_job_box_html(job));
}

// Disables buttons while a job runs and enables them again afterwards. Only buttons the job disabled itself are
// enabled again, a button that is disabled for its own reason (e.g. Delete of a Python version in use) stays so
function set_job_disabled(elements, is_running) {
    elements.forEach(element => {
        if (is_running && !element.disabled) {
            element.disabled = true;
            element.dataset.job_disabled = 'true';
        } else if (!is_running && element.dataset.job_disabled === 'true') {
            element.disabled = false;
            delete element.dataset.job_disabled;
        }
    });
}

// Builds the progress box of a running job: its label with a spinner and the newest log lines
function build_job_box_html(job) {
    const lines = (job.log_tail || []).map(line => escape_html(line)).join('\n');

    return `
        <div class="job-label"><i class="fa fa-circle-o-notch fa-spin"></i> ${escape_html(job.label)}</div>
        <pre class="job-log-tail">${lines}</pre>`;
}

// Reloads what a finished job changed and runs its callback once the new state is rendered
async function finish_job(key, runtimes_message) {
    const callback = job_finish_callbacks[key];
    delete job_finish_callbacks[key];

    if (key === runtimes_job_key) {
        await load_runtime_list();

        if (runtimes_message)
            swal2.fire({ title: "Python Versions", text: runtimes_message, icon: "error" });
    } else
        await reload_instance_item(key);

    if (callback)
        callback();
}

// Registers a callback that runs once when the next job of a key has finished
function on_job_finished(key, callback) {
    job_finish_callbacks[key] = callback;
}

// Marks a job as started right after the request that started it, so its label and the disabled buttons show at
// once, and asks the server for its progress soon.
// A job that already ended before the first poll is still seen as finished, its result is shown
function mark_job_pending(key) {
    running_jobs[key] = { running: true, label: 'Starting...', log_tail: [], pending_after_poll: job_poll_count };

    if (key === runtimes_job_key)
        show_runtime_job(running_jobs[key]);
    else
        show_instance_job(key, running_jobs[key]);

    poll_jobs_soon();
}

// Polls once now, used right after a job was started so its label shows without waiting
function poll_jobs_soon() {
    clearTimeout(job_poll_timer);
    job_poll_timer = setTimeout(poll_jobs, 300);
}