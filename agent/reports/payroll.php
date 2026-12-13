<?php

/*
 * Payroll - each person's hours from their timesheets (functions/timesheets.php) over a pay period, or any dates:
 * billable and other ticket time, each charge code, unaccounted time, paid and unpaid, regular and overtime - and on
 * California rules double time and premium hours - with leave left at the end, what they paid for themselves
 * (mileage and purchases, paid back in Trips and Expenses), and how many of their pay periods are approved. CSV:
 * the summary (a row a person) and the detail (a row a person, day and code).
 */

require_once "includes/inc_report.php";
reportEnforce('payroll');

// The last pay period that has ended, to start with
if (!isset($_GET['period'])) {
    $last = timesheetPeriodShift(timesheetPeriodFor(), -1);
    $_GET = ['period' => 'custom', 'from' => $last['start'], 'to' => $last['end']] + $_GET;
}
$period = reportPeriod('custom');
$agent_id = reportAgentId();
$from = $period['start'];
$to = $period['end'];
$settings = timesheetSettings();
$approval = $settings['approval'];
$overtime = $settings['ot_day'] || $settings['ot_week'];

// Everyone who keeps a timesheet, and anyone who has left, or was left out, with hours in these dates
$people = $agent_id ? array_intersect_key(timesheetUsers([$agent_id], true), [$agent_id => true]) : timesheetUsers(timesheetUsersWithActivity($from, $to));
$ids = array_keys($people);
$codes = timesheetCodes(true);
$banks = leaveBanks();
$totals = timesheetTotals($ids, $from, $to);
$pay_back = timesheetPayBack($ids, $from, $to);
$balances = leaveBalancesAt($ids, $to);

