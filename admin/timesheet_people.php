<?php

/*
 * Admin > Settings > Timesheets > People - each agent's timesheet details (functions/timesheets.php): whether they
 * keep one, their normal week (for short days, unaccounted time and closure days), who approves theirs, their
 * employee ID, pay type and hire date, California non-exempt rules, and their leave balances, own rates and
 * adjustments (functions/timesheet_leave.php). Handlers in admin/post/timesheet.php.
 */

// Default Column Sortby Filter
$sort = "user_name";
$order = "ASC";

require_once "includes/inc_all_admin.php";

$views = [
    '' => ['label' => 'Keep one', 'icon' => 'fa-user-clock', 'title' => 'Keep a timesheet'],
    'out' => ['label' => 'Left out', 'icon' => 'fa-user-slash', 'title' => 'Don\'t keep a timesheet'],
];
$show = (string) ($_GET['show'] ?? '');
$show = isset($views[$show]) ? $show : '';

// Every active agent, then searched, cut, sorted and paged here
$search = mb_strtolower(trim(stripslashes((string) $q)));
$roles = [];
$result = mysqli_query($mysqli, "SELECT role_id, role_name FROM user_roles");
while ($row = mysqli_fetch_row($result)) {
    $roles[intval($row[0])] = $row[1];
}
$everyone = timesheetUsers([], true);
$rows = [];
$view_counts = ['' => 0, 'out' => 0];
foreach ($everyone as $user_id => $person) {
    if ($search !== '' && mb_strpos(mb_strtolower($person['user_name'] . ' ' . timesheetPerson($user_id)['employee_id']), $search) === false) {
        continue;
    }
    $details = timesheetPerson($user_id);
    $view = $details['keeps'] ? '' : 'out';
    $view_counts[$view]++;
    if ($view === $show) {
        $rows[] = ['user_id' => $user_id, 'user_name' => $person['user_name'], 'role' => $roles[intval($person['user_role_id'])] ?? ''] + $details;
    }
}
$sortable_columns = [
    'user_name' => function ($row) { return mb_strtolower($row['user_name']); },
    'role' => function ($row) { return mb_strtolower($row['role']); },
    'pay_type' => function ($row) { return $row['pay_type']; },
    'employee_id' => function ($row) { return mb_strtolower($row['employee_id']); },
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
$pill_url = function ($view) {
    return '?' . http_build_query(array_filter(['q' => $_GET['q'] ?? '', 'show' => $view]));
};

?>

<?= adminNavGroupTabsHtml('timesheets') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title my-2"><i class="fas fa-fw fa-user-clock me-2"></i>Timesheet People</h3>
    </div>
    <div class="card-header py-3">
        <form autocomplete="off">
            <?php if ($show !== '') { ?><input type="hidden" name="show" value="<?= escapeHtml($show) ?>"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?= escapeHtml(stripslashes($q)) ?>" placeholder="Search people..." title="Name or employee ID">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
                <div class="col-lg-8 col-md-6">
                    <div class="d-flex justify-content-end gap-2">
                        <!-- Keep a timesheet, or left out - with how many of each -->
                        <div class="btn-group text-nowrap" role="group" aria-label="Keep one or left out">
                            <?php foreach ($views as $view_key => $view) { $on = $show === (string) $view_key; ?>
                                <a href="<?= escapeHtml($pill_url($view_key)) ?>" class="btn <?= $on ? 'btn-dark' : 'btn-outline-dark' ?>" title="<?= escapeHtml($view['title']) ?>">
                                    <i class="fas fa-fw <?= $view['icon'] ?>"></i><span class="d-none d-sm-inline ms-1"><?= escapeHtml($view['label']) ?></span>
                                    <span class="badge rounded-pill <?= $on ? 'bg-white' : 'bg-secondary' ?> bg-opacity-25 text-reset ms-1"><?= number_format(intval($view_counts[$view_key])) ?></span>
                                </a>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light text-nowrap <?= $num_rows[0] ? '' : 'd-none' ?>">
            <tr>
                <th class="ps-3"><?= sortLink('user_name', 'Person') ?></th>
                <th class="d-none d-lg-table-cell"><?= sortLink('role', 'Role') ?></th>
                <th class="d-none d-md-table-cell">Normal week</th>
                <th class="d-none d-lg-table-cell">Approver</th>
                <th class="d-none d-md-table-cell"><?= sortLink('employee_id', 'Employee ID') ?></th>
                <th><?= sortLink('pay_type', 'Pay') ?></th>
                <th class="d-none d-sm-table-cell">Leave</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row) {
                $user_id = $row['user_id'];
                $week = timesheetSchedule($user_id);
                $edit_url = "modals/timesheet/timesheet_person_edit.php?id=$user_id";
                $leave_url = "modals/timesheet/timesheet_person_leave.php?id=$user_id"; ?>
                <tr>
                    <td class="ps-3"><a class="ajax-modal fw-semibold text-body" href="#" data-modal-url="<?= $edit_url ?>" title="Edit their timesheet details"><?= escapeHtml($row['user_name']) ?></a></td>
                    <td class="d-none d-lg-table-cell small"><?= escapeHtml($row['role'] ?: '-') ?></td>
                    <td class="d-none d-md-table-cell small">
                        <?= timesheetHours(array_sum($week), false, 'decimal') ?> h · <?= escapeHtml(implode(' ', array_filter(array_map(function ($n) use ($week) { return $week[$n] ? TIMESHEET_WEEKDAYS[$n] : ''; }, range(1, 7))))) ?>
                        <?php if ($row['schedule'] === '') { ?><span class="text-body-secondary">(company)</span><?php } ?>
                    </td>
                    <td class="d-none d-lg-table-cell small"><?= $row['approver_id'] ? escapeHtml($everyone[$row['approver_id']]['user_name'] ?? 'Someone no longer here') : '<span class="text-body-secondary">Anyone with Full access</span>' ?></td>
                    <td class="d-none d-md-table-cell small font-monospace"><?= escapeHtml($row['employee_id'] ?: '-') ?></td>
                    <td class="small text-nowrap">
                        <?= escapeHtml(TIMESHEET_PAY_TYPE_SHORT[$row['pay_type']]) ?>
                        <?php if (timesheetCaOn($user_id)) { ?><span class="badge rounded-pill text-bg-warning ms-1" title="California non-exempt rules from <?= date('M j, Y', strtotime($row['california_from'])) ?>">California</span><?php } ?>
                    </td>
                    <td class="d-none d-sm-table-cell small">
                        <?php foreach (leaveBanksFor($user_id) as $bank) {
                            $balance = leaveBalance($user_id, $bank); ?>
                            <span class="me-2 text-nowrap <?= $balance['booked'] < 0 ? 'text-danger' : '' ?>"><?= escapeHtml($bank['leave_bank_name']) ?> <strong><?= timesheetHours($balance['booked'], false, 'decimal') ?></strong></span>
                        <?php } ?>
                    </td>
                    <td class="text-end">
                        <div class="dropdown dropstart">
                            <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="<?= $edit_url ?>"><i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit</a>
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="<?= $leave_url ?>" data-modal-size="lg"><i class="fas fa-fw fa-umbrella-beach text-secondary me-2"></i>Leave</a>
                                <a class="dropdown-item" href="/agent/timesheet.php?user_id=<?= $user_id ?>"><i class="fas fa-fw fa-business-time text-secondary me-2"></i>Their Timesheet</a>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <?php
    $empty_state = [
        'thing' => 'people',
        'icon' => 'fa-user-clock',
        'filtered' => $q !== '',
        'views' => ['show'],
        'view' => $show === 'out' ? ['title' => 'Nobody left out', 'icon' => 'fa-user-slash', 'text' => 'Someone who doesn\'t keep a timesheet - an owner, say - is listed here.'] : [],
        'text' => 'Every active agent is listed here.',
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<?php
require_once "../includes/footer.php";
