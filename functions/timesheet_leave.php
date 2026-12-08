<?php

/*
 * ITFlow - leave balances (database 4.5.9), part of timesheets (functions/timesheets.php).
 *
 * A leave bank (leave_banks - PTO, Sick ...) is used up by the hours on its charge codes and filled by its
 * ledger (leave_ledger): what was earned, granted, carried over or adjusted.
 *   balance on a date = the ledger up to then - hours on its codes up to then
 * Earning, per bank (Admin > Settings > Timesheets > Leave Banks): a set amount each pay period, a set amount
 * for every so many hours worked, a set amount at the start of each leave year (1 Jan, or each person's hire
 * anniversary), or not at all. Optional: a maximum balance, a waiting period after the hire date, whether it can
 * go below zero, and a person's own rate (People). Nothing is earned before the hire date, or for pay periods that
 * ended before the bank was made. A pay period's earnings go in when it is approved (and come off if it is
 * reopened), or once it has settled - locked, or a week after it ends - when timesheets aren't approved. At the
 * start of each leave year what is over the carry-over limit goes (keep all, up to a cap, or none - worked out
 * again for its first 60 days) and the yearly grant comes in - both from the timesheets cron job. A charge code
 * belongs to one bank at most. What goes in by itself has a unique (person, bank, kind, ref), so it goes in once.
 */

const LEAVE_METHODS = ['none' => 'Not earned (adjust by hand)', 'period' => 'Each pay period', 'worked' => 'Per hour worked', 'yearly' => 'Once a year'];
const LEAVE_KINDS = ['accrual' => 'Earned', 'grant' => 'Yearly grant', 'carryover' => 'Year end', 'adjust' => 'Adjustment', 'start' => 'Starting balance'];

/** Days into a leave year the carry-over is worked out again - for late approvals and corrections to last year. */
const LEAVE_CARRYOVER_DAYS = 60;

/** leave_bank_id => row, with 'codes' as a list of charge code ids, in order - the archived ones too when asked. */
function leaveBanks($with_archived = false) {
    global $mysqli;
    static $cache = [];
    $key = $with_archived ? 'all' : 'active';
    if (!isset($cache[$key])) {
        $cache[$key] = [];
        $result = mysqli_query($mysqli, "SELECT leave_bank_id, leave_bank_name, leave_bank_charge_codes, leave_bank_method, leave_bank_rate, leave_bank_per_worked, leave_bank_max,
            leave_bank_carryover_max, leave_bank_year_start, leave_bank_waiting_days, leave_bank_allow_negative, leave_bank_created_at, leave_bank_archived_at FROM leave_banks"
            . ($with_archived ? '' : ' WHERE leave_bank_archived_at IS NULL') . " ORDER BY leave_bank_order, leave_bank_name");
        while ($row = mysqli_fetch_assoc($result)) {
            $row['codes'] = array_values(array_filter(array_map('intval', explode(',', (string) $row['leave_bank_charge_codes']))));
            $cache[$key][intval($row['leave_bank_id'])] = $row;
        }
    }
    return $cache[$key];
}

/** A person's own setting for a bank: ['rate' => minutes or null for the bank's, 'excluded' => bool]. */
function leaveRate($user_id, $bank_id) {
    global $mysqli;
    static $rates = null;
    if ($rates === null) {
        $rates = [];
        $result = mysqli_query($mysqli, "SELECT leave_rate_user_id, leave_rate_bank_id, leave_rate_minutes, leave_rate_excluded FROM leave_rates");
        while ($row = mysqli_fetch_row($result)) {
            $rates[intval($row[0])][intval($row[1])] = ['rate' => $row[2] === null ? null : intval($row[2]), 'excluded' => intval($row[3]) === 1];
        }
    }
    return $rates[intval($user_id)][intval($bank_id)] ?? ['rate' => null, 'excluded' => false];
}

