<?php

/*
 * ITFlow - timesheets and payroll (database 4.5.9), a module switched on in Admin > Settings > Modules.
 *
 * Everyone who keeps a timesheet (Admin > Settings > Timesheets > People) has one for each pay period -
 * semi-monthly (1st to 15th, 16th to the end), monthly, every two weeks or weekly. A day's hours are:
 *   - ticket time, filled in by itself from the time worked on ticket replies - on the day the work was
 *     done (the note's start, else when it was posted) where the person is (their own time zone);
 *     billable as the settings say, the rest "other ticket time";
 *   - hours put on charge codes (charge_codes): work (Admin, Training ...), lost time, leave (PTO,
 *     Holiday, Sick ...) and breaks (Lunch - accounted for but not worked), each paid or unpaid;
 *   - closure days (Admin > SLA) filled in with the person's normal hours, on the code set to do it.
 * The person submits the period, someone with Full Timesheets access (or their own approver) approves
 * it or sends it back, and an approved period is locked. Approving copies its ticket time, unaccounted
 * time and each day's pay figures in as entries (TIMESHEET_STORED_SOURCES), so payroll doesn't move
 * when a reply or a setting changes later. Optional: overtime over a day or a week, a normal day's
 * unaccounted hours as lost time, rounding, locking a period some days after it ends, and reminders.
 *
 * Leave balances are functions/timesheet_leave.php, California time records functions/timesheet_california.php.
 * Mileage and purchases a person paid for themselves - their own-vehicle trips and expenses paid personally -
 * show beside their hours (timesheetPayBack()); ITFlow pays them back, in Trips and Expenses.
 *
 * Permission module_timesheets: anyone keeps their own; Read sees everyone's and the payroll report,
 * Modify corrects other people's, Full approves (and changes their own after submitting). A person's
 * own approver sees, corrects and approves theirs too.
 *
 * Pages: agent/timesheet.php (one person's period, drawn by agent/js/timesheet.js, saving through
 * agent/ajax.php timesheet_save_day), agent/timesheets.php (everyone, one period), agent/modals/timesheet/,
 * handlers in agent/post/timesheet.php, agent/reports/payroll.php, Admin > Settings > Timesheets
 * (admin/settings_timesheet.php, charge_codes.php, leave_banks.php, timesheet_people.php), and the
 * timesheets cron job (cron/timesheets.php).
 */

const TIMESHEET_KINDS = ['work' => 'Work', 'lost' => 'Lost time', 'leave' => 'Leave', 'break' => 'Break / lunch (not worked)'];
const TIMESHEET_PERIODS = ['semi_monthly' => 'Semi-monthly (1st-15th, 16th-end)', 'monthly' => 'Monthly', 'biweekly' => 'Every two weeks', 'weekly' => 'Weekly'];
const TIMESHEET_PAY_TYPES = ['hourly' => 'Hourly', 'salary' => 'Salaried (no overtime)', 'contractor' => 'Contractor (no overtime, no California rules)'];
const TIMESHEET_PAY_TYPE_SHORT = ['hourly' => 'Hourly', 'salary' => 'Salaried', 'contractor' => 'Contractor'];
const TIMESHEET_WEEKDAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
const TIMESHEET_STATUSES = [
    'open' => ['Open', 'bg-body-tertiary text-body border'],
    'submitted' => ['Submitted', 'text-bg-warning'],
    'returned' => ['Sent back', 'text-bg-danger'],
    'approved' => ['Approved', 'text-bg-success'],
];

/*
 * What an approved period keeps (timesheet_entries source, charge code 0 unless said): its ticket time
 * (ticket_billable, ticket_other), unaccounted time (auto_lost - a 0 on its first day marks the period as
 * kept), paid breaks approved before they became part of the hours logged (break_paid), time not on a
 * code put on the default code (unallocated, on that code), and each day's pay figures - pay_rules
 * (every day: 1 a California day, 0 not), overtime, double, meal_premium and rest_premium.
 */
const TIMESHEET_STORED_SOURCES = ['ticket_billable', 'ticket_other', 'auto_lost', 'break_paid', 'unallocated', 'pay_rules', 'overtime', 'double', 'meal_premium', 'rest_premium'];

/** Pay periods looked back over for "behind on timesheets". */
const TIMESHEET_BEHIND_PERIODS = 6;

/** The signed-in agent's Timesheets level (0 = their own timesheet only). */
function timesheetLevel() {
    return intval(lookupUserPermission('module_timesheets'));
}

/*
 * ---------- settings ----------
 */

/**
 * The company's rules (Admin > Settings > Timesheets): period, anchor (first day for every two weeks),
 * week_start 1 (Mon) | 7 (Sun), approval, future all | leave | none (hours on days to come), lock_days
 * (0 never), remind_due, remind_late_days, format decimal | hm, rounding 0 | 6 | 15 | 30 (each day's
 * ticket time), ticket_time, billable all | flag | client, schedule ('' = the business days and hours in
 * Admin > SLA), ot_day / ot_week (minutes, 0 off), auto_lost, auto_lost_paid, unallocated_code (California).
 */
