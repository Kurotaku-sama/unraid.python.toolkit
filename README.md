# <img src="images/icon.png" alt="Plugin Icon" height="48"> Python Toolkit Plugin for Unraid

**If you like my work feel free to support me on:**<br>
[![PayPal](https://img.shields.io/badge/PayPal-8A2BE2?style=for-the-badge&logo=paypal&labelColor=9370DB)](https://paypal.me/kurotaku1337)
[![Ko-fi](https://img.shields.io/badge/Kofi-8A2BE2?style=for-the-badge&logo=ko-fi&labelColor=9370DB)](https://ko-fi.com/kurotaku1337)

---

**Install several Python 3 versions side by side on your Unraid server, each with its own pip packages that stay installed across every reboot. Internet is only needed to download Python and your packages once.**

Python Toolkit is a replacement for **Python 3 for UNRAID** by desertwitch, which reached its end of support on November 30, 2026. Unlike that plugin, Python Toolkit does not bundle Python. It downloads every version for you from python-build-standalone (ready made Python builds by Astral), so a new Python release is ready to install the day it comes out, no plugin update needed.

Each Python version you set up is an **instance**: one Python with its own packages, commands and scripts. Pick a Python version, add the packages you need in a list, and `python3`, `pip` and the commands of your packages, e.g. `yt-dlp`, work in every terminal and in your scripts. Unraid forgets anything you install by hand at the next reboot, Python Toolkit puts your packages back every time.

The plugin can also start Python programs with the array and end them cleanly before a shutdown, and keep Python and your packages up to date with a click or on a schedule.

<p align="center">
  <img src="images/screenshots/instances.png" alt="The instance list of Python Toolkit with an opened instance and its package list" width="900">
</p>

---

## Contents

- [Screenshots](#screenshots)
- [Installation](#installation)
- [Getting Started](#getting-started)
- [Moving from Python 3 for UNRAID](#moving-from-python-3-for-unraid)
- [Features](#features)
- [Support](#support)
- [Notes](#notes)
- [Disclaimer](#disclaimer)
- [Credits](#credits)
- [Libraries Used](#libraries-used)

---

## Screenshots

<details>
<summary><strong>Help</strong>: a built in manual with search</summary>
<img src="images/screenshots/help.png" alt="The Help dialog">
</details>

<details>
<summary><strong>New instance</strong>: choose a Python version, or copy an existing instance with its packages, settings and scripts to a newer one</summary>
<img src="images/screenshots/new_instance.png" alt="The form of a new instance with Migrate From" width="900">
</details>

<details>
<summary><strong>Package list</strong>: fixed versions, notes, dependencies, and packages that wait for a build of a new Python version</summary>
<img src="images/screenshots/instance_packages.png" alt="The package list of an instance with two waiting packages" width="900">
</details>

<details>
<summary><strong>Settings of an instance</strong>: commands, default instance and automatic updates</summary>
<img src="images/screenshots/instance_settings.png" alt="The settings tab of an instance" width="900">
</details>

<details>
<summary><strong>Start and stop scripts</strong>: an editor for the six scripts of every instance</summary>
<img src="images/screenshots/instance_scripts.png" alt="The scripts tab of an instance with the editor" width="900">
<img src="images/screenshots/instance_scripts_selection.png" alt="The script selection with the six scripts of an instance">
</details>

<details>
<summary><strong>Python Versions</strong>: downloaded versions and a newer build ready to install</summary>
<img src="images/screenshots/python_versions.png" alt="The Python Versions tab" width="900">
</details>

<details>
<summary><strong>Settings</strong>: package indexes, appearance and notifications</summary>
<img src="images/screenshots/settings.png" alt="The Settings tab" width="900">
</details>

<details>
<summary><strong>Processes</strong>: every running Python program, with Restart, Stop and Kill</summary>
<img src="images/screenshots/processes.png" alt="The Processes tab" width="900">
</details>

<details>
<summary><strong>Logs</strong>: one log per instance and per script</summary>
<img src="images/screenshots/logs.png" alt="The Logs tab with the Python Versions log and Log Actions" width="900">
<img src="images/screenshots/logs_selection.png" alt="The log selection of the Logs tab">
</details>

<details>
<summary><strong>Terminal</strong>: the commands of two instances and of their packages</summary>
<img src="images/screenshots/terminal.png" alt="Version output of python3, pip and package commands in a terminal" width="900">
</details>

---

## Installation

You can either install it from the Community Applications in your Unraid Server or manually.

1. Open **Plugins > Install Plugin**, paste this URL and click **Install**:
   ```
   https://raw.githubusercontent.com/Kurotaku-sama/unraid.python.toolkit/main/python.toolkit.plg
   ```

---

## Getting Started

1. Open **Settings > Python Toolkit**, click **Add Instance**, keep the suggested values and click **Create**. A Python version that is not on the boot drive yet is downloaded automatically.
2. Click the name of the instance to open it, type a package like `requests` into the last line of its package list and click **Save & Apply** and confirm.
3. Type `python3 --version` in a terminal, it shows the Python of the instance.

The first instance is the default one and gets `python3`, `pip` and the other general names. If another Python plugin is still installed, it keeps these names, see [Moving from Python 3 for UNRAID](#moving-from-python-3-for-unraid). Every instance also has its own commands, e.g. `python3.14` and `pip3.14`.

The **Help/Manual** button explains every feature in great detail. It is very long, so learning by doing is usually quicker: the [Screenshots](#screenshots) above show how instances and their packages can be set up and are a good starting point. Whenever something is unclear, click the circled question mark next to it, it jumps straight to the matching part of the help.

---

## Moving from Python 3 for UNRAID

Only if you used that plugin before. Packages no longer go into `autoexec.sh`, they go on the package list of an instance, which installs and caches them.

1. Add an instance with the Python version you used before (or a newer one).
2. Put the packages your old `autoexec.sh` installed with pip on its package list and click **Save & Apply**.
3. Copy the rest of your `autoexec.sh` (everything except the pip lines) into `1_instance_started.sh` on the **Scripts** tab of the instance (or `2_array_started.sh` when it needs the array).
4. Uninstall Python 3 for UNRAID and reboot. Python Toolkit then takes over `python3`, `pip3` and the other general names.

Until the old plugin is uninstalled and the server rebooted, `pip` and `python3` still belong to it. A package installed with `pip` in a terminal then goes into the old Python and is gone after the reboot. Until then use the package list or the pip command of the instance, e.g. `pip3.15`.

---

## Features

- **Any Python Version**: From 3.8 up to the newest release, no compiler and no plugin update needed
- **Several Instances**: Python versions side by side, each with its own packages
- **Package Manager**: Add packages in a list, with fixed versions and notes
- **Survives Reboots**: Python and your packages are stored on the boot drive and come back after every reboot
- **Works Offline**: Once set up, Python and every package come from the boot drive, the server needs no internet anymore, not even after a reboot (only updates do)
- **pip in a Terminal**: `pip install` works as usual and the package stays after a reboot
- **Updates**: Python and packages with one click or on a schedule
- **Start and Stop Scripts**: Start Python programs with the array and stop them cleanly
- **Processes**: See every running Python program and stop or restart it
- **And much more**

---

## Support

For support or bug reports, check out the [Unraid forum thread](https://forums.unraid.net/topic/201496-plugin-python-toolkit/), open an [issue on GitHub](https://github.com/Kurotaku-sama/unraid.python.toolkit/issues) or contact me via Discord: **Kurotaku**. Please describe the exact steps to reproduce the problem, add your Unraid version and, if possible, logs or screenshots of the error.

---

## Notes

- Requires Unraid 6.9 or newer, x86_64. The design is built on the styles of Unraid 7.2+, on older versions every feature works, but some colors and borders may be missing.
- Your instances and packages are stored in `/boot/config/plugins/python.toolkit` and are part of the flash backup. Each Python version takes about 35 MB there, plus the cached packages of every instance.
- Some packages need a compiler, which Unraid does not have. The plugin tells you which ones and installs all others.
- Uninstalling runs `6_instance_stopping.sh` of every running instance and ends every program still running with its Python, then removes Python from RAM and every command. Your data on the boot drive stays, installing the plugin again brings everything back.
- Why so focused on offline? Honestly, because I am extremely paranoid and if the world ever ends, I still want a server that keeps running without the internet.

---

## Disclaimer

This plugin is provided as-is without warranty. The developer cannot be held responsible for any data loss or system instability. Always maintain backups of important scripts and configurations.

---

## Credits

A big thank you to **desertwitch**, who maintained **Python 3 for UNRAID** for years and made Python on Unraid easy for so many people. Python Toolkit was written from scratch, but that plugin was the inspiration for it.

Python itself comes from the [python-build-standalone](https://github.com/astral-sh/python-build-standalone) project. "Python" and the Python logo are trademarks of the Python Software Foundation, this plugin is a community project and not affiliated with the PSF.

---

## Libraries Used

- **[CodeMirror](https://codemirror.net/)**
  Used to provide a syntax-highlighted editor for the start and stop scripts.
- **[Sortable.js](https://sortablejs.github.io/Sortable/)**
  Used to provide drag and drop for the order of the package list.
- **[SweetAlert2](https://sweetalert2.github.io/)**
  Used for every dialog and notification, styled to match the Unraid theme.