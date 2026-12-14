<?php

/*
 * Timesheets > Team - everyone's timesheets for one pay period (functions/timesheets.php): their hours by kind,
 * the billable share and where each stands. For Timesheets Read, and people's own approvers (their people). With
 * approval on: who is behind on theirs, with reminders, and the submitted ones ticked and approved together (Full
 * access, or their approver). Anyone who has left but has hours in the period is listed too. Searched by name,
 * cut by status, sorted by any column and paged as the other lists are. ?start= any date in the period.
 */

// Default Column Sortby Filter
$sort = "user_name";
$order = "ASC";

require_once "includes/inc_all.php";

if (timesheetLevel() < 1 && !timesheetMyReports()) {
    enforceUserPermission('module_timesheets');
}

$settings = timesheetSettings();
$approval = $settings['approval'];
$overtime = $settings['ot_day'] || $settings['ot_week'];
$period = timesheetPeriodFromRequest($_GET['start'] ?? '');
$period_ended = $period['end'] < date('Y-m-d');
$people = timesheetVisibleUsers($period);
$sheets = timesheetSheets(array_keys($people), $period);
$totals = timesheetTotals(array_keys($people), $period['start'], $period['end']);
$behind = timesheetBehind(array_diff(array_keys(timesheetVisibleUsers()), [intval($session_user_id)]));

$views = $approval ? [
    '' => ['label' => 'Everyone', 'icon' => 'fa-users', 'title' => 'Everyone who keeps a timesheet'],
    'submitted' => ['label' => 'Waiting', 'icon' => 'fa-hourglass-half', 'title' => 'Submitted, waiting for approval'],
    'open' => ['label' => 'Not submitted', 'icon' => 'fa-pen', 'title' => 'Open, or sent back'],
    'approved' => ['label' => 'Approved', 'icon' => 'fa-check', 'title' => 'Approved and locked'],
] : [];
$show = (string) ($_GET['show'] ?? '');
$show = isset($views[$show]) ? $show : '';

// Everyone this agent sees, then searched, cut by status, sorted and paged here - the hours are worked out, not stored
$search = mb_strtolower(trim(stripslashes((string) $q)));
$rows = [];
$view_counts = array_fill_keys(array_keys($views), 0);
$sum = ['billable' => 0, 'other' => 0, 'work' => 0, 'lost' => 0, 'leave' => 0, 'total' => 0, 'overtime' => 0, 'accounted' => 0, 'not_clocked' => 0, 'worked' => 0];
foreach ($people as $user_id => $person) {
    if ($search !== '' && mb_strpos(mb_strtolower($person['user_name']), $search) === false) {
        continue;
    }
    $t = $totals[$user_id];
    $status = $sheets[$user_id]['timesheet_status'] ?? 'open';
    $view = $status === 'returned' ? 'open' : $status;
    if ($views) {
        $view_counts['']++;
        $view_counts[$view]++;
    }
    if ($show !== '' && $view !== $show) {
        continue;
    }
    foreach ($sum as $key => $value) {
        $sum[$key] += $t[$key];
    }
    $rows[] = ['user_id' => $user_id, 'user_name' => $person['user_name'], 'user_status' => intval($person['user_status']), 'status' => $status,
        'work' => $t['work'] + $t['unallocated'] + $t['break_paid'], 'share' => $t['accounted'] ? $t['billable'] / $t['accounted'] : -1,
        'can_approve' => $approval && timesheetMayApprove($user_id)] + $t;
}
$not_clocked = $sum['not_clocked'] > 0;
$waiting = $view_counts['submitted'] ?? 0;
$bulk = $approval && in_array(true, array_column($rows, 'can_approve'), true);

