<?php

/*
 * ITFlow - California time records for non-exempt people (database 4.5.9), part of timesheets
 * (functions/timesheets.php). Who: Admin > Settings > Timesheets > People, "California non-exempt rules",
 * from a date (timesheet_people.timesheet_person_california_from) - never contractors.
 *
 * For them the timesheet also records each day when work starts and ends and when each meal period starts and
 * ends (Labor Code 1174, the IWC wage orders' section 7), to the minute and never rounded - typed by the person,
 * every change kept (timesheet_time_changes) with who made it and why; a change made by someone else waits for
 * the person to acknowledge it. Those times are the hours worked: charge codes and ticket time say what the time
 * was spent on, and time on neither is "not on a code" - still worked and paid.
 *
 * Meal periods (Labor Code 512, wage order section 11): 30 minutes starting by the end of the 5th hour worked when
 * the day is over 5 hours, a second by the end of the 10th when it is over 10. A day whose times show one missing,
 * late or short asks the person why: they chose to skip, shorten or delay it (or waived it), or they weren't able
 * to take it - then an hour of premium pay is owed (Labor Code 226.7, at most one meal premium a day). Rest breaks
 * are paid and not recorded; a day the person says they couldn't take one owes a rest premium hour. Unanswered
 * counts as owed.
 *
 * Overtime (Labor Code 510): over 8 hours a day 1.5x, over 12 a day 2x, over 40 regular hours a week 1.5x, and the
 * 7th day worked in a row in the workweek 1.5x for its first 8 hours, 2x after. Premium hours are paid on top and
 * aren't hours worked.
 *
 * Submitting a period takes a signed attestation (timesheet_attestations): the statement word for word, the typed
 * name, when, from where, and a copy of the times signed for. Taking it back, sending it back or reopening it sets
 * the signature aside, and the next submit signs again.
 *
 * This is the record-keeping side, not legal advice - the rules and the statement's wording are for an employment
 * lawyer to confirm.
 */

const TIMESHEET_CA_ATTEST_VERSION = '2026-10';
const TIMESHEET_CA_ANSWERS = ['chose' => 'I chose to skip, shorten or delay it', 'not_provided' => 'I was not able to take it (premium hour owed)'];

/** Most blocks of work in a day - the page's "Add another block" stops there too. */
const TIMESHEET_CA_MAX_BLOCKS = 12;

/** Is this person on California non-exempt rules - on a date (a day, or a period's last day), from the day the rules started for them? */
function timesheetCaOn($user_id, $date = null) {
    $person = timesheetPerson($user_id);
    return $person['pay_type'] !== 'contractor' && $person['california_from'] !== '' && ($date === null || $date >= $person['california_from']);
}

/*
 * ---------- reading the records ----------
 */

