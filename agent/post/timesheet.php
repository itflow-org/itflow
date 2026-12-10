<?php

/*
 * Timesheets (functions/timesheets.php): submitting one - signing it first on California rules - taking it back,
 * approving or sending it back, reopening it, acknowledging changes someone else made to your times, reminding
 * people who are behind, and approving several at once (agent/timesheets.php). The hours themselves save as they
 * are typed (agent/ajax.php timesheet_save_day).
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

$timesheet_posts = ['timesheet_save', 'withdraw_timesheet', 'decide_timesheet', 'reopen_timesheet', 'acknowledge_timesheet_changes', 'remind_timesheets', 'approve_timesheets'];
if (array_intersect($timesheet_posts, array_keys($_POST)) && !moduleOn('timesheets')) {
    flashAlert(moduleOffText('timesheets'), 'error');
    redirect();
}

if (isset($_POST['timesheet_save'])) {

    validateCSRFToken();

    $user_id = intval($_POST['user_id'] ?? 0);
    if (!timesheetMaySee($user_id) || !(timesheetUsers([$user_id])[$user_id] ?? null)) {
        flashAlert("That timesheet isn't yours.", 'error');
        redirect();
    }
    $period = timesheetPeriodFromRequest($_POST['start'] ?? '');
    $locked = timesheetWhyLocked(timesheetSheet($user_id, $period));
    if ($locked !== '') {
        flashAlert(escapeHtml($locked), 'error');
        redirect();
    }
    if ($user_id !== intval($session_user_id) && !timesheetMayCorrect($user_id)) {
        flashAlert('Only they can submit their timesheet.', 'error');
        redirect();
    }
    // California non-exempt: they sign first - what they certify, their answer about breaks, their typed name
    $ca = timesheetCaOn($user_id, $period['end']);
    if (!$ca && !timesheetSettings()['approval']) {
        flashAlert("Timesheets aren't approved here - saving is enough.", 'error');
        redirect();
    }
    $ok = true;
    $message = '';
    if ($ca) {
        [$ok, $message] = timesheetCaAttest($user_id, $period, $_POST);
    }
    if ($ok && timesheetSettings()['approval']) {
        [$ok, $message] = timesheetSubmit($user_id, $period);
    }
    flashAlert(escapeHtml($message), $ok ? 'success' : 'error');
    redirect();

}

if (isset($_POST['withdraw_timesheet'])) {

    validateCSRFToken();

    [$sheet, $period] = timesheetSheetForRequest($_POST['withdraw_timesheet']);
    if (intval($sheet['timesheet_user_id']) !== intval($session_user_id)) {
        flashAlert('Only they can take their timesheet back.', 'error');
        redirect();
    }
    [$ok, $message] = timesheetWithdraw($sheet['timesheet_user_id'], $period);
    flashAlert(escapeHtml($message), $ok ? 'success' : 'error');
    redirect();

}

if (isset($_POST['decide_timesheet'])) {

    validateCSRFToken();

    $user_id = intval($_POST['user_id'] ?? 0);
    if (!timesheetSettings()['approval']) {
        flashAlert("Timesheets aren't approved here (Admin > Settings > Timesheets).", 'error');
        redirect();
    }
    if (!(timesheetUsers([$user_id])[$user_id] ?? null) || !timesheetMayApprove($user_id)) {
        flashAlert("You can't approve that timesheet.", 'error');
        redirect();
    }
    $period = timesheetPeriodFromRequest($_POST['start'] ?? '');
    [$ok, $message] = timesheetDecide($user_id, $period, ($_POST['decision'] ?? '') === 'return' ? 'return' : 'approve', $_POST['note'] ?? '');
    flashAlert(escapeHtml($message), $ok ? 'success' : 'error');
    redirect();

}

if (isset($_POST['reopen_timesheet'])) {

    validateCSRFToken();

    [$sheet, $period] = timesheetSheetForRequest($_POST['reopen_timesheet']);
    if (!timesheetMayApprove($sheet['timesheet_user_id'])) {
        flashAlert("You can't reopen that timesheet.", 'error');
        redirect();
    }
    [$ok, $message] = timesheetReopen($sheet['timesheet_user_id'], $period);
    flashAlert(escapeHtml($message), $ok ? 'success' : 'error');
    redirect();

}

if (isset($_POST['acknowledge_timesheet_changes'])) {

    validateCSRFToken();

    $period = timesheetPeriodFromRequest($_POST['acknowledge_timesheet_changes']);
    $done = timesheetCaAcknowledge($period);
    if ($done) {
        logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . " acknowledged $done change(s) to their times for {$period['label']}"), 0,
            timesheetSheet($session_user_id, $period)['timesheet_id']);
    }
    flashAlert($done ? 'Thanks - acknowledged' : 'Nothing to acknowledge', $done ? 'success' : 'info');
    redirect();

}

// Remind people who are behind on their timesheets (agent/timesheets.php) - one, or everyone listed
if (isset($_POST['remind_timesheets'])) {

    validateCSRFToken();

    $wanted = $_POST['remind_timesheets'] === 'all' ? array_map('intval', (array) ($_POST['remind_ids'] ?? [])) : [intval($_POST['remind_timesheets'])];
    // Only people this agent may see, and not themselves
    $wanted = array_values(array_filter($wanted, function ($user_id) use ($session_user_id) {
        return $user_id && $user_id !== intval($session_user_id) && timesheetMaySee($user_id);
    }));
    $behind = timesheetBehind($wanted);
    $sent = $skipped = [];
    foreach ($wanted as $user_id) {
        [$ok, $result] = timesheetRemind($user_id, $behind[$user_id] ?? []);
        if ($ok) {
            $sent[] = $result;
        } else {
            $skipped[] = $result;
        }
    }
    if ($sent) {
        flashAlert('Reminded ' . escapeHtml(implode(', ', $sent)) . ($skipped ? ' - ' . count($skipped) . ' not: ' . escapeHtml(implode(' ', array_unique($skipped))) : ''));
    } else {
        flashAlert(escapeHtml($skipped ? implode(' ', array_unique($skipped)) : 'Nobody to remind.'), 'error');
    }
    redirect();

}

if (isset($_POST['approve_timesheets'])) {

    validateCSRFToken();

    $period = timesheetPeriodFromRequest($_POST['start'] ?? '');
    $people = timesheetSettings()['approval'] ? timesheetVisibleUsers($period) : [];
    $done = $refused = 0;
    foreach (array_map('intval', (array) ($_POST['user_ids'] ?? [])) as $user_id) {
        if (isset($people[$user_id]) && timesheetSheet($user_id, $period)['timesheet_status'] === 'submitted' && timesheetMayApprove($user_id)) {
            [$ok] = timesheetDecide($user_id, $period, 'approve');
            $done += $ok ? 1 : 0;
            $refused += $ok ? 0 : 1;
        }
    }
    if ($done) {
        flashAlert("Approved $done timesheet" . ($done === 1 ? '' : 's') . ($refused ? " - $refused couldn't be, open each to see why" : ''));
    } else {
        flashAlert($refused ? "None could be approved - open each to see why" : 'Nothing to approve - only submitted timesheets are approved here.', 'error');
    }
    redirect();

}
