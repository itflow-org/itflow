<?php

/*
 * Admin > Settings > Timesheets (admin/settings_timesheet.php): edit_timesheet_settings saves the company's rules
 * for timesheets. Hours are typed as hours and kept as minutes. Something that can't be read comes back to the page
 * saying so - nothing is saved. The pay period doesn't change while timesheets wait for approval: under new dates
 * they couldn't be opened, approved or sent back.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_timesheet_settings'])) {

    validateCSRFToken();

    $columns = ['config_timesheet_period', 'config_timesheet_period_anchor', 'config_timesheet_week_start', 'config_timesheet_approval', 'config_timesheet_future',
        'config_timesheet_lock_days', 'config_timesheet_remind_due', 'config_timesheet_remind_late_days', 'config_timesheet_hours_format', 'config_timesheet_rounding',
        'config_timesheet_ticket_time', 'config_timesheet_billable', 'config_timesheet_schedule', 'config_timesheet_overtime_day', 'config_timesheet_overtime_week',
        'config_timesheet_auto_lost', 'config_timesheet_auto_lost_paid', 'config_timesheet_unallocated_code_id'];
    $before = settingsCurrent($columns);
    $errors = [];

    $period = (string) ($_POST['config_timesheet_period'] ?? '');
    $anchor = trim((string) ($_POST['config_timesheet_period_anchor'] ?? ''));
    $schedule = timesheetScheduleFromPost((array) ($_POST['schedule'] ?? []));
    $ot_day = timesheetParseHours($_POST['config_timesheet_overtime_day'] ?? '');
    $ot_week = timesheetParseHoursAny($_POST['config_timesheet_overtime_week'] ?? '');
    if (!isset(TIMESHEET_PERIODS[$period])) {
        $errors['config_timesheet_period'] = 'Pick how long a pay period is.';
    }
    if ($anchor !== '' && !calendarIsDate($anchor)) {
        $errors['config_timesheet_period_anchor'] = 'A date.';
    } elseif ($period === 'biweekly' && $anchor === '') {
        $errors['config_timesheet_period_anchor'] = 'Every two weeks needs a first day.';
    }
    if ($schedule === null) {
        $errors['config_timesheet_schedule'] = 'Hours a day, e.g. 8 or 7.5 - or empty.';
    }
    if ($ot_day === null || $ot_day > 1440) {
        $errors['config_timesheet_overtime_day'] = 'Hours a day, e.g. 8 - or empty for none.';
    }
    if ($ot_week === null || $ot_week > 168 * 60) {
        $errors['config_timesheet_overtime_week'] = 'Hours a week, e.g. 40 - or empty for none.';
    }
    // The pay period moving: not while timesheets wait for approval
    $moved = $period !== $before['config_timesheet_period'] || ($period === 'biweekly' && $anchor !== (string) $before['config_timesheet_period_anchor']);
    if ($moved && !$errors && ($waiting = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM timesheets WHERE timesheet_status = 'submitted'"))[0]))) {
        $errors['config_timesheet_period'] = "$waiting timesheet" . ($waiting === 1 ? ' is' : 's are') . ' waiting for approval - approve or send them back first, then change the pay period.';
    }
    if ($errors) {
        settingsRefuse('timesheet', $errors);
    }

    $after = [
        'config_timesheet_period' => $period,
        'config_timesheet_period_anchor' => $anchor === '' ? null : $anchor,
        'config_timesheet_week_start' => intval($_POST['config_timesheet_week_start'] ?? 1) === 7 ? 7 : 1,
        'config_timesheet_approval' => empty($_POST['config_timesheet_approval']) ? 0 : 1,
        'config_timesheet_future' => in_array($_POST['config_timesheet_future'] ?? '', ['all', 'leave', 'none'], true) ? $_POST['config_timesheet_future'] : 'all',
        'config_timesheet_lock_days' => max(0, min(365, intval($_POST['config_timesheet_lock_days'] ?? 0))),
        'config_timesheet_remind_due' => empty($_POST['config_timesheet_remind_due']) ? 0 : 1,
        'config_timesheet_remind_late_days' => max(0, min(60, intval($_POST['config_timesheet_remind_late_days'] ?? 0))),
        'config_timesheet_hours_format' => ($_POST['config_timesheet_hours_format'] ?? '') === 'hm' ? 'hm' : 'decimal',
        'config_timesheet_rounding' => in_array(intval($_POST['config_timesheet_rounding'] ?? 0), [0, 6, 15, 30], true) ? intval($_POST['config_timesheet_rounding']) : 0,
        'config_timesheet_ticket_time' => empty($_POST['config_timesheet_ticket_time']) ? 0 : 1,
        'config_timesheet_billable' => in_array($_POST['config_timesheet_billable'] ?? '', ['all', 'flag', 'client'], true) ? $_POST['config_timesheet_billable'] : 'all',
        'config_timesheet_schedule' => $schedule === '' ? null : $schedule,
        'config_timesheet_overtime_day' => $ot_day,
        'config_timesheet_overtime_week' => $ot_week,
        'config_timesheet_auto_lost' => empty($_POST['config_timesheet_auto_lost']) ? 0 : 1,
        'config_timesheet_auto_lost_paid' => empty($_POST['config_timesheet_auto_lost_paid']) ? 0 : 1,
        'config_timesheet_unallocated_code_id' => isset(timesheetUnallocatedCodes()[intval($_POST['config_timesheet_unallocated_code_id'] ?? 0)]) ? intval($_POST['config_timesheet_unallocated_code_id']) : 0,
    ];
    $kept = $moved && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM timesheets LIMIT 1"));

    settingsSave('timesheet', $before, $after);
    if ($kept) {
        flashAlert('<strong>Timesheets</strong> saved. The pay period changed: timesheets already kept stay on their own dates.', 'warning');
    }

    redirect();

}