// The pay periods in these dates, and how many of each person's are approved
$periods = [];
for ($p = timesheetPeriodFor($from), $guard = 0; $p['start'] <= $to && $guard < 120; $p = timesheetPeriodShift($p, 1), $guard++) {
    $periods[] = $p;
}
$approved = [];
if ($ids) {
    $result = mysqli_query($mysqli, "SELECT timesheet_user_id, COUNT(*) FROM timesheets WHERE timesheet_status = 'approved' AND timesheet_user_id IN (" . implode(',', $ids) . ")
        AND timesheet_period_start >= '" . escapeSql($periods[0]['start']) . "' AND timesheet_period_start <= '" . escapeSql($to) . "' GROUP BY timesheet_user_id");
    while ($row = mysqli_fetch_row($result)) {
        $approved[intval($row[0])] = intval($row[1]);
    }
}

// A column for each code with hours in the dates
$used = [];
foreach ($totals as $t) {
    $used += array_filter($t['codes']);
}
$code_columns = array_intersect_key($codes, $used);

$rows = [];
$sum = ['billable' => 0, 'accounted' => 0, 'lost' => 0, 'leave' => 0, 'leave_paid' => 0, 'paid' => 0, 'overtime' => 0, 'regular' => 0];
$any_ca = false;
foreach ($people as $user_id => $person) {
    $t = $totals[$user_id];
    $pay = $pay_back[$user_id] ?? ['miles' => 0, 'mileage' => 0, 'purchases' => 0, 'owed' => 0, 'paid_back' => 0, 'items' => []];
    if (!$t['total'] && !$t['not_clocked'] && !$pay['items'] && !$agent_id) {
        continue;
    }
    $any_ca = $any_ca || $t['ca'];
    $details = timesheetPerson($user_id);
    $row = ['user_id' => $user_id, 'person' => $person['user_name'], 'avatar' => $person['user_avatar'], 'email' => $person['user_email'],
        'employee_id' => $details['employee_id'], 'pay_type' => TIMESHEET_PAY_TYPE_SHORT[$details['pay_type']], 'ca' => $t['ca'] ? 'Yes' : 'No',
        'share' => $t['accounted'] ? round($t['billable'] / $t['accounted'] * 100, 1) : null, 'approved' => ($approved[$user_id] ?? 0) . ' of ' . count($periods),
        'miles' => $pay['miles'], 'mileage' => $pay['mileage'], 'purchases' => $pay['purchases'], 'owed' => $pay['owed'], 'paid_back' => $pay['paid_back'],
        'meal_premium' => intdiv($t['meal_premium'], 60), 'rest_premium' => intdiv($t['rest_premium'], 60)];
    // Hours as seconds, as the report tables count them
    foreach (['billable', 'other', 'auto_lost', 'break_paid', 'unallocated', 'not_clocked', 'worked', 'leave', 'unpaid', 'paid', 'regular', 'overtime', 'double', 'work', 'lost', 'total'] as $key) {
        $row[$key] = $t[$key] * 60;
    }
    foreach ($code_columns as $code_id => $code) {
        $row["code_$code_id"] = ($t['codes'][$code_id] ?? 0) * 60;
    }
    foreach ($banks as $bank_id => $bank) {
        $row["bank_$bank_id"] = isset($balances[$user_id][$bank_id]) ? $balances[$user_id][$bank_id] * 60 : null;
    }
    foreach ($sum as $key => $value) {
        $sum[$key] += $t[$key];
    }
    $rows[] = $row;
}
$any_pay_back = array_sum(array_column($rows, 'mileage')) + array_sum(array_column($rows, 'purchases')) > 0;
$with_ids = in_array(true, array_map(function ($row) { return $row['employee_id'] !== ''; }, $rows), true);

$columns = [
    'person' => ['label' => 'Person', 'html' => function ($r) {
        return reportAgentCell($r['user_id'], $r['person'], $r['avatar']);
    }],
    'employee_id' => ['label' => 'Employee ID', 'screen' => $with_ids],
    'billable' => ['label' => 'Billable', 'type' => 'hours', 'decimals' => 2, 'title' => 'Ticket time on billable tickets'],
    'other' => ['label' => 'Other tickets', 'type' => 'hours', 'decimals' => 2, 'title' => 'Ticket time on tickets that aren\'t billable'],
];
foreach ($code_columns as $code_id => $code) {
    $columns["code_$code_id"] = ['label' => $code['charge_code_name'], 'type' => 'hours', 'decimals' => 2,
        'title' => TIMESHEET_KINDS[$code['charge_code_kind']] . (intval($code['charge_code_paid']) ? ', paid' : ', unpaid')];
}
$columns += [
    'auto_lost' => ['label' => 'Unaccounted', 'type' => 'hours', 'decimals' => 2, 'screen' => (bool) $settings['auto_lost'], 'csv' => $settings['auto_lost'] ? null : false,
        'title' => 'Normal hours nothing accounted for - lost time' . ($settings['auto_lost_paid'] ? ', and paid' : ', not paid')],
    'break_paid' => ['label' => 'Paid breaks', 'type' => 'hours', 'decimals' => 2, 'screen' => array_sum(array_column($rows, 'break_paid')) > 0, 'title' => 'Paid breaks - on break codes set as paid, or as approved'],
    'unallocated' => ['label' => 'Not on a code', 'type' => 'hours', 'decimals' => 2, 'screen' => array_sum(array_column($rows, 'unallocated')) > 0, 'csv' => $any_ca ? null : false,
        'title' => 'California rules: clocked time (the start and end times typed) not on a ticket or a code - worked and paid'],
    'not_clocked' => ['label' => 'Not clocked', 'type' => 'hours', 'decimals' => 2, 'screen' => array_sum(array_column($rows, 'not_clocked')) > 0, 'csv' => $any_ca ? null : false, 'class' => 'text-warning-emphasis',
        'title' => 'California rules: ticket time and hours on codes outside the start and end times typed - not worked or paid until the times are put right'],
    'worked' => ['label' => 'Worked', 'type' => 'hours', 'decimals' => 2, 'title' => 'Ticket time, admin and other work, and lost time - not breaks or lunch'],
    'leave' => ['label' => 'Leave', 'type' => 'hours', 'decimals' => 2],
    'unpaid' => ['label' => 'Unpaid', 'type' => 'hours', 'decimals' => 2],
    'paid' => ['label' => 'Paid hours', 'type' => 'hours', 'decimals' => 2, 'class' => 'fw-semibold',
        'title' => 'What payroll pays: worked, paid breaks and paid leave, less unpaid codes' . ($settings['auto_lost_paid'] ? '' : ' and unaccounted time')],
    'regular' => ['label' => 'Regular', 'type' => 'hours', 'decimals' => 2, 'screen' => $overtime || $any_ca, 'title' => 'Paid hours less overtime and double time'],
    'overtime' => ['label' => 'Overtime', 'type' => 'hours', 'decimals' => 2, 'screen' => $overtime || $any_ca,
        'title' => 'Over the daily and weekly limits (Admin > Settings > Timesheets) for hourly people; California non-exempt: over 8 a day, 40 a week, and the first 8 of a 7th day in a row'],
    'double' => ['label' => 'Double time', 'type' => 'hours', 'decimals' => 2, 'screen' => $any_ca, 'csv' => $any_ca ? null : false, 'title' => 'California non-exempt: over 12 hours a day, and over 8 on a 7th day in a row'],
    'meal_premium' => ['label' => 'Meal premium', 'type' => 'count', 'screen' => $any_ca, 'csv' => $any_ca ? null : false, 'title' => 'Hours of premium pay owed for days a meal period couldn\'t be taken'],
    'rest_premium' => ['label' => 'Rest premium', 'type' => 'count', 'screen' => $any_ca, 'csv' => $any_ca ? null : false, 'title' => 'Hours of premium pay owed for days a rest break couldn\'t be taken'],
    'share' => ['label' => 'Billable %', 'type' => 'percent'],
    'miles' => ['label' => ucfirst(tripUnit()), 'type' => 'decimal', 'decimals' => 1, 'screen' => $any_pay_back, 'csv' => $any_pay_back ? null : false, 'title' => 'Driven in their own vehicle'],
    'mileage' => ['label' => 'Mileage', 'type' => 'money', 'screen' => $any_pay_back, 'csv' => $any_pay_back ? null : false, 'title' => 'Their own-vehicle trips - at the rate, or as paid'],
    'purchases' => ['label' => 'Purchases', 'type' => 'money', 'screen' => $any_pay_back, 'csv' => $any_pay_back ? null : false, 'title' => 'Expenses they paid personally'],
    'owed' => ['label' => 'To pay back', 'type' => 'money', 'screen' => $any_pay_back, 'csv' => $any_pay_back ? null : false, 'class' => 'fw-semibold',
        'title' => 'Mileage and purchases not paid back yet - in Trips (Pay Mileage) and Expenses (Reimburse)'],
];
foreach ($banks as $bank_id => $bank) {
    $columns["bank_$bank_id"] = ['label' => $bank['leave_bank_name'] . ' Left', 'type' => 'hours', 'decimals' => 2, 'title' => $bank['leave_bank_name'] . ' balance at the end of these dates'];
}
$columns['approved'] = ['label' => 'Approved', 'title' => 'Pay periods approved', 'screen' => (bool) $approval, 'csv' => $approval ? null : false, 'html' => function ($r) use ($periods) {
    return '<span class="badge rounded-pill ' . (intval($r['approved']) === count($periods) ? 'text-bg-success' : 'text-bg-warning') . '">' . escapeHtml($r['approved']) . '</span>';
}];
$table_totals = ['person' => 'Total'];
foreach ($columns as $key => $column) {
    if ($key !== 'person' && $key !== 'share' && reportColumnIsNumber($column) && !str_starts_with($key, 'bank_')) {
        $table_totals[$key] = array_sum(array_column($rows, $key));
    }
}
$table_totals['share'] = $sum['accounted'] ? round($sum['billable'] / $sum['accounted'] * 100, 1) : null;

if (reportExporting('detail')) {
    $detail = [];
    $all_days = timesheetDays($ids, $from, $to);
    $entries = timesheetEntries($ids, $from, $to);
    $ca_days = timesheetCaDays($ids, $from, $to);
    $answers = timesheetDayAnswers($ids, $from, $to);
    foreach ($people as $user_id => $person) {
        $days = [];
        foreach ($ca_days[$user_id] ?? [] as $date => $c) {
            if (!$c['periods'] && !$c['issues'] && !$c['answers']['rest_missed']) {
                continue;
            }
            $notes = [timesheetCaPeriodsText($c['periods'])];
            foreach ($c['issues'] as $n => $status) {
                $notes[] = timesheetCaIssueText($n, $status) . ': ' . (TIMESHEET_CA_ANSWERS[$c['answers']["meal$n"]] ?? 'not answered (premium owed)');
            }
            if ($c['answers']['rest_missed']) {
                $notes[] = 'Could not take a rest break (premium owed)';
            }
            // The day's record, not more hours - the rows below it, less Not clocked, add up to the time worked
            $days[] = ['date' => $date, 'code' => 'Work times', 'kind' => 'Time record', 'paid' => '', 'hours' => null,
                'note' => timesheetHours($c['clocked'], false, 'decimal') . ' h worked: ' . implode('; ', $notes)];
        }
        foreach ($answers[$user_id] ?? [] as $date => $a) {
            if ($a['rest_missed'] && !isset($ca_days[$user_id][$date])) {
                $days[] = ['date' => $date, 'code' => 'Rest break', 'kind' => 'Time record', 'paid' => '', 'hours' => null, 'note' => 'Could not take a rest break'];
            }
        }
        foreach ($all_days[$user_id] ?? [] as $date => $d) {
            foreach ($d['filled'] as $code_id => $m) {
                $code = $codes[$code_id] ?? ['charge_code_name' => "Code $code_id", 'charge_code_kind' => 'work'];
                $days[] = ['date' => $date, 'code' => $code['charge_code_name'], 'kind' => TIMESHEET_KINDS[$code['charge_code_kind']], 'paid' => 'Yes', 'hours' => $m * 60, 'note' => 'Time not on a code'];
            }
            $not_clocked = $d['ca'] ? max(0, $d['billable'] + $d['other'] + $d['work'] + $d['lost'] - $d['clocked']) : 0;
            foreach ([
                ['Work - not on a code', 'Work', 'Yes', $d['unallocated'], ''],
                ['Not clocked', 'Not worked', 'No', -$not_clocked, 'Ticket or code time outside the start and end times typed for the day'],
                ['Unaccounted (lost)', 'Lost time', $settings['auto_lost_paid'] ? 'Yes' : 'No', $d['auto_lost'], ''],
                ['Breaks (paid, as approved)', 'Break', 'Yes', $d['break_paid'], ''],
                ['Ticket time - billable', 'Work', 'Yes', $d['billable'], ''],
                ['Ticket time - other', 'Work', 'Yes', $d['other'], ''],
            ] as [$label, $kind, $paid, $minutes, $note]) {
                if ($minutes) {
                    $days[] = ['date' => $date, 'code' => $label, 'kind' => $kind, 'paid' => $paid, 'hours' => $minutes * 60, 'note' => $note];
                }
            }
        }
        foreach ($entries[$user_id] ?? [] as $date => $by_code) {
            foreach ($by_code as $code_id => $entry) {
                if ($entry['minutes']) {
                    $code = $codes[$code_id] ?? ['charge_code_name' => "Code $code_id", 'charge_code_kind' => 'work', 'charge_code_paid' => 1];
                    $days[] = ['date' => $date, 'code' => $code['charge_code_name'], 'kind' => TIMESHEET_KINDS[$code['charge_code_kind']], 'paid' => intval($code['charge_code_paid']) ? 'Yes' : 'No',
                        'hours' => $entry['minutes'] * 60, 'note' => (string) $entry['note']];
                }
            }
        }
        foreach ($pay_back[$user_id]['items'] ?? [] as $item) {
            $days[] = ['date' => $item['date'], 'code' => $item['kind'] === 'mileage' ? 'Mileage' : 'Purchase', 'kind' => 'Paid for themselves', 'paid' => timesheetPayBackState($item['state']),
                'hours' => null, 'amount' => $item['amount'], 'note' => $item['what']];
        }
        usort($days, function ($a, $b) {
            return [$a['date'], $a['code']] <=> [$b['date'], $b['code']];
        });
        foreach ($days as $day) {
            $detail[] = ['person' => $person['user_name'], 'employee_id' => timesheetPerson($user_id)['employee_id'], 'email' => $person['user_email']] + $day;
        }
    }
    reportCsv('Payroll detail', [
        'person' => ['label' => 'Person'], 'employee_id' => ['label' => 'Employee ID'], 'email' => ['label' => 'Email'], 'date' => ['label' => 'Date'], 'code' => ['label' => 'Charge code'],
        'kind' => ['label' => 'Kind'], 'paid' => ['label' => 'Paid'], 'hours' => ['label' => 'Hours', 'type' => 'hours'], 'amount' => ['label' => 'Amount', 'type' => 'money'], 'note' => ['label' => 'Note'],
    ], $detail);
}
if (reportExporting()) {
    $csv_columns = ['person' => ['label' => 'Person'], 'employee_id' => ['label' => 'Employee ID'], 'email' => ['label' => 'Email'], 'pay_type' => ['label' => 'Pay type']]
        + array_diff_key($columns, ['person' => true, 'employee_id' => true]);
    $csv_columns['approved'] = ['label' => 'Pay periods approved', 'csv' => $approval ? null : false];
    reportCsv('Payroll', $csv_columns, $rows, $table_totals + ['email' => '', 'employee_id' => '', 'pay_type' => '', 'approved' => '']);
}

require_once "includes/inc_report_layout.php";

// The last twelve pay periods, to jump to
$pay_options = '<div class="col-sm-6 col-lg-auto"><div class="input-group"><span class="input-group-text"><i class="fas fa-fw fa-money-check-alt"></i></span>'
    . '<select class="form-select select2" aria-label="Pay period" data-report-jump><option value="">Pay period...</option>';
for ($p = timesheetPeriodFor(), $i = 0; $i < 12; $p = timesheetPeriodShift($p, -1), $i++) {
    $pay_options .= '<option value="' . escapeHtml(reportUrl(['period' => 'custom', 'from' => $p['start'], 'to' => $p['end'], 'export' => null, 'table' => null])) . '"'
        . ($p['start'] === $from && $p['end'] === $to ? ' selected' : '') . '>' . escapeHtml($p['label']) . '</option>';
}
$pay_options .= '</select></div></div>';
$not_approved = count(array_filter($rows, function ($r) use ($periods) {
    return intval($r['approved']) < count($periods);
}));
$with_hours = array_values(array_filter($rows, function ($r) {
    return $r['total'] > 0;
}));

?>

<div class="itflow-report">

    <?php reportHeader('payroll', [
        'period' => $period,
        'agent' => $agent_id,
        'controls' => $pay_options,
        'export' => ['summary' => 'Payroll summary (a row a person)', 'detail' => 'Detail (a row a person, day and code)'],
    ]); ?>

    <?= reportStats(array_values(array_filter([
        ['label' => 'Paid hours', 'value' => reportHours($sum['paid'] * 60, 2) . ' h', 'sub' => '<span class="text-body-tertiary">' . count($rows) . ' ' . (count($rows) === 1 ? 'person' : 'people') . '</span>'],
        ['label' => 'Billable', 'value' => reportPercent($table_totals['share'] === null ? null : round($table_totals['share'])),
            'sub' => escapeHtml(reportHours($sum['billable'] * 60, 2)) . ' h <span class="text-body-tertiary">of ' . escapeHtml(reportHours($sum['accounted'] * 60, 2)) . ' h worked</span>'],
        ['label' => 'Lost time', 'value' => reportHours($sum['lost'] * 60, 2) . ' h', 'tone' => $sum['lost'] ? 'danger' : '',
            'sub' => '<span class="text-body-tertiary">' . ($sum['accounted'] ? round($sum['lost'] / $sum['accounted'] * 100) : 0) . '% of hours worked</span>'],
        ['label' => 'Leave', 'value' => reportHours($sum['leave'] * 60, 2) . ' h',
            'sub' => $sum['leave'] > $sum['leave_paid'] ? escapeHtml(reportHours(($sum['leave'] - $sum['leave_paid']) * 60, 2)) . ' h <span class="text-body-tertiary">unpaid</span>' : '<span class="text-body-tertiary">All paid</span>'],
        $overtime || $any_ca ? ['label' => 'Overtime', 'value' => reportHours($sum['overtime'] * 60, 2) . ' h', 'tone' => $sum['overtime'] ? 'warning' : '',
            'sub' => '<span class="text-body-tertiary">' . escapeHtml(reportHours($sum['regular'] * 60, 2)) . ' h regular</span>'] : null,
        $approval ? ['label' => 'Not approved', 'value' => reportCount($not_approved), 'tone' => $not_approved ? 'warning' : 'success',
            'sub' => '<span class="text-body-tertiary">' . ($not_approved ? 'people with a period still open' : 'Every timesheet approved') . '</span>', 'url' => '/agent/timesheets.php?start=' . $from] : null,
        $any_pay_back ? ['label' => 'To pay back', 'value' => reportMoney(array_sum(array_column($rows, 'owed'))),
            'sub' => '<span class="text-body-tertiary">mileage and purchases, in Trips and Expenses</span>'] : null,
    ]))) ?>

    <?php if ($with_hours) { ?>
        <?= reportSectionOpen('Where the hours went', 'Each person') ?>
            <div class="card-body">
                <?= reportChart([
                    'type' => 'bar', 'horizontal' => true, 'stacked' => true,
                    'labels' => array_column($with_hours, 'person'),
                    'series' => array_map(function ($series) use ($with_hours) {
                        return ['label' => $series[0], 'data' => array_map(function ($r) use ($series) { return round($r[$series[1]] / 3600, 2); }, $with_hours), 'tone' => $series[2], 'stack' => 'h'];
                    }, [['Billable', 'billable', 'success'], ['Other tickets', 'other', 'accent'], ['Admin & work', 'work', 'purple'], ['Lost', 'lost', 'danger'], ['Leave', 'leave', 'warning']]),
                    'format' => 'hours', 'legend' => true,
                ], '', 'Hours per person by kind') ?>
            </div>
        </div>
    <?php } ?>

    <?= reportSectionOpen('Payroll', count($periods) . ' pay period' . (count($periods) === 1 ? '' : 's') . ' in these dates') ?>
        <?= reportTable($columns, $rows, ['empty' => 'No hours in these dates.', 'totals' => $table_totals,
            'totals_html' => ['approved' => '', 'share' => $table_totals['share'] === null ? '' : reportPercent(round($table_totals['share']))]]) ?>
        <div class="card-footer small text-body-secondary">
            Ticket time is the time worked on ticket replies each day - as it was when the period was approved, or as it is now for periods not approved yet.
            Paid hours are hours worked plus paid breaks and paid leave, less hours on unpaid codes; lunch and other break codes aren't hours worked.
            <?= $sum['lost'] && $settings['auto_lost'] ? 'Lost time includes normal hours nothing accounted for' . ($settings['auto_lost_paid'] ? '' : ' (not paid)') . '. ' : '' ?>
            <?= $overtime ? 'Overtime is hours over ' . escapeHtml(implode(' and then over ', array_filter([$settings['ot_day'] ? timesheetHours($settings['ot_day'], true, 'decimal') . ' h a day' : '', $settings['ot_week'] ? timesheetHours($settings['ot_week'], true, 'decimal') . ' h a week' : '']))) . ', for hourly people, on the day it is worked. ' : '' ?>
            <?= $any_pay_back ? 'Mileage and purchases are paid back in Trips and Expenses, not with payroll. ' : '' ?>
            Charge codes, overtime and each person's normal week are set in Admin &gt; Settings &gt; Timesheets.
        </div>
    </div>

</div>

<?php require_once "../../includes/footer.php"; ?>
<script src="<?= staticFileUrl('/js/reports.js') ?>"></script>
