<?php

/*
 * Admin > Settings > Modules (admin/settings_module.php):
 * edit_module_settings saves which modules are in use, whether the Knowledge
 * Base's public help center is open and search engines may list it, and whether
 * people can sign up to the client portal themselves. The white-label key is saved with the company
 * (admin/post/settings_company.php) since 26.12.7.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_module_settings'])) {

    validateCSRFToken();

    $modules = ['config_module_enable_itdoc', 'config_module_enable_ticketing', 'config_module_enable_accounting', 'config_client_portal_enable'];
    if (isset($config_module_enable_calendar)) {
        // Database 3.9.4's five
        array_push($modules, 'config_module_enable_dispatch', 'config_module_enable_bookkeeping', 'config_module_enable_purchasing', 'config_module_enable_trips', 'config_module_enable_calendar');
    }
    if (isset($config_module_enable_kb)) {
        // Database 3.9.5's Knowledge Base
        $modules[] = 'config_module_enable_kb';
    }
    if (isset($config_module_enable_timesheets)) {
        // Database 4.5.9's timesheets
        $modules[] = 'config_module_enable_timesheets';
    }
    // The public help center (database 3.9.6), search engines listing it (4.6.8) and signing up to the portal (3.4.6) - each under its module
    $kb_public_search = isset($config_kb_public_enable) && version_compare(CURRENT_DATABASE_VERSION, '4.6.8', '>=') ? ['config_kb_public_search'] : [];
    $more = array_merge(isset($config_kb_public_enable) ? ['config_kb_public_enable'] : [], $kb_public_search, portalInvitesReady() ? ['config_client_portal_signup'] : []);
    $before = settingsCurrent(array_merge($modules, $more));

    $after = [];
    foreach (array_merge($modules, $more) as $module) {
        $after[$module] = empty($_POST[$module]) ? 0 : 1;
    }

    settingsSave('module', $before, $after);

    redirect();

}
