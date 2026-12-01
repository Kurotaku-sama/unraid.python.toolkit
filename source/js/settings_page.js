// Runs once the page is loaded: Community Applications shows an update notice of the plugin when one is available,
// and every text area of the Settings tab becomes an editor
$(function() {
    if (typeof caPluginUpdateCheck === "function")
        caPluginUpdateCheck(`${plugin}.plg`, { name: plugin_name });

    attach_settings_codemirror_editors();
});