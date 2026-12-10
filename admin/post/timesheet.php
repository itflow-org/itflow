<?php

/*
 * Admin > Settings > Timesheets' tabs (functions/timesheets.php, functions/timesheet_leave.php): charge codes
 * (admin/charge_codes.php), leave banks (admin/leave_banks.php), and each person's details, leave rates and leave
 * adjustments (admin/timesheet_people.php). The rules themselves are admin/post/settings_timesheet.php.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['add_charge_code']) || isset($_POST['edit_charge_code'])) {

    validateCSRFToken();

    $code_id = intval($_POST['charge_code_id'] ?? 0);
    $was = $code_id ? (timesheetCodes(true)[$code_id] ?? null) : null;
    if ($code_id && !$was) {
        flashAlert('That charge code is gone.', 'error');
        redirect();
    }
    $name = trim((string) ($_POST['charge_code_name'] ?? ''));
    $daily_max = timesheetParseHours($_POST['charge_code_daily_max'] ?? '');
    if ($name === '') {
        flashAlert('Give the charge code a name.', 'error');
        redirect();
    }
    if ($daily_max === null || $daily_max > 1440) {
        flashAlert('The most a day is hours - 8 or 7.5, say.', 'error');
        redirect();
    }
    // Kind and paid decide how approved periods were paid: not changed under them (the form doesn't send them then)
    $locked = $was && timesheetCodeLocked($code_id);
    $kind = $locked ? $was['charge_code_kind'] : (isset(TIMESHEET_KINDS[$_POST['charge_code_kind'] ?? '']) ? $_POST['charge_code_kind'] : 'work');
    $paid = $locked ? intval($was['charge_code_paid']) : (empty($_POST['charge_code_paid']) ? 0 : 1);
    $color = (string) ($_POST['charge_code_color'] ?? '');
    $roles = implode(',', array_filter(array_map('intval', (array) ($_POST['charge_code_roles'] ?? []))));
    $set = "charge_code_name = '" . escapeSql(mb_substr($name, 0, 100)) . "', charge_code_kind = '$kind', charge_code_paid = $paid,
        charge_code_color = " . (preg_match('/^#[0-9a-f]{6}$/i', $color) ? "'$color'" : 'NULL') . ", charge_code_roles = " . ($roles === '' ? 'NULL' : "'$roles'") . ",
        charge_code_note_required = " . (empty($_POST['charge_code_note_required']) ? 0 : 1) . ", charge_code_daily_max = " . ($daily_max ?: 'NULL') . ",
        charge_code_closure_fill = " . (empty($_POST['charge_code_closure_fill']) ? 0 : 1);
    if ($code_id) {
        mysqli_query($mysqli, "UPDATE charge_codes SET $set WHERE charge_code_id = $code_id");
    } else {
        $next = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(charge_code_order), 0) + 1 FROM charge_codes"))[0]);
        mysqli_query($mysqli, "INSERT INTO charge_codes SET $set, charge_code_order = $next");
        $code_id = mysqli_insert_id($mysqli);
    }
    logAudit('Settings', $was ? 'Edit' : 'Create', "$session_name " . ($was ? 'edited' : 'created') . " charge code " . escapeSql($name), 0, $code_id);
    flashAlert('Charge code <strong>' . escapeHtml($name) . '</strong> ' . ($was ? 'saved' : 'created'));
    redirect();

}

if (isset($_GET['move_charge_code'])) {

    validateCSRFToken();

    $code_id = intval($_GET['move_charge_code']);
    $ids = array_keys(timesheetCodes());
    $at = array_search($code_id, $ids, true);
    $to = $at === false ? false : $at + (($_GET['direction'] ?? '') === 'up' ? -1 : 1);
    if ($to !== false && isset($ids[$to])) {
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
        foreach ($ids as $i => $id) {
            mysqli_query($mysqli, "UPDATE charge_codes SET charge_code_order = " . ($i + 1) . " WHERE charge_code_id = " . intval($id));
        }
        logAudit('Settings', 'Edit', "$session_name moved charge code " . escapeSql(timesheetCodes()[$code_id]['charge_code_name']) . ' ' . (($_GET['direction'] ?? '') === 'up' ? 'up' : 'down'), 0, $code_id);
    }
    redirect();

}

if (isset($_GET['archive_charge_code']) || isset($_GET['restore_charge_code'])) {

    validateCSRFToken();

    $archive = isset($_GET['archive_charge_code']);
    $code = timesheetCodes(true)[intval($archive ? $_GET['archive_charge_code'] : $_GET['restore_charge_code'])] ?? null;
    if ($code) {
        mysqli_query($mysqli, "UPDATE charge_codes SET charge_code_archived_at = " . ($archive ? 'NOW()' : 'NULL') . " WHERE charge_code_id = " . intval($code['charge_code_id']));
        logAudit('Settings', $archive ? 'Archive' : 'Restore', "$session_name " . ($archive ? 'archived' : 'restored') . " charge code " . escapeSql($code['charge_code_name']), 0, intval($code['charge_code_id']));
        flashAlert('Charge code <strong>' . escapeHtml($code['charge_code_name']) . '</strong> ' . ($archive ? 'archived - the hours on it stay' : 'restored'), $archive ? 'error' : 'success');
    }
    redirect();

}

if (isset($_GET['delete_charge_code'])) {

    validateCSRFToken();

    $code = timesheetCodes(true)[intval($_GET['delete_charge_code'])] ?? null;
    if (!$code) {
        redirect();
    }
    if (mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM timesheet_entries WHERE timesheet_entry_charge_code_id = " . intval($code['charge_code_id']) . " LIMIT 1"))) {
        flashAlert('People have hours on <strong>' . escapeHtml($code['charge_code_name']) . '</strong> - archive it instead.', 'error');
        redirect();
    }
    mysqli_query($mysqli, "DELETE FROM charge_codes WHERE charge_code_id = " . intval($code['charge_code_id']));
    logAudit('Settings', 'Delete', "$session_name deleted charge code " . escapeSql($code['charge_code_name']));
    flashAlert('Charge code <strong>' . escapeHtml($code['charge_code_name']) . '</strong> deleted', 'error');
    redirect();

}

if (isset($_POST['add_leave_bank']) || isset($_POST['edit_leave_bank'])) {

    validateCSRFToken();

    $bank_id = intval($_POST['leave_bank_id'] ?? 0);
    $was = $bank_id ? (leaveBanks(true)[$bank_id] ?? null) : null;
    if ($bank_id && !$was) {
        flashAlert('That leave bank is gone.', 'error');
        redirect();
    }
    $name = trim((string) ($_POST['leave_bank_name'] ?? ''));
    $method = isset(LEAVE_METHODS[$_POST['leave_bank_method'] ?? '']) ? $_POST['leave_bank_method'] : 'none';
    $rate = timesheetParseHoursAny($_POST['leave_bank_rate'] ?? '');
    $per_worked = timesheetParseHoursAny($_POST['leave_bank_per_worked'] ?? '');
    $max_text = trim((string) ($_POST['leave_bank_max'] ?? ''));
    $max = $max_text === '' ? null : timesheetParseHoursAny($max_text);
    $carry = (string) ($_POST['leave_bank_carryover'] ?? 'all');
    $carry_max = $carry === 'all' ? null : ($carry === 'none' ? 0 : timesheetParseHoursAny($_POST['leave_bank_carryover_max'] ?? ''));
    if ($name === '' || $rate === null || $per_worked === null || ($max_text !== '' && $max === null) || ($carry === 'cap' && !$carry_max) || ($method === 'worked' && !$per_worked)) {
        flashAlert('Not saved - give it a name, and hours as numbers: for per hour worked, how many hours worked earn it; for keep up to, how many hours.', 'error');
        redirect();
    }
    $code_ids = array_values(array_filter(array_map('intval', (array) ($_POST['leave_bank_charge_codes'] ?? []))));
    // A code takes from one bank only - otherwise a day off would come out of two balances
    foreach (leaveBanks(true) as $other_id => $other) {
        if ($other_id !== $bank_id && array_intersect($code_ids, $other['codes'])) {
            flashAlert('Not saved - a charge code picked here is already ' . escapeHtml($other['leave_bank_name']) . '\'s.', 'error');
            redirect();
        }
    }
    $codes = implode(',', $code_ids);
    $set = "leave_bank_name = '" . escapeSql(mb_substr($name, 0, 100)) . "', leave_bank_charge_codes = " . ($codes === '' ? 'NULL' : "'$codes'") . ", leave_bank_method = '$method',
        leave_bank_rate = $rate, leave_bank_per_worked = $per_worked, leave_bank_max = " . ($max === null ? 'NULL' : $max) . ",
        leave_bank_carryover_max = " . ($carry_max === null ? 'NULL' : $carry_max) . ", leave_bank_year_start = '" . (($_POST['leave_bank_year_start'] ?? '') === 'hire' ? 'hire' : 'jan1') . "',
        leave_bank_waiting_days = " . max(0, min(3650, intval($_POST['leave_bank_waiting_days'] ?? 0))) . ", leave_bank_allow_negative = " . (empty($_POST['leave_bank_allow_negative']) ? 0 : 1);
    if ($bank_id) {
        mysqli_query($mysqli, "UPDATE leave_banks SET $set WHERE leave_bank_id = $bank_id");
    } else {
        $next = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(leave_bank_order), 0) + 1 FROM leave_banks"))[0]);
        mysqli_query($mysqli, "INSERT INTO leave_banks SET $set, leave_bank_order = $next");
        $bank_id = mysqli_insert_id($mysqli);
    }
    logAudit('Settings', $was ? 'Edit' : 'Create', "$session_name " . ($was ? 'edited' : 'created') . " leave bank " . escapeSql($name), 0, $bank_id);
    flashAlert('Leave bank <strong>' . escapeHtml($name) . '</strong> ' . ($was ? 'saved' : 'created'));
    redirect();

}

if (isset($_GET['archive_leave_bank']) || isset($_GET['restore_leave_bank'])) {

    validateCSRFToken();

    $archive = isset($_GET['archive_leave_bank']);
    $bank = leaveBanks(true)[intval($archive ? $_GET['archive_leave_bank'] : $_GET['restore_leave_bank'])] ?? null;
    if ($bank) {
        mysqli_query($mysqli, "UPDATE leave_banks SET leave_bank_archived_at = " . ($archive ? 'NOW()' : 'NULL') . " WHERE leave_bank_id = " . intval($bank['leave_bank_id']));
        logAudit('Settings', $archive ? 'Archive' : 'Restore', "$session_name " . ($archive ? 'archived' : 'restored') . " leave bank " . escapeSql($bank['leave_bank_name']), 0, intval($bank['leave_bank_id']));
        flashAlert('Leave bank <strong>' . escapeHtml($bank['leave_bank_name']) . '</strong> ' . ($archive ? 'archived - its history stays' : 'restored'), $archive ? 'error' : 'success');
    }
    redirect();

}

if (isset($_POST['edit_timesheet_person'])) {

    validateCSRFToken();

    $user_id = intval($_POST['user_id'] ?? 0);
    $person = timesheetUsers([$user_id], true)[$user_id] ?? null;
    $schedule = timesheetScheduleFromPost((array) ($_POST['schedule'] ?? []));
    if (!$person || $schedule === null) {
        flashAlert('Not saved - check the hours in their normal week.', 'error');
        redirect();
    }
    $approver_id = intval($_POST['timesheet_person_approver_id'] ?? 0);
    if ($approver_id === $user_id || !isset(timesheetUsers([], true)[$approver_id])) {
        $approver_id = 0;
    }
    $employee_id = trim((string) ($_POST['timesheet_person_employee_id'] ?? ''));
    $pay_type = isset(TIMESHEET_PAY_TYPES[$_POST['timesheet_person_pay_type'] ?? '']) ? $_POST['timesheet_person_pay_type'] : 'hourly';
    $hire = (string) ($_POST['timesheet_person_hire_date'] ?? '');
    $california = (string) ($_POST['timesheet_person_california_from'] ?? '');
    $california = !empty($_POST['timesheet_person_california']) && $pay_type !== 'contractor' ? (calendarIsDate($california) ? $california : date('Y-m-d')) : '';
    $set = "timesheet_person_keeps = " . (empty($_POST['timesheet_person_keeps']) ? 0 : 1) . ", timesheet_person_schedule = " . ($schedule === '' ? 'NULL' : "'$schedule'") . ",
        timesheet_person_approver_id = $approver_id, timesheet_person_employee_id = " . ($employee_id === '' ? 'NULL' : "'" . escapeSql(mb_substr($employee_id, 0, 50)) . "'") . ",
        timesheet_person_pay_type = '$pay_type', timesheet_person_hire_date = " . (calendarIsDate($hire) ? "'$hire'" : 'NULL') . ",
        timesheet_person_california_from = " . ($california === '' ? 'NULL' : "'$california'");
    mysqli_query($mysqli, "INSERT INTO timesheet_people SET timesheet_person_user_id = $user_id, $set ON DUPLICATE KEY UPDATE $set");
    logAudit('Settings', 'Edit', "$session_name edited the timesheet details of " . escapeSql($person['user_name']), 0, $user_id);
    flashAlert('<strong>' . escapeHtml($person['user_name']) . '</strong>\'s timesheet details saved');
    redirect();

}

if (isset($_POST['edit_leave_rates'])) {

    validateCSRFToken();

    $user_id = intval($_POST['user_id'] ?? 0);
    $person = timesheetUsers([$user_id], true)[$user_id] ?? null;
    if (!$person) {
        redirect();
    }
    $sets = [];
    foreach (leaveBanks() as $bank_id => $bank) {
        $text = trim((string) ($_POST['rates'][$bank_id] ?? ''));
        $rate = $text === '' ? null : timesheetParseHoursAny($text);
        if ($text !== '' && $rate === null) {
            flashAlert('Not saved - ' . escapeHtml($bank['leave_bank_name']) . '\'s rate is hours, 3.33 say.', 'error');
            redirect();
        }
        $sets[$bank_id] = "leave_rate_minutes = " . ($rate === null ? 'NULL' : $rate) . ", leave_rate_excluded = " . (empty($_POST['excluded'][$bank_id]) ? 0 : 1);
    }
    foreach ($sets as $bank_id => $set) {
        mysqli_query($mysqli, "INSERT INTO leave_rates SET leave_rate_user_id = $user_id, leave_rate_bank_id = " . intval($bank_id) . ", $set ON DUPLICATE KEY UPDATE $set");
    }
    logAudit('Settings', 'Edit', "$session_name edited the leave rates of " . escapeSql($person['user_name']), 0, $user_id);
    flashAlert('<strong>' . escapeHtml($person['user_name']) . '</strong>\'s leave rates saved');
    redirect();

}

if (isset($_POST['add_leave_adjustment'])) {

    validateCSRFToken();

    $user_id = intval($_POST['user_id'] ?? 0);
    $person = timesheetUsers([$user_id], true)[$user_id] ?? null;
    $bank = leaveBanks()[intval($_POST['leave_bank_id'] ?? 0)] ?? null;
    $hours = trim((string) ($_POST['hours'] ?? ''));
    $minutes = is_numeric($hours) && abs((float) $hours) <= 10000 ? (int) round((float) $hours * 60)
        : (str_starts_with($hours, '-') ? -1 : 1) * (timesheetParseHours(ltrim($hours, '+-')) ?? 0);
    $date = (string) ($_POST['date'] ?? '');
    if (!$person || !$bank || !$minutes || !calendarIsDate($date)) {
        flashAlert('Not added - pick a bank, and give the hours (16, or -4 to take off) and a date.', 'error');
        redirect();
    }
    leavePost($user_id, $bank['leave_bank_id'], $date, $minutes, ($_POST['kind'] ?? '') === 'start' ? 'start' : 'adjust', null, trim((string) ($_POST['note'] ?? '')));
    logAudit('Settings', 'Edit', escapeSql(stripslashes($session_name) . " changed the {$bank['leave_bank_name']} balance of {$person['user_name']} by " . timesheetHours($minutes, false, 'decimal') . ' h'), 0, $user_id);
    flashAlert(escapeHtml($person['user_name'] . ' ' . $bank['leave_bank_name'] . ' ' . ($minutes > 0 ? '+' : '') . timesheetHours($minutes, false, 'decimal') . ' h'));
    redirect();

}

if (isset($_GET['delete_leave_adjustment'])) {

    validateCSRFToken();

    $ledger_id = intval($_GET['delete_leave_adjustment']);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT leave_ledger_user_id, leave_ledger_minutes, leave_bank_name FROM leave_ledger JOIN leave_banks ON leave_bank_id = leave_ledger_bank_id
        WHERE leave_ledger_id = $ledger_id AND leave_ledger_kind IN ('adjust', 'start')"));
    if ($row) {
        mysqli_query($mysqli, "DELETE FROM leave_ledger WHERE leave_ledger_id = $ledger_id");
        logAudit('Settings', 'Delete', escapeSql(stripslashes($session_name) . " removed a {$row['leave_bank_name']} adjustment of " . timesheetHours($row['leave_ledger_minutes'], false, 'decimal') . ' h from '
            . timesheetUserName($row['leave_ledger_user_id'])), 0, intval($row['leave_ledger_user_id']));
        flashAlert('Adjustment removed', 'error');
    }
    redirect();

}
