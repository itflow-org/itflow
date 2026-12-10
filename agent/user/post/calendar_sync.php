<?php

/*
 * Your account > Calendar (agent/user/user_calendar.php): connect_your_calendar sends you to sign
 * in to your calendar - coming back to calendar_sync_return.php - or connects it with the sign-in
 * typed in the Connect window (modals/calendar_sync_connect.php); pick_your_calendar moves ITFlow's
 * events to another of its calendars; sync_your_calendar brings it in line now, and
 * disconnect_your_calendar takes ITFlow's events out of it and forgets it (functions/calendar_sync.php).
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['connect_your_calendar'])) {

    validateCSRFToken();

    $kind_key = (string) $_POST['connect_your_calendar'];
    $kind = calendarSyncKindsReady()[$kind_key] ?? null;
    try {
        if ($kind && empty($kind['sign_in'])) {
            // Typed in the Connect window
            $given = array_map('strval', array_intersect_key((array) ($_POST['calendar_sync'] ?? []), $kind['form']));
            $connection = calendarSyncConnect($session_user_id, $kind_key, $given);
            logAudit("Calendar Sync", "Connect", "$session_name connected their calendar (" . escapeSql($connection['calendar_connection_account']) . ")");
            flashAlert(escapeHtml('Connected - your work goes into ' . $connection['calendar_connection_name'] . ' within a minute.'));
            redirect('user_calendar.php');
        }
        $url = calendarSyncSignInUrl($kind_key);
    } catch (Throwable $e) {
        flashAlert(escapeHtml("Your calendar wasn't connected: " . $e->getMessage()), 'error');
        redirect('user_calendar.php');
    }
    header('Location: ' . $url);
    exit;
}

if (isset($_POST['pick_your_calendar'])) {

    validateCSRFToken();

    try {
        $left = calendarSyncPickCalendar($session_user_id, (string) ($_POST['calendar'] ?? ''));
        $connection = calendarSyncConnection($session_user_id);
        flashAlert(escapeHtml('Your work goes into ' . $connection['calendar_connection_name'] . ' within a minute'
            . ($left ? " - $left of ITFlow's events couldn't be taken out of the calendar they were in; they are in the ITFlow category." : '.')));
    } catch (Throwable $e) {
        flashAlert(escapeHtml($e->getMessage()), 'error');
    }

    redirect('user_calendar.php');
}

if (isset($_GET['sync_your_calendar'])) {

    validateCSRFToken($_GET['csrf_token']);

    try {
        flashAlert(escapeHtml('Synced: ' . calendarSyncRun($session_user_id, true) . '.'));
    } catch (Throwable $e) {
        flashAlert(escapeHtml("Your calendar didn't sync: " . $e->getMessage()), 'error');
    }

    redirect('user_calendar.php');
}

if (isset($_GET['disconnect_your_calendar'])) {

    validateCSRFToken($_GET['csrf_token']);

    try {
        $left = calendarSyncDisconnect($session_user_id);
    } catch (Throwable $e) {
        flashAlert(escapeHtml($e->getMessage()), 'error');
        redirect('user_calendar.php');
    }
    logAudit("Calendar Sync", "Disconnect", "$session_name disconnected their calendar");
    flashAlert(escapeHtml('Your calendar is disconnected' . ($left ? " - $left of ITFlow's events couldn't be taken out of it; they are in the ITFlow category." : '.')));

    redirect('user_calendar.php');
}