$sortable_columns = [
    'user_name' => function ($row) { return mb_strtolower($row['user_name']); },
    'billable_minutes' => function ($row) { return $row['billable']; },
    'other_minutes' => function ($row) { return $row['other']; },
    'work_minutes' => function ($row) { return $row['work']; },
    'lost_minutes' => function ($row) { return $row['lost']; },
    'leave_minutes' => function ($row) { return $row['leave']; },
    'not_clocked_minutes' => function ($row) { return $row['not_clocked']; },
    'total_minutes' => function ($row) { return $row['total']; },
    'overtime_minutes' => function ($row) { return $row['overtime']; },
    'billable_percent' => function ($row) { return $row['share']; },
    'status' => function ($row) { return array_search($row['status'], ['returned', 'open', 'submitted', 'approved'], true); },
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'user_name';
}
$key = $sortable_columns[$sort];
usort($rows, function ($a, $b) use ($key, $order) {
    $cmp = $key($a) <=> $key($b) ?: strcasecmp($a['user_name'], $b['user_name']);
    return $order === 'DESC' ? -$cmp : $cmp;
});
$num_rows = [count($rows)];
$rows = array_slice($rows, $record_from, $record_to);

$csrf = $_SESSION['csrf_token'];
$url = function ($start) use ($show) {
    return '?' . http_build_query(array_filter(['start' => $start, 'q' => $_GET['q'] ?? '', 'show' => $show]));
};
$pill_url = function ($view) use ($period) {
    return '?' . http_build_query(array_filter(['start' => $period['start'], 'q' => $_GET['q'] ?? '', 'show' => $view]));
};

?>

<?= agentNavGroupTabsHtml('timesheets') ?>

<?php if ($behind) { ?>
    <div class="card border-warning-subtle mb-3" data-timesheets-behind>
        <form action="post.php" method="post">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <?php foreach (array_keys($behind) as $user_id) { ?><input type="hidden" name="remind_ids[]" value="<?= intval($user_id) ?>"><?php } ?>
            <div class="card-header bg-warning-subtle d-flex flex-wrap align-items-center gap-2">
                <strong><i class="fas fa-fw fa-exclamation-triangle text-warning-emphasis me-2"></i>Behind on Timesheets</strong>
                <span class="small text-body-secondary">Pay periods that have ended and aren't submitted, in the last <?= TIMESHEET_BEHIND_PERIODS ?></span>
                <?php if (count($behind) > 1) { ?>
                    <button type="submit" name="remind_timesheets" value="all" class="btn btn-sm btn-warning ms-auto"><i class="fas fa-bell me-2"></i>Remind All <?= count($behind) ?></button>
                <?php } ?>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($behind as $user_id => $late) { ?>
                    <div class="list-group-item d-flex flex-wrap align-items-center gap-2 py-2">
                        <a class="fw-semibold" href="timesheet.php?user_id=<?= intval($user_id) ?>&start=<?= $late['periods'][0]['start'] ?>"><?= escapeHtml(timesheetUserName($user_id)) ?></a>
                        <span class="small"><?= count($late['periods']) ?> period<?= count($late['periods']) === 1 ? '' : 's' ?>: <?= escapeHtml(implode(', ', array_column($late['periods'], 'label'))) ?></span>
                        <span class="small text-body-secondary ms-auto"><?= $late['reminded_at'] !== '' ? 'Reminded <span title="' . formatDateTime($late['reminded_at']) . '">' . escapeHtml(timeAgo($late['reminded_at'])) . '</span>' : 'Not reminded yet' ?></span>
                        <button type="submit" name="remind_timesheets" value="<?= intval($user_id) ?>" class="btn btn-sm btn-outline-secondary"><i class="fas fa-bell me-1"></i>Remind</button>
                    </div>
                <?php } ?>
            </div>
            <div class="card-footer small text-body-secondary">A reminder is a notification and an email. Automatic reminders are set in Admin &gt; Settings &gt; Timesheets.</div>
        </form>
    </div>
<?php } ?>

