<?php

/*
 * Your account > Calendar (agent/user/user_calendar.php): connect_your_calendar sends you to sign
 * in to your calendar - coming back to calendar_sync_return.php - sync_your_calendar brings it in
 * line now, and disconnect_your_calendar takes ITFlow's events out of it and forgets it
 * (functions/calendar_sync.php).
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['connect_your_calendar'])) {

    validateCSRFToken();

    try {
        $url = calendarSyncSignInUrl((string) $_POST['connect_your_calendar']);
    } catch (Throwable $e) {
        flashAlert(escapeHtml($e->getMessage()), 'error');
        redirect('user_calendar.php');
    }
    header('Location: ' . $url);
    exit;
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