/** Work periods: [user_id][date] => [['start', 'end' (Y-m-d H:i:s, as typed), 'gap' => '' (the first) | meal | off], ...] in order. */
function timesheetCaPeriods(array $user_ids, $from, $to) {
    global $mysqli;
    $user_ids = timesheetIds($user_ids);
    $periods = [];
    if ($user_ids) {
        $result = mysqli_query($mysqli, "SELECT work_period_user_id, work_period_date, work_period_start_at, work_period_end_at, work_period_gap_before FROM timesheet_work_periods
            WHERE work_period_user_id IN (" . implode(',', $user_ids) . ") AND work_period_date BETWEEN '" . escapeSql($from) . "' AND '" . escapeSql($to) . "' ORDER BY work_period_start_at");
        while ($row = mysqli_fetch_row($result)) {
            $list = &$periods[intval($row[0])][$row[1]];
            $list[] = ['start' => $row[2], 'end' => $row[3], 'gap' => $list ? ($row[4] === 'off' ? 'off' : 'meal') : ''];
            unset($list);
        }
    }
    return $periods;
}

/*
 * ---------- the rules ----------
 */

/**
 * A day's work periods against the meal rules: ['worked' => minutes, 'meals' => [1 => status, 2 => status]] - null when
 * that meal isn't due, else ok | missing | late | short. Time off between split shifts counts like a meal break here.
 */
function timesheetCaAnalyze(array $periods) {
    $worked = 0;
    $gaps = [];
    $last_end = null;
    foreach ($periods as $p) {
        $start = strtotime($p['start']);
        $end = strtotime($p['end']);
        if ($last_end !== null) {
            $gaps[] = ['before' => $worked, 'minutes' => intdiv(max(0, $start - $last_end), 60)];
        }
        $worked += intdiv(max(0, $end - $start), 60);
        $last_end = $end;
    }
    $meals = [1 => null, 2 => null];
    $used = -1;
    foreach ([1 => 300, 2 => 600] as $n => $by) {
        if ($worked <= $by) {
            continue;
        }
        $status = 'missing';
        foreach ($gaps as $i => $gap) {
            if ($i > $used && $gap['minutes'] >= 30 && $gap['before'] <= $by) {
                $status = 'ok';
                $used = $i;
                break;
            }
        }
        // Not met: say how, and let a later or shorter break stand in for this meal, so the next one is judged on its own
        if ($status !== 'ok' && isset($gaps[$used + 1])) {
            $used++;
            $status = $gaps[$used]['before'] <= $by ? 'short' : 'late';
        }
        $meals[$n] = $status;
    }
    return ['worked' => $worked, 'meals' => $meals];
}

/** "No 2nd meal period (due for a day over 10 hours)", "1st meal period started after the end of the 5th hour", ... */
function timesheetCaIssueText($n, $status) {
    $which = $n === 1 ? '1st' : '2nd';
    return [
        'missing' => "No $which meal period (due for a day over " . ($n === 1 ? '5' : '10') . ' hours)',
        'late' => "$which meal period started after the end of the " . ($n === 1 ? '5th' : '10th') . ' hour',
        'short' => "$which meal period was under 30 minutes",
    ][$status] ?? '';
}

/**
 * California days: [user_id][date] => ['clocked', 'meals', 'issues' => [n => status], 'unanswered' => [n ...],
 * 'answers', 'meal_premium', 'rest_premium' (minutes), 'periods']. On a day approved since its pay figures were
 * kept, whether it's a California day and its premiums are as approved; other days follow the person's rules now.
 */
function timesheetCaDays(array $user_ids, $from, $to) {
    $user_ids = timesheetIds($user_ids);
    return timesheetMemo('ca_days', [$user_ids, $from, $to], function () use ($user_ids, $from, $to) {
        $stored = timesheetStoredRules($user_ids, $from, $to);
        $ca_users = array_values(array_filter($user_ids, function ($user_id) use ($stored) {
            return timesheetCaOn($user_id) || in_array(true, array_column($stored[$user_id] ?? [], 'ca'), true);
        }));
        if (!$ca_users) {
            return [];
        }
        $periods = timesheetCaPeriods($ca_users, $from, $to);
        $answers = timesheetDayAnswers($ca_users, $from, $to);
        $days = [];
        foreach ($ca_users as $user_id) {
            foreach (timesheetDateRange($from, $to) as $date) {
                $kept = $stored[$user_id][$date] ?? null;
                if ($kept ? !$kept['ca'] : !timesheetCaOn($user_id, $date)) {
                    continue;
                }
                $day_periods = $periods[$user_id][$date] ?? [];
                $a = timesheetCaAnalyze($day_periods);
                $answer = $answers[$user_id][$date] ?? ['meal1' => '', 'meal2' => '', 'rest_missed' => 0];
                $issues = array_filter($a['meals'], function ($status) {
                    return $status !== null && $status !== 'ok';
                });
                $unanswered = [];
                $premium = false;
                foreach ($issues as $n => $status) {
                    if (!isset(TIMESHEET_CA_ANSWERS[$answer["meal$n"]])) {
                        $unanswered[] = $n;
                    }
                    // Unanswered counts as owed until the person says otherwise
                    $premium = $premium || $answer["meal$n"] !== 'chose';
                }
                $days[$user_id][$date] = ['clocked' => $a['worked'], 'meals' => $a['meals'], 'issues' => $issues, 'unanswered' => $unanswered, 'answers' => $answer,
                    'meal_premium' => $kept ? $kept['meal_premium'] : ($premium ? 60 : 0), 'rest_premium' => $kept ? $kept['rest_premium'] : ($answer['rest_missed'] ? 60 : 0),
                    'periods' => $day_periods];
            }
        }
        return $days;
    });
}

/** California overtime over days of hours worked (date => minutes, from the start of a workweek, every date): date => ['regular', 'overtime', 'double']. */
function timesheetCaOvertime(array $worked) {
    ksort($worked);
    $out = [];
    $week_regular = [];
    foreach ($worked as $date => $w) {
        $w = max(0, intval($w));
        $week = timesheetWeekStart($date);
        // The 7th day in a row of the workweek: every day of the week so far worked
        $seventh = $w > 0 && (int) round((strtotime($date) - strtotime($week)) / 86400) === 6;
        for ($i = 0; $seventh && $i < 6; $i++) {
            $seventh = intval($worked[date('Y-m-d', strtotime("$week +$i days"))] ?? 0) > 0;
        }
        if ($seventh) {
            $regular = 0;
            $overtime = min($w, 480);
            $double = max(0, $w - 480);
        } else {
            $regular = min($w, 480);
            $double = max(0, $w - 720);
            $overtime = $w - $regular - $double;
        }
        // Over 40 regular hours in the workweek: the rest of the regular hours are overtime
        $so_far = $week_regular[$week] ?? 0;
        $past = max(0, $so_far + $regular - 2400) - max(0, $so_far - 2400);
        $week_regular[$week] = $so_far + $regular;
        $out[$date] = ['regular' => $regular - $past, 'overtime' => $overtime + $past, 'double' => $double];
    }
    return $out;
}

/*
 * ---------- the times ----------
 */

/** "8:00 AM - 12:00 PM, 12:30 PM - 5:00 PM", with "off" between split shifts (or "no times"). */
function timesheetCaPeriodsText(array $periods) {
    if (!$periods) {
        return 'no times';
    }
    $text = '';
    foreach (array_values($periods) as $i => $p) {
        $text .= ($i ? (($p['gap'] ?? '') === 'off' ? ' / off / ' : ', ') : '') . date('g:i A', strtotime($p['start'])) . ' - ' . date('g:i A', strtotime($p['end']))
            . (substr($p['end'], 0, 10) > substr($p['start'], 0, 10) ? ' (+1 day)' : '');
    }
    return $text;
}

/** A day's blocks for the timesheet page: [['start' => 'H:i', 'end' => 'H:i', 'gap' => '' | meal | off]]. */
function timesheetCaBlocks(array $periods) {
    return array_map(function ($p) {
        return ['start' => substr($p['start'], 11, 5), 'end' => substr($p['end'], 11, 5), 'gap' => (string) ($p['gap'] ?? '')];
    }, array_values($periods));
}

/**
 * A day's blocks (start, end, the gap before: meal | off) as work periods: [periods, error]. Empty rows are skipped.
 * Blocks go in time order: one ending before it starts runs past midnight, and one starting before the block above
 * ended is after midnight only when that leaves at most 12 hours between them - else it is out of order. A block
 * can't start and end at once, and the day spans 24 hours at most. Times are kept as typed.
 */
function timesheetCaParseBlocks($date, array $blocks) {
    $rows = [];
    foreach (array_values($blocks) as $block) {
        if (!is_array($block)) {
            continue;
        }
        $start = trim((string) ($block['start'] ?? ''));
        $end = trim((string) ($block['end'] ?? ''));
        if ($start === '' && $end === '') {
            continue;
        }
        foreach ([$start, $end] as $time) {
            if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time)) {
                return [[], $time === '' ? 'each block needs a start and an end' : "a time couldn't be read"];
            }
        }
        $rows[] = [$start, $end, ($block['gap'] ?? '') === 'off' ? 'off' : 'meal'];
    }
    if (count($rows) > TIMESHEET_CA_MAX_BLOCKS) {
        return [[], 'at most ' . TIMESHEET_CA_MAX_BLOCKS . ' blocks a day'];
    }
    $periods = [];
    $day = 0;
    $first = $last_end = null;
    // A clock time on the day, or a calendar day or more later - never 86400 seconds, an hour out on the nights the clocks change
    $at = function ($time, $days) use ($date) {
        return strtotime("$date $time" . ($days ? " +$days day" : ''));
    };
    foreach ($rows as $i => [$start_time, $end_time, $gap]) {
        $start = $at($start_time, $day);
        if ($last_end !== null && $start < $last_end) {
            $start = $at($start_time, ++$day);
            if ($start - $last_end > 12 * 3600) {
                return [[], 'blocks go in time order - ' . date('g:i A', $start) . ' starts before the block above it ends'];
            }
        }
        $end = $at($end_time, $day);
        if ($end === $start) {
            return [[], "a block can't start and end at the same time"];
        }
        if ($end < $start) {
            $end = $at($end_time, ++$day);
        }
        $first = $first ?? $start;
        if ($end > strtotime(date('Y-m-d H:i:s', $first) . ' +1 day') || $day > 1) {
            return [[], 'spans more than 24 hours'];
        }
        $periods[] = ['start' => date('Y-m-d H:i:s', $start), 'end' => date('Y-m-d H:i:s', $end), 'gap' => $i ? $gap : ''];
        $last_end = $end;
    }
    return [$periods, ''];
}