/** The banks a person has - not left out of. */
function leaveBanksFor($user_id) {
    return array_filter(leaveBanks(), function ($bank) use ($user_id) {
        return !leaveRate($user_id, $bank['leave_bank_id'])['excluded'];
    });
}

/** "8 h every pay period", "1 h for every 30 h worked", "80 h a year (1 Jan)" ... */
function leaveRuleText(array $bank, $rate = null) {
    $rate = $rate ?? intval($bank['leave_bank_rate']);
    $h = function ($m) {
        return timesheetHours($m, false, 'decimal') . ' h';
    };
    switch ($bank['leave_bank_method']) {
        case 'period':
            return $h($rate) . ' every pay period';
        case 'worked':
            return $h($rate) . ' for every ' . $h($bank['leave_bank_per_worked']) . ' worked';
        case 'yearly':
            return $h($rate) . ' a year (' . ($bank['leave_bank_year_start'] === 'hire' ? 'hire anniversary' : '1 Jan') . ')';
    }
    return 'Not earned by itself';
}

/** Is the person still in the bank's waiting period on this date? */
function leaveWaiting(array $bank, $user_id, $date) {
    $hire = timesheetPerson($user_id)['hire_date'];
    return $hire !== '' && intval($bank['leave_bank_waiting_days']) > 0 && $date < date('Y-m-d', strtotime("$hire +" . intval($bank['leave_bank_waiting_days']) . ' days'));
}

/** Minutes on a bank's codes for a person up to a date - or all of them, booked ahead too, when $to is null. */
function leaveUsed($user_id, array $bank, $to = null) {
    global $mysqli;
    if (!$bank['codes']) {
        return 0;
    }
    return intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(SUM(timesheet_entry_minutes), 0) FROM timesheet_entries WHERE timesheet_entry_source = 'manual'
        AND timesheet_entry_user_id = " . intval($user_id) . " AND timesheet_entry_charge_code_id IN (" . implode(',', $bank['codes']) . ")"
        . ($to === null ? '' : " AND timesheet_entry_date <= '" . escapeSql($to) . "'")))[0]);
}

/** The ledger's total for a person and bank up to a date (all of it when $to is null). */
function leaveCredited($user_id, $bank_id, $to = null) {
    global $mysqli;
    return intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(SUM(leave_ledger_minutes), 0) FROM leave_ledger WHERE leave_ledger_user_id = " . intval($user_id) . "
        AND leave_ledger_bank_id = " . intval($bank_id) . ($to === null ? '' : " AND leave_ledger_date <= '" . escapeSql($to) . "'")))[0]);
}

/**
 * ['now' => the balance today, 'booked' => with everything dated after today, 'used_ahead' => leave booked after
 * today, 'earned_ahead' => hours put in dated after today - leave earned in a period that ends later, say].
 */
function leaveBalance($user_id, array $bank) {
    $today = timesheetToday($user_id);
    $credited = [leaveCredited($user_id, $bank['leave_bank_id'], $today), leaveCredited($user_id, $bank['leave_bank_id'])];
    $used = [leaveUsed($user_id, $bank, $today), leaveUsed($user_id, $bank)];
    return ['now' => $credited[0] - $used[0], 'booked' => $credited[1] - $used[1], 'used_ahead' => $used[1] - $used[0], 'earned_ahead' => $credited[1] - $credited[0]];
}

/** What is dated after today - "4 booked ahead, 2.5 more to come" - or '' when nothing is. */
function leaveBalanceAhead(array $balance) {
    return implode(', ', array_filter([
        $balance['used_ahead'] ? timesheetHours($balance['used_ahead'], false) . ' booked ahead' : '',
        $balance['earned_ahead'] ? timesheetHours($balance['earned_ahead'], false) . ' more to come' : '',
    ]));
}

