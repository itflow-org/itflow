<?php

/*
 * Admin > Integrations > Calendar Sync (admin/settings_calendar_sync.php). edit_calendar_sync_settings
 * saves Microsoft 365's app - a secret typed in is sealed (calendarSyncSeal()), one left empty is
 * kept, and an empty client ID forgets its secret - and CalDAV's switch and server. sync_agent_calendar brings one agent's calendar
 * in line now; disconnect_agent_calendar takes ITFlow's events out of it and forgets it
 * (functions/calendar_sync.php).
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_calendar_sync_settings'])) {

    validateCSRFToken();

    $before = settingsCurrent(['config_calendar_sync_microsoft_tenant', 'config_calendar_sync_microsoft_client_id', 'config_calendar_sync_microsoft_client_secret',
        'config_calendar_sync_caldav', 'config_calendar_sync_caldav_url']);
    $tenant = trim((string) ($_POST['config_calendar_sync_microsoft_tenant'] ?? ''));
    $id = trim((string) ($_POST['config_calendar_sync_microsoft_client_id'] ?? ''));
    $secret = trim((string) ($_POST['config_calendar_sync_microsoft_client_secret'] ?? ''));
    $server = rtrim(trim((string) ($_POST['config_calendar_sync_caldav_url'] ?? '')), '/');
    $errors = [];
    if ($server !== '' && (!preg_match('~^https?://[^/\s?#]+~i', $server) || !filter_var($server, FILTER_VALIDATE_URL) || mb_strlen($server) > 500)) {
        $errors['config_calendar_sync_caldav_url'] = 'Its whole address, starting with https://.';
    }
    if ($tenant !== '' && !preg_match('/^[A-Za-z0-9.-]{1,100}$/', $tenant)) {
        $errors['config_calendar_sync_microsoft_tenant'] = 'Its ID (a GUID) or a domain of the directory, as Entra shows it.';
    }
    if (mb_strlen($id) > 200) {
        $errors['config_calendar_sync_microsoft_client_id'] = 'Up to 200 characters.';
    }
    if (mb_strlen($secret) > 500) {
        $errors['config_calendar_sync_microsoft_client_secret'] = 'Up to 500 characters.';
    }
    if ($id !== '' && $secret === '' && trim((string) $before['config_calendar_sync_microsoft_client_secret']) === '') {
        $errors['config_calendar_sync_microsoft_client_secret'] = 'Its secret is needed too.';
    }
    if ($errors) {
        settingsRefuse('calendar_sync', $errors);
    }

    settingsSave('calendar_sync', $before, [
        'config_calendar_sync_microsoft_tenant' => $tenant,
        'config_calendar_sync_microsoft_client_id' => $id,
        'config_calendar_sync_microsoft_client_secret' => $id === '' ? '' : ($secret !== '' ? calendarSyncSeal($secret) : (string) $before['config_calendar_sync_microsoft_client_secret']),
        'config_calendar_sync_caldav' => isset($_POST['config_calendar_sync_caldav']) ? 1 : 0,
        'config_calendar_sync_caldav_url' => $server,
    ]);

    redirect();
}

if (isset($_GET['sync_agent_calendar'])) {

    validateCSRFToken($_GET['csrf_token']);

    $user_id = intval($_GET['sync_agent_calendar']);
    $name = (string) getFieldById('users', $user_id, 'user_name');
    try {
        $said = calendarSyncRun($user_id, true);
        flashAlert(escapeHtml("$name's calendar: $said."));
    } catch (Throwable $e) {
        flashAlert(escapeHtml("$name's calendar didn't sync: " . $e->getMessage()), 'error');
    }

    redirect();
}

if (isset($_GET['disconnect_agent_calendar'])) {

    validateCSRFToken($_GET['csrf_token']);

    $user_id = intval($_GET['disconnect_agent_calendar']);
    $name = (string) getFieldById('users', $user_id, 'user_name');
    try {
        $left = calendarSyncDisconnect($user_id);
    } catch (Throwable $e) {
        flashAlert(escapeHtml($e->getMessage()), 'error');
        redirect();
    }
    logAudit("Calendar Sync", "Disconnect", "$session_name disconnected " . escapeSql($name) . "'s calendar");
    flashAlert(escapeHtml("$name's calendar is disconnected" . ($left ? " - $left of ITFlow's events couldn't be taken out of it; they are in the ITFlow category." : '.')));

    redirect();
}