/**
 * Save the times and answers of one day from the timesheet page: $blocks [i][start|end|gap], $answers [meal1|meal2|
 * rest_missed]. Only the person answers their own meal questions; someone else changing the times says why, and the
 * person is asked to acknowledge it. [ok, message, whether anything changed]
 */
function timesheetCaSave(array $sheet, array $period, $date, array $blocks, array $answers, $reason) {
    global $mysqli, $session_user_id;
    $user_id = intval($sheet['timesheet_user_id']);
    $own = $user_id === intval($session_user_id);
    $reason = mb_substr(trim((string) $reason), 0, 255);
    $label = date('D, M j', strtotime($date));
    if (timesheetLockedDates($user_id, $date, $date, ['submitted', 'approved'], $period['start'])) {
        return [false, "$label is on another timesheet that is handed in.", false];
    }
    [$periods, $error] = timesheetCaParseBlocks($date, $blocks);
    if ($error !== '') {
        return [false, "Not saved - $label: $error.", false];
    }
    if ($periods && $date > timesheetToday($user_id)) {
        return [false, "Not saved - $label: times go on once the day has come.", false];
    }
    $current = timesheetCaPeriods([$user_id], $date, $date)[$user_id][$date] ?? [];
    $times_changed = timesheetCaPeriodsText($periods) !== timesheetCaPeriodsText($current);
    if ($times_changed && !$own && $reason === '') {
        return [false, 'Not saved - say why you are changing their times (they see it and are asked to acknowledge it).', false];
    }
    $date_sql = escapeSql($date);
    if ($times_changed) {
        mysqli_query($mysqli, "DELETE FROM timesheet_work_periods WHERE work_period_user_id = $user_id AND work_period_date = '$date_sql'");
        foreach ($periods as $p) {
            mysqli_query($mysqli, "INSERT INTO timesheet_work_periods SET work_period_user_id = $user_id, work_period_date = '$date_sql', work_period_start_at = '{$p['start']}',
                work_period_end_at = '{$p['end']}', work_period_gap_before = " . ($p['gap'] === 'off' ? "'off'" : 'NULL') . ", work_period_updated_by = " . intval($session_user_id));
        }
        mysqli_query($mysqli, "INSERT INTO timesheet_time_changes SET time_change_user_id = $user_id, time_change_date = '$date_sql', time_change_by = " . intval($session_user_id) . ",
            time_change_by_name = '" . escapeSql(mb_substr(timesheetWho(), 0, 200)) . "', time_change_before = '" . escapeSql(timesheetCaPeriodsText($current)) . "',
            time_change_after = '" . escapeSql(timesheetCaPeriodsText($periods)) . "', time_change_reason = " . ($reason === '' ? 'NULL' : "'" . escapeSql($reason) . "'") . ",
            time_change_acknowledged_at = " . ($own ? 'NOW()' : 'NULL'));
    }
    // The person's own answers about their meal periods and rest breaks
    $answered = false;
    if ($own) {
        $before = timesheetDayAnswers([$user_id], $date, $date)[$user_id][$date] ?? ['meal1' => '', 'meal2' => '', 'rest_missed' => 0];
        $meal1 = isset(TIMESHEET_CA_ANSWERS[$answers['meal1'] ?? '']) ? $answers['meal1'] : '';
        $meal2 = isset(TIMESHEET_CA_ANSWERS[$answers['meal2'] ?? '']) ? $answers['meal2'] : '';
        $rest = empty($answers['rest_missed']) ? 0 : 1;
        if ([$meal1, $meal2, $rest] !== [$before['meal1'], $before['meal2'], $before['rest_missed']]) {
            $set = "timesheet_day_meal1 = " . ($meal1 === '' ? 'NULL' : "'$meal1'") . ", timesheet_day_meal2 = " . ($meal2 === '' ? 'NULL' : "'$meal2'") . ",
                timesheet_day_rest_missed = $rest, timesheet_day_updated_by = $user_id";
            mysqli_query($mysqli, "INSERT INTO timesheet_days SET timesheet_day_user_id = $user_id, timesheet_day_date = '$date_sql', $set ON DUPLICATE KEY UPDATE $set");
            $answered = true;
        }
    }
    if ($times_changed || $answered) {
        timesheetForget();
        timesheetCaChangedAfterSigning($sheet, $period);
        $sheet = timesheetSheetSaved($user_id, $period);
        if (!$own && $times_changed) {
            logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . ' changed the work times of ' . timesheetUserName($user_id) . " on $label - $reason"), 0, $sheet['timesheet_id']);
            timesheetNotify($user_id, timesheetWho() . " changed your work times on $label - please review them", timesheetLink($user_id, $period), $sheet['timesheet_id']);
        }
    }
    return [true, '', $times_changed || $answered];
}