function timesheetSettings($refresh = false) {
    global $mysqli;
    static $settings = null;
    if ($settings !== null && !$refresh) {
        return $settings;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_timesheet_period, config_timesheet_period_anchor, config_timesheet_week_start, config_timesheet_approval,
        config_timesheet_future, config_timesheet_lock_days, config_timesheet_remind_due, config_timesheet_remind_late_days, config_timesheet_hours_format,
        config_timesheet_rounding, config_timesheet_ticket_time, config_timesheet_billable, config_timesheet_schedule, config_timesheet_overtime_day,
        config_timesheet_overtime_week, config_timesheet_auto_lost, config_timesheet_auto_lost_paid, config_timesheet_unallocated_code_id FROM settings WHERE company_id = 1")) ?: [];
    $anchor = (string) ($row['config_timesheet_period_anchor'] ?? '');
    return $settings = [
        'period' => isset(TIMESHEET_PERIODS[$row['config_timesheet_period'] ?? '']) ? $row['config_timesheet_period'] : 'semi_monthly',
        'anchor' => calendarIsDate($anchor) ? $anchor : '2026-01-05',
        'week_start' => intval($row['config_timesheet_week_start'] ?? 1) === 7 ? 7 : 1,
        'approval' => intval($row['config_timesheet_approval'] ?? 1),
        'future' => in_array($row['config_timesheet_future'] ?? '', ['all', 'leave', 'none'], true) ? $row['config_timesheet_future'] : 'all',
        'lock_days' => max(0, intval($row['config_timesheet_lock_days'] ?? 0)),
        'remind_due' => intval($row['config_timesheet_remind_due'] ?? 0),
        'remind_late_days' => max(0, intval($row['config_timesheet_remind_late_days'] ?? 0)),
        'format' => ($row['config_timesheet_hours_format'] ?? '') === 'hm' ? 'hm' : 'decimal',
        'rounding' => in_array(intval($row['config_timesheet_rounding'] ?? 0), [6, 15, 30], true) ? intval($row['config_timesheet_rounding']) : 0,
        'ticket_time' => intval($row['config_timesheet_ticket_time'] ?? 1),
        'billable' => in_array($row['config_timesheet_billable'] ?? '', ['all', 'flag', 'client'], true) ? $row['config_timesheet_billable'] : 'all',
        'schedule' => timesheetScheduleClean($row['config_timesheet_schedule'] ?? '') ?? '',
        'ot_day' => max(0, intval($row['config_timesheet_overtime_day'] ?? 0)),
        'ot_week' => max(0, intval($row['config_timesheet_overtime_week'] ?? 0)),
        'auto_lost' => intval($row['config_timesheet_auto_lost'] ?? 0),
        'auto_lost_paid' => intval($row['config_timesheet_auto_lost_paid'] ?? 0),
        'unallocated_code' => intval($row['config_timesheet_unallocated_code_id'] ?? 0),
    ];
}

/** "480,480,480,480,480,0,0" when it is a week of minutes, else null. */
function timesheetScheduleClean($text) {
    $parts = explode(',', (string) $text);
    if (count($parts) !== 7) {
        return null;
    }
    foreach ($parts as $part) {
        if (!preg_match('/^\d{1,4}$/', trim($part)) || intval($part) > 1440) {
            return null;
        }
    }
    return implode(',', array_map('intval', $parts));
}

/** A form's hours a day, $input[1..7] - "480,480,...", '' when all are empty, or null when one can't be read. */
function timesheetScheduleFromPost($input) {
    $minutes = [];
    $any = false;
    foreach (range(1, 7) as $n) {
        $text = trim((string) ($input[$n] ?? ''));
        $any = $any || $text !== '';
        $m = timesheetParseHours($text);
        if ($m === null || $m > 1440) {
            return null;
        }
        $minutes[] = $m;
    }
    return $any ? implode(',', $minutes) : '';
}

/** The company's normal week, [1..7 => minutes]: the setting, or the business days and hours in Admin > SLA. */
function timesheetCompanySchedule() {
    $schedule = timesheetSettings()['schedule'];
    if ($schedule !== '') {
        return array_combine(range(1, 7), array_map('intval', explode(',', $schedule)));
    }
    $days = getSlaSettings()['business_days'] ?: [1, 2, 3, 4, 5];
    $minutes = (int) round(reportWorkdayHours() * 60);
    $week = [];
    foreach (range(1, 7) as $day) {
        $week[$day] = in_array($day, $days, true) ? $minutes : 0;
    }
    return $week;
}

/** Each person's details (Admin > Settings > Timesheets > People), by user_id. $refresh after a save. */
function timesheetPeople($refresh = false) {
    global $mysqli;
    static $people = null;
    if ($people === null || $refresh) {
        $people = [];
        $result = mysqli_query($mysqli, "SELECT timesheet_person_user_id, timesheet_person_keeps, timesheet_person_schedule, timesheet_person_approver_id, timesheet_person_employee_id,
            timesheet_person_pay_type, timesheet_person_hire_date, timesheet_person_california_from FROM timesheet_people");
        while ($row = mysqli_fetch_assoc($result)) {
            $people[intval($row['timesheet_person_user_id'])] = $row;
        }
    }
    return $people;
}

/** One person's details, with the defaults: keeps, schedule, approver_id, employee_id, pay_type, hire_date, california_from. */
function timesheetPerson($user_id) {
    $row = timesheetPeople()[intval($user_id)] ?? [];
    return [
        'keeps' => intval($row['timesheet_person_keeps'] ?? 1) === 1,
        'schedule' => timesheetScheduleClean($row['timesheet_person_schedule'] ?? '') ?? '',
        'approver_id' => intval($row['timesheet_person_approver_id'] ?? 0),
        'employee_id' => (string) ($row['timesheet_person_employee_id'] ?? ''),
        'pay_type' => isset(TIMESHEET_PAY_TYPES[$row['timesheet_person_pay_type'] ?? '']) ? $row['timesheet_person_pay_type'] : 'hourly',
        'hire_date' => calendarIsDate($row['timesheet_person_hire_date'] ?? '') ? $row['timesheet_person_hire_date'] : '',
        'california_from' => calendarIsDate($row['timesheet_person_california_from'] ?? '') ? $row['timesheet_person_california_from'] : '',
    ];
}

/** Today's date where the person is (their own time zone, Your account > Preferences). */
function timesheetToday($user_id) {
    return substr(timezoneNow(timezoneOf($user_id)), 0, 10);
}

/** A date and time as ITFlow keeps them (company time) - the date it was where the person is. */
function timesheetLocalDate($user_id, $datetime) {
    $zone = timezoneOwn($user_id);
    return substr($zone === '' ? (string) $datetime : timezoneConvert((string) $datetime, timezoneCompany(), $zone), 0, 10);
}

/** The first day a person can owe hours: their hire date, else the day their login was made. */
function timesheetStartDate($user_id) {
    global $mysqli;
    static $created = null;
    $hire = timesheetPerson($user_id)['hire_date'];
    if ($hire !== '') {
        return $hire;
    }
    if ($created === null) {
        $created = [];
        $result = mysqli_query($mysqli, "SELECT user_id, DATE(user_created_at) FROM users WHERE user_type = 1");
        while ($row = mysqli_fetch_row($result)) {
            $created[intval($row[0])] = (string) $row[1];
        }
    }
    return $created[intval($user_id)] ?? '';
}

/**
 * The last day someone worked here, for unaccounted time ('' = still here): archived - the day they were archived;
 * disabled - the last day they logged anything, as there is no date for that.
 */
function timesheetEndDate($user_id) {
    global $mysqli;
    static $ends = null;
    if ($ends === null) {
        $ends = [];
        $result = mysqli_query($mysqli, "SELECT user_id, DATE(user_archived_at),
                GREATEST(COALESCE((SELECT DATE(MAX(ticket_reply_created_at)) FROM ticket_replies WHERE ticket_reply_by = users.user_id AND ticket_reply_type <> 'Client'), '1970-01-01'),
                    COALESCE((SELECT MAX(timesheet_entry_date) FROM timesheet_entries WHERE timesheet_entry_user_id = users.user_id AND timesheet_entry_minutes > 0), '1970-01-01'))
            FROM users WHERE user_type = 1 AND (user_archived_at IS NOT NULL OR user_status <> 1)");
        while ($row = mysqli_fetch_row($result)) {
            $ends[intval($row[0])] = (string) ($row[1] ?: $row[2]);
        }
    }
    return $ends[intval($user_id)] ?? '';
}

/** A person's normal week, [1..7 => minutes]. */
function timesheetSchedule($user_id) {
    $own = timesheetPerson($user_id)['schedule'];
    return $own !== '' ? array_combine(range(1, 7), array_map('intval', explode(',', $own))) : timesheetCompanySchedule();
}

/** The minutes a person is expected to work on a date - none on closure days. */
function timesheetExpected($user_id, $date) {
    return timesheetClosure($date) !== '' ? 0 : (timesheetSchedule($user_id)[intval(date('N', strtotime($date)))] ?? 0);
}

/*
 * ---------- pay periods ----------
 */

/** The pay period a date falls in (today when none): ['start', 'end', 'label']. */
function timesheetPeriodFor($date = null) {
    $settings = timesheetSettings();
    $time = strtotime($date ?: date('Y-m-d')) ?: time();
    $day = intval(date('j', $time));
    switch ($settings['period']) {
        case 'monthly':
            $start = date('Y-m-01', $time);
            $end = date('Y-m-t', $time);
            break;
        case 'weekly':
            $start = timesheetWeekStart(date('Y-m-d', $time));
            $end = date('Y-m-d', strtotime("$start +6 days"));
            break;
        case 'biweekly':
            $days = (int) round(($time - strtotime($settings['anchor'])) / 86400);
            $offset = (($days % 14) + 14) % 14;
            $start = date('Y-m-d', strtotime("-$offset days", $time));
            $end = date('Y-m-d', strtotime("$start +13 days"));
            break;
        default:
            $start = date($day <= 15 ? 'Y-m-01' : 'Y-m-16', $time);
            $end = date($day <= 15 ? 'Y-m-15' : 'Y-m-t', $time);
    }
    return ['start' => $start, 'end' => $end, 'label' => timesheetRangeText($start, $end)];
}

/** A stored timesheet's own dates as a period - the pay period setting may have changed since. */
function timesheetPeriodOf(array $sheet) {
    return ['start' => $sheet['timesheet_period_start'], 'end' => $sheet['timesheet_period_end'], 'label' => timesheetRangeText($sheet['timesheet_period_start'], $sheet['timesheet_period_end'])];
}

/** "Oct 1 - 15, 2026" */
function timesheetRangeText($start, $end) {
    $s = strtotime($start);
    $e = strtotime($end);
    return date('M j', $s) . ' - ' . (date('Y-m', $s) === date('Y-m', $e) ? date('j, Y', $e) : date('M j, Y', $e));
}

/** The period before (-1) or after (+1) this one. */
function timesheetPeriodShift(array $period, $step) {
    return timesheetPeriodFor(date('Y-m-d', strtotime($step < 0 ? $period['start'] . ' -1 day' : $period['end'] . ' +1 day')));
}

/** The period ?start= is in (any date in it), or the current one - where $user_id is, when given. */
function timesheetPeriodFromRequest($value, $user_id = 0) {
    return calendarIsDate($value) ? timesheetPeriodFor($value) : timesheetPeriodFor($user_id ? timesheetToday($user_id) : null);
}

/** Every date from $from to $to, Y-m-d. */
function timesheetDateRange($from, $to) {
    $dates = [];
    for ($t = strtotime($from), $end = strtotime($to), $guard = 0; $t && $t <= $end && $guard < 4000; $t = strtotime('+1 day', $t), $guard++) {
        $dates[] = date('Y-m-d', $t);
    }
    return $dates;
}

/** The dates of a period. */
function timesheetDates(array $period) {
    return timesheetDateRange($period['start'], $period['end']);
}

/** The first day of the week a date is in. */
function timesheetWeekStart($date) {
    $offset = (intval(date('N', strtotime($date))) - timesheetSettings()['week_start'] + 7) % 7;
    return date('Y-m-d', strtotime("$date -$offset days"));
}

/** A period's dates in weeks. */
function timesheetWeeks(array $period) {
    $weeks = [];
    foreach (timesheetDates($period) as $date) {
        $weeks[timesheetWeekStart($date)][] = $date;
    }
    return array_values($weeks);
}

/** A closure day's name (Admin > SLA), or ''. */
function timesheetClosure($date) {
    return (string) (getBusinessHolidays()[$date] ?? '');
}

/*
 * ---------- hours ----------
 */

/** Minutes as hours: 450 -> "7.5" (or "7:30" in the hours and minutes format), 0 -> "" unless $blank_zero is false. */
function timesheetHours($minutes, $blank_zero = true, $format = null) {
    $minutes = intval($minutes);
    if ($minutes === 0 && $blank_zero) {
        return '';
    }
    if (($format ?? timesheetSettings()['format']) === 'hm') {
        return ($minutes < 0 ? '-' : '') . intdiv(abs($minutes), 60) . ':' . sprintf('%02d', abs($minutes) % 60);
    }
    return rtrim(rtrim(number_format($minutes / 60, 2, '.', ''), '0'), '.');
}

/** "7.5", "7:30", "450m", "7h30" -> minutes (a day at most); '' -> 0; null when it can't be read. */
function timesheetParseHours($text) {
    $text = strtolower(trim(str_replace(',', '.', (string) $text)));
    if ($text === '') {
        return 0;
    }
    if (preg_match('/^(\d{1,2}):(\d{1,2})$/', $text, $m) || preg_match('/^(\d{1,2})h\s*(\d{1,2})?m?$/', $text, $m)) {
        return intval($m[2] ?? 0) < 60 ? intval($m[1]) * 60 + intval($m[2] ?? 0) : null;
    }
    if (preg_match('/^(\d{1,4})\s*m(in)?$/', $text, $m)) {
        return intval($m[1]);
    }
    if ($text !== '.' && preg_match('/^\d{0,2}(\.\d{1,2})?$/', $text)) {
        return (int) round((float) $text * 60);
    }
    return null;
}

/** Hours of any size, for settings ("80", "3.33", "7:30") -> minutes; '' -> 0; null when it can't be read. */
function timesheetParseHoursAny($text) {
    $text = trim(str_replace(',', '.', (string) $text));
    if (is_numeric($text) && (float) $text >= 0 && (float) $text <= 10000) {
        return (int) round((float) $text * 60);
    }
    return timesheetParseHours($text);
}

/*
 * ---------- charge codes ----------
 */

/** charge_code_id => row, in order - the archived ones too when asked (an old period can still have them). */
function timesheetCodes($with_archived = false, $refresh = false) {
    global $mysqli;
    static $cache = [];
    $key = $with_archived ? 'all' : 'active';
    if (!isset($cache[$key]) || $refresh) {
        $cache[$key] = [];
        $result = mysqli_query($mysqli, "SELECT charge_code_id, charge_code_name, charge_code_kind, charge_code_paid, charge_code_color, charge_code_roles, charge_code_note_required,
            charge_code_daily_max, charge_code_closure_fill, charge_code_order, charge_code_archived_at FROM charge_codes"
            . ($with_archived ? '' : ' WHERE charge_code_archived_at IS NULL') . " ORDER BY charge_code_order, charge_code_name");
        while ($row = mysqli_fetch_assoc($result)) {
            $cache[$key][intval($row['charge_code_id'])] = $row;
        }
    }
    return $cache[$key];
}

/** Does a code have hours on approved timesheets? Those were paid as it is, so its kind and whether it's paid stay. */
function timesheetCodeLocked($code_id) {
    global $mysqli;
    return mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM timesheet_entries JOIN timesheets ON timesheet_user_id = timesheet_entry_user_id AND timesheet_status = 'approved'
        AND timesheet_entry_date BETWEEN timesheet_period_start AND timesheet_period_end WHERE timesheet_entry_charge_code_id = " . intval($code_id) . " AND timesheet_entry_minutes > 0 LIMIT 1")) > 0;
}

/** A code's color, or grey. */
function timesheetCodeColor(array $code) {
    return preg_match('/^#[0-9a-f]{6}$/i', (string) ($code['charge_code_color'] ?? '')) ? $code['charge_code_color'] : '#6c757d';
}

/** The codes time worked but not on a code can go on (California): active, paid, work or lost time. */
function timesheetUnallocatedCodes() {
    return array_filter(timesheetCodes(), function ($code) {
        return in_array($code['charge_code_kind'], ['work', 'lost'], true) && intval($code['charge_code_paid']);
    });
}

/** The code that time worked but not on a code goes on (the setting), or null. */
function timesheetUnallocatedCode() {
    return timesheetUnallocatedCodes()[timesheetSettings()['unallocated_code']] ?? null;
}

/** The active codes a person may use - all of them, or the ones given to their role. */
function timesheetCodesFor($user_id) {
    global $mysqli;
    static $roles = [];
    $user_id = intval($user_id);
    if (!isset($roles[$user_id])) {
        $roles[$user_id] = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_role_id FROM users WHERE user_id = $user_id"))[0] ?? 0);
    }
    $role = $roles[$user_id];
    return array_filter(timesheetCodes(), function ($code) use ($role) {
        $code_roles = array_filter(array_map('intval', explode(',', (string) $code['charge_code_roles'])));
        return !$code_roles || in_array($role, $code_roles, true);
    });
}

/*
 * ---------- people and timesheets ----------
 */

/**
 * Agents who keep a timesheet - active ones not left out on the People tab - and anyone named in $also (someone
 * who has left, or was left out, with hours in the dates looked at). $everyone: those left out too. user_id => row
 */
function timesheetUsers(array $also = [], $everyone = false) {
    global $mysqli;
    static $cache = [];
    $also = array_values(array_unique(array_filter(array_map('intval', $also))));
    sort($also);
    $key = implode(',', $also) . ($everyone ? '+all' : '');
    if (!isset($cache[$key])) {
        $result = mysqli_query($mysqli, "SELECT user_id, user_name, user_email, user_avatar, user_status, user_role_id FROM users WHERE user_type = 1" . serviceAccountsOutSql() . "
            AND ((user_status = 1 AND user_archived_at IS NULL)" . ($also ? ' OR user_id IN (' . implode(',', $also) . ')' : '') . ") ORDER BY user_name");
        $cache[$key] = [];
        while ($row = mysqli_fetch_assoc($result)) {
            $user_id = intval($row['user_id']);
            if ($everyone || timesheetPerson($user_id)['keeps'] || in_array($user_id, $also, true)) {
                $cache[$key][$user_id] = $row;
            }
        }
    }
    return $cache[$key];
}

/** People with anything for a timesheet in these dates - hours, a timesheet handed in, ticket time, own-vehicle trips or expenses paid personally. */
function timesheetUsersWithActivity($from, $to) {
    global $mysqli;
    $from = escapeSql($from);
    $to = escapeSql($to);
    $ids = [];
    $result = mysqli_query($mysqli, "SELECT timesheet_entry_user_id FROM timesheet_entries WHERE timesheet_entry_date BETWEEN '$from' AND '$to' AND timesheet_entry_minutes > 0
        UNION SELECT timesheet_user_id FROM timesheets WHERE timesheet_period_end >= '$from' AND timesheet_period_start <= '$to' AND timesheet_status <> 'open'");
    while ($row = mysqli_fetch_row($result)) {
        $ids[] = intval($row[0]);
    }
    // Ticket time (a day either side - a reply is dated where its author was), and what they paid for themselves - only for people who keep a
    // timesheet (an API login's or an owner's ticket time is not one)
    $result = mysqli_query($mysqli, "SELECT ticket_reply_by FROM ticket_replies WHERE ticket_reply_created_at BETWEEN DATE_SUB('$from', INTERVAL 1 DAY) AND DATE_ADD('$to', INTERVAL 2 DAY)
            AND ticket_reply_time_worked > '00:00:00' AND ticket_reply_type <> 'Client' AND ticket_reply_by > 0
        UNION SELECT trip_user_id FROM trips WHERE trip_own_vehicle = 1 AND trip_date BETWEEN '$from' AND '$to' AND trip_user_id > 0 AND trip_archived_at IS NULL
        UNION SELECT expense_paid_by FROM expenses WHERE expense_paid_by > 0 AND expense_date BETWEEN '$from' AND '$to' AND expense_archived_at IS NULL");
    while ($row = mysqli_fetch_row($result)) {
        if (!in_array(intval($row[0]), $ids, true) && timesheetPerson($row[0])['keeps']) {
            $ids[] = intval($row[0]);
        }
    }
    return $ids;
}

/** A person's timesheet for a period - the stored row, or an open one not kept yet (timesheet_id 0). */
function timesheetSheet($user_id, array $period) {
    global $mysqli;
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT timesheets.*, user_name AS decided_by_name FROM timesheets LEFT JOIN users ON user_id = timesheet_decided_by
        WHERE timesheet_user_id = " . intval($user_id) . " AND timesheet_period_start = '" . escapeSql($period['start']) . "'"));
    return $row ?: ['timesheet_id' => 0, 'timesheet_user_id' => intval($user_id), 'timesheet_period_start' => $period['start'], 'timesheet_period_end' => $period['end'],
        'timesheet_status' => 'open', 'timesheet_submitted_at' => null, 'timesheet_decided_by' => 0, 'decided_by_name' => null, 'timesheet_decided_at' => null,
        'timesheet_decision_note' => null, 'timesheet_reminded_due_at' => null, 'timesheet_reminded_late_at' => null];
}

/** The stored row, made when it isn't there yet. */
function timesheetSheetSaved($user_id, array $period) {
    global $mysqli;
    mysqli_query($mysqli, "INSERT IGNORE INTO timesheets SET timesheet_user_id = " . intval($user_id) . ", timesheet_period_start = '" . escapeSql($period['start']) . "',
        timesheet_period_end = '" . escapeSql($period['end']) . "'");
    return timesheetSheet($user_id, $period);
}

/** Several people's stored timesheets for one period: user_id => row. */
function timesheetSheets(array $user_ids, array $period) {
    global $mysqli;
    $user_ids = array_filter(array_map('intval', $user_ids));
    $sheets = [];
    if ($user_ids) {
        $result = mysqli_query($mysqli, "SELECT timesheet_id, timesheet_user_id, timesheet_status FROM timesheets WHERE timesheet_period_start = '" . escapeSql($period['start']) . "'
            AND timesheet_user_id IN (" . implode(',', $user_ids) . ")");
        while ($row = mysqli_fetch_assoc($result)) {
            $sheets[intval($row['timesheet_user_id'])] = $row;
        }
    }
    return $sheets;
}

/** A status badge. */
function timesheetBadge($status) {
    [$label, $class] = TIMESHEET_STATUSES[$status] ?? TIMESHEET_STATUSES['open'];
    return '<span class="badge rounded-pill ' . $class . '">' . $label . '</span>';
}

/** The people whose own approver is the signed-in agent. */
function timesheetMyReports() {
    global $session_user_id;
    $ids = [];
    foreach (timesheetPeople() as $user_id => $row) {
        if (intval($row['timesheet_person_approver_id']) === intval($session_user_id) && $user_id !== intval($session_user_id)) {
            $ids[] = $user_id;
        }
    }
    return $ids;
}

/** May the signed-in agent see this person's timesheets? Their own, Timesheets Read, or their approver. */
function timesheetMaySee($user_id) {
    global $session_user_id;
    return intval($user_id) === intval($session_user_id) || timesheetLevel() >= 1 || in_array(intval($user_id), timesheetMyReports(), true);
}

/** May the signed-in agent approve this person's timesheets? Full access, or their approver - their own only with Full. */
function timesheetMayApprove($user_id) {
    global $session_user_id;
    if (intval($user_id) === intval($session_user_id)) {
        return timesheetLevel() >= 3;
    }
    return timesheetLevel() >= 3 || in_array(intval($user_id), timesheetMyReports(), true);
}

/** May the signed-in agent correct this person's hours? Timesheets Modify, or their approver. */
function timesheetMayCorrect($user_id) {
    return timesheetLevel() >= 2 || in_array(intval($user_id), timesheetMyReports(), true);
}

/**
 * The people the signed-in agent may look at: everyone with Timesheets Read, else the people they approve. With a
 * period, people who have left or were left out but have hours in it come too. user_id => row
 */
function timesheetVisibleUsers(?array $period = null) {
    $users = timesheetUsers($period ? timesheetUsersWithActivity($period['start'], $period['end']) : []);
    return timesheetLevel() >= 1 ? $users : array_intersect_key($users, array_flip(timesheetMyReports()));
}

/** Has the period locked itself - the set number of days after it ended? */
function timesheetAutoLocked(array $sheet) {
    $days = timesheetSettings()['lock_days'];
    return $days > 0 && $sheet['timesheet_status'] !== 'approved'
        && timesheetToday($sheet['timesheet_user_id']) > date('Y-m-d', strtotime($sheet['timesheet_period_end'] . " +$days days"));
}

/**
 * Days from $start to $end on a timesheet of this person with one of these statuses: date => status (approved
 * over submitted). $except_start leaves out the timesheet starting that day - the one being worked on - so after
 * the pay period changes, the days of an older one handed in aren't changed from a newer one.
 */
function timesheetLockedDates($user_id, $start, $end, array $statuses, $except_start = null) {
    global $mysqli;
    $locked = [];
    $statuses = array_intersect($statuses, array_keys(TIMESHEET_STATUSES));
    if (!$statuses) {
        return $locked;
    }
    $result = mysqli_query($mysqli, "SELECT timesheet_period_start, timesheet_period_end, timesheet_status FROM timesheets WHERE timesheet_user_id = " . intval($user_id) . "
        AND timesheet_status IN ('" . implode("', '", $statuses) . "') AND timesheet_period_start <= '" . escapeSql($end) . "' AND timesheet_period_end >= '" . escapeSql($start) . "'"
        . ($except_start !== null ? " AND timesheet_period_start <> '" . escapeSql($except_start) . "'" : '') . " ORDER BY timesheet_status = 'approved'");
    while ($row = mysqli_fetch_assoc($result)) {
        foreach (timesheetDateRange(max($row['timesheet_period_start'], $start), min($row['timesheet_period_end'], $end)) as $day) {
            $locked[$day] = $row['timesheet_status'];
        }
    }
    return $locked;
}

/**
 * Can time on $date change for this person from outside their timesheet - a note's time, a ticket deleted? '' or
 * the words for why not: on a submitted or approved timesheet, or one that has closed itself (and the signed-in
 * agent can't correct it). Always '' while timesheets are off or ticket time isn't counted.
 */
function timesheetDayLock($user_id, $date) {
    global $session_user_id;
    if (!moduleOn('timesheets') || !timesheetSettings()['ticket_time'] || !calendarIsDate($date)) {
        return '';
    }
    $held = timesheetLockedDates($user_id, $date, $date, ['submitted', 'approved']);
    if ($held) {
        return $held[$date] === 'approved' ? 'is on an approved timesheet - reopen it first' : 'is on a submitted timesheet - take it back or send it back first';
    }
    $correct = intval($user_id) === intval($session_user_id) ? timesheetLevel() >= 3 : timesheetMayCorrect($user_id);
    return !$correct && timesheetAutoLocked(timesheetSheet($user_id, timesheetPeriodFor($date)))
        ? 'is on a timesheet that closed ' . timesheetSettings()['lock_days'] . ' days after its period ended - ask someone who corrects timesheets' : '';
}

/**
 * Before a note's time changes (agent/post/ticket.php, editing or archiving a reply - $new_time '00:00:00'): once the
 * day it counts on is on a submitted or approved timesheet, or one that closed itself, its time stays. '' or why not.
 */
function timesheetReplyTimeLock($ticket_reply_id, $new_time, $new_work_start = null) {
    global $mysqli;
    if (!moduleOn('timesheets') || !timesheetSettings()['ticket_time']) {
        return '';
    }
    $reply = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply_by, ticket_reply_type, ticket_reply_time_worked, ticket_reply_created_at, ticket_reply_work_start
        FROM ticket_replies WHERE ticket_reply_id = " . intval($ticket_reply_id) . " AND ticket_reply_archived_at IS NULL"));
    if (!$reply || $reply['ticket_reply_type'] === 'Client') {
        return '';
    }
    $old_seconds = ticketTimeSeconds($reply['ticket_reply_time_worked']);
    $new_seconds = ticketTimeSeconds($new_time);
    $old_date = timesheetLocalDate($reply['ticket_reply_by'], $reply['ticket_reply_work_start'] ?: $reply['ticket_reply_created_at']);
    $new_date = $new_work_start ? timesheetLocalDate($reply['ticket_reply_by'], $new_work_start) : $old_date;
    if ($old_seconds === $new_seconds && $old_date === $new_date) {
        return '';
    }
    foreach (array_unique([$old_seconds ? $old_date : '', $new_seconds ? $new_date : '']) as $date) {
        if ($date !== '' && ($why = timesheetDayLock($reply['ticket_reply_by'], $date)) !== '') {
            return 'The time on this note stays ' . $reply['ticket_reply_time_worked'] . ': ' . date('M j', strtotime($date)) . " $why.";
        }
    }
    return '';
}

/**
 * Why a ticket - or all of a client's tickets - can't be deleted for timesheets, or '': ticket time on a submitted
 * timesheet is still worked out from its notes. (An approved period keeps its own copy.) For the pages and the API.
 */
function timesheetDeleteBlocked($ticket_id, $client_id = 0) {
    global $mysqli;
    if (!moduleOn('timesheets') || !timesheetSettings()['ticket_time']) {
        return '';
    }
    $submitted = [];
    $result = mysqli_query($mysqli, "SELECT timesheet_user_id, timesheet_period_start, timesheet_period_end FROM timesheets WHERE timesheet_status = 'submitted'");
    while ($row = mysqli_fetch_assoc($result)) {
        $submitted[intval($row['timesheet_user_id'])][] = $row;
    }
    if (!$submitted) {
        return '';
    }
    $which = intval($client_id) ? 'ticket_client_id = ' . intval($client_id) : 'ticket_id = ' . intval($ticket_id);
    $result = mysqli_query($mysqli, "SELECT ticket_reply_by, ticket_reply_created_at, ticket_reply_work_start, ticket_prefix, ticket_number FROM ticket_replies
        JOIN tickets ON ticket_id = ticket_reply_ticket_id WHERE $which AND ticket_reply_archived_at IS NULL AND ticket_reply_time_worked > '00:00:00'
        AND ticket_reply_type <> 'Client' AND ticket_reply_by IN (" . implode(',', array_keys($submitted)) . ")");
    while ($row = mysqli_fetch_assoc($result)) {
        $user_id = intval($row['ticket_reply_by']);
        $date = timesheetLocalDate($user_id, $row['ticket_reply_work_start'] ?: $row['ticket_reply_created_at']);
        foreach ($submitted[$user_id] as $sheet) {
            if ($date >= $sheet['timesheet_period_start'] && $date <= $sheet['timesheet_period_end']) {
                return 'Not deleted: ticket ' . ticketReference($row) . ' has time on ' . (timesheetUsers([$user_id])[$user_id]['user_name'] ?? 'someone') . "'s timesheet for "
                    . timesheetRangeText($sheet['timesheet_period_start'], $sheet['timesheet_period_end']) . ', which is waiting for approval. Approve it or send it back first.';
            }
        }
    }
    return '';
}

/** May the signed-in agent change this timesheet's hours? '' or why not. */
function timesheetWhyLocked(array $sheet) {
    global $session_user_id;
    $own = intval($sheet['timesheet_user_id']) === intval($session_user_id);
    // Modify corrects other people's timesheets; on your own it takes Full access to get past the locks
    $correct = $own ? timesheetLevel() >= 3 : timesheetMayCorrect($sheet['timesheet_user_id']);
    if ($sheet['timesheet_status'] === 'approved') {
        return 'This period is approved and locked.' . (timesheetMayApprove($sheet['timesheet_user_id']) ? ' Reopen it to change it.' : '');
    }
    if (!$own && !$correct) {
        return 'You can see this timesheet but not change it.';
    }
    if ($own && !$correct && $sheet['timesheet_status'] === 'submitted') {
        return 'Submitted for approval - take it back to change it.';
    }
    if (!$correct && timesheetAutoLocked($sheet)) {
        return 'This period closed ' . timesheetSettings()['lock_days'] . ' days after it ended - ask your manager to change it.';
    }
    return '';
}

/** Can hours go on this date with this code? '' or why not - days still to come, as the setting says ("today" where the person is). */
function timesheetFutureBlock($date, array $code, $user_id) {
    $future = timesheetSettings()['future'];
    if ($date <= timesheetToday($user_id) || $future === 'all' || ($future === 'leave' && $code['charge_code_kind'] === 'leave')) {
        return '';
    }
    return $future === 'leave' ? 'only leave can go on days still to come' : 'hours go on once the day has come';
}

/*
 * ---------- what is on a timesheet ----------
 */

/**
 * What one page or save works out more than once - ticket notes, days, kept figures: the first call for a kind
 * and its arguments runs $make, later ones get its answer. timesheetForget() drops it all, after a write.
 */
function timesheetMemo($kind, array $args, ?callable $make = null) {
    static $memo = [];
    if ($make === null) {
        $memo = [];
        return null;
    }
    $key = $kind . ':' . json_encode($args);
    if (!array_key_exists($key, $memo)) {
        $memo[$key] = $make();
    }
    return $memo[$key];
}

function timesheetForget() {
    timesheetMemo('', []);
}

/** A list of user ids, cleaned and sorted - the memo's key. */
function timesheetIds(array $user_ids) {
    $user_ids = array_values(array_unique(array_filter(array_map('intval', $user_ids))));
    sort($user_ids);
    return $user_ids;
}

/** The pay figures kept on approval: [user_id][date] => ['ca' => bool, 'overtime', 'double', 'meal_premium', 'rest_premium']. */
function timesheetStoredRules(array $user_ids, $from, $to) {
    $user_ids = timesheetIds($user_ids);
    if (!$user_ids) {
        return [];
    }
    return timesheetMemo('rules', [$user_ids, $from, $to], function () use ($user_ids, $from, $to) {
        global $mysqli;
        $values = [];
        $result = mysqli_query($mysqli, "SELECT timesheet_entry_user_id, timesheet_entry_date, timesheet_entry_source, timesheet_entry_minutes FROM timesheet_entries
            WHERE timesheet_entry_user_id IN (" . implode(',', $user_ids) . ") AND timesheet_entry_source IN ('pay_rules', 'overtime', 'double', 'meal_premium', 'rest_premium')
            AND timesheet_entry_date BETWEEN '" . escapeSql($from) . "' AND '" . escapeSql($to) . "'");
        while ($row = mysqli_fetch_row($result)) {
            $values[intval($row[0])][$row[1]][$row[2]] = intval($row[3]);
        }
        $rules = [];
        foreach ($values as $user_id => $dates) {
            foreach ($dates as $date => $v) {
                if (isset($v['pay_rules'])) {
                    $rules[$user_id][$date] = ['ca' => $v['pay_rules'] === 1, 'overtime' => $v['overtime'] ?? 0, 'double' => $v['double'] ?? 0,
                        'meal_premium' => $v['meal_premium'] ?? 0, 'rest_premium' => $v['rest_premium'] ?? 0];
                }
            }
        }
        return $rules;
    });
}

/** Hours on charge codes: [user_id][date][charge_code_id] => ['minutes', 'note']. */
function timesheetEntries(array $user_ids, $from, $to) {
    global $mysqli;
    $user_ids = timesheetIds($user_ids);
    $entries = [];
    if ($user_ids) {
        $result = mysqli_query($mysqli, "SELECT timesheet_entry_user_id, timesheet_entry_date, timesheet_entry_charge_code_id, timesheet_entry_minutes, timesheet_entry_note FROM timesheet_entries
            WHERE timesheet_entry_source = 'manual' AND timesheet_entry_user_id IN (" . implode(',', $user_ids) . ") AND timesheet_entry_date BETWEEN '" . escapeSql($from) . "' AND '" . escapeSql($to) . "'");
        while ($row = mysqli_fetch_row($result)) {
            $entries[intval($row[0])][$row[1]][intval($row[2])] = ['minutes' => intval($row[3]), 'note' => $row[4]];
        }
    }
    return $entries;
}

/**
 * SQL for "this ticket's time is billable": all ticket time, tickets marked billable, or tickets for a client -
 * never our own work's: an internal ticket's, which there's no one to bill for, or one on your own company's
 * client record (functions/ticket_internal.php).
 */
function timesheetBillableSql($rule) {
    return '(' . ($rule === 'flag' ? 'ticket_billable = 1' : ($rule === 'client' ? 'ticket_client_id > 0' : '1 = 1')) . ' AND ticket_internal = 0' . clientNotOwnSql('ticket_client_id') . ')';
}

/**
 * Notes with time worked by these people that count on $from - $to, oldest first: on the day the work was done
 * (the note's start), else the day it was posted - where the person is. Each: user_id, date, reply_id, ticket_id,
 * ticket_prefix, ticket_number, subject, client_id, client_name, billable, seconds, start / end ('Y-m-d H:i:s' on the
 * person's clock, or null for a note without them - taken as ending when it was posted).
 */
function timesheetReplyRows(array $user_ids, $from, $to) {
    $user_ids = timesheetIds($user_ids);
    if (!$user_ids || !timesheetSettings()['ticket_time']) {
        return [];
    }
    return timesheetMemo('replies', [$user_ids, $from, $to], function () use ($user_ids, $from, $to) {
        global $mysqli;
        $where = "ticket_reply_archived_at IS NULL AND ticket_reply_type <> 'Client' AND ticket_reply_time_worked > '00:00:00' AND ticket_reply_by IN (" . implode(',', $user_ids) . ")";
        // Two days either side, for people in other time zones - each part on its own index
        $wide_from = escapeSql(date('Y-m-d', strtotime("$from -2 days")) . ' 00:00:00');
        $wide_to = escapeSql(date('Y-m-d', strtotime("$to +3 days")) . ' 00:00:00');
        $columns = "ticket_reply_id, ticket_reply_by, ticket_reply_created_at, ticket_reply_work_start, ticket_reply_work_end, TIME_TO_SEC(ticket_reply_time_worked) AS seconds,
            IF(" . timesheetBillableSql(timesheetSettings()['billable']) . ", 1, 0) AS billable, ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_client_id, client_name";
        $from_sql = "FROM ticket_replies JOIN tickets ON ticket_id = ticket_reply_ticket_id LEFT JOIN clients ON client_id = ticket_client_id";
        $result = mysqli_query($mysqli, "SELECT $columns, ticket_reply_created_at AS sort_at $from_sql
                WHERE $where AND ticket_reply_work_start IS NULL AND ticket_reply_created_at >= '$wide_from' AND ticket_reply_created_at < '$wide_to'
            UNION ALL SELECT $columns, ticket_reply_work_start AS sort_at $from_sql
                WHERE $where AND ticket_reply_work_start >= '$wide_from' AND ticket_reply_work_start < '$wide_to'
            ORDER BY sort_at, ticket_reply_id");
        $rows = [];
        while ($row = mysqli_fetch_assoc($result)) {
            $user_id = intval($row['ticket_reply_by']);
            $date = timesheetLocalDate($user_id, $row['ticket_reply_work_start'] ?: $row['ticket_reply_created_at']);
            if ($date < $from || $date > $to) {
                continue;
            }
            $zone = timezoneOwn($user_id);
            $local = function ($value) use ($zone) {
                return $value && $zone !== '' ? timezoneConvert($value, timezoneCompany(), $zone) : $value;
            };
            $rows[] = [
                'user_id' => $user_id, 'date' => $date, 'reply_id' => intval($row['ticket_reply_id']), 'ticket_id' => intval($row['ticket_id']),
                'ticket_prefix' => $row['ticket_prefix'], 'ticket_number' => $row['ticket_number'], 'subject' => (string) $row['ticket_subject'],
                'client_id' => intval($row['ticket_client_id']), 'client_name' => (string) $row['client_name'], 'billable' => intval($row['billable']),
                'seconds' => intval($row['seconds']), 'start' => $local($row['ticket_reply_work_start']), 'end' => $local($row['ticket_reply_work_end']),
            ];
        }
        return $rows;
    });
}

/** Minutes rounded to the nearest 6, 15 or 30 when set (each day's ticket time). */
function timesheetRound($minutes) {
    $step = timesheetSettings()['rounding'];
    return $step ? (int) (round($minutes / $step) * $step) : (int) round($minutes);
}

/**
 * Ticket time for timesheets: [user_id][date] => ['billable', 'other'] - from the notes as they are now, and on an
 * approved period what it kept (with 'approved' => true, its 'auto_lost' when kept, its 'break_paid', and
 * 'unallocated' => [charge_code_id => minutes]).
 */
function timesheetTicketMinutes(array $user_ids, $from, $to) {
    $user_ids = timesheetIds($user_ids);
    return timesheetMemo('tickets', [$user_ids, $from, $to], function () use ($user_ids, $from, $to) {
        global $mysqli;
        $minutes = timesheetTicketMinutesLive($user_ids, $from, $to);
        if (!$user_ids) {
            return $minutes;
        }
        $result = mysqli_query($mysqli, "SELECT timesheet_user_id, timesheet_period_start, timesheet_period_end, EXISTS (SELECT 1 FROM timesheet_entries
                WHERE timesheet_entry_user_id = timesheet_user_id AND timesheet_entry_source = 'auto_lost' AND timesheet_entry_date BETWEEN timesheet_period_start AND timesheet_period_end)
            FROM timesheets WHERE timesheet_status = 'approved' AND timesheet_user_id IN (" . implode(',', $user_ids) . ")
            AND timesheet_period_end >= '" . escapeSql($from) . "' AND timesheet_period_start <= '" . escapeSql($to) . "'");
        $approved = [];
        while ($row = mysqli_fetch_row($result)) {
            $u = intval($row[0]);
            foreach (timesheetDateRange(max($from, $row[1]), min($to, $row[2])) as $date) {
                $minutes[$u][$date] = ['billable' => 0, 'other' => 0, 'break_paid' => 0, 'approved' => true] + ($row[3] ? ['auto_lost' => 0] : []);
                $approved[$u][$date] = true;
            }
        }
        if (!$approved) {
            return $minutes;
        }
        $keys = ['ticket_billable' => 'billable', 'ticket_other' => 'other', 'auto_lost' => 'auto_lost', 'break_paid' => 'break_paid'];
        $result = mysqli_query($mysqli, "SELECT timesheet_entry_user_id, timesheet_entry_date, timesheet_entry_source, timesheet_entry_charge_code_id, timesheet_entry_minutes FROM timesheet_entries
            WHERE timesheet_entry_user_id IN (" . implode(',', array_keys($approved)) . ") AND timesheet_entry_source IN ('ticket_billable', 'ticket_other', 'auto_lost', 'break_paid', 'unallocated')
            AND timesheet_entry_date BETWEEN '" . escapeSql($from) . "' AND '" . escapeSql($to) . "'");
        while ($row = mysqli_fetch_row($result)) {
            $u = intval($row[0]);
            if (!isset($approved[$u][$row[1]])) {
                continue;
            }
            if ($row[2] === 'unallocated') {
                $minutes[$u][$row[1]]['unallocated'][intval($row[3])] = intval($row[4]);
            } else {
                $minutes[$u][$row[1]][$keys[$row[2]]] = intval($row[4]);
            }
        }
        return $minutes;
    });
}

/** Ticket time from the notes as they are now: [user_id][date] => ['billable', 'other'] minutes, rounded a day at a time. */
function timesheetTicketMinutesLive(array $user_ids, $from, $to) {
    $seconds = [];
    foreach (timesheetReplyRows($user_ids, $from, $to) as $row) {
        $key = $row['billable'] ? 'b' : 'o';
        $seconds[$row['user_id']][$row['date']][$key] = ($seconds[$row['user_id']][$row['date']][$key] ?? 0) + $row['seconds'];
    }
    $minutes = [];
    foreach ($seconds as $user_id => $days) {
        foreach ($days as $date => $sum) {
            $minutes[$user_id][$date] = ['billable' => timesheetRound(($sum['b'] ?? 0) / 60), 'other' => timesheetRound(($sum['o'] ?? 0) / 60)];
        }
    }
    return $minutes;
}

/**
 * Each person's days: [user_id][date] => minutes of billable, other (ticket time), work, lost, auto_lost (a finished
 * day's normal hours nothing accounts for, when the setting is on - lost time, unpaid unless set paid), leave_paid,
 * leave_unpaid, unpaid_work, break (lunch and the like), break_code_paid, break_paid, and codes => [charge_code_id =>
 * minutes]. California days (ca true) also: clocked (the typed times - the hours worked), unallocated (clocked time on
 * no ticket or code), filled ([charge_code_id => minutes] of it put on the default code), meal_premium, rest_premium.
 */
function timesheetDays(array $user_ids, $from, $to) {
    $user_ids = timesheetIds($user_ids);
    return timesheetMemo('days', [$user_ids, $from, $to], function () use ($user_ids, $from, $to) {
        $codes = timesheetCodes(true);
        $entries = timesheetEntries($user_ids, $from, $to);
        $tickets = timesheetTicketMinutes($user_ids, $from, $to);
        $ca_days = timesheetCaDays($user_ids, $from, $to);
        $settings = timesheetSettings();
        $fill_code = timesheetUnallocatedCode();
        $blank = ['billable' => 0, 'other' => 0, 'work' => 0, 'lost' => 0, 'auto_lost' => 0, 'leave_paid' => 0, 'leave_unpaid' => 0, 'unpaid_work' => 0,
            'break' => 0, 'break_code_paid' => 0, 'break_paid' => 0, 'codes' => [], 'ca' => false, 'clocked' => 0, 'unallocated' => 0, 'filled' => [],
            'meal_premium' => 0, 'rest_premium' => 0];
        $days = [];
        foreach ($user_ids as $user_id) {
            $days[$user_id] = [];
            $started = timesheetStartDate($user_id);
            $ended = timesheetEndDate($user_id);
            $today = timesheetToday($user_id);
            foreach (timesheetDateRange($from, $to) as $date) {
                $d = $blank;
                $t = $tickets[$user_id][$date] ?? [];
                $d['billable'] = $t['billable'] ?? 0;
                $d['other'] = $t['other'] ?? 0;
                $d['break_paid'] = intval($t['break_paid'] ?? 0);
                foreach ($entries[$user_id][$date] ?? [] as $code_id => $entry) {
                    $m = $entry['minutes'];
                    $code = $codes[$code_id] ?? ['charge_code_kind' => 'work', 'charge_code_paid' => 1];
                    $paid = intval($code['charge_code_paid']) === 1;
                    $d['codes'][$code_id] = $m;
                    if ($code['charge_code_kind'] === 'leave') {
                        $d[$paid ? 'leave_paid' : 'leave_unpaid'] += $m;
                    } elseif ($code['charge_code_kind'] === 'break') {
                        $d['break'] += $m;
                        $d['break_code_paid'] += $paid ? $m : 0;
                    } else {
                        $d[$code['charge_code_kind'] === 'lost' ? 'lost' : 'work'] += $m;
                        $d['unpaid_work'] += $paid ? 0 : $m;
                    }
                }
                if (isset($t['auto_lost'])) {
                    $d['auto_lost'] = $t['auto_lost'];
                } elseif ($settings['auto_lost'] && $date < $today && $date >= $started && ($ended === '' || $date <= $ended)) {
                    // Lunch and breaks are accounted for - they aren't lost time
                    $accounted = $d['billable'] + $d['other'] + $d['work'] + $d['lost'] + $d['leave_paid'] + $d['leave_unpaid'] + $d['break'] + $d['break_paid'];
                    $d['auto_lost'] = max(0, timesheetExpected($user_id, $date) - $accounted);
                }
                $d['lost'] += $d['auto_lost'];
                $d['unpaid_work'] += $settings['auto_lost_paid'] ? 0 : $d['auto_lost'];
                if (isset($ca_days[$user_id][$date])) {
                    // Every minute between start and end is worked and paid - no unaccounted time, no unpaid work codes, and breaks are inside the times
                    $c = $ca_days[$user_id][$date];
                    $d['lost'] -= $d['auto_lost'];
                    $d['auto_lost'] = $d['unpaid_work'] = $d['break_paid'] = $d['break_code_paid'] = 0;
                    $d['ca'] = true;
                    $d['clocked'] = $c['clocked'];
                    $d['unallocated'] = max(0, $c['clocked'] - ($d['billable'] + $d['other'] + $d['work'] + $d['lost']));
                    $approved_day = !empty($t['approved']);
                    // Onto the default code: as kept on an approved day, else the code set now - up to its daily limit
                    $fills = $approved_day ? ($t['unallocated'] ?? []) : ($fill_code ? [intval($fill_code['charge_code_id']) => $d['unallocated']] : []);
                    foreach ($fills as $code_id => $m) {
                        $m = min($m, $d['unallocated']);
                        $max = intval($codes[$code_id]['charge_code_daily_max'] ?? 0);
                        if ($max > 0 && !$approved_day) {
                            $m = min($m, max(0, $max - ($d['codes'][$code_id] ?? 0)));
                        }
                        if ($m <= 0) {
                            continue;
                        }
                        $d[($codes[$code_id]['charge_code_kind'] ?? 'work') === 'lost' ? 'lost' : 'work'] += $m;
                        $d['codes'][$code_id] = ($d['codes'][$code_id] ?? 0) + $m;
                        $d['filled'][$code_id] = $m;
                        $d['unallocated'] -= $m;
                    }
                    $d['meal_premium'] = $c['meal_premium'];
                    $d['rest_premium'] = $c['rest_premium'];
                }
                $days[$user_id][$date] = $d;
            }
        }
        return $days;
    });
}

/** A day's paid hours worked, from timesheetDays() - paid breaks count (short breaks are work time). */
function timesheetDayWorked(array $d) {
    return $d['ca'] ? $d['clocked'] : $d['billable'] + $d['other'] + $d['work'] + $d['lost'] - $d['unpaid_work'] + $d['break_paid'] + $d['break_code_paid'];
}

/**
 * Totals over dates: user_id => minutes of billable, other, codes [charge_code_id => minutes], work, lost, auto_lost,
 * leave_paid, leave (paid and unpaid), unpaid, worked (no breaks), break, break_paid, paid, total, overtime, double,
 * regular, and on California days clocked, unallocated, not_clocked (ticket or code time outside the typed times -
 * not worked), meal_premium and rest_premium, accounted (worked plus not_clocked), ca (any California day).
 * Overtime (hourly people, when set): over the daily limit each day, then the hours past the weekly limit going
 * through each week a day at a time - a week across two pay periods splits its overtime by date. Approved days keep
 * the overtime, double time and premiums they were approved with.
 */
function timesheetTotals(array $user_ids, $from, $to) {
    $all_days = timesheetDays($user_ids, timesheetWeekStart($from), $to);
    $stored = timesheetStoredRules($user_ids, $from, $to);
    $totals = [];
    foreach (timesheetIds($user_ids) as $user_id) {
        $t = ['billable' => 0, 'other' => 0, 'codes' => [], 'work' => 0, 'lost' => 0, 'auto_lost' => 0, 'leave_paid' => 0, 'unpaid' => 0, 'overtime' => 0, 'double' => 0,
            'break' => 0, 'break_paid' => 0, 'clocked' => 0, 'unallocated' => 0, 'not_clocked' => 0, 'meal_premium' => 0, 'rest_premium' => 0, 'ca' => false];
        $ca_adjust = $leave_unpaid = $unpaid_work = 0;
        foreach ($all_days[$user_id] ?? [] as $date => $d) {
            if ($date < $from) {
                continue;
            }
            foreach (['billable', 'other', 'work', 'lost', 'auto_lost', 'leave_paid', 'clocked', 'unallocated', 'meal_premium', 'rest_premium', 'break'] as $key) {
                $t[$key] += $d[$key];
            }
            foreach ($d['codes'] as $code_id => $m) {
                $t['codes'][$code_id] = ($t['codes'][$code_id] ?? 0) + $m;
            }
            $leave_unpaid += $d['leave_unpaid'];
            $unpaid_work += $d['unpaid_work'];
            $t['break_paid'] += $d['break_paid'] + $d['break_code_paid'];
            if ($d['ca']) {
                $on_codes = $d['billable'] + $d['other'] + $d['work'] + $d['lost'];
                $ca_adjust += $d['clocked'] - $on_codes;
                $t['not_clocked'] += max(0, $on_codes - $d['clocked']);
                $t['ca'] = true;
            }
        }
        $t['unpaid'] = $leave_unpaid + $unpaid_work;
        $t['worked'] = $t['billable'] + $t['other'] + $t['work'] + $t['lost'] + $ca_adjust;
        $t['accounted'] = $t['worked'] + $t['not_clocked'];
        $t['leave'] = $t['leave_paid'] + $leave_unpaid;
        $t['paid'] = $t['worked'] - $unpaid_work + $t['leave_paid'] + $t['break_paid'];
        $t['total'] = $t['worked'] + $t['leave'] + $t['break_paid'];
        $split = timesheetOvertimeSplit($user_id, $all_days[$user_id] ?? [], timesheetCaOn($user_id, $to));
        foreach (array_keys($all_days[$user_id] ?? []) as $date) {
            if ($date >= $from) {
                $day = $stored[$user_id][$date] ?? $split[$date] ?? ['overtime' => 0, 'double' => 0];
                $t['overtime'] += $day['overtime'];
                $t['double'] += $day['double'];
            }
        }
        $t['regular'] = $t['paid'] - $t['overtime'] - $t['double'];
        $totals[$user_id] = $t;
    }
    return $totals;
}

/**
 * Overtime and double time each day as worked out now: date => ['overtime', 'double'], for a person's days from
 * timesheetDays() starting on the first day of a week. On California rules ($ca) California's; otherwise the daily
 * and weekly limits, for hourly people only.
 */
function timesheetOvertimeSplit($user_id, array $days, $ca) {
    $settings = timesheetSettings();
    $split = [];
    if ($ca) {
        foreach (timesheetCaOvertime(array_map('timesheetDayWorked', $days)) as $date => $day) {
            $split[$date] = ['overtime' => $day['overtime'], 'double' => $day['double']];
        }
    } elseif (($settings['ot_day'] || $settings['ot_week']) && timesheetPerson($user_id)['pay_type'] === 'hourly') {
        $week_regular = [];
        foreach ($days as $date => $d) {
            $worked = timesheetDayWorked($d);
            $over = $settings['ot_day'] ? max(0, $worked - $settings['ot_day']) : 0;
            if ($settings['ot_week']) {
                $week = timesheetWeekStart($date);
                $so_far = $week_regular[$week] ?? 0;
                $regular = $worked - $over;
                $over += max(0, $so_far + $regular - $settings['ot_week']) - max(0, $so_far - $settings['ot_week']);
                $week_regular[$week] = $so_far + $regular;
            }
            $split[$date] = ['overtime' => $over, 'double' => 0];
        }
    }
    return $split;
}

/** "62%" of the hours on the sheet on billable tickets, or '-'. */
function timesheetBillableShare(array $t) {
    $of = $t['accounted'] ?? $t['worked'];
    return $of > 0 ? round($t['billable'] / $of * 100) . '%' : '-';
}

/** A day's tickets with time on them, most time first: ticket rows with 'minutes', 'billable', 'client_name'. */
function timesheetDayTickets($user_id, $date) {
    $tickets = [];
    foreach (timesheetReplyRows([$user_id], $date, $date) as $row) {
        $id = $row['ticket_id'];
        $tickets[$id] = ['ticket_id' => $id, 'ticket_prefix' => $row['ticket_prefix'], 'ticket_number' => $row['ticket_number'], 'ticket_subject' => $row['subject'],
            'ticket_client_id' => $row['client_id'], 'client_name' => $row['client_name'], 'billable' => $row['billable'],
            'seconds' => $row['seconds'] + intval($tickets[$id]['seconds'] ?? 0)];
    }
    usort($tickets, function ($a, $b) {
        return $b['seconds'] <=> $a['seconds'];
    });
    foreach ($tickets as &$row) {
        $row['minutes'] = (int) round($row['seconds'] / 60);
    }
    unset($row);
    return $tickets;
}

/** The answers a person gave about their days - [user_id][date] => ['meal1', 'meal2', 'rest_missed'] (timesheet_days). */
function timesheetDayAnswers(array $user_ids, $from, $to) {
    global $mysqli;
    $user_ids = timesheetIds($user_ids);
    $answers = [];
    if ($user_ids) {
        $result = mysqli_query($mysqli, "SELECT timesheet_day_user_id, timesheet_day_date, timesheet_day_meal1, timesheet_day_meal2, timesheet_day_rest_missed FROM timesheet_days
            WHERE timesheet_day_user_id IN (" . implode(',', $user_ids) . ") AND timesheet_day_date BETWEEN '" . escapeSql($from) . "' AND '" . escapeSql($to) . "'");
        while ($row = mysqli_fetch_row($result)) {
            $answers[intval($row[0])][$row[1]] = ['meal1' => (string) $row[2], 'meal2' => (string) $row[3], 'rest_missed' => intval($row[4])];
        }
    }
    return $answers;
}

/** "I could not take a rest break this day" - the person's own answer about a day that has come. On California days it owes a premium hour. */
function timesheetRestMissedSave($user_id, $date, $missed) {
    global $mysqli, $session_user_id;
    $user_id = intval($user_id);
    if ($user_id !== intval($session_user_id) || !calendarIsDate($date) || $date > timesheetToday($user_id)) {
        return false;
    }
    $rest = $missed ? 1 : 0;
    if (intval(timesheetDayAnswers([$user_id], $date, $date)[$user_id][$date]['rest_missed'] ?? 0) === $rest) {
        return false;
    }
    $set = "timesheet_day_rest_missed = $rest, timesheet_day_updated_by = $user_id";
    mysqli_query($mysqli, "INSERT INTO timesheet_days SET timesheet_day_user_id = $user_id, timesheet_day_date = '" . escapeSql($date) . "', $set ON DUPLICATE KEY UPDATE $set");
    timesheetForget();
    return true;
}

/*
 * ---------- mileage and purchases ----------
 * What a person paid for themselves, beside their hours: trips in their own vehicle (Trips) and expenses paid
 * personally by them (Expenses). ITFlow pays them back - a trip by Pay Mileage, which makes a mileage expense paid
 * personally, and those expenses by Reimburse - so this only shows where each stands.
 */

/**
 * user_id => ['miles', 'mileage' (still to pay at the rate, or as claimed), 'purchases', 'owed', 'paid_back', 'items' =>
 * [date, kind mileage | purchase, what, amount, state to_claim | to_reimburse | paid_back, url]].
 */
function timesheetPayBack(array $user_ids, $from, $to) {
    global $mysqli;
    $user_ids = timesheetIds($user_ids);
    $out = [];
    if (!$user_ids || !moduleOn('accounting')) {
        return $out;
    }
    $in = implode(',', $user_ids);
    $from_sql = escapeSql($from);
    $to_sql = escapeSql($to);
    $rate = tripRules()['rate'];
    $add = function ($user_id, array $item) use (&$out) {
        $o = &$out[$user_id];
        $o = ($o ?? ['miles' => 0.0, 'mileage' => 0.0, 'purchases' => 0.0, 'owed' => 0.0, 'paid_back' => 0.0, 'items' => []]);
        $o['items'][] = $item;
        $o[$item['kind'] === 'mileage' ? 'mileage' : 'purchases'] += $item['amount'];
        $o[$item['state'] === 'paid_back' ? 'paid_back' : 'owed'] += $item['amount'];
        $o['miles'] += $item['miles'] ?? 0;
        unset($o);
    };
    if (moduleOn('trips')) {
        // A claimed trip is worth its share of its mileage expense - the miles at the rate it was paid at
        $result = mysqli_query($mysqli, "SELECT trip_id, trip_user_id, trip_date, trip_purpose, trip_destination, trip_miles, trip_expense_id, expense_amount, expense_reimbursement_id,
                (SELECT SUM(t2.trip_miles) FROM trips t2 WHERE t2.trip_expense_id = trips.trip_expense_id) AS claim_miles
            FROM trips LEFT JOIN expenses ON trip_expense_id > 0 AND expense_id = trip_expense_id
            WHERE trip_own_vehicle = 1 AND trip_archived_at IS NULL AND trip_miles > 0 AND trip_user_id IN ($in) AND trip_date BETWEEN '$from_sql' AND '$to_sql' ORDER BY trip_date, trip_id");
        while ($row = mysqli_fetch_assoc($result)) {
            $miles = floatval($row['trip_miles']);
            $claimed = intval($row['trip_expense_id']) > 0 && $row['expense_amount'] !== null;
            $amount = $claimed && floatval($row['claim_miles']) > 0 ? round(floatval($row['expense_amount']) * $miles / floatval($row['claim_miles']), 2) : round($miles * $rate, 2);
            $add(intval($row['trip_user_id']), ['date' => $row['trip_date'], 'kind' => 'mileage', 'miles' => $miles, 'amount' => $amount,
                'what' => tripDistanceText($miles) . ' - ' . trim($row['trip_purpose'] ?: $row['trip_destination']),
                'state' => !$claimed ? 'to_claim' : (intval($row['expense_reimbursement_id']) ? 'paid_back' : 'to_reimburse'), 'url' => '/agent/trips.php']);
        }
    }
    // Expenses paid personally - not the mileage expenses Pay Mileage made, which are the trips above
    $result = mysqli_query($mysqli, "SELECT expense_id, expense_paid_by, expense_date, expense_description, expense_amount, expense_reimbursement_id, vendor_name FROM expenses
        LEFT JOIN vendors ON vendor_id = expense_vendor_id
        WHERE expense_paid_by IN ($in) AND expense_archived_at IS NULL AND expense_date BETWEEN '$from_sql' AND '$to_sql'
        AND NOT EXISTS (SELECT 1 FROM trips WHERE trip_expense_id = expense_id) ORDER BY expense_date, expense_id");
    while ($row = mysqli_fetch_assoc($result)) {
        $add(intval($row['expense_paid_by']), ['date' => $row['expense_date'], 'kind' => 'purchase', 'amount' => floatval($row['expense_amount']),
            'what' => trim(($row['vendor_name'] ? $row['vendor_name'] . ' - ' : '') . strip_tags((string) $row['expense_description'])),
            'state' => intval($row['expense_reimbursement_id']) ? 'paid_back' : 'to_reimburse', 'url' => '/agent/expenses.php']);
    }
    return $out;
}

/** Where a paid-back item stands, in words. */
function timesheetPayBackState($state) {
    return ['to_claim' => 'To pay back (Trips)', 'to_reimburse' => 'To reimburse (Expenses)', 'paid_back' => 'Paid back'][$state] ?? $state;
}

/** The timesheet page's box of what the person paid for themselves in the period - '' when nothing. */
function timesheetPayBackBox($user_id, array $period) {
    $pay = timesheetPayBack([$user_id], $period['start'], $period['end'])[intval($user_id)] ?? null;
    if (!$pay) {
        return '';
    }
    $html = '<div class="card mb-3"><div class="card-header py-2 d-flex align-items-center"><strong class="me-auto"><i class="fas fa-fw fa-receipt me-2"></i>Paid for themselves</strong>'
        . '<span class="small text-body-secondary">' . escapeHtml(billingMoney($pay['owed'])) . ' to pay back</span></div><ul class="list-group list-group-flush small">';
    foreach ($pay['items'] as $item) {
        $html .= '<li class="list-group-item d-flex gap-2"><span class="text-nowrap text-body-secondary">' . date('M j', strtotime($item['date'])) . '</span>'
            . '<span class="flex-grow-1 min-w-0"><span class="d-block text-truncate"><i class="fas fa-fw ' . ($item['kind'] === 'mileage' ? 'fa-route' : 'fa-shopping-cart') . ' me-1 text-body-secondary"></i>'
            . escapeHtml($item['what']) . '</span><span class="' . ($item['state'] === 'paid_back' ? 'text-success' : 'text-warning-emphasis') . '">' . escapeHtml(timesheetPayBackState($item['state'])) . '</span></span>'
            . '<span class="text-nowrap">' . escapeHtml(billingMoney($item['amount'])) . '</span></li>';
    }
    return $html . '</ul><div class="card-footer small text-body-secondary py-2">Their own-vehicle trips and expenses they paid personally. They are paid back in Trips and Expenses.</div></div>';
}

/*
 * ---------- changing a timesheet ----------
 */

/** Who is doing it, for logs and notifications ($session_name is kept SQL-escaped). */
function timesheetWho() {
    global $session_name;
    return stripslashes((string) ($session_name ?? ''));
}

/** One change to a timesheet at a time - a save, a submit and a decision: the lock's name, or '' when someone else has it. */
function timesheetLock($user_id, $start, $timeout = 15) {
    global $mysqli;
    $name = 'itflow_timesheet_' . intval($user_id) . '_' . preg_replace('/\D/', '', (string) $start);
    return intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT GET_LOCK('$name', " . intval($timeout) . ")"))[0] ?? 0) === 1 ? $name : '';
}

function timesheetUnlock($name) {
    global $mysqli;
    if ($name !== '') {
        mysqli_query($mysqli, "SELECT RELEASE_LOCK('" . escapeSql($name) . "')");
    }
}

/**
 * Save hours: $cells[date][charge_code_id] = hours text, $notes[date][charge_code_id] = a note. [ok, message].
 * Checked: dates in the period (not ones another handed-in timesheet holds), codes the person may use (or already
 * has hours on), a day at most 24 hours with its ticket time, a code's daily limit and note, days still to come,
 * and leave balances that can't go below zero.
 */
function timesheetSaveCells(array $sheet, array $period, array $cells, array $notes = []) {
    global $mysqli, $session_user_id;
    $user_id = intval($sheet['timesheet_user_id']);
    $codes = timesheetCodes(true);
    $allowed = timesheetCodesFor($user_id);
    $dates = array_diff_key(array_flip(timesheetDates($period)), timesheetLockedDates($user_id, $period['start'], $period['end'], ['submitted', 'approved'], $period['start']));
    $tickets = timesheetTicketMinutes([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $current = timesheetEntries([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $wanted = [];
    $problems = [];
    foreach ($cells as $date => $by_code) {
        if (!isset($dates[$date]) || !is_array($by_code)) {
            continue;
        }
        foreach ($by_code as $code_id => $text) {
            $code_id = intval($code_id);
            $had = $current[$date][$code_id] ?? null;
            if (!isset($codes[$code_id]) || (!isset($allowed[$code_id]) && !$had)) {
                continue;
            }
            $code = $codes[$code_id];
            $label = date('M j', strtotime($date)) . ' ' . $code['charge_code_name'];
            $minutes = timesheetParseHours($text);
            $note = trim((string) ($notes[$date][$code_id] ?? ($had['note'] ?? '')));
            if ($minutes === null || $minutes > 1440) {
                $problems[] = "$label: use e.g. 7.5 or 7:30";
                continue;
            }
            $was = intval($had['minutes'] ?? 0);
            // An archived code, or one no longer given to their role, keeps what it had but takes nothing new
            if (($code['charge_code_archived_at'] !== null || !isset($allowed[$code_id])) && $minutes > $was) {
                continue;
            }
            if ($minutes > $was && ($why = timesheetFutureBlock($date, $code, $user_id)) !== '') {
                $problems[] = "$label: $why";
                continue;
            }
            if ($minutes && intval($code['charge_code_daily_max']) > 0 && $minutes > intval($code['charge_code_daily_max'])) {
                $problems[] = "$label: at most " . timesheetHours($code['charge_code_daily_max'], false) . ' hours a day';
                continue;
            }
            if ($minutes && intval($code['charge_code_note_required']) && $note === '') {
                $problems[] = "$label: needs a note";
                continue;
            }
            $wanted[$date][$code_id] = [$minutes, mb_substr($note, 0, 255)];
        }
    }
    if ($problems) {
        return [false, 'Not saved - ' . implode('; ', array_slice($problems, 0, 4)) . (count($problems) > 4 ? ' (and ' . (count($problems) - 4) . ' more)' : '') . '.'];
    }
    $leave_wanted = [];
    foreach ($wanted as $date => $by_code) {
        foreach ($by_code as $code_id => [$minutes]) {
            $leave_wanted[$date][$code_id] = $minutes;
        }
    }
    if (($short = leaveCheckSave($user_id, $leave_wanted, $current)) !== '') {
        return [false, "Not saved - $short."];
    }
    foreach ($wanted as $date => $by_code) {
        $day = array_sum(array_column($by_code, 0)) + ($tickets[$date]['billable'] ?? 0) + ($tickets[$date]['other'] ?? 0);
        foreach ($current[$date] ?? [] as $code_id => $entry) {
            $day += isset($by_code[$code_id]) ? 0 : $entry['minutes'];
        }
        if ($day > 1440) {
            return [false, 'Not saved - ' . date('M j', strtotime($date)) . ' adds up to more than 24 hours.'];
        }
    }
    $changed = 0;
    $closure_code = timesheetClosureCode($user_id);
    foreach ($wanted as $date => $by_code) {
        foreach ($by_code as $code_id => [$minutes, $note]) {
            $had = $current[$date][$code_id] ?? null;
            if (intval($had['minutes'] ?? 0) === $minutes && (!$minutes || (string) ($had['note'] ?? '') === $note)) {
                continue;
            }
            $where = "timesheet_entry_user_id = $user_id AND timesheet_entry_date = '" . escapeSql($date) . "' AND timesheet_entry_charge_code_id = $code_id AND timesheet_entry_source = 'manual'";
            $note_sql = $note === '' ? 'NULL' : "'" . escapeSql($note) . "'";
            if ($minutes === 0 && $had && $closure_code && intval($closure_code['charge_code_id']) === $code_id && timesheetClosure($date) !== '') {
                // A closure day's hours cleared stay as a 0, so they aren't filled in again
                mysqli_query($mysqli, "UPDATE timesheet_entries SET timesheet_entry_minutes = 0, timesheet_entry_note = $note_sql, timesheet_entry_updated_by = " . intval($session_user_id) . " WHERE $where");
            } elseif ($minutes === 0) {
                mysqli_query($mysqli, "DELETE FROM timesheet_entries WHERE $where");
            } else {
                mysqli_query($mysqli, "INSERT INTO timesheet_entries SET timesheet_entry_user_id = $user_id, timesheet_entry_date = '" . escapeSql($date) . "', timesheet_entry_charge_code_id = $code_id,
                    timesheet_entry_source = 'manual', timesheet_entry_minutes = $minutes, timesheet_entry_note = $note_sql, timesheet_entry_updated_by = " . intval($session_user_id) . "
                    ON DUPLICATE KEY UPDATE timesheet_entry_minutes = $minutes, timesheet_entry_note = $note_sql, timesheet_entry_updated_by = " . intval($session_user_id));
            }
            $changed++;
        }
    }
    if ($changed) {
        timesheetForget();
        // Signed (California): the signature no longer covers these hours - they sign again
        timesheetCaChangedAfterSigning($sheet, $period);
    }
    $typed = $changed;
    $changed += timesheetFillClosures($user_id, $period);
    if ($changed) {
        $sheet = timesheetSheetSaved($user_id, $period);
        if ($typed && $user_id !== intval($session_user_id)) {
            logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . " changed $typed entr" . ($typed === 1 ? 'y' : 'ies') . ' on the timesheet of ' . timesheetUserName($user_id) . ' for ' . $period['label']), 0, $sheet['timesheet_id']);
            timesheetNotifyChanged($user_id, $period, intval($sheet['timesheet_id']));
        }
    }
    return [true, $changed ? 'Timesheet saved' : 'Nothing changed'];
}

/** A person's name, for logs and messages. */
function timesheetUserName($user_id) {
    return timesheetUsers([$user_id], true)[intval($user_id)]['user_name'] ?? 'user ' . intval($user_id);
}

/** Tell a person someone changed their hours - once an hour while someone works on their timesheet (the day panel saves as it's typed). */
function timesheetNotifyChanged($user_id, array $period, $timesheet_id) {
    global $mysqli;
    $text = timesheetWho() . ' changed hours on your timesheet for ' . $period['label'];
    $recent = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM notifications WHERE notification_user_id = " . intval($user_id) . " AND notification_type = 'Timesheet'
        AND notification = '" . escapeSql($text) . "' AND notification_timestamp > NOW() - INTERVAL 1 HOUR LIMIT 1"));
    if (!$recent) {
        timesheetNotify($user_id, $text, timesheetLink($user_id, $period), $timesheet_id);
    }
}

/** The code closure days are filled in with - the first one set to that the person may use - or null. */
function timesheetClosureCode($user_id) {
    foreach (timesheetCodesFor($user_id) as $code) {
        if (intval($code['charge_code_closure_fill'])) {
            return $code;
        }
    }
    return null;
}

/**
 * Closure days (Admin > SLA) up to today with nothing on that code: filled in with the person's normal hours that
 * weekday, the closure's name as the note. A day whose hours were cleared keeps a 0 and isn't filled again. When the
 * timesheet is saved, submitted or approved, a closure day changes, and from the cron job. How many days were filled.
 */
function timesheetFillClosures($user_id, array $period) {
    global $mysqli, $session_user_id;
    $code = timesheetClosureCode($user_id);
    if (!$code) {
        return 0;
    }
    $user_id = intval($user_id);
    $code_id = intval($code['charge_code_id']);
    $schedule = timesheetSchedule($user_id);
    $current = timesheetEntries([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $started = timesheetStartDate($user_id);
    $today = timesheetToday($user_id);
    $held = timesheetLockedDates($user_id, $period['start'], $period['end'], ['submitted', 'approved'], $period['start']);
    $filled = 0;
    foreach (timesheetDates($period) as $date) {
        $minutes = $schedule[intval(date('N', strtotime($date)))] ?? 0;
        if ($date > $today || $date < $started || timesheetClosure($date) === '' || !$minutes || isset($current[$date][$code_id]) || isset($held[$date])) {
            continue;
        }
        mysqli_query($mysqli, "INSERT IGNORE INTO timesheet_entries SET timesheet_entry_user_id = $user_id, timesheet_entry_date = '$date', timesheet_entry_charge_code_id = $code_id,
            timesheet_entry_source = 'manual', timesheet_entry_minutes = $minutes, timesheet_entry_note = '" . escapeSql(mb_substr(timesheetClosure($date), 0, 255)) . "',
            timesheet_entry_updated_by = " . intval($session_user_id ?? 0));
        $filled += mysqli_affected_rows($mysqli) > 0 ? 1 : 0;
    }
    if ($filled) {
        timesheetForget();
    }
    return $filled;
}

/**
 * A closure day added or taken away (Admin > SLA): hours filled in for it come off the day where the timesheet is
 * still open, and open timesheets are filled in again - a new closure day already gone gets its hours now. $date and
 * $name of the day taken away, or null after adding. A sentence for the message ('' when nothing changed).
 */
function timesheetClosuresChanged($removed_date = null, $removed_name = null) {
    global $mysqli;
    if (!moduleOn('timesheets')) {
        return '';
    }
    getBusinessHolidays(true);
    $codes = array_keys(array_filter(timesheetCodes(true), function ($code) {
        return intval($code['charge_code_closure_fill']) === 1;
    }));
    if (!$codes) {
        return '';
    }
    $fixed = $kept = 0;
    if ($removed_date !== null) {
        $result = mysqli_query($mysqli, "SELECT timesheet_entry_id, timesheet_entry_user_id FROM timesheet_entries WHERE timesheet_entry_date = '" . escapeSql($removed_date) . "'
            AND timesheet_entry_source = 'manual' AND timesheet_entry_charge_code_id IN (" . implode(',', $codes) . ")
            AND timesheet_entry_note = '" . escapeSql(mb_substr((string) $removed_name, 0, 255)) . "'");
        while ($row = mysqli_fetch_row($result)) {
            if (timesheetLockedDates($row[1], $removed_date, $removed_date, ['submitted', 'approved'])) {
                $kept++;
                continue;
            }
            mysqli_query($mysqli, "DELETE FROM timesheet_entries WHERE timesheet_entry_id = " . intval($row[0]));
            $fixed++;
        }
    } else {
        // Open timesheets of this period and the last, filled in now for closure days already gone
        $periods = [timesheetPeriodFor(), timesheetPeriodShift(timesheetPeriodFor(), -1)];
        foreach (array_keys(timesheetUsers()) as $user_id) {
            foreach ($periods as $period) {
                if (in_array(timesheetSheet($user_id, $period)['timesheet_status'], ['open', 'returned'], true)) {
                    $fixed += timesheetFillClosures($user_id, $period);
                }
            }
        }
    }
    timesheetForget();
    $parts = array_filter([
        $fixed ? "$fixed timesheet day" . ($fixed === 1 ? '' : 's') . ' updated' : '',
        $kept ? "$kept on submitted or approved timesheets left as " . ($kept === 1 ? 'it is' : 'they are') . ' - reopen them to change' : '',
    ]);
    return $parts ? ' - ' . implode('; ', $parts) : '';
}

/** A stored timesheet by id for a handler, when the agent may see it, with its own period - or back with an error. */
function timesheetSheetForRequest($timesheet_id) {
    global $mysqli;
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT timesheet_user_id, timesheet_period_start, timesheet_period_end FROM timesheets WHERE timesheet_id = " . intval($timesheet_id)));
    if (!$row || !timesheetMaySee($row['timesheet_user_id'])) {
        flashAlert("That timesheet isn't there, or isn't yours", 'error');
        redirect();
    }
    $period = timesheetPeriodOf($row);
    return [timesheetSheet($row['timesheet_user_id'], $period), $period];
}

/** The people who approve timesheets - Full Timesheets access, or admins. user_id => row */
function timesheetApprovers() {
    global $mysqli;
    $result = mysqli_query($mysqli, "SELECT users.user_id, user_name, user_email FROM users JOIN user_roles ON role_id = users.user_role_id
        LEFT JOIN user_role_permissions ON user_role_permissions.user_role_id = role_id AND module_id = (SELECT module_id FROM modules WHERE module_name = 'module_timesheets' LIMIT 1)
        WHERE user_type = 1" . serviceAccountsOutSql() . " AND user_status = 1 AND user_archived_at IS NULL AND (role_is_admin = 1 OR user_role_permission_level >= 3)");
    $approvers = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $approvers[intval($row['user_id'])] = $row;
    }
    return $approvers;
}

/** Who approves this person: their own approver when set and active, else everyone with Full access. */
function timesheetApproversFor($user_id) {
    $approver_id = timesheetPerson($user_id)['approver_id'];
    $approver = $approver_id && $approver_id !== intval($user_id) ? (timesheetUsers([], true)[$approver_id] ?? null) : null;
    return $approver ? [$approver_id => $approver] : timesheetApprovers();
}

/** A notification for someone, and an email too when $email (reminders, a timesheet sent back) and mail is set up. */
function timesheetNotify($user_id, $text, $link, $timesheet_id, $email = false) {
    global $config_base_url;
    appNotifyUsers([$user_id], 'Timesheet', $text, $link, 0, $timesheet_id);
    $user = $email ? (timesheetUsers([$user_id], true)[intval($user_id)] ?? null) : null;
    if ($user && filter_var($user['user_email'], FILTER_VALIDATE_EMAIL)) {
        emailQueue([['email' => $user['user_email'], 'name' => $user['user_name']]], $text, [
            'kind' => 'Timesheet', 'tone' => 'primary', 'title' => 'Your timesheet', 'intro' => [$text . '.'],
            'button' => ['label' => 'Open your timesheet', 'url' => "https://$config_base_url$link"],
        ]);
    }
}

/** A timesheet page's link. */
function timesheetLink($user_id, array $period) {
    return '/agent/timesheet.php?user_id=' . intval($user_id) . '&start=' . $period['start'];
}

/** Submit a period for approval. [ok, message] */
function timesheetSubmit($user_id, array $period) {
    global $mysqli, $session_user_id;
    $lock = timesheetLock($user_id, $period['start']);
    if ($lock === '') {
        return [false, 'Someone else is working on this timesheet right now - try again.'];
    }
    try {
        $sheet = timesheetSheet($user_id, $period);
        if (!in_array($sheet['timesheet_status'], ['open', 'returned'], true)) {
            return [false, 'This timesheet is already ' . strtolower(TIMESHEET_STATUSES[$sheet['timesheet_status']][0]) . '.'];
        }
        if (!timesheetSettings()['approval']) {
            return [false, "Timesheets aren't approved here (Admin > Settings > Timesheets) - saving is enough."];
        }
        timesheetFillClosures($user_id, $period);
        $sheet = timesheetSheetSaved($user_id, $period);
        if (timesheetCaOn($user_id, $period['end']) && !timesheetCaAttestation($sheet['timesheet_id'])) {
            return [false, 'It needs their signed attestation - they submit it themselves.'];
        }
        mysqli_query($mysqli, "UPDATE timesheets SET timesheet_status = 'submitted', timesheet_submitted_at = NOW(), timesheet_decision_note = NULL
            WHERE timesheet_id = " . intval($sheet['timesheet_id']) . " AND timesheet_status IN ('open', 'returned')");
        if (mysqli_affected_rows($mysqli) !== 1) {
            return [false, 'This timesheet changed in the meantime - reload it and try again.'];
        }
        timesheetForget();
        $name = timesheetUserName($user_id);
        foreach (array_keys(timesheetApproversFor($user_id)) as $approver_id) {
            if ($approver_id !== intval($session_user_id)) {
                timesheetNotify($approver_id, "$name's timesheet for {$period['label']} is waiting for approval", timesheetLink($user_id, $period), $sheet['timesheet_id']);
            }
        }
        logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . ' submitted ' . (intval($user_id) === intval($session_user_id) ? 'their timesheet' : "the timesheet of $name") . " for {$period['label']}"), 0, $sheet['timesheet_id']);
        return [true, 'Submitted for approval'];
    } finally {
        timesheetUnlock($lock);
    }
}

/** Take a submitted period back - its own person, before it is decided. [ok, message] */
function timesheetWithdraw($user_id, array $period) {
    global $mysqli;
    $lock = timesheetLock($user_id, $period['start']);
    if ($lock === '') {
        return [false, 'Someone else is working on this timesheet right now - try again.'];
    }
    try {
        $sheet = timesheetSheet($user_id, $period);
        mysqli_query($mysqli, "UPDATE timesheets SET timesheet_status = 'open', timesheet_submitted_at = NULL WHERE timesheet_id = " . intval($sheet['timesheet_id']) . " AND timesheet_status = 'submitted'");
        if (mysqli_affected_rows($mysqli) !== 1) {
            return [false, 'Only a submitted timesheet can be taken back.'];
        }
        timesheetCaSupersede($sheet['timesheet_id']);
        timesheetForget();
        logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . " took back the timesheet for {$period['label']}"), 0, $sheet['timesheet_id']);
        return [true, 'Taken back - change it and submit it again'];
    } finally {
        timesheetUnlock($lock);
    }
}

/**
 * Keep the period's ticket time, unaccounted time, time not on a code put on the default code, and each day's pay
 * figures (TIMESHEET_STORED_SOURCES) - on approval, worked out live first - in place of any kept before. Days another
 * approved timesheet holds (from before a pay period change) keep that one's.
 */
function timesheetSnapshot($user_id, array $period) {
    global $mysqli, $session_user_id;
    $user_id = intval($user_id);
    $dates = array_values(array_diff(timesheetDates($period), array_keys(timesheetLockedDates($user_id, $period['start'], $period['end'], ['approved'], $period['start']))));
    if (!$dates) {
        return;
    }
    mysqli_query($mysqli, "DELETE FROM timesheet_entries WHERE timesheet_entry_user_id = $user_id AND timesheet_entry_source IN ('" . implode("', '", TIMESHEET_STORED_SOURCES) . "')
        AND timesheet_entry_date IN ('" . implode("', '", $dates) . "')");
    timesheetForget();
    $week_days = timesheetDays([$user_id], timesheetWeekStart($period['start']), $period['end'])[$user_id] ?? [];
    $split = timesheetOvertimeSplit($user_id, $week_days, timesheetCaOn($user_id, $period['end']));
    $live = timesheetTicketMinutesLive([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $rows = [];
    $add = function ($date, $source, $minutes, $code_id = 0) use (&$rows, $user_id, $session_user_id) {
        $rows[] = "($user_id, '$date', " . intval($code_id) . ", '$source', " . intval($minutes) . ', ' . intval($session_user_id ?? 0) . ')';
    };
    foreach ($dates as $i => $date) {
        $d = $week_days[$date];
        foreach ($d['filled'] as $code_id => $m) {
            $add($date, 'unallocated', $m, $code_id);
        }
        // Every day with some, and the first day always - a 0 there marks the period as kept
        if ($d['auto_lost'] > 0 || $i === 0) {
            $add($date, 'auto_lost', $d['auto_lost']);
        }
        foreach (['ticket_billable' => $live[$date]['billable'] ?? 0, 'ticket_other' => $live[$date]['other'] ?? 0, 'break_paid' => $d['break_paid'],
            'overtime' => $split[$date]['overtime'] ?? 0, 'double' => $split[$date]['double'] ?? 0, 'meal_premium' => $d['meal_premium'], 'rest_premium' => $d['rest_premium']] as $source => $minutes) {
            if ($minutes > 0) {
                $add($date, $source, $minutes);
            }
        }
        $add($date, 'pay_rules', $d['ca'] ? 1 : 0);
    }
    mysqli_query($mysqli, "INSERT INTO timesheet_entries (timesheet_entry_user_id, timesheet_entry_date, timesheet_entry_charge_code_id, timesheet_entry_source, timesheet_entry_minutes,
        timesheet_entry_updated_by) VALUES " . implode(', ', $rows));
    timesheetForget();
}

/** Approve ($decision 'approve') or send back ('return', with why) a timesheet - Full access, or the person's approver. [ok, message] */
function timesheetDecide($user_id, array $period, $decision, $note = '') {
    global $mysqli, $session_user_id;
    $note = mb_substr(trim((string) $note), 0, 255);
    $lock = timesheetLock($user_id, $period['start']);
    if ($lock === '') {
        return [false, 'Someone else is working on this timesheet right now - try again.'];
    }
    try {
        $sheet = timesheetSheet($user_id, $period);
        $ca = timesheetCaOn($user_id, $period['end']);
        if ($decision === 'approve') {
            if ($sheet['timesheet_status'] === 'approved') {
                return [false, 'This timesheet is already approved.'];
            }
            if ($ca && timesheetSettings()['approval'] && !timesheetCaAttestation($sheet['timesheet_id'])) {
                return [false, 'It needs their signed attestation first - they sign it when they submit it.'];
            }
            if ($ca && ($waiting = count(timesheetCaUnacknowledged($user_id, $period)))) {
                return [false, "They have $waiting change" . ($waiting === 1 ? '' : 's') . ' to their times to acknowledge first - it shows on their timesheet.'];
            }
            // After a pay period change: an older timesheet holding some of these days and waiting for approval is decided first
            $older = timesheetLockedDates($user_id, $period['start'], $period['end'], ['submitted'], $period['start']);
            if ($older) {
                return [false, 'Another of their timesheets, from before the pay period changed, holds ' . date('M j', strtotime(array_key_first($older))) . ' and is waiting for approval - decide that one first.'];
            }
            timesheetFillClosures($user_id, $period);
            $sheet = timesheetSheetSaved($user_id, $period);
            timesheetSnapshot($user_id, $period);
            leaveAccruePeriod($user_id, $period);
            mysqli_query($mysqli, "UPDATE timesheets SET timesheet_status = 'approved', timesheet_decided_by = " . intval($session_user_id) . ", timesheet_decided_at = NOW(),
                timesheet_decision_note = " . ($note === '' ? 'NULL' : "'" . escapeSql($note) . "'") . " WHERE timesheet_id = " . intval($sheet['timesheet_id']));
            $done = 'approved';
        } else {
            if ($note === '') {
                return [false, 'Say why it is being sent back.'];
            }
            mysqli_query($mysqli, "UPDATE timesheets SET timesheet_status = 'returned', timesheet_decided_by = " . intval($session_user_id) . ", timesheet_decided_at = NOW(),
                timesheet_decision_note = '" . escapeSql($note) . "' WHERE timesheet_id = " . intval($sheet['timesheet_id']) . " AND timesheet_status = 'submitted'");
            if (mysqli_affected_rows($mysqli) !== 1) {
                return [false, 'Only a submitted timesheet can be sent back.'];
            }
            timesheetCaSupersede($sheet['timesheet_id']);
            $done = 'sent back';
        }
        timesheetForget();
        if (intval($user_id) !== intval($session_user_id)) {
            // Sent back: by email too, so they know to fix it
            timesheetNotify($user_id, "Your timesheet for {$period['label']} was $done by " . timesheetWho() . ($note !== '' ? " - $note" : ''), timesheetLink($user_id, $period),
                $sheet['timesheet_id'], $decision !== 'approve');
        }
        logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . " $done the timesheet of " . timesheetUserName($user_id) . " for {$period['label']}"), 0, $sheet['timesheet_id']);
        return [true, "Timesheet $done"];
    } finally {
        timesheetUnlock($lock);
    }
}

/** Reopen an approved period - Full access, or the person's approver. Its ticket and unaccounted time are live again. [ok, message] */
function timesheetReopen($user_id, array $period) {
    global $mysqli;
    $lock = timesheetLock($user_id, $period['start']);
    if ($lock === '') {
        return [false, 'Someone else is working on this timesheet right now - try again.'];
    }
    try {
        $sheet = timesheetSheet($user_id, $period);
        if ($sheet['timesheet_status'] !== 'approved') {
            return [false, 'Only an approved timesheet can be reopened.'];
        }
        // What it kept goes - except on days another approved timesheet holds (from before a pay period change)
        $dates = array_values(array_diff(timesheetDates($period), array_keys(timesheetLockedDates($user_id, $period['start'], $period['end'], ['approved'], $period['start']))));
        if ($dates) {
            mysqli_query($mysqli, "DELETE FROM timesheet_entries WHERE timesheet_entry_user_id = " . intval($user_id) . " AND timesheet_entry_source IN ('" . implode("', '", TIMESHEET_STORED_SOURCES) . "')
                AND timesheet_entry_date IN ('" . implode("', '", $dates) . "')");
        }
        mysqli_query($mysqli, "UPDATE timesheets SET timesheet_status = 'open', timesheet_submitted_at = NULL, timesheet_decided_by = 0, timesheet_decided_at = NULL, timesheet_decision_note = NULL
            WHERE timesheet_id = " . intval($sheet['timesheet_id']));
        timesheetForget();
        timesheetCaSupersede($sheet['timesheet_id']);
        leaveUnaccruePeriod($user_id, $period);
        logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . ' reopened the approved timesheet of ' . timesheetUserName($user_id) . " for {$period['label']}"), 0, $sheet['timesheet_id']);
        return [true, 'Reopened - approve it again when it is right'];
    } finally {
        timesheetUnlock($lock);
    }
}

/** Submitted timesheets the signed-in agent can approve - the menu's badge. */
function timesheetWaitingCount() {
    global $mysqli, $session_user_id;
    if (!moduleOn('timesheets') || !timesheetSettings()['approval']) {
        return 0;
    }
    if (timesheetLevel() >= 3) {
        $who = '';
    } elseif ($reports = timesheetMyReports()) {
        $who = ' AND timesheet_user_id IN (' . implode(',', array_map('intval', $reports)) . ')';
    } else {
        return 0;
    }
    return intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM timesheets WHERE timesheet_status = 'submitted' AND timesheet_user_id <> " . intval($session_user_id) . $who))[0]);
}

/*
 * ---------- reminders and the cron job ----------
 */

/** Does the person want to be reminded to fill theirs in? (Your account > Preferences - on unless turned off.) */
function timesheetRemindersOn($user_id) {
    global $mysqli;
    static $off = null;
    if ($off === null) {
        $off = [];
        $result = mysqli_query($mysqli, "SELECT user_id FROM user_settings WHERE user_config_timesheet_reminders = 0");
        while ($row = mysqli_fetch_row($result)) {
            $off[intval($row[0])] = true;
        }
    }
    return !isset($off[intval($user_id)]);
}

/** Closure days filled in on everyone's period that just ended, where it isn't handed in. Lines for the log. */
function timesheetFillEndedClosures() {
    $log = [];
    $last = timesheetPeriodShift(timesheetPeriodFor(), -1);
    foreach (timesheetUsers() as $user_id => $user) {
        if (!in_array(timesheetSheet($user_id, $last)['timesheet_status'], ['submitted', 'approved'], true) && ($filled = timesheetFillClosures($user_id, $last))) {
            timesheetSheetSaved($user_id, $last);
            $log[] = "{$user['user_name']}: $filled closure day(s) filled in for {$last['label']}";
        }
    }
    return $log;
}

/** The reminders that are due - on a period's last day, and when the last one is late - each sent once. Lines for the log. */
function timesheetSendReminders() {
    global $mysqli;
    $settings = timesheetSettings();
    $log = [];
    foreach (timesheetUsers() as $user_id => $user) {
        if (!timesheetRemindersOn($user_id)) {
            continue;
        }
        // Their own day - someone remote is reminded on their last day, not the office's
        $today = timesheetToday($user_id);
        $current = timesheetPeriodFor($today);
        $last = timesheetPeriodShift($current, -1);
        $late = $settings['remind_late_days'];
        foreach ([
            'due' => [$settings['remind_due'] && $current['end'] === $today, $current, "Your timesheet for {$current['label']} ends today - check your hours" . ($settings['approval'] ? ' and submit it' : '')],
            'late' => [$settings['approval'] && $late && $today >= date('Y-m-d', strtotime($last['end'] . " +$late days")), $last, "Your timesheet for {$last['label']} has not been submitted yet"],
        ] as $when => [$due, $period, $text]) {
            if (!$due) {
                continue;
            }
            $sheet = timesheetSheet($user_id, $period);
            if (in_array($sheet['timesheet_status'], ['open', 'returned'], true) && empty($sheet["timesheet_reminded_{$when}_at"])) {
                $sheet = timesheetSheetSaved($user_id, $period);
                mysqli_query($mysqli, "UPDATE timesheets SET timesheet_reminded_{$when}_at = NOW() WHERE timesheet_id = " . intval($sheet['timesheet_id']));
                timesheetNotify($user_id, $text, timesheetLink($user_id, $period), $sheet['timesheet_id'], true);
                $log[] = "Reminded {$user['user_name']}: " . ($when === 'due' ? 'period ends today' : 'last period not submitted');
            }
        }
    }
    return $log;
}

/**
 * Who is behind: people (of $user_ids) with pay periods that have ended and aren't submitted - open, or sent back
 * and not sent again - in the last TIMESHEET_BEHIND_PERIODS, from when they started. Only with approval on.
 * user_id => ['periods' => oldest first, 'reminded_at' => the newest reminder, or ''].
 */
function timesheetBehind(array $user_ids) {
    global $mysqli;
    $user_ids = timesheetIds($user_ids);
    if (!timesheetSettings()['approval'] || !$user_ids) {
        return [];
    }
    $periods = [];
    $period = timesheetPeriodShift(timesheetPeriodFor(), -1);
    for ($i = 0; $i < TIMESHEET_BEHIND_PERIODS; $i++) {
        array_unshift($periods, $period);
        $period = timesheetPeriodShift($period, -1);
    }
    $stored = [];
    $result = mysqli_query($mysqli, "SELECT timesheet_user_id, timesheet_period_start, timesheet_status,
            GREATEST(COALESCE(timesheet_reminded_due_at, '1000-01-01'), COALESCE(timesheet_reminded_late_at, '1000-01-01'))
        FROM timesheets WHERE timesheet_user_id IN (" . implode(',', $user_ids) . ") AND timesheet_period_start >= '" . escapeSql($periods[0]['start']) . "'");
    while ($row = mysqli_fetch_row($result)) {
        $stored[intval($row[0])][$row[1]] = ['status' => $row[2], 'reminded' => $row[3] > '1000-01-01' ? $row[3] : ''];
    }
    $behind = [];
    foreach ($user_ids as $user_id) {
        $start = timesheetStartDate($user_id);
        foreach ($periods as $p) {
            $row = $stored[$user_id][$p['start']] ?? null;
            if (($start !== '' && $p['end'] < $start) || ($row && !in_array($row['status'], ['open', 'returned'], true))) {
                continue;
            }
            $behind[$user_id]['periods'][] = $p;
            $behind[$user_id]['reminded_at'] = max($behind[$user_id]['reminded_at'] ?? '', $row['reminded'] ?? '');
        }
    }
    return $behind;
}

/** A reminder by hand to someone behind (agent/timesheets.php) - a notification and an email, whatever their own choice. Not twice within an hour. [ok, message] */
function timesheetRemind($user_id, array $behind) {
    global $mysqli;
    $periods = $behind['periods'] ?? [];
    if (!$periods) {
        return [false, 'They are up to date.'];
    }
    if (($behind['reminded_at'] ?? '') !== '' && strtotime($behind['reminded_at']) > time() - 3600) {
        return [false, 'They were reminded in the last hour.'];
    }
    $sheet = timesheetSheetSaved($user_id, $periods[0]);
    mysqli_query($mysqli, "UPDATE timesheets SET timesheet_reminded_late_at = NOW() WHERE timesheet_id = " . intval($sheet['timesheet_id']));
    $more = count($periods) - 1;
    timesheetNotify($user_id, "Please submit your timesheet for {$periods[0]['label']}" . ($more ? " and $more more" : '') . ' - ' . timesheetWho() . ' sent a reminder',
        timesheetLink($user_id, $periods[0]), $sheet['timesheet_id'], true);
    $name = timesheetUserName($user_id);
    logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . " reminded $name to submit their timesheet"), 0, $sheet['timesheet_id']);
    return [true, $name];
}

/*
 * ---------- what the timesheet page shows (agent/timesheet.php, agent/js/timesheet.js) ----------
 */

/** The codes for the day panel: charge_code_id => [name, color, kind, paid, note, max, usable]. */
function timesheetViewCodes($user_id, array $period) {
    $allowed = timesheetCodesFor($user_id);
    $ca = timesheetCaOn($user_id, $period['end']);
    $codes = [];
    foreach (timesheetCodes(true) as $code_id => $code) {
        $codes[$code_id] = [
            'name' => (string) $code['charge_code_name'], 'color' => timesheetCodeColor($code), 'kind' => (string) $code['charge_code_kind'],
            'paid' => intval($code['charge_code_paid']), 'note' => intval($code['charge_code_note_required']), 'max' => intval($code['charge_code_daily_max']),
            // On California rules meal periods are typed as times, so break codes aren't offered
            'usable' => isset($allowed[$code_id]) && $code['charge_code_archived_at'] === null && !($ca && $code['charge_code_kind'] === 'break'),
        ];
    }
    return $codes;
}

/**
 * A period's days for the page (or only the $only dates): date => what each row and the day panel show - the day,
 * its closure, normal hours, ticket time, hours on codes, unaccounted and unallocated time, the total, California
 * times and answers, and its ticket entries with when they were worked (overlap: two at once; outside: not inside a
 * California day's typed times).
 */
function timesheetViewDays($user_id, array $period, array $only = []) {
    $user_id = intval($user_id);
    $days = timesheetDays([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $entries = timesheetEntries([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $ca_days = timesheetCaDays([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $answers = timesheetDayAnswers([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $today = timesheetToday($user_id);
    $notes = [];
    foreach (timesheetReplyRows([$user_id], $period['start'], $period['end']) as $row) {
        $notes[$row['date']][] = $row;
    }
    $see_tickets = moduleOn('ticketing') && lookupUserPermission('module_support') >= 1;
    $out = [];
    foreach ($days as $date => $d) {
        if ($only && !in_array($date, $only, true)) {
            continue;
        }
        $codes = [];
        foreach ($entries[$date] ?? [] as $code_id => $entry) {
            if ($entry['minutes'] || (string) $entry['note'] !== '') {
                $codes[$code_id] = ['m' => $entry['minutes'], 'note' => (string) $entry['note']];
            }
        }
        $c = $ca_days[$date] ?? null;
        $periods = $c['periods'] ?? [];
        $day_entries = [];
        foreach ($notes[$date] ?? [] as $i => $row) {
            $overlap = $outside = false;
            if ($row['start']) {
                foreach ($notes[$date] as $j => $other) {
                    $overlap = $overlap || ($i !== $j && $other['start'] && $row['start'] < $other['end'] && $other['start'] < $row['end']);
                }
                if ($periods) {
                    $outside = true;
                    foreach ($periods as $p) {
                        $outside = $outside && !($row['start'] >= $p['start'] && $row['end'] <= $p['end']);
                    }
                }
            }
            $visible = $see_tickets && (!$row['client_id'] || hasClientAccess($row['client_id']));
            $day_entries[] = [
                'ticket' => $visible ? ticketReference(['ticket_prefix' => $row['ticket_prefix'], 'ticket_number' => $row['ticket_number']]) . ' ' . $row['subject'] : 'A ticket you can\'t see',
                'url' => $visible ? ticketUrl($row['ticket_id'], $row['client_id']) : '',
                'start' => $row['start'] ? substr($row['start'], 11, 5) : null, 'end' => $row['end'] ? substr($row['end'], 11, 5) : null,
                'minutes' => (int) round($row['seconds'] / 60), 'billable' => $row['billable'], 'overlap' => $overlap, 'outside' => $outside,
            ];
        }
        $expected = timesheetExpected($user_id, $date);
        // What the day adds up to: hours worked (the typed times on California rules), leave, and paid breaks
        $total = ($d['ca'] ? $d['clocked'] : $d['billable'] + $d['other'] + $d['work'] + $d['lost'] + $d['break_paid'] + $d['break_code_paid']) + $d['leave_paid'] + $d['leave_unpaid'];
        $out[$date] = [
            'dow' => date('D', strtotime($date)), 'label' => date('M j', strtotime($date)), 'long' => date('l, M j', strtotime($date)),
            'closure' => timesheetClosure($date), 'expected' => $expected, 'today' => $date === $today, 'future' => $date > $today,
            'tickets' => ['billable' => $d['billable'], 'other' => $d['other']], 'codes' => (object) $codes,
            'break_paid' => $d['break_paid'], 'auto_lost' => $d['auto_lost'], 'unallocated' => $d['unallocated'], 'filled' => (object) $d['filled'],
            'total' => $total, 'under' => !$d['ca'] && $expected > 0 && $date <= $today && $total < $expected,
            'ca' => $c ? ['blocks' => timesheetCaBlocks($periods), 'worked' => $c['clocked'], 'meals' => $c['meals'], 'answers' => $c['answers'],
                'meal_premium' => $c['meal_premium'], 'rest_premium' => $c['rest_premium']] : null,
            'rest_missed' => intval($answers[$date]['rest_missed'] ?? 0),
            'entries' => $day_entries,
        ];
    }
    return $out;
}

/** The figures along the top of the timesheet page. HTML. */
function timesheetViewSummary($user_id, array $period) {
    $user_id = intval($user_id);
    $t = timesheetTotals([$user_id], $period['start'], $period['end'])[$user_id];
    $settings = timesheetSettings();
    $pay_type = timesheetPerson($user_id)['pay_type'];
    $stats = [
        [$t['ca'] ? 'Hours worked' : 'Total hours', timesheetHours($t['ca'] ? $t['worked'] : $t['total'], false),
            $t['ca'] ? ($t['leave'] ? '+ ' . timesheetHours($t['leave']) . ' h leave' : 'From your times') : ($t['break_paid'] ? 'incl. ' . timesheetHours($t['break_paid']) . ' h paid breaks' : 'Worked and leave'), ''],
    ];
    if ($t['not_clocked']) {
        $stats[] = ['Not clocked', timesheetHours($t['not_clocked'], false), 'Ticket or code time outside your start and end times', 'warning'];
    }
    $stats[] = ['Ticket time', timesheetHours($t['billable'] + $t['other'], false),
        ($t['accounted'] ? round(($t['billable'] + $t['other']) / $t['accounted'] * 100) . '% of hours worked · ' : '')
        . ($settings['billable'] === 'all' && !$t['other'] ? 'all billable' : timesheetHours($t['billable'], false) . ' h billable (' . timesheetBillableShare($t) . ')'), ''];
    if ($t['ca'] || $settings['ot_day'] || $settings['ot_week']) {
        $stats[] = ['Overtime', timesheetHours($t['overtime'], false), $t['ca'] ? timesheetHours($t['double'], false) . ' h double time' : ($pay_type !== 'hourly' ? TIMESHEET_PAY_TYPE_SHORT[$pay_type] : 'Over your limits'), ''];
    }
    if ($t['ca']) {
        $premiums = intdiv($t['meal_premium'], 60) + intdiv($t['rest_premium'], 60);
        $stats[] = ['Premium pay', $premiums . ' h', $premiums ? intdiv($t['meal_premium'], 60) . ' meal · ' . intdiv($t['rest_premium'], 60) . ' rest' : 'No missed breaks', $premiums ? 'danger' : ''];
    } else {
        $stats[] = ['Lost time', timesheetHours($t['lost'], false), $t['auto_lost'] ? timesheetHours($t['auto_lost']) . ' h unaccounted' : 'Lost time codes', $t['lost'] ? 'warning' : ''];
    }
    $stats[] = ['Leave', timesheetHours($t['leave'], false), $t['leave'] > $t['leave_paid'] ? timesheetHours($t['leave'] - $t['leave_paid']) . ' h unpaid' : 'Paid', ''];
    $html = '<div class="itflow-timesheet-stats">';
    foreach ($stats as [$label, $value, $sub, $tone]) {
        $html .= '<div class="itflow-timesheet-stat"><div class="itflow-timesheet-stat-label">' . escapeHtml($label) . '</div>'
            . '<div class="itflow-timesheet-stat-value' . ($tone ? " text-$tone" : '') . '">' . escapeHtml($value) . '</div>'
            . '<div class="itflow-timesheet-stat-sub">' . escapeHtml($sub) . '</div></div>';
    }
    return $html . '</div>';
}

require_once __DIR__ . '/timesheet_leave.php';
require_once __DIR__ . '/timesheet_california.php';
