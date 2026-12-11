<?php

/*
 * Admin > Settings > Timesheets > Leave Banks - PTO, sick time and the like (functions/timesheet_leave.php): the
 * charge codes that use each up, how it is earned, its maximum and what happens at year end. Each person's balance,
 * own rate and adjustments are on the People tab. Archived ones stop showing and keep their history. Handlers in
 * admin/post/timesheet.php.
 */

// Default Column Sortby Filter
$sort = "leave_bank_order";
$order = "ASC";

require_once "includes/inc_all_admin.php";

$views = [
    '' => ['label' => 'In use', 'icon' => 'fa-check-circle', 'where' => 'leave_bank_archived_at IS NULL', 'title' => 'On timesheets'],
    'archived' => ['label' => 'Archived', 'icon' => 'fa-archive', 'where' => 'leave_bank_archived_at IS NOT NULL', 'title' => 'Their history kept'],
];
$show = (string) ($_GET['show'] ?? '');
$show = isset($views[$show]) ? $show : '';
$sortable_columns = [
    'leave_bank_order' => "leave_bank_order $order, leave_bank_name ASC",
    'leave_bank_name' => "leave_bank_name $order",
    'leave_bank_method' => "leave_bank_method $order, leave_bank_name ASC",
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'leave_bank_order';
}
$filters = "leave_bank_name LIKE '%$q%'";

$sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS leave_bank_id FROM leave_banks WHERE $filters AND {$views[$show]['where']}
    ORDER BY {$sortable_columns[$sort]} LIMIT $record_from, $record_to");
$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));
$view_counts = array_combine(array_keys($views), mysqli_fetch_row(mysqli_query($mysqli, "SELECT " . implode(', ', array_map(function ($view) {
    return "COALESCE(SUM({$view['where']}), 0)";
}, $views)) . " FROM leave_banks WHERE $filters")));
$banks = leaveBanks(true);
$codes = timesheetCodes(true);
$csrf = $_SESSION['csrf_token'];
$pill_url = function ($view) {
    return '?' . http_build_query(array_filter(['q' => $_GET['q'] ?? '', 'show' => $view]));
};
$hours = function ($minutes) {
    return timesheetHours($minutes, false, 'decimal') . ' h';
};

?>

<?= adminNavGroupTabsHtml('timesheets') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title mt-2"><i class="fas fa-fw fa-umbrella-beach me-2"></i>Leave Banks</h3>
        <div class="card-tools">
            <button type="button" class="btn btn-primary ajax-modal" data-modal-url="modals/timesheet/leave_bank_add.php">
                <i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New Leave Bank</span>
            </button>
        </div>
    </div>
    <div class="card-header py-3">
        <form autocomplete="off">
            <?php if ($show !== '') { ?><input type="hidden" name="show" value="<?= escapeHtml($show) ?>"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?= escapeHtml(stripslashes($q)) ?>" placeholder="Search leave banks..." title="Name">
                        <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                    </div>
                </div>
            </div>
        </form>
        <nav class="nav nav-pills itflow-asset-tabs mt-2 flex-nowrap overflow-auto">
            <?php foreach ($views as $view_key => $view) { ?>
                <a class="nav-link text-nowrap <?= $show === (string) $view_key ? 'active' : '' ?>" href="<?= escapeHtml($pill_url($view_key)) ?>" title="<?= escapeHtml($view['title']) ?>"><i class="fas fa-fw <?= $view['icon'] ?> me-1"></i><?= escapeHtml($view['label']) ?> <span class="badge rounded-pill ms-1"><?= intval($view_counts[$view_key]) ?></span></a>
            <?php } ?>
        </nav>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light text-nowrap <?= $num_rows[0] ? '' : 'd-none' ?>">
            <tr>
                <th class="ps-3"><?= sortLink('leave_bank_name', 'Leave Bank') ?></th>
                <th class="d-none d-md-table-cell">Uses Up</th>
                <th><?= sortLink('leave_bank_method', 'Earned') ?></th>
                <th class="d-none d-lg-table-cell">At Most</th>
                <th class="d-none d-lg-table-cell">Year End</th>
                <th class="d-none d-xl-table-cell">Other</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php while ($row = mysqli_fetch_row($sql)) {
                $bank = $banks[intval($row[0])];
                $bank_id = intval($bank['leave_bank_id']);
                $name = escapeHtml($bank['leave_bank_name']);
                $edit_url = "modals/timesheet/leave_bank_edit.php?id=$bank_id";
                $other = array_filter([intval($bank['leave_bank_waiting_days']) ? 'From ' . intval($bank['leave_bank_waiting_days']) . ' days after hire' : '',
                    intval($bank['leave_bank_allow_negative']) ? 'Can go below 0' : 'Not below 0']); ?>
                <tr>
                    <td class="ps-3"><a class="ajax-modal fw-semibold text-body" href="#" data-modal-url="<?= $edit_url ?>" title="Edit <?= $name ?>"><i class="fas fa-fw fa-umbrella-beach text-body-secondary me-2"></i><?= $name ?></a></td>
                    <td class="d-none d-md-table-cell small"><?= $bank['codes'] ? escapeHtml(implode(', ', array_map(function ($id) use ($codes) { return $codes[$id]['charge_code_name'] ?? "Code $id"; }, $bank['codes']))) : '<span class="text-danger">No codes</span>' ?></td>
                    <td class="small"><?= escapeHtml(leaveRuleText($bank)) ?></td>
                    <td class="d-none d-lg-table-cell small"><?= $bank['leave_bank_max'] !== null ? $hours($bank['leave_bank_max']) : '<span class="text-body-tertiary">-</span>' ?></td>
                    <td class="d-none d-lg-table-cell small"><?= $bank['leave_bank_carryover_max'] === null ? 'Keep all' : (intval($bank['leave_bank_carryover_max']) ? 'Keep up to ' . $hours($bank['leave_bank_carryover_max']) : 'Use it or lose it') ?>
                        <span class="text-body-secondary">(<?= $bank['leave_bank_year_start'] === 'hire' ? 'hire anniversary' : '1 Jan' ?>)</span></td>
                    <td class="d-none d-xl-table-cell small"><?= escapeHtml(implode(' · ', $other)) ?></td>
                    <td class="text-end">
                        <div class="dropdown dropstart">
                            <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="<?= $edit_url ?>"><i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit</a>
                                <div class="dropdown-divider"></div>
                                <?php if ($bank['leave_bank_archived_at'] === null) { ?>
                                    <a class="dropdown-item text-danger confirm-link" href="post.php?archive_leave_bank=<?= $bank_id ?>&csrf_token=<?= $csrf ?>" data-confirm-text="Its balances stop showing - its history stays."><i class="fas fa-fw fa-archive me-2"></i>Archive</a>
                                <?php } else { ?>
                                    <a class="dropdown-item" href="post.php?restore_leave_bank=<?= $bank_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-redo-alt text-secondary me-2"></i>Restore</a>
                                <?php } ?>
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
        'thing' => 'leave banks',
        'icon' => 'fa-umbrella-beach',
        'filtered' => $q !== '',
        'archived' => $show === 'archived',
        'views' => ['show'],
        'text' => 'PTO, sick time and the like - hours on their charge codes come out of them, and they fill up as you set.',
        'actions' => [['label' => 'New Leave Bank', 'modal' => 'modals/timesheet/leave_bank_add.php']],
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<?php
require_once "../includes/footer.php";