/** Changes to a person's times in a period, newest first. */
function timesheetCaChanges($user_id, array $period) {
    global $mysqli;
    return mysqli_fetch_all(mysqli_query($mysqli, "SELECT time_change_id, time_change_date, time_change_by, time_change_by_name, time_change_at, time_change_before, time_change_after,
        time_change_reason, time_change_acknowledged_at FROM timesheet_time_changes WHERE time_change_user_id = " . intval($user_id) . "
        AND time_change_date BETWEEN '" . escapeSql($period['start']) . "' AND '" . escapeSql($period['end']) . "' ORDER BY time_change_id DESC"), MYSQLI_ASSOC);
}

/** Changes someone else made to a person's times and they haven't acknowledged yet. */
function timesheetCaUnacknowledged($user_id, array $period) {
    return array_values(array_filter(timesheetCaChanges($user_id, $period), function ($change) {
        return $change['time_change_acknowledged_at'] === null;
    }));
}

/** The signed-in person acknowledges the changes others made to their times in a period. How many. */
function timesheetCaAcknowledge(array $period) {
    global $mysqli, $session_user_id;
    mysqli_query($mysqli, "UPDATE timesheet_time_changes SET time_change_acknowledged_at = NOW() WHERE time_change_user_id = " . intval($session_user_id) . "
        AND time_change_acknowledged_at IS NULL AND time_change_date BETWEEN '" . escapeSql($period['start']) . "' AND '" . escapeSql($period['end']) . "'");
    return mysqli_affected_rows($mysqli);
}

/*
 * ---------- submitting, and the attestation ----------
 */

/** What stops a period being submitted: days with time on tickets or work codes but no start and end times, and meal questions not answered. */
function timesheetCaProblems($user_id, array $period) {
    $user_id = intval($user_id);
    $days = timesheetDays([$user_id], $period['start'], $period['end'])[$user_id] ?? [];
    $problems = [];
    foreach (timesheetCaDays([$user_id], $period['start'], $period['end'])[$user_id] ?? [] as $date => $c) {
        $label = date('D, M j', strtotime($date));
        $d = $days[$date] ?? [];
        if (!$c['clocked'] && intval($d['billable'] ?? 0) + intval($d['other'] ?? 0) + intval($d['work'] ?? 0) + intval($d['lost'] ?? 0)) {
            $problems[] = "$label: hours on tickets or charge codes, but no start and end times";
        }
        foreach ($c['unanswered'] as $n) {
            $problems[] = "$label: " . timesheetCaIssueText($n, $c['issues'][$n]) . ' - say why';
        }
    }
    return $problems;
}

/** The statement the person signs, with their name in it. */
function timesheetCaStatement($name, array $period) {
    return "I, $name, certify that this timesheet for {$period['label']} is complete and accurate. It shows every start and end time "
        . "of the work I did and of my meal periods, including any work before or after my shift, and I did not work off the clock. "
        . "Where a meal period was missed, late or short, or I could not take a rest break, I have said so on that day. "
        . "I understand I am owed one hour of premium pay for each day I was not able to take a meal period, and one for each day I was not "
        . "able to take a rest break, and that I can raise any problem with my hours without retaliation.";
}

/** A timesheet's signature, when it has one not set aside - or null. */
function timesheetCaAttestation($timesheet_id) {
    global $mysqli;
    if (!intval($timesheet_id)) {
        return null;
    }
    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT attestation_id, attestation_at, attestation_signature_name, attestation_breaks_ok, attestation_exceptions
        FROM timesheet_attestations WHERE attestation_timesheet_id = " . intval($timesheet_id) . " AND attestation_superseded_at IS NULL ORDER BY attestation_id DESC LIMIT 1")) ?: null;
}

/** Set a timesheet's signature aside - taken back, sent back, reopened. */
function timesheetCaSupersede($timesheet_id) {
    global $mysqli;
    mysqli_query($mysqli, "UPDATE timesheet_attestations SET attestation_superseded_at = NOW() WHERE attestation_timesheet_id = " . intval($timesheet_id) . " AND attestation_superseded_at IS NULL");
}

/**
 * After a change to a signed timesheet's times, answers or hours: the signature no longer covers what is there, so it
 * is set aside and the person signs again - a submitted one goes back to them, saying why.
 */
function timesheetCaChangedAfterSigning(array $sheet, array $period) {
    global $mysqli, $session_user_id;
    $timesheet_id = intval($sheet['timesheet_id'] ?? 0);
    if (!$timesheet_id || !timesheetCaAttestation($timesheet_id)) {
        return;
    }
    timesheetCaSupersede($timesheet_id);
    mysqli_query($mysqli, "UPDATE timesheets SET timesheet_status = 'returned', timesheet_decided_by = " . intval($session_user_id) . ", timesheet_decided_at = NOW(),
        timesheet_decision_note = '" . escapeSql(mb_substr('Changed after it was signed by ' . timesheetWho() . ' - check it and sign it again', 0, 255)) . "'
        WHERE timesheet_id = $timesheet_id AND timesheet_status = 'submitted'");
    $returned = mysqli_affected_rows($mysqli) === 1;
    logAudit('Timesheet', 'Edit', escapeSql(timesheetWho() . ' changed the signed timesheet of ' . timesheetUserName($sheet['timesheet_user_id']) . " for {$period['label']} - the signature was set aside"
        . ($returned ? ' and it went back to them' : '')), 0, $timesheet_id);
    if (intval($sheet['timesheet_user_id']) !== intval($session_user_id)) {
        timesheetNotify($sheet['timesheet_user_id'], "Your timesheet for {$period['label']} was changed after you signed it - please check it and sign it again",
            timesheetLink($sheet['timesheet_user_id'], $period), $timesheet_id, true);
    }
}

/**
 * Sign: $post has timesheet_ca_accurate, timesheet_ca_breaks (ok | exceptions), timesheet_ca_exceptions and
 * timesheet_ca_signature. Only the person signs their own. Keeps the statement, their answer and a copy of the
 * period's times and totals. [ok, message]
 */
function timesheetCaAttest($user_id, array $period, array $post) {
    global $mysqli, $session_user_id;
    $user_id = intval($user_id);
    if ($user_id !== intval($session_user_id)) {
        return [false, 'Only they can sign their timesheet - ask them to submit it.'];
    }
    if ($problems = timesheetCaProblems($user_id, $period)) {
        return [false, 'Not submitted - ' . implode('; ', array_slice($problems, 0, 4)) . (count($problems) > 4 ? ' (and ' . (count($problems) - 4) . ' more)' : '') . '.'];
    }
    $name = trim((string) ($post['timesheet_ca_signature'] ?? ''));
    $exceptions = mb_substr(trim((string) ($post['timesheet_ca_exceptions'] ?? '')), 0, 2000);
    $breaks = (string) ($post['timesheet_ca_breaks'] ?? '');
    $user_name = timesheetUserName($user_id);
    if (empty($post['timesheet_ca_accurate'])) {
        return [false, 'Not submitted - tick the box to certify your hours.'];
    }
    if (!in_array($breaks, ['ok', 'exceptions'], true)) {
        return [false, 'Not submitted - say whether you had your meal periods and rest breaks.'];
    }
    if ($breaks === 'exceptions' && $exceptions === '') {
        return [false, 'Not submitted - describe the missed or short breaks.'];
    }
    if (mb_strtolower(preg_replace('/\s+/', ' ', $name)) !== mb_strtolower(preg_replace('/\s+/', ' ', trim($user_name)))) {
        return [false, "Not submitted - type your name exactly as $user_name to sign."];
    }
    $sheet = timesheetSheetSaved($user_id, $period);
    $totals = timesheetTotals([$user_id], $period['start'], $period['end'])[$user_id];
    $snapshot = ['days' => [], 'totals' => array_intersect_key($totals, array_flip(['worked', 'leave', 'paid', 'regular', 'overtime', 'double', 'meal_premium', 'rest_premium']))];
    foreach (timesheetCaDays([$user_id], $period['start'], $period['end'])[$user_id] ?? [] as $date => $c) {
        if ($c['periods'] || $c['issues'] || $c['answers']['rest_missed']) {
            $snapshot['days'][$date] = ['times' => timesheetCaPeriodsText($c['periods']), 'worked' => $c['clocked'], 'rest_missed' => $c['answers']['rest_missed'],
                'meals' => array_map(function ($n) use ($c) {
                    return timesheetCaIssueText($n, $c['issues'][$n]) . ': ' . (TIMESHEET_CA_ANSWERS[$c['answers']["meal$n"]] ?? 'not answered');
                }, array_keys($c['issues']))];
        }
    }
    timesheetCaSupersede($sheet['timesheet_id']);
    mysqli_query($mysqli, "INSERT INTO timesheet_attestations SET attestation_timesheet_id = " . intval($sheet['timesheet_id']) . ", attestation_user_id = $user_id,
        attestation_period_start = '" . escapeSql($period['start']) . "', attestation_period_end = '" . escapeSql($period['end']) . "',
        attestation_signature_name = '" . escapeSql(mb_substr($name, 0, 200)) . "', attestation_ip = '" . escapeSql(mb_substr((string) getIP(), 0, 64)) . "',
        attestation_user_agent = '" . escapeSql(mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)) . "', attestation_text_version = '" . TIMESHEET_CA_ATTEST_VERSION . "',
        attestation_statement = '" . mysqli_real_escape_string($mysqli, timesheetCaStatement($user_name, $period)) . "', attestation_breaks_ok = " . ($breaks === 'ok' ? 1 : 0) . ",
        attestation_exceptions = " . ($breaks === 'ok' ? 'NULL' : "'" . mysqli_real_escape_string($mysqli, $exceptions) . "'") . ",
        attestation_snapshot = '" . mysqli_real_escape_string($mysqli, json_encode($snapshot)) . "'");
    // Signing acknowledges the changes others made, which the statement covers
    timesheetCaAcknowledge($period);
    logAudit('Timesheet', 'Edit', escapeSql("$user_name signed the attestation for their timesheet of {$period['label']}"), 0, $sheet['timesheet_id']);
    return [true, 'Signed'];
}

/*
 * ---------- on the timesheet page (agent/timesheet.php) ----------
 */

/** Changes to the times: the person acknowledges those others made; everyone sees the history. '' when not on the rules. */
function timesheetCaChangesBox($user_id, array $period, $own) {
    if (!timesheetCaOn($user_id, $period['end'])) {
        return '';
    }
    $changes = timesheetCaChanges($user_id, $period);
    $others = array_values(array_filter($changes, function ($change) use ($user_id) {
        return intval($change['time_change_by']) !== intval($user_id);
    }));
    if (!$others) {
        return $changes ? '<details class="small text-body-secondary mb-3"><summary>Change history (' . count($changes) . ')</summary>' . timesheetCaChangesTable($changes) . '</details>' : '';
    }
    $waiting = count(array_filter($others, function ($change) {
        return $change['time_change_acknowledged_at'] === null;
    }));
    $html = '<div class="alert ' . ($waiting ? 'alert-warning' : 'alert-light border') . ' small mb-3"><div class="d-flex flex-wrap align-items-center gap-2 mb-2"><strong class="me-auto"><i class="fas fa-user-edit me-1"></i>'
        . ($waiting ? "$waiting change" . ($waiting === 1 ? '' : 's') . ' to ' . ($own ? 'your' : 'their') . ' times made by someone else - ' . ($own ? 'please review' : 'waiting for them to acknowledge')
            : 'Changes made by someone else (acknowledged)') . '</strong>';
    if ($own && $waiting) {
        $html .= '<form action="post.php" method="post" class="m-0"><input type="hidden" name="csrf_token" value="' . escapeHtml($_SESSION['csrf_token']) . '">'
            . '<button type="submit" name="acknowledge_timesheet_changes" value="' . escapeHtml($period['start']) . '" class="btn btn-sm btn-warning"><i class="fas fa-check me-1"></i>I Have Reviewed These</button></form>';
    }
    return $html . '</div>' . timesheetCaChangesTable($others)
        . (count($changes) > count($others) ? '<details class="mt-2"><summary>All changes (' . count($changes) . ')</summary>' . timesheetCaChangesTable($changes) . '</details>' : '') . '</div>';
}

function timesheetCaChangesTable(array $changes) {
    $html = '<div class="table-responsive"><table class="table table-sm mb-0 small"><thead><tr><th>Day</th><th>Changed</th><th>By</th><th>Before</th><th>After</th><th>Why</th><th>Acknowledged</th></tr></thead><tbody>';
    foreach ($changes as $change) {
        $html .= '<tr><td class="text-nowrap">' . date('D, M j', strtotime($change['time_change_date'])) . '</td><td class="text-nowrap">' . date('M j, g:i A', strtotime($change['time_change_at'])) . '</td>'
            . '<td>' . escapeHtml($change['time_change_by_name']) . '</td><td>' . escapeHtml($change['time_change_before']) . '</td><td>' . escapeHtml($change['time_change_after']) . '</td>'
            . '<td>' . escapeHtml((string) $change['time_change_reason']) . '</td><td class="text-nowrap">'
            . ($change['time_change_acknowledged_at'] ? date('M j, g:i A', strtotime($change['time_change_acknowledged_at'])) : '<span class="text-warning-emphasis">Not yet</span>') . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/** "Before you can submit" for the signing window ('' when nothing). */
function timesheetCaProblemsHtml(array $problems) {
    return $problems ? '<div class="alert alert-warning small"><strong>Before you can submit:</strong><ul class="mb-0">' . implode('', array_map(function ($problem) {
        return '<li>' . escapeHtml($problem) . '</li>';
    }, $problems)) . '</ul></div>' : '';
}

/** The signing window, posted with the timesheet's form - opened by agent/js/timesheet.js when Submit is pressed. */
function timesheetCaSignModal($user_id, array $period, $form_id) {
    $name = timesheetUserName($user_id);
    $form = ' form="' . escapeHtml($form_id) . '"';
    return '<div class="modal fade" id="timesheetSign" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg"><div class="modal-content">'
        . '<div class="modal-header bg-dark"><h5 class="modal-title"><i class="fas fa-fw fa-file-signature me-2"></i>Sign and Submit Your Hours</h5><button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button></div>'
        . '<div class="modal-body"><div data-timesheet-ca-problems>' . timesheetCaProblemsHtml(timesheetCaProblems($user_id, $period)) . '</div>'
        . '<p class="border rounded p-3 bg-body-tertiary">' . escapeHtml(timesheetCaStatement($name, $period)) . '</p>'
        . '<div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="timesheet_ca_accurate" value="1" id="timesheetCaAccurate"' . $form . '><label class="form-check-label" for="timesheetCaAccurate">'
        . 'I certify the times on this timesheet are complete and accurate, and I did not work off the clock.</label></div>'
        . '<div class="mb-2 fw-semibold">Meal periods and rest breaks</div>'
        . '<div class="form-check"><input class="form-check-input" type="radio" name="timesheet_ca_breaks" value="ok" id="timesheetCaBreaksOk"' . $form . '><label class="form-check-label" for="timesheetCaBreaksOk">'
        . 'I was able to take every meal period and rest break I was entitled to, except where I said otherwise on the day.</label></div>'
        . '<div class="form-check mb-2"><input class="form-check-input" type="radio" name="timesheet_ca_breaks" value="exceptions" id="timesheetCaBreaksNo"' . $form . '><label class="form-check-label" for="timesheetCaBreaksNo">'
        . 'Something else to report about my breaks or hours:</label></div>'
        . '<div class="input-group mb-3"><span class="input-group-text"><i class="fas fa-fw fa-comment"></i></span><textarea class="form-control" name="timesheet_ca_exceptions" rows="2" maxlength="2000"' . $form
        . ' placeholder="e.g. On Tuesday I could not take my afternoon rest break; I answered a call during lunch on the 9th"></textarea></div>'
        . '<label class="form-label" for="timesheetCaSignature">Type your full name to sign <span class="text-body-secondary small">(' . escapeHtml($name) . ')</span></label>'
        . '<div class="input-group"><span class="input-group-text"><i class="fas fa-fw fa-signature"></i></span><input type="text" class="form-control" id="timesheetCaSignature" name="timesheet_ca_signature" maxlength="200" autocomplete="off"' . $form . '></div>'
        . '<div class="form-text">Signed electronically with the date, time and where it was sent from. Your manager is told about anything you report.</div>'
        . '</div><div class="modal-footer"><button type="submit" name="timesheet_save" value="submit" class="btn btn-success"' . $form . '><i class="fas fa-file-signature me-2"></i>Sign and Submit</button>'
        . '<button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button></div></div></div></div>';
}

/** What the approver sees about the signature in the Approve window. '' when not on the rules. */
function timesheetCaApproverNote($user_id, array $period, array $sheet) {
    if (!timesheetCaOn($user_id, $period['end'])) {
        return '';
    }
    $attest = timesheetCaAttestation($sheet['timesheet_id']);
    $t = timesheetTotals([$user_id], $period['start'], $period['end'])[intval($user_id)];
    $html = '<div class="border rounded p-2 small mb-3"><div class="fw-semibold mb-1"><i class="fas fa-user-clock me-1"></i>California non-exempt</div>'
        . timesheetHours($t['worked'], false) . ' h worked · ' . timesheetHours($t['overtime'], false) . ' h overtime · ' . timesheetHours($t['double'], false) . ' h double time'
        . ($t['meal_premium'] ? ' · <span class="text-danger">' . intdiv($t['meal_premium'], 60) . ' meal premium hour(s)</span>' : '')
        . ($t['rest_premium'] ? ' · <span class="text-danger">' . intdiv($t['rest_premium'], 60) . ' rest premium hour(s)</span>' : '') . '<br>';
    if ($attest) {
        $html .= '<i class="fas fa-file-signature text-success me-1"></i>Signed by ' . escapeHtml($attest['attestation_signature_name']) . ' on ' . date('M j, g:i A', strtotime($attest['attestation_at']));
        if (!intval($attest['attestation_breaks_ok'])) {
            $html .= '<div class="alert alert-warning py-1 px-2 mt-1 mb-0"><strong>They reported:</strong> ' . nl2br(escapeHtml((string) $attest['attestation_exceptions'])) . '</div>';
        }
    } else {
        $html .= '<span class="text-danger"><i class="fas fa-exclamation-circle me-1"></i>Not signed by them yet - it can\'t be approved until they submit it.</span>';
    }
    if ($waiting = count(timesheetCaUnacknowledged($user_id, $period))) {
        $html .= '<div class="text-warning-emphasis mt-1"><i class="fas fa-user-edit me-1"></i>' . $waiting . ' change(s) to their times they haven\'t acknowledged yet.</div>';
    }
    return $html . '</div>';
}
