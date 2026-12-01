// The topics of the Help dialog. The dialog itself is js/defaults/swal_help.js, the same file in every plugin.

// Note above the search field, the first thing every reader sees, also after jumping to a topic through a help icon
const help_intro = 'This plugin has many features, most people only need a small part of them. Start with Quick Start, try things out and look things up here when needed. The <i class="fa fa-question-circle"></i> next to a setting jumps straight to its topic.';

// Every info block shown inside the Help dialog as a tree of at most three levels, related topics sit below a
// common parent. A block has a title, an optional content, optional children and an id. The id is what the help icons
// next to the settings open (see build_help_icon_html()), so a title can change without breaking them. A reference to
// another topic inside a content is written as <a class="help-link" data-help-link="ID">Title</a>, a click jumps there
const help_blocks = [
    {
        id: 'quick_start',
        title: "Quick Start",
        content: `
            <p>Python and pip on your Unraid server that survive every reboot. An instance is one Python with its own packages, commands and scripts. Open the topics below for a step by step guide and tips.</p>
        `,
        children: [
            {
                id: 'quick_first_instance',
                title: "Your First Instance, Step by Step",
                content: `
                    <ol>
                        <li>Click <strong>Add Instance</strong>, keep the suggested values and click <strong>Create</strong>. A Python version that is not on the boot drive yet is downloaded automatically.</li>
                        <li>Click the name of the instance to open it and type a package, e.g. <strong>requests</strong>, into the last line of its package list.</li>
                        <li>Click <strong>Save &amp; Apply</strong> and confirm.</li>
                        <li>Type <strong>python3 --version</strong> in a terminal, it shows the Python of the instance. Done.</li>
                    </ol>
                    <p>The first instance is the default one and gets <strong>python3</strong>, <strong>pip</strong> and the other general names, as long as no other Python plugin holds them.</p>
                    <p>Used to pip? <strong>pip install requests</strong> in a terminal does the same as steps 2 and 3, see <a class="help-link" data-help-link="pip_terminal">pip in a Terminal</a>.</p>
                `
            },
            {
                id: 'quick_tips',
                title: "Tips",
                content: `
                    <ul>
                        <li>The <i class="fa fa-question-circle"></i> next to a setting explains it, a click opens the matching part of this help. The one at the right of a title opens the help about that whole section.</li>
                        <li>While you search, the <i class="fa fa-map-marker"></i> at the right of a found topic shows it in context: it ends the search and shows every topic again, this one stays open.</li>
                        <li>Already using another Python plugin? See <a class="help-link" data-help-link="migration">Moving from Another Python Plugin</a>.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'instances',
        title: "Instances",
        content: `
            <p>An instance is one Python with its own packages, commands and scripts. You can have as many as you like, even several of the same Python version, e.g. when two scripts need packages that do not get along.</p>
            <ul>
                <li>Click an instance to open it, inside are the tabs <strong>Packages</strong>, <strong>Settings</strong> and <strong>Scripts</strong>.</li>
                <li>A <i class="fa fa-star"></i> marks the default instance, see <a class="help-link" data-help-link="default_instance">Default Instance</a>.</li>
                <li>Installing packages, updates and the other slow work runs in the background on the server. The instance shows how far it is, and closing the page does not stop it.</li>
            </ul>
        `,
        children: [
            {
                id: 'add_instance',
                title: "Adding an Instance",
                content: `
                    <p><strong>Add Instance</strong> above the list opens the fields of a new instance.</p>
                    <ul>
                        <li><strong>Name</strong>: only shown in the plugin, e.g. <strong>Media scripts</strong>. The name of the chosen Python version is suggested, e.g. <strong>Python 3.15</strong>.</li>
                        <li><strong>Python Version</strong>: <strong>On the boot drive</strong> works without internet, <strong>Download</strong> fetches the version first (about 35 MB). The newest stable version is preselected.</li>
                        <li><strong>Show older builds</strong> and <strong>Show pre-releases</strong> below it add more versions, see <a class="help-link" data-help-link="python_older">Older Builds and Pre-Releases</a>.</li>
                        <li><strong>Python Command</strong> and <strong>pip Command</strong>: filled in for the chosen version, e.g. <strong>python3.14</strong> and <strong>pip3.14</strong>. You can choose other names, see <a class="help-link" data-help-link="commands">Commands</a>.</li>
                        <li><strong>Default Instance</strong>: <strong>Yes</strong> gives it python3, pip3 and the other general commands, see <a class="help-link" data-help-link="default_instance">Default Instance</a>.</li>
                        <li><strong>Migrate From</strong> (once an instance exists): copies an existing instance into the new one, with the Python version chosen here, e.g. to move to a newer Python. <strong>Import</strong> chooses what is copied: its <strong>Packages</strong>, its <strong>Settings</strong> (updates, schedule, package and general commands) and its <strong>Scripts</strong>. The existing instance stays as it is. The copied scripts run as soon as the new instance is set up, a program both instances start then runs twice.</li>
                    </ul>
                    <p><strong>Create</strong> sets the instance up. Its packages are added afterwards in its <strong>Packages</strong> tab.</p>
                `
            },
            {
                id: 'instance_status_colors',
                title: "Status Colors",
                content: `
                    <ul>
                        <li><strong class="state-ready">Green</strong>: ready, Python and every package work.</li>
                        <li><strong class="state-working">Cyan</strong>: a task is running right now, e.g. the setup of the instance, an update or a package installation.</li>
                        <li><strong class="state-warning">Yellow</strong>: Python works, but something needs a look, e.g. a package failed.</li>
                        <li><strong class="state-disabled">Grey</strong>: disabled, see <a class="help-link" data-help-link="enabled">Enabling and Disabling</a>.</li>
                        <li><strong class="state-error">Red</strong>: Python is not running, e.g. its archive is missing on the boot drive. The instance then shows a <strong>Restore</strong> button, which sets Python up again and downloads a missing archive first (needs internet).</li>
                        <li>A <span class="state-ready">green <i class="fa fa-arrow-circle-up"></i></span> behind the name: updates were found, see <a class="help-link" data-help-link="updates">Updates</a>.</li>
                    </ul>
                    <p>Packages that only wait for a build keep the instance <span class="state-ready">green</span>, see <a class="help-link" data-help-link="package_problems">When a Package Fails</a>.</p>
                `
            },
            {
                id: 'instance_settings',
                title: "Settings of an Instance",
                content: `
                    <ul>
                        <li><strong>Enabled</strong>: see <a class="help-link" data-help-link="enabled">Enabling and Disabling</a>.</li>
                        <li><strong>Name</strong>: only shown in the plugin, e.g. <strong>Media scripts</strong>.</li>
                        <li><strong>Python Command</strong>: starts the Python of this instance, e.g. <strong>python-media</strong>. See <a class="help-link" data-help-link="commands">Commands</a>.</li>
                        <li><strong>pip Command</strong>: starts pip of this instance, e.g. <strong>pip-media</strong>.</li>
                        <li><strong>Default Instance</strong>: this instance also gets the general commands. See <a class="help-link" data-help-link="default_instance">Default Instance</a>.</li>
                        <li><strong>General Commands</strong>: only shown for the default instance, switches <strong>python3</strong>, <strong>python</strong>, <strong>py</strong>, <strong>pip3</strong> and <strong>pip</strong> on and off one by one.</li>
                        <li><strong>Package Commands</strong>: commands that packages bring along work in every terminal. See <a class="help-link" data-help-link="package_commands">Package Commands</a>.</li>
                        <li><strong>Automatic Python Updates</strong>: what the schedule does with a newer build of this Python version.</li>
                        <li><strong>Automatic Package Updates</strong>: what the schedule does with package updates.</li>
                        <li><strong>Update Schedule</strong>: when the schedule runs. See <a class="help-link" data-help-link="scheduled_updates">Scheduled Updates</a>.</li>
                        <li><strong>Remove Instance</strong>: runs its 6_instance_stopping.sh, then deletes its commands, packages, cache and scripts. The Python version stays. This cannot be undone.</li>
                    </ul>
                `
            },
            {
                id: 'enabled',
                title: "Enabling and Disabling",
                content: `
                    <p><strong>Enabled</strong> in the Settings tab switches an instance on and off. <strong>Save Settings</strong> applies it right away, no reboot needed.</p>
                    <ul>
                        <li><strong>Disabling</strong>: its 6_instance_stopping.sh runs, its commands go and its Python leaves RAM.</li>
                        <li><strong>Enabling</strong>: Python comes back, the packages come from the cache and its 1_instance_started.sh runs (and 2_array_started.sh while the array runs).</li>
                        <li>Settings, packages, cache and scripts always stay on the boot drive.</li>
                        <li>A disabled instance is skipped at boot and needs no RAM.</li>
                        <li>Its package list can still be changed and updated.</li>
                        <li>Scheduled updates skip it, unless <strong>Update Inactive Instances</strong> is on in the Settings.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'commands',
        title: "Commands",
        content: `
            <p>Every instance gets its own commands, e.g. <strong>python3.14</strong> and <strong>pip3.14</strong>, or names you choose like <strong>python-media</strong>. They work in every terminal, in User Scripts and in cron jobs.</p>
            <ul>
                <li>Start a script with <strong>python-media myscript.py</strong>.</li>
                <li>Or let the script pick its instance with its first line (the shebang), e.g. <strong>#!/usr/bin/env python-media</strong>.</li>
                <li>Allowed are letters, numbers, dots, <strong>+</strong>, <strong>_</strong> and <strong>-</strong>.</li>
                <li>A name that already exists on the server is not accepted.</li>
                <li>Commands of Unraid and other plugins are never touched.</li>
            </ul>
        `,
        children: [
            {
                id: 'default_instance',
                title: "Default Instance",
                content: `
                    <p>The default instance also gets the general commands <strong>python3</strong>, <strong>python</strong>, <strong>py</strong>, <strong>pip3</strong> and <strong>pip</strong>. Each can be switched off.</p>
                    <ul>
                        <li>Scripts with <strong>#!/usr/bin/env python3</strong> use the default instance.</li>
                        <li><strong>Make Default</strong> on another instance switches the Python version right away, no reboot needed.</li>
                        <li>The first instance automatically becomes the default.</li>
                        <li>Without a default instance, or while it is disabled, the general commands do not exist.</li>
                        <li>A name another plugin already uses stays with that plugin, the default instance does not get it. See <a class="help-link" data-help-link="conflicts">Python From Other Plugins</a>.</li>
                    </ul>
                `
            },
            {
                id: 'package_commands',
                title: "Package Commands",
                content: `
                    <p>Some packages bring their own commands, e.g. <strong>yt-dlp</strong> or <strong>pyinstaller</strong>. With <strong>Package Commands: Yes</strong> (the default) they work in every terminal.</p>
                    <ul>
                        <li>With <strong>No</strong> the packages still work, only their commands are not created.</li>
                        <li>A name Unraid or another plugin already uses is not created.</li>
                        <li>When the package is removed, or the instance is disabled or removed, its commands are removed as well.</li>
                        <li>The Settings tab lists the package commands of the instance: <strong>green</strong> ones run this instance, <strong>yellow</strong> ones are taken by another instance, <strong>grey</strong> ones are not created or taken by Unraid or another plugin. Hovering a name tells which.</li>
                    </ul>
                    <p>Two instances with the same package, e.g. both have <strong>yt-dlp</strong>: only one of them gets the command <strong>yt-dlp</strong>, the default instance first, else the one added first. To run the yt-dlp of the other instance:</p>
                    <ul>
                        <li>In the scripts of that instance, <strong>yt-dlp</strong> already is its own.</li>
                        <li>Anywhere else, use its full path: <strong>/opt/${plugin}/&lt;ID&gt;/bin/yt-dlp</strong>. The ID is shown at the bottom of the Settings tab of the instance.</li>
                        <li>Or start the package with the Python of that instance: <strong>python-media -m yt_dlp</strong>.</li>
                    </ul>
                    <p>The command follows right away: when the default instance gets the package or switches Package Commands on, or when the instance that has the command is disabled or removed, the other one takes it over.</p>
                `
            }
        ]
    },
    {
        id: 'packages',
        title: "Packages",
        content: `
            <p>The <strong>Packages</strong> tab of an instance is its list of pip packages. Every script that uses the instance can import them. Dependencies are handled for you, only list the packages you actually use.</p>
        `,
        children: [
            {
                id: 'package_editing',
                title: "Adding and Changing Packages",
                content: `
                    <ul>
                        <li><strong>Add</strong>: type the name into the last line and press Enter, e.g. <strong>requests</strong> or <strong>requests[socks]</strong>.</li>
                        <li><strong>Fixed Version</strong>: empty means the newest version. A version here (e.g. <strong>2.32.3</strong>, <strong>1.0rc1</strong> or <strong>2.*</strong> for the newest 2.x) is never changed by updates. Only versions pip understands are accepted.</li>
                        <li><strong>Notes</strong>: a note, e.g. what the package is for.</li>
                        <li><strong>Name</strong>: fixed once saved. To switch packages, remove one and add the other.</li>
                        <li><strong>Save &amp; Apply</strong>: lists what will change, then installs and removes after you confirm.</li>
                    </ul>
                    <ul>
                        <li><strong>pip</strong> and <strong>setuptools</strong> are managed for you, see <a class="help-link" data-help-link="base_packages">pip and setuptools</a>.</li>
                        <li>Virtual environments (<strong>python3 -m venv</strong>) work as usual and are not affected.</li>
                    </ul>
                `
            },
            {
                id: 'base_packages',
                title: "pip and setuptools",
                content: `
                    <p>Every instance needs <strong>pip</strong> and <strong>setuptools</strong>. They are installed, cached and updated with your packages without being on the list. The line <strong>Managed automatically</strong> below the list shows their versions.</p>
                    <ul>
                        <li>To use another version, put the package on the list with a <strong>Fixed Version</strong>, e.g. <strong>pip</strong> with <strong>24.0</strong>, then <strong>Save &amp; Apply</strong>.</li>
                        <li>A fixed version is never changed by updates.</li>
                        <li>A fixed pip version must be 22.2 or newer.</li>
                        <li>On the list without a version they stay up to date, as before.</li>
                        <li>Taken off the list again, they are managed automatically again and never removed. The installed version stays until the next <strong>Update Packages</strong> or scheduled package update brings the newest one.</li>
                    </ul>
                `
            },
            {
                id: 'package_markers',
                title: "Markers in the List",
                content: `
                    <ul>
                        <li><span class="package-not-installed">not installed</span> in the <strong>Installed</strong> column: the package is on the list but not installed, e.g. it failed or the list is not saved yet. A failure shows its reason below the package.</li>
                        <li><span class="package-update">&rarr; 2.32.4</span> behind the installed version: <strong>Check for Updates</strong> found this newer version.</li>
                        <li><span class="package-update"><i class="fa fa-arrow-circle-up"></i></span> behind the dependency count: a newer version of one of its dependencies was found. Opened, that dependency is green and shows the step, e.g. <strong>3.5.2 &rarr; 3.5.3</strong>.</li>
                        <li><span class="package-warning-icon"><i class="fa fa-exclamation-triangle"></i></span> behind the version: the local cache holds no file of this package, it would be missing after a reboot without internet.</li>
                    </ul>
                `
            },
            {
                id: 'package_view',
                title: "Sorting, Search and Order",
                content: `
                    <ul>
                        <li><strong>Sorting</strong>: click a column title. First click ascending, second descending, third back to the list order.</li>
                        <li>Every list starts with the setting <strong>Default Package Sorting</strong>.</li>
                        <li><strong>Rearrange</strong>: drag the packages into any order, <strong>Save Order</strong> stores it.</li>
                        <li><strong>Search</strong>: finds packages by name. Whether it also looks at the notes and the dependencies is set in the <strong>Settings</strong>.</li>
                        <li><strong>Installed On</strong> and <strong>Updated On</strong>: hover the date for the time.</li>
                        <li>Long lists scroll inside (setting <strong>Limit Package List Height</strong>).</li>
                    </ul>
                `
            },
            {
                id: 'package_dependencies',
                title: "Dependencies",
                content: `
                    <ul>
                        <li>Packages your packages need are installed and cached with them, they are not on the list.</li>
                        <li>The number in the <strong>Deps</strong> column shows what a package pulls in.</li>
                        <li>The line below the list shows every dependency, hover one to see who needs it.</li>
                        <li>A dependency can be put on the list itself, e.g. to give it a fixed version.</li>
                        <li>A dependency no package needs anymore is removed with the next Save &amp; Apply.</li>
                    </ul>
                `
            },
            {
                id: 'offline',
                title: "Local Cache and Offline Use",
                content: `
                    <p>Every package of the list is stored as a file (wheel) on the boot drive. At boot the packages are installed from there, so no internet is needed.</p>
                    <ul>
                        <li>Only what is missing or newer is downloaded.</li>
                        <li>Old versions and removed packages are cleaned up by themselves.</li>
                        <li>A new cache only replaces the old one once it is complete, a lost connection never empties it.</li>
                        <li>Anything still missing is downloaded at boot when the server has internet then, otherwise with the next package run or scheduled package update.</li>
                    </ul>
                `
            },
            {
                id: 'pip_terminal',
                title: "pip in a Terminal",
                content: `
                    <p><strong>pip</strong> of an instance is a wrapper around the real pip. It puts what you install on the package list, so it is back after every reboot.</p>
                    <ul>
                        <li><strong>pip</strong>, <strong>pip3</strong>, <strong>pip3.15</strong> ...: go through the wrapper, the package goes on the package list.</li>
                        <li><strong>python3 -m pip</strong>: the real pip, the package does not go on the package list and is gone from the instance after a reboot.</li>
                        <li>Only exact versions (<strong>==</strong>) go on the list, other rules like <strong>&gt;=2.30</strong> keep the newest version.</li>
                        <li>While a task of the instance runs, pip waits until it is finished.</li>
                    </ul>
                `,
                children: [
                    {
                        id: 'pip_examples',
                        title: "pip Examples",
                        content: `
                            <ul>
                                <li><strong>pip install requests</strong>: adds it to the list and installs only it and its dependencies, the other packages of the list stay as they are.</li>
                                <li><strong>pip install requests==2.32.3</strong>: stores the fixed version.</li>
                                <li><strong>pip install -U requests</strong>: updates only requests and what it needs newer.</li>
                                <li><strong>pip install -r requirements.txt</strong>: takes every package of the file.</li>
                                <li><strong>pip uninstall requests</strong>: takes it off the list and out of the cache, <strong>-y</strong> skips the question.</li>
                                <li><strong>pip list</strong>, <strong>pip show requests</strong>: show what is installed, the list stays as it is.</li>
                                <li><strong>PYTHON_TOOLKIT_PLAIN_PIP=1 pip install ...</strong>: the real pip for this one call.</li>
                            </ul>
                            <p>A package that cannot be installed is not added, pip shows why.</p>
                            <p>Not on the package list: pip in a virtual environment (it keeps its packages in its own folder) or in the instance scripts, and installs from a URL, a local folder or with <strong>-e</strong>, <strong>--user</strong> or <strong>--target</strong>.</p>
                        `
                    }
                ]
            },
            {
                id: 'package_problems',
                title: "When a Package Fails",
                content: `
                    <p>A failed package shows the reason below its name, all other packages are installed anyway. <strong class="state-warning">Yellow</strong> waits and is tried again by itself, <strong class="state-error">red</strong> needs your attention.</p>
                    <ul>
                        <li><strong>No build for Python 3.x yet</strong> (<span class="state-warning">yellow</span>): the package has no ready-made file for this Python version yet, and Unraid cannot compile it.</li>
                        <li><strong>Not found</strong> (<span class="state-warning">yellow</span>): check the spelling, or the version does not exist for this Python.</li>
                        <li><strong>Dependency ...</strong>: the package is fine, but a package it needs failed.</li>
                        <li><strong>Conflicts</strong> (<span class="state-error">red</span>): two packages need different versions of the same dependency. Put them into separate instances.</li>
                    </ul>
                    <p>Waiting packages:</p>
                    <ul>
                        <li>They are no error and stay on the list.</li>
                        <li>They are tried again at every boot, with <strong>Update Packages</strong> and with every scheduled run of package updates.</li>
                        <li>Once a build exists they are installed by themselves and you get a notification.</li>
                        <li>Need it right now? Use an older Python version for this instance.</li>
                    </ul>
                `
            },
            {
                id: 'export',
                title: "Import and Export",
                content: `
                    <ul>
                        <li><strong>Export requirements.txt</strong>: downloads the saved list, notes included as comments.</li>
                        <li>The file also works with pip anywhere else: <strong>pip install -r requirements.txt</strong>.</li>
                        <li><strong>Import requirements.txt</strong>: adds the packages of a file to the list, e.g. from another instance.</li>
                        <li>Lines the list cannot keep (options, URLs, ranges like &gt;=) are skipped and named.</li>
                        <li>Nothing is installed before <strong>Save &amp; Apply</strong>.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'updates',
        title: "Updates",
        content: `
            <p>Python and the packages can be updated with a click or on a schedule. <strong>Check for Updates</strong> only shows what is new, nothing is installed before you click <strong>Install Updates</strong>. A new instance also updates itself once a month (<strong>Install and notify</strong>), this can be changed on its Settings tab.</p>
        `,
        children: [
            {
                id: 'update_buttons',
                title: "Check and Update with a Click",
                content: `
                    <ul>
                        <li><strong>Check for Updates</strong>: shows newer versions of Python and the packages. <strong>Install Updates</strong> installs them.</li>
                        <li><strong>Update Packages</strong>: updates every package without a fixed version, after a confirmation.</li>
                        <li><strong>Update Packages</strong> also tries the packages that are still missing again.</li>
                        <li>A package that failed is no update, the package list shows its reason.</li>
                    </ul>
                `
            },
            {
                id: 'python_updates',
                title: "Python Updates",
                content: `
                    <ul>
                        <li>Within its version an instance updates itself, e.g. from <strong>3.14.2</strong> to <strong>3.14.5</strong>.</li>
                        <li>The packages are installed again from the cache, they stay compatible.</li>
                        <li>6_instance_stopping.sh runs before, 1_instance_started.sh (and 2_array_started.sh while the array runs) afterwards.</li>
                        <li><strong>Update</strong> on the <strong>Python Versions</strong> tab does the same.</li>
                    </ul>
                    <p>A newer version, e.g. 3.15 for 3.14, is a new instance next to the old one:</p>
                    <ol>
                        <li>Click <strong>Add Instance</strong>, choose the newer version and the old instance under <strong>Migrate From</strong>. Its packages, settings and scripts are copied, the old instance stays as it is.</li>
                        <li><strong>Default Instance: Yes</strong> moves python3, pip3 and the other general commands to the new instance.</li>
                        <li>Disable or remove the old instance once you no longer need it.</li>
                    </ol>
                `
            },
            {
                id: 'scheduled_updates',
                title: "Scheduled Updates",
                content: `
                    <p>Each instance has its own schedule in its <strong>Settings</strong> tab.</p>
                    <ul>
                        <li><strong>Automatic Python Updates</strong> and <strong>Automatic Package Updates</strong>, each on its own:
                            <ul>
                                <li><strong>Disabled</strong>: nothing happens.</li>
                                <li><strong>Notify only</strong>: an Unraid notification says what was found.</li>
                                <li><strong>Install and notify</strong>: installs and sends the result.</li>
                                <li><strong>Install silently</strong>: installs and only sends a notification when something fails.</li>
                            </ul>
                        </li>
                        <li><strong>Update Schedule</strong>: <strong>Hourly</strong>, <strong>Daily</strong>, <strong>Weekly</strong> (Sunday), <strong>Monthly</strong> (the 1st) or <strong>Custom</strong>.</li>
                        <li>Daily, Weekly and Monthly run at night around 5 o'clock.</li>
                        <li>Custom takes a cron time, e.g. <strong>0 4 * * *</strong> for every day at 4:00.</li>
                        <li>A cron time has five fields: minute, hour, day of month, month and day of week. Each is <strong>*</strong>, a number, a range like <strong>1-5</strong>, a list like <strong>1,15</strong> or a step like <strong>*/15</strong>.</li>
                        <li>Only numbers work, names like <strong>MON</strong> or shortcuts like <strong>@daily</strong> do not. Sunday is <strong>0</strong> or <strong>7</strong>.</li>
                        <li>With package updates on, every run also tries the missing packages again.</li>
                        <li>Disabled instances are skipped, unless <strong>Update Inactive Instances</strong> is enabled in the Settings.</li>
                    </ul>
                    <p>Own schedules instead? Set both update settings to <strong>Disabled</strong> and see <a class="help-link" data-help-link="updates_command_line">Updates From the Command Line (Advanced)</a>.</p>
                `
            },
            {
                id: 'updates_command_line',
                title: "Updates From the Command Line (Advanced)",
                content: `
                    <p>Paste one of these lines into a terminal, or into a script of the <strong>User Scripts</strong> plugin with its own schedule. The update settings of the instances do not matter here.</p>
                    <p><strong>Update every instance</strong>, Python and packages:</p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php --all</pre>
                    <p><strong>Only some instances</strong>, by name (quotes for spaces) or by the ID from the Settings tab:</p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php "Python 3.15" "Media scripts"</pre>
                    <p>This updates the two instances named <strong>Python 3.15</strong> and <strong>Media scripts</strong>.</p>
                    <p><strong>Only look for updates</strong>, nothing is installed:</p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php --all --check</pre>
                    <p><strong>Only Python</strong> or <strong>only the packages</strong>:</p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php --all --python</pre>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php --all --packages</pre>
                    <p><strong>Only single packages of one instance</strong>, here of the instance named <strong>Python 3.15</strong>:</p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php "Python 3.15" --package requests --package yt-dlp</pre>
                    <p>Options for the end of the line:</p>
                    <ul>
                        <li><strong>--notify</strong>: send the result as an Unraid notification.</li>
                        <li><strong>--force</strong>: include disabled instances.</li>
                    </ul>
                    <ul>
                        <li>Without <strong>--all</strong> or a name nothing happens, only the help is shown.</li>
                        <li>The exit code is 1 when something failed.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'scripts',
        title: "Instance Scripts",
        content: `
            <p>Every instance has six shell scripts in its <strong>Scripts</strong> tab. Use them to start a Python program in the background and to end it again. Each one runs on its own at a fixed moment.</p>
            <p>Packages belong on the package list, not into a script.</p>
        `,
        children: [
            {
                id: 'scripts_which',
                title: "Which Script Do I Need?",
                content: `
                    <ul>
                        <li>Your program needs <strong>/mnt/user</strong>: start it in <strong>2_array_started.sh</strong>, end it in <strong>3_array_stopping.sh</strong>.</li>
                        <li>It does not: start it in <strong>1_instance_started.sh</strong>, end it in <strong>6_instance_stopping.sh</strong>.</li>
                        <li>Should a program from 2 also end when you only turn the instance off? Add the same end line to <strong>6_instance_stopping.sh</strong>.</li>
                    </ul>
                    <p>Example for a bot on a share, in <strong>2_array_started.sh</strong>:</p>
                    <pre>nohup python3 /mnt/user/scripts/bot.py &amp;</pre>
                    <p>And in <strong>3_array_stopping.sh</strong>:</p>
                    <pre>pkill -f /mnt/user/scripts/bot.py</pre>
                `
            },
            {
                id: 'scripts_overview',
                title: "When Each Script Runs",
                content: `
                    <p>1 and 2 run when things start, 3 to 5 when the array stops, 6 when the instance stops.</p>
                    <div style="overflow-x: auto;">
                        <table style="border-collapse: collapse;">
                            <tr><th style="padding: 4px 10px 4px 0; text-align: left;">Script</th><th style="padding: 4px 10px 4px 0; text-align: left;">Runs when</th><th style="padding: 4px 10px 4px 0; text-align: left;">Use it for</th></tr>
                            <tr><td style="padding: 4px 10px 4px 0; vertical-align: top;"><strong>1_instance_started.sh</strong></td><td style="padding: 4px 10px 4px 0; vertical-align: top;">the instance has started, e.g. at boot or when it is enabled</td><td style="padding: 4px 10px 4px 0; vertical-align: top;">programs that do not need the array</td></tr>
                            <tr><td style="padding: 4px 10px 4px 0; vertical-align: top;"><strong>2_array_started.sh</strong></td><td style="padding: 4px 10px 4px 0; vertical-align: top;">the array has started and <strong>/mnt/user</strong> can be used, always after 1</td><td style="padding: 4px 10px 4px 0; vertical-align: top;">programs that need your shares</td></tr>
                            <tr><td style="padding: 4px 10px 4px 0; vertical-align: top;"><strong>3_array_stopping.sh</strong></td><td style="padding: 4px 10px 4px 0; vertical-align: top;">the array is told to stop, also before every shutdown and reboot</td><td style="padding: 4px 10px 4px 0; vertical-align: top;">ending what 2 started, while everything still runs</td></tr>
                            <tr><td style="padding: 4px 10px 4px 0; vertical-align: top;"><strong>4_array_unmounting.sh</strong></td><td style="padding: 4px 10px 4px 0; vertical-align: top;">right before the disks are unmounted. Docker, VMs and shares are already stopped, /mnt/user is still there</td><td style="padding: 4px 10px 4px 0; vertical-align: top;">a last safety net for anything that still uses the array</td></tr>
                            <tr><td style="padding: 4px 10px 4px 0; vertical-align: top;"><strong>5_array_stopped.sh</strong></td><td style="padding: 4px 10px 4px 0; vertical-align: top;">the array is stopped and /mnt/user is gone</td><td style="padding: 4px 10px 4px 0; vertical-align: top;">work after the array is down, rarely needed</td></tr>
                            <tr><td style="padding: 4px 10px 4px 0; vertical-align: top;"><strong>6_instance_stopping.sh</strong></td><td style="padding: 4px 10px 4px 0; vertical-align: top;">the instance stops, e.g. when it is disabled, removed or updated. Not at shutdown, use 3 or 4 for that</td><td style="padding: 4px 10px 4px 0; vertical-align: top;">ending what 1 started</td></tr>
                        </table>
                    </div>
                `
            },
            {
                id: 'scripts_editor',
                title: "Editing and Testing",
                content: `
                    <ul>
                        <li>A new script only holds <strong>#!/bin/bash</strong> and does nothing.</li>
                        <li>A script runs with the program its first line names (the shebang). <strong>#!/usr/bin/env python3</strong> runs it as Python code with this instance, other shells like <strong>#!/bin/sh</strong> work as well. A script without a shebang runs with bash.</li>
                        <li><strong>Run Script</strong> saves the shown script and runs it right away.</li>
                        <li>The files are in <strong>/boot/config/plugins/${plugin}/instances/&lt;ID&gt;/scripts/</strong>.</li>
                    </ul>
                `
            },
            {
                id: 'scripts_details',
                title: "Details (Advanced)",
                content: `
                    <ul>
                        <li>Every script runs at its own moment only, whether the others ran or not.</li>
                        <li>A script with only comments does nothing.</li>
                        <li>By default every script is stopped after 3 minutes. Programs started in the background with <strong>&amp;</strong> keep running.</li>
                        <li>Another limit: write it into the second line of the script, in seconds. <strong># timeout=0</strong> means no limit, but a stop script without limit can hold up a shutdown.
                            <pre>#!/bin/bash
# timeout=600</pre>
                        </li>
                        <li>2 runs once per array start, also when the instance only became ready after the array.</li>
                        <li>Inside every script <strong>python3</strong>, <strong>python</strong>, <strong>pip3</strong> and <strong>pip</strong> belong to this instance.</li>
                        <li>pip in a script is plain pip, what it installs is gone after a reboot.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'python_versions',
        title: "Python Versions",
        content: `
            <p>The <strong>Python Versions</strong> tab lists the Python versions on the boot drive. Every instance is made from one of them, so a boot works without internet.</p>
            <ul>
                <li><strong>Download Python Version</strong> stores a version (about 35 MB). <strong>Add Instance</strong> does it on the way.</li>
                <li>A version can only be deleted when no instance uses it.</li>
                <li>The plugin itself contains no Python. Every version comes straight from the <a href="https://github.com/astral-sh/python-build-standalone" target="_blank" rel="noopener noreferrer">python-build-standalone</a> project, so new versions and builds show up here as soon as they are released, without a plugin update.</li>
            </ul>
        `,
        children: [
            {
                id: 'python_builds',
                title: "Newer Builds",
                content: `
                    <ul>
                        <li>A newer build of a downloaded version is shown next to it, e.g. 3.14.9 for 3.14.1.</li>
                        <li>A rebuild of the same version shows its build date and brings newer libraries, e.g. OpenSSL.</li>
                        <li><strong>Update</strong> moves every instance to the new build and deletes the old one.</li>
                        <li>It always stays the same version, 3.14 never becomes 3.15.</li>
                        <li>The list is kept for a week, <strong>Refresh List</strong> fetches it right away.</li>
                    </ul>
                `
            },
            {
                id: 'python_older',
                title: "Older Builds and Pre-Releases",
                content: `
                    <ul>
                        <li><strong>Show older builds</strong>: adds earlier builds and versions at their end of life.</li>
                        <li>Only use them when you need that exact version.</li>
                        <li><strong>Show pre-releases</strong>: adds test versions of an upcoming Python, e.g. 3.16.0a2.</li>
                        <li>A pre-release disappears once its final version is out.</li>
                    </ul>
                `
            },
            {
                id: 'python_storage',
                title: "Storage and RAM",
                content: `
                    <ul>
                        <li>Python versions and package caches are on the boot drive and part of its backup.</li>
                        <li>A running instance lives in RAM in <strong>/opt/${plugin}</strong>, about 100 MB plus its packages.</li>
                        <li>Nothing runs from the boot drive, it is only read at boot.</li>
                        <li>A downloaded Python version that no instance uses anymore, e.g. the old build after an update, is deleted automatically (setting <strong>Remove Unused Python Versions</strong>).</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'processes',
        title: "Processes",
        content: `
            <p>The <strong>Processes</strong> tab lists every Python program running right now, grouped by instance. Programs inside Docker and VMs are not shown.</p>
            <ul>
                <li><strong>Background</strong>: started by a script, cron or nohup.</li>
                <li><strong>Terminal</strong>: running in a terminal right now.</li>
                <li><strong>${plugin_name} task</strong>: the plugin itself is working, e.g. installing packages. It finishes without your help.</li>
                <li>Programs of an instance can be restarted, stopped or killed here, one by one or all at once.</li>
                <li><strong>Restart</strong> asks a background program to end, kills it after 10 seconds if it still runs, and starts it again with the same command, folder and log.</li>
                <li><strong>Previous build</strong>: the program was started before a Python update of its instance and still runs the old Python. Restart the program to use the new one.</li>
                <li><strong>Other Python</strong>: a Python program that belongs to no instance, e.g. of another plugin. It is only listed.</li>
            </ul>
        `
    },
    {
        id: 'logs',
        title: "Logs",
        content: `
            <p>The <strong>Logs</strong> tab shows what happened since the last boot. A log without content is marked <strong>(empty)</strong>.</p>
            <ul>
                <li><strong>Python Versions</strong>: downloading, updating and deleting Python versions, and removed instances.</li>
                <li><strong>Everything</strong>: Python Versions and every instance together, sorted by time.</li>
                <li><strong>A section per instance</strong>: <strong>Instance</strong> (start, stop, Python updates), <strong>pip</strong> (every package run) and one log per script.</li>
                <li>A program a script starts in the background keeps writing into the log of that script.</li>
                <li><strong>Log Actions</strong> lists every log with content: <strong>Download</strong> saves the checked ones (several as a zip), <strong>Delete</strong> empties them after a second click. The button is only enabled while a log has content.</li>
                <li>Logs are kept in RAM and start fresh at every boot.</li>
                <li>The important lines are also in the Unraid syslog.</li>
            </ul>
        `
    },
    {
        id: 'settings',
        title: "Settings",
        content: `
            <p>The <strong>Settings</strong> tab of the plugin applies to every instance.</p>
        `,
        children: [
            {
                id: 'settings_general',
                title: "Packages and Updates",
                content: `
                    <ul>
                        <li><strong>Package Index</strong>: where pip looks for packages, empty means PyPI.</li>
                        <li><strong>Extra Package Indexes</strong>: further sources, one URL per line.</li>
                        <li><strong>Remove Unused Python Versions</strong>: deletes an old archive after an update when nothing uses it.</li>
                        <li><strong>Update Inactive Instances</strong>: disabled instances take part in their update schedule.</li>
                    </ul>
                `
            },
            {
                id: 'settings_appearance',
                title: "Appearance",
                content: `
                    <ul>
                        <li><strong>Remember Open Instances</strong>: opened instances stay open after a reload, in this browser.</li>
                        <li><strong>Instance Sorting</strong>: the order after the default instance, by Python version, name or date added.</li>
                        <li><strong>Separate Disabled Instances</strong>: disabled instances come after the enabled ones.</li>
                        <li><strong>Package Search Includes Dependencies</strong>: the package search also finds a package by what it pulls in, e.g. <strong>cffi</strong> shows every package that needs it.</li>
                        <li><strong>Package Search Includes Notes</strong>: the package search also looks at the notes.</li>
                        <li><strong>Default Package Sorting</strong>: how every package list starts, <strong>List order</strong> is the order set with <strong>Rearrange</strong>.</li>
                        <li><strong>Limit Package List Height</strong>: long package lists scroll inside.</li>
                        <li><strong>Refresh Processes Automatically</strong>: whether <strong>Refresh automatically</strong> on the Processes tab is ticked when the page loads.</li>
                        <li><strong>Processes Refresh Interval</strong>: the seconds between two refreshes of the Processes tab, from 1 to 60.</li>
                    </ul>
                `
            },
            {
                id: 'settings_notifications',
                title: "Notifications",
                content: `
                    <ul>
                        <li><strong>Boot Problems</strong>: an instance could not be started at boot, or some of its packages could not be installed.</li>
                        <li><strong>Missing Packages Offline</strong>: a package could not be installed at boot because it is not in the local cache yet. A package that already failed before the boot sends none.</li>
                        <li><strong>Script Errors</strong>: a script of an instance ended with an error or ran into its time limit.</li>
                        <li>They show at the bell, and by mail or Discord if that is set up in Unraid.</li>
                        <li>All of them are off by default.</li>
                        <li>Notifications about updates are set per instance.</li>
                        <li>A waiting package that finally gets installed sends one. Only a scheduled run with package updates set to <strong>Install silently</strong> keeps it to itself.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'conflicts',
        title: "Python From Other Plugins",
        content: `
            <p>If something else already provides <strong>python</strong>, <strong>python3</strong>, <strong>pip</strong> or <strong>pip3</strong>, a warning is shown at the top of the page. Typical sources are another plugin, e.g. <strong>Python 3 for UNRAID</strong>, or old packages in <strong>/boot/extra</strong>.</p>
            <ul>
                <li>${plugin_name} still works, every instance has its own commands.</li>
                <li>Only the taken general names are missing for your default instance.</li>
                <li>To take them over, remove the other source (uninstall the plugin or delete the packages in /boot/extra) and reboot. Your default instance then gets the names automatically.</li>
                <li>Make sure no other plugin or script writes an alias for python or pip into <strong>/root/.bash_profile</strong>, it would prevent your instance from being called by that name in a terminal.</li>
            </ul>
        `,
        children: [
            {
                id: 'migration',
                title: "Moving from Another Python Plugin",
                content: `
                    <ol>
                        <li>Add an instance with the Python version you used before (or a newer one).</li>
                        <li>Add the packages your old setup installed with pip to its package list and click <strong>Save &amp; Apply</strong>.</li>
                        <li>Copy whatever else your old start script did (e.g. the <strong>autoexec.sh</strong> of Python 3 for UNRAID, without its pip lines) into <strong>1_instance_started.sh</strong>, or <strong>2_array_started.sh</strong> when it needs the array.</li>
                        <li>Uninstall the old plugin and reboot.</li>
                    </ol>
                    <p>Until the old plugin is uninstalled and the server rebooted, <strong>pip</strong> and <strong>python3</strong> still belong to it. A package installed with <strong>pip</strong> in a terminal then goes into the old Python and is gone after the reboot. Until then use the package list or the pip command of the instance, e.g. <strong>pip3.15</strong>.</p>
                `
            }
        ]
    },
    {
        id: 'uninstall',
        title: "Uninstalling the Plugin",
        content: `
            <ul>
                <li>Uninstalling runs 6_instance_stopping.sh of every running instance first.</li>
                <li>Every program still running with the Python of an instance is ended then, e.g. a background script or a package installation.</li>
                <li>Then every running instance is removed from RAM, together with its commands and the logs.</li>
                <li>Your data stays in <strong>/boot/config/plugins/${plugin}</strong>: settings, instances, Python versions, packages and scripts.</li>
                <li>Installing again brings everything back without a reboot.</li>
                <li>To remove the data as well, delete that folder: <strong>rm -rf /boot/config/plugins/${plugin}</strong></li>
            </ul>
        `
    }
];