<div class="card">
    <div class="card-header bg-dark py-2 d-flex flex-wrap align-items-center gap-2">
        <h3 class="card-title my-2 me-auto"><i class="fas fa-fw fa-users me-2"></i>Team Timesheets</h3>
        <div class="btn-group">
            <a class="btn btn-light btn-sm" href="<?= escapeHtml($url(timesheetPeriodShift($period, -1)['start'])) ?>" title="The period before"><i class="fas fa-chevron-left"></i></a>
            <a class="btn btn-light btn-sm fw-semibold" href="<?= escapeHtml($url(timesheetPeriodFor()['start'])) ?>" title="This period"><?= escapeHtml($period['label']) ?></a>
            <a class="btn btn-light btn-sm" href="<?= escapeHtml($url(timesheetPeriodShift($period, 1)['start'])) ?>" title="The period after"><i class="fas fa-chevron-right"></i></a>
        </div>
        <?php if (reportCanOpen('payroll')) { ?>
            <a class="btn btn-outline-light btn-sm" href="reports/payroll.php?period=custom&from=<?= $period['start'] ?>&to=<?= $period['end'] ?>"><i class="fas fa-file-invoice-dollar me-2"></i>Payroll Report</a>
        <?php } ?>
    </div>

    <div class="card-header py-3">
        <form autocomplete="off">
            <input type="hidden" name="start" value="<?= $period['start'] ?>">
            <?php if ($show !== '') { ?><input type="hidden" name="show" value="<?= escapeHtml($show) ?>"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?= escapeHtml(stripslashes((string) $q)) ?>" placeholder="Search people..." title="Their name">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <div class="col small text-body-secondary text-lg-end">
                    <?= escapeHtml(timesheetHours($sum['total'], false)) ?> hours · <?= timesheetBillableShare($sum) ?> of hours worked billable · <?= escapeHtml(timesheetHours($sum['lost'], false)) ?> lost<?php if ($not_clocked) { ?> · <span class="text-warning-emphasis"><?= escapeHtml(timesheetHours($sum['not_clocked'], false)) ?> ticket hours outside clocked times</span><?php } ?>
                </div>
            </div>
        </form>
        <?php if ($views) { ?>
            <nav class="nav nav-pills itflow-asset-tabs mt-2 flex-nowrap overflow-auto">
                <?php foreach ($views as $view_key => $view) { ?>
                    <a class="nav-link text-nowrap <?= $show === (string) $view_key ? 'active' : '' ?>" href="<?= escapeHtml($pill_url($view_key)) ?>" title="<?= escapeHtml($view['title']) ?>"><i class="fas fa-fw <?= $view['icon'] ?> me-1"></i><?= escapeHtml($view['label']) ?> <span class="badge rounded-pill ms-1"><?= intval($view_counts[$view_key]) ?></span></a>
                <?php } ?>
            </nav>
        <?php } ?>
    </div>

    <form action="post.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="start" value="<?= $period['start'] ?>">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light text-nowrap <?= $num_rows[0] ? '' : 'd-none' ?>">
                    <tr>
                        <?php if ($bulk) { ?><th style="width: 36px"></th><?php } ?>
                        <th class="ps-3"><?= sortLink('user_name', 'Person') ?></th>
                        <th class="text-end"><?= sortLink('billable_minutes', 'Billable') ?></th>
                        <th class="text-end d-none d-md-table-cell"><?= sortLink('other_minutes', 'Other tickets') ?></th>
                        <th class="text-end d-none d-lg-table-cell"><?= sortLink('work_minutes', 'Admin &amp; work', null, 'Hours on work codes, paid breaks, and clocked time not on a code') ?></th>
                        <th class="text-end d-none d-lg-table-cell"><?= sortLink('lost_minutes', 'Lost', null, 'Lost time codes and unaccounted time') ?></th>
                        <th class="text-end d-none d-md-table-cell"><?= sortLink('leave_minutes', 'Leave') ?></th>
                        <?php if ($not_clocked) { ?><th class="text-end"><?= sortLink('not_clocked_minutes', 'Not clocked', null, 'California rules: ticket time and hours on codes outside the start and end times typed for the day - not paid until the times are put right') ?></th><?php } ?>
                        <th class="text-end"><?= sortLink('total_minutes', 'Total', null, 'Billable + Other tickets + Admin & work + Lost + Leave, less Not clocked') ?></th>
                        <?php if ($overtime) { ?><th class="text-end d-none d-sm-table-cell"><?= sortLink('overtime_minutes', 'Overtime') ?></th><?php } ?>
                        <th class="text-end d-none d-sm-table-cell"><?= sortLink('billable_percent', 'Billable %') ?></th>
                        <?php if ($approval) { ?><th><?= sortLink('status', 'Status') ?></th><th></th><?php } ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row) {
                        $user_id = $row['user_id']; ?>
                        <tr>
                            <?php if ($bulk) { ?>
                                <td><input class="form-check-input" type="checkbox" name="user_ids[]" value="<?= $user_id ?>" <?= $row['status'] === 'submitted' && $row['can_approve'] ? '' : 'disabled' ?> aria-label="Approve <?= escapeHtml($row['user_name']) ?>"></td>
                            <?php } ?>
                            <td class="ps-3">
                                <a class="fw-semibold" href="timesheet.php?user_id=<?= $user_id ?>&start=<?= $period['start'] ?>"><?= escapeHtml($row['user_name']) ?></a>
                                <?php if ($row['user_status'] !== 1) { ?><span class="badge rounded-pill text-bg-secondary ms-1">Inactive</span><?php } ?>
                            </td>
                            <td class="text-end"><?= timesheetHours($row['billable'], false) ?></td>
                            <td class="text-end d-none d-md-table-cell"><?= timesheetHours($row['other'], false) ?></td>
                            <td class="text-end d-none d-lg-table-cell"><?= timesheetHours($row['work'], false) ?></td>
                            <td class="text-end d-none d-lg-table-cell <?= $row['lost'] ? 'text-danger' : '' ?>"><?= timesheetHours($row['lost'], false) ?></td>
                            <td class="text-end d-none d-md-table-cell"><?= timesheetHours($row['leave'], false) ?></td>
                            <?php if ($not_clocked) { ?><td class="text-end <?= $row['not_clocked'] ? 'text-warning-emphasis fw-semibold' : '' ?>"><?= $row['not_clocked'] ? '&minus;' . timesheetHours($row['not_clocked'], false) : timesheetHours(0, false) ?></td><?php } ?>
                            <td class="text-end fw-semibold"><?= timesheetHours($row['total'], false) ?></td>
                            <?php if ($overtime) { ?><td class="text-end d-none d-sm-table-cell"><?= timesheetHours($row['overtime'], false) ?></td><?php } ?>
                            <td class="text-end d-none d-sm-table-cell"><?= timesheetBillableShare($row) ?></td>
                            <?php if ($approval) { ?>
                                <td class="text-nowrap"><?= timesheetBadge($row['status']) ?><?= $period_ended && in_array($row['status'], ['open', 'returned'], true) && isset($behind[$user_id]) ? ' <span class="badge rounded-pill text-bg-danger">Late</span>' : '' ?></td>
                                <td class="text-end text-nowrap">
                                    <?php if ($row['status'] === 'submitted' && $row['can_approve']) { ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger ajax-modal" data-modal-url="modals/timesheet/timesheet_decide.php?user_id=<?= $user_id ?>&start=<?= $period['start'] ?>&decision=return"><i class="fas fa-undo me-1"></i>Send Back</button>
                                    <?php } ?>
                                </td>
                            <?php } ?>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
        <?php if ($bulk && $waiting) { ?>
            <div class="card-body border-top d-flex py-2">
                <button type="submit" name="approve_timesheets" class="btn btn-success ms-auto"><i class="fas fa-check-double me-2"></i>Approve Ticked</button>
            </div>
        <?php } ?>
    </form>
    <?php
    $empty_state = [
        'thing' => 'timesheets',
        'icon' => 'fa-business-time',
        'filtered' => $q !== '' || $show !== '',
        'views' => ['show'],
        'text' => 'Everyone who keeps a timesheet shows here for each pay period - who keeps one is set in Admin > Settings > Timesheets > People.',
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<?php
require_once "../includes/footer.php";
