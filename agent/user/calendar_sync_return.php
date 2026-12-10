<?php

/*
 * Back from signing in to your calendar (Account > Calendar, agent/user/post/calendar_sync.php): the
 * code it came back with makes your connection (calendarSyncConnect()), if the sign-in was
 * started here in the last 15 minutes. The address apps are given as their redirect address
 * (calendarSyncReturnUrl()).
 */

require_once "../../config.php";
require_once "../../functions.php";
require_once "../../includes/check_login.php";

$pending = $_SESSION['calendar_sync_sign_in'] ?? null;
unset($_SESSION['calendar_sync_sign_in']);

if (!is_array($pending) || !hash_equals((string) $pending['state'], (string) ($_GET['state'] ?? '')) || time() - intval($pending['at']) > 900) {
    flashAlert('That sign-in wasn\'t started here, or took too long - click Connect again.', 'error');
    redirect('user_calendar.php');
}

if (isset($_GET['error'])) {
    $said = trim(preg_replace('/\s*Trace ID:.*$/s', '', (string) ($_GET['error_description'] ?? $_GET['error'])));
    flashAlert(escapeHtml("Your calendar wasn't connected: $said"), 'error');
    redirect('user_calendar.php');
}

try {
    $connection = calendarSyncConnect($session_user_id, $pending['kind'], ['code' => (string) ($_GET['code'] ?? ''), 'verifier' => $pending['verifier']]);
    logAudit("Calendar Sync", "Connect", "$session_name connected their calendar (" . escapeSql($connection['calendar_connection_account']) . ")");
    flashAlert(escapeHtml('Connected ' . $connection['calendar_connection_account'] . ' - your work goes into it within a minute.'));
} catch (Throwable $e) {
    flashAlert(escapeHtml("Your calendar wasn't connected: " . $e->getMessage()), 'error');
}

redirect('user_calendar.php');