/** Several people's balances on every bank they have at the end of a date: [user_id][leave_bank_id] => minutes - for reports. */
function leaveBalancesAt(array $user_ids, $to) {
    global $mysqli;
    $user_ids = timesheetIds($user_ids);
    $balances = [];
    if (!$user_ids || !leaveBanks()) {
        return $balances;
    }
    $in = implode(',', $user_ids);
    $credited = $used = [];
    $result = mysqli_query($mysqli, "SELECT leave_ledger_user_id, leave_ledger_bank_id, SUM(leave_ledger_minutes) FROM leave_ledger WHERE leave_ledger_user_id IN ($in)
        AND leave_ledger_date <= '" . escapeSql($to) . "' GROUP BY leave_ledger_user_id, leave_ledger_bank_id");
    while ($row = mysqli_fetch_row($result)) {
        $credited[intval($row[0])][intval($row[1])] = intval($row[2]);
    }
    $result = mysqli_query($mysqli, "SELECT timesheet_entry_user_id, timesheet_entry_charge_code_id, SUM(timesheet_entry_minutes) FROM timesheet_entries WHERE timesheet_entry_source = 'manual'
        AND timesheet_entry_user_id IN ($in) AND timesheet_entry_date <= '" . escapeSql($to) . "' GROUP BY timesheet_entry_user_id, timesheet_entry_charge_code_id");
    while ($row = mysqli_fetch_row($result)) {
        $used[intval($row[0])][intval($row[1])] = intval($row[2]);
    }
    foreach ($user_ids as $user_id) {
        foreach (leaveBanksFor($user_id) as $bank_id => $bank) {
            $balances[$user_id][$bank_id] = ($credited[$user_id][$bank_id] ?? 0) - array_sum(array_intersect_key($used[$user_id] ?? [], array_flip($bank['codes'])));
        }
    }
    return $balances;
}

/** Add to the ledger. What goes in by itself (with a ref) goes in once; whether a row went in. */
function leavePost($user_id, $bank_id, $date, $minutes, $kind, $ref = null, $note = '') {
    global $mysqli, $session_user_id;
    $minutes = intval($minutes);
    if (!$minutes) {
        return false;
    }
    mysqli_query($mysqli, "INSERT IGNORE INTO leave_ledger SET leave_ledger_user_id = " . intval($user_id) . ", leave_ledger_bank_id = " . intval($bank_id) . ",
        leave_ledger_date = '" . escapeSql($date) . "', leave_ledger_minutes = $minutes, leave_ledger_kind = '" . escapeSql($kind) . "',
        leave_ledger_ref = " . ($ref === null ? 'NULL' : "'" . escapeSql($ref) . "'") . ", leave_ledger_note = " . ($note === '' ? 'NULL' : "'" . escapeSql(mb_substr($note, 0, 255)) . "'") . ",
        leave_ledger_created_by = " . intval($session_user_id ?? 0));
    return mysqli_affected_rows($mysqli) > 0;
}

/** What a person earns in a pay period on a bank (minutes), before the maximum. */
function leaveEarned(array $bank, $user_id, array $period) {
    $rate = leaveRate($user_id, $bank['leave_bank_id'])['rate'] ?? intval($bank['leave_bank_rate']);
    $hire = timesheetPerson($user_id)['hire_date'];
    if ($rate <= 0 || leaveWaiting($bank, $user_id, $period['end']) || ($hire !== '' && $hire > $period['end']) || $period['end'] < substr($bank['leave_bank_created_at'], 0, 10)) {
        return 0;
    }
    if ($bank['leave_bank_method'] === 'period') {
        return $rate;
    }
    if ($bank['leave_bank_method'] === 'worked' && intval($bank['leave_bank_per_worked']) > 0) {
        $worked = 0;
        foreach (timesheetDays([$user_id], $period['start'], $period['end'])[intval($user_id)] ?? [] as $day) {
            // Unaccounted time never earns leave (timesheetDayWorked() leaves it out when it's unpaid)
            $worked += timesheetDayWorked($day) - (timesheetSettings()['auto_lost_paid'] ? $day['auto_lost'] : 0);
        }
        return (int) floor($worked * $rate / intval($bank['leave_bank_per_worked']));
    }
    return 0;
}

/** A pay period's earnings for a person, in place of any added for it before. How many banks earned. */
function leaveAccruePeriod($user_id, array $period) {
    $posted = 0;
    leaveUnaccruePeriod($user_id, $period);
    foreach (leaveBanksFor($user_id) as $bank_id => $bank) {
        if (!in_array($bank['leave_bank_method'], ['period', 'worked'], true)) {
            continue;
        }
        $earned = leaveEarned($bank, $user_id, $period);
        if ($bank['leave_bank_max'] !== null) {
            $room = intval($bank['leave_bank_max']) - (leaveCredited($user_id, $bank_id, $period['end']) - leaveUsed($user_id, $bank, $period['end']));
            $earned = max(0, min($earned, $room));
        }
        $posted += leavePost($user_id, $bank_id, $period['end'], $earned, 'accrual', $period['start'], $period['label']) ? 1 : 0;
    }
    return $posted;
}

/** Take a pay period's earnings off again - it was reopened. */
function leaveUnaccruePeriod($user_id, array $period) {
    global $mysqli;
    mysqli_query($mysqli, "DELETE FROM leave_ledger WHERE leave_ledger_user_id = " . intval($user_id) . " AND leave_ledger_kind = 'accrual' AND leave_ledger_ref = '" . escapeSql($period['start']) . "'");
}

/** The first day of the leave year a date is in, for a person and bank - 1 Jan, or their hire anniversary. */
function leaveYearStart(array $bank, $user_id, $date) {
    $hire = timesheetPerson($user_id)['hire_date'];
    if ($bank['leave_bank_year_start'] !== 'hire' || $hire === '') {
        return substr($date, 0, 4) . '-01-01';
    }
    $year = intval(substr($date, 0, 4));
    $start = $year . substr($hire, 4);
    if (substr($hire, 5) === '02-29' && !checkdate(2, 29, $year)) {
        $start = "$year-02-28";
    }
    return $start > $date ? ($year - 1) . substr($start, 4) : $start;
}

/**
 * The start of each leave year (cron): what is over the carry-over limit goes, then the yearly grant comes in. Not in
 * the leave year someone was hired in - theirs starts at the next - and no carry-over for years before the bank was
 * made; a bank made mid-year grants this year at once. For the first LEAVE_CARRYOVER_DAYS the carry-over is worked
 * out again each run, so last year's late changes still count. Lines for the log.
 */
function leaveYearEnds() {
    global $mysqli;
    $log = [];
    $done = [];
    $result = mysqli_query($mysqli, "SELECT leave_ledger_user_id, leave_ledger_bank_id, leave_ledger_kind, leave_ledger_ref, leave_ledger_minutes FROM leave_ledger
        WHERE leave_ledger_kind IN ('carryover', 'grant') AND leave_ledger_date >= '" . (intval(date('Y')) - 2) . "-01-01'");
    while ($row = mysqli_fetch_row($result)) {
        $done["$row[0]-$row[1]-$row[2]-$row[3]"] = intval($row[4]);
    }
    foreach (timesheetUsers() as $user_id => $user) {
        $today = timesheetToday($user_id);
        foreach (leaveBanksFor($user_id) as $bank_id => $bank) {
            $year = leaveYearStart($bank, $user_id, $today);
            $hire = timesheetPerson($user_id)['hire_date'];
            if ($hire !== '' && $hire > $year) {
                continue;
            }
            $before = date('Y-m-d', strtotime("$year -1 day"));
            if ($bank['leave_bank_carryover_max'] !== null && substr($bank['leave_bank_created_at'], 0, 10) < $year
                && $today < date('Y-m-d', strtotime("$year +" . LEAVE_CARRYOVER_DAYS . ' days'))) {
                $removed = $done["$user_id-$bank_id-carryover-$year"] ?? 0;
                $balance = leaveCredited($user_id, $bank_id, $before) - $removed - leaveUsed($user_id, $bank, $before);
                $over = max(0, $balance - intval($bank['leave_bank_carryover_max']));
                if (-$removed !== $over) {
                    mysqli_query($mysqli, "DELETE FROM leave_ledger WHERE leave_ledger_user_id = $user_id AND leave_ledger_bank_id = " . intval($bank_id) . "
                        AND leave_ledger_kind = 'carryover' AND leave_ledger_ref = '" . escapeSql($year) . "'");
                    leavePost($user_id, $bank_id, $before, -$over, 'carryover', $year, 'Over the carry-over limit at year end');
                    $log[] = "{$user['user_name']} {$bank['leave_bank_name']}: " . timesheetHours($over, false, 'decimal') . ' h over the carry-over limit';
                }
            }
            if ($bank['leave_bank_method'] === 'yearly' && !isset($done["$user_id-$bank_id-grant-$year"]) && !leaveWaiting($bank, $user_id, $today)) {
                $rate = leaveRate($user_id, $bank_id)['rate'] ?? intval($bank['leave_bank_rate']);
                if ($bank['leave_bank_max'] !== null) {
                    $rate = max(0, min($rate, intval($bank['leave_bank_max']) - (leaveCredited($user_id, $bank_id, $year) - leaveUsed($user_id, $bank, $year))));
                }
                if (leavePost($user_id, $bank_id, $year, $rate, 'grant', $year, 'Yearly grant')) {
                    $log[] = "{$user['user_name']} {$bank['leave_bank_name']}: " . timesheetHours($rate, false, 'decimal') . ' h granted';
                }
            }
        }
    }
    return $log;
}

/**
 * Without approval, a pay period earns once its hours have settled (cron): when it locks, or 7 days after it ends.
 * The last few periods, each once - one that earned nothing is looked at again, in case hours were added. Lines for the log.
 */
function leaveAccrueEnded() {
    global $mysqli;
    $log = [];
    if (timesheetSettings()['approval']) {
        return $log;
    }
    $wait = timesheetSettings()['lock_days'] ?: 7;
    $period = timesheetPeriodShift(timesheetPeriodFor(), -1);
    for ($i = 0; $i < 4; $i++, $period = timesheetPeriodShift($period, -1)) {
        if (date('Y-m-d') <= date('Y-m-d', strtotime($period['end'] . " +$wait days"))) {
            continue;
        }
        foreach (timesheetUsers(timesheetUsersWithActivity($period['start'], $period['end'])) as $user_id => $user) {
            $done = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM leave_ledger WHERE leave_ledger_user_id = $user_id AND leave_ledger_kind = 'accrual'
                AND leave_ledger_ref = '" . escapeSql($period['start']) . "' LIMIT 1"));
            $accrues = array_filter(leaveBanksFor($user_id), function ($bank) {
                return in_array($bank['leave_bank_method'], ['period', 'worked'], true);
            });
            if (!$done && $accrues && leaveAccruePeriod($user_id, $period)) {
                $log[] = "{$user['user_name']}: leave earned for {$period['label']}";
            }
        }
    }
    return $log;
}

/**
 * A save on a timesheet would take a bank below zero where that isn't allowed - why, or ''. $wanted is
 * [date][charge_code_id] => minutes about to be saved, $current the entries there now.
 */
function leaveCheckSave($user_id, array $wanted, array $current) {
    foreach (leaveBanksFor($user_id) as $bank) {
        if (intval($bank['leave_bank_allow_negative']) || !$bank['codes']) {
            continue;
        }
        $change = 0;
        foreach ($wanted as $date => $by_code) {
            foreach ($by_code as $code_id => $minutes) {
                if (in_array(intval($code_id), $bank['codes'], true)) {
                    $change += $minutes - intval($current[$date][$code_id]['minutes'] ?? 0);
                }
            }
        }
        if ($change > 0 && ($left = leaveBalance($user_id, $bank)['booked']) - $change < 0) {
            return 'not enough ' . $bank['leave_bank_name'] . ' - ' . timesheetHours(max(0, $left), false) . ' hours left';
        }
    }
    return '';
}

/** A person's ledger on a bank, newest first, with what was used each day. */
function leaveHistory($user_id, array $bank, $limit = 60) {
    global $mysqli;
    $rows = mysqli_fetch_all(mysqli_query($mysqli, "SELECT leave_ledger_id, leave_ledger_date AS date, leave_ledger_minutes AS minutes, leave_ledger_kind AS kind, leave_ledger_note AS note,
            user_name AS created_by_name
        FROM leave_ledger LEFT JOIN users ON user_id = leave_ledger_created_by WHERE leave_ledger_user_id = " . intval($user_id) . " AND leave_ledger_bank_id = " . intval($bank['leave_bank_id']) . "
        ORDER BY leave_ledger_date DESC, leave_ledger_id DESC LIMIT " . intval($limit)), MYSQLI_ASSOC);
    if ($bank['codes']) {
        $result = mysqli_query($mysqli, "SELECT timesheet_entry_date, SUM(timesheet_entry_minutes), GROUP_CONCAT(timesheet_entry_note SEPARATOR '; ') FROM timesheet_entries
            WHERE timesheet_entry_source = 'manual' AND timesheet_entry_user_id = " . intval($user_id) . " AND timesheet_entry_charge_code_id IN (" . implode(',', $bank['codes']) . ")
            AND timesheet_entry_minutes > 0 GROUP BY timesheet_entry_date ORDER BY timesheet_entry_date DESC LIMIT " . intval($limit));
        while ($row = mysqli_fetch_row($result)) {
            $rows[] = ['leave_ledger_id' => 0, 'date' => $row[0], 'minutes' => -intval($row[1]), 'kind' => 'used', 'note' => $row[2], 'created_by_name' => null];
        }
    }
    usort($rows, function ($a, $b) {
        return strcmp($b['date'], $a['date']);
    });
    return array_slice($rows, 0, $limit);
}

/** The balances on a timesheet (agent/timesheet.php) - each bank, drawn again after each save. '' when there are none. */
function leaveTimesheetBox($user_id) {
    $banks = array_filter(leaveBanksFor($user_id), function ($bank) {
        return $bank['codes'];
    });
    if (!$banks) {
        return '';
    }
    $html = '<div class="d-flex flex-wrap gap-2 mb-3">';
    foreach ($banks as $bank_id => $bank) {
        $balance = leaveBalance($user_id, $bank);
        $html .= '<div class="itflow-timesheet-stat flex-fill">'
            . '<div class="small text-body-secondary"><i class="fas fa-fw fa-umbrella-beach me-1"></i>' . escapeHtml($bank['leave_bank_name']) . ' left'
            . ' <a href="#" class="ajax-modal ms-1" data-modal-url="modals/timesheet/timesheet_leave.php?user_id=' . intval($user_id) . '&bank_id=' . intval($bank_id) . '">History</a></div>'
            . '<div class="fs-5 fw-semibold' . ($balance['booked'] < 0 ? ' text-danger' : '') . '">' . timesheetHours($balance['booked'], false) . '</div>'
            . '<div class="small text-body-secondary">' . escapeHtml(leaveBalanceAhead($balance) !== '' ? timesheetHours($balance['now'], false) . ' today, ' . leaveBalanceAhead($balance) : leaveRuleText($bank, leaveRate($user_id, $bank_id)['rate'])) . '</div></div>';
    }
    return $html . '</div>';
}
