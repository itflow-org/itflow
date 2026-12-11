<?php

/*
 * Admin > Settings > Timesheets > Charge Codes - what people put hours against besides ticket time
 * (functions/timesheets.php): work (Admin, Training ...), lost time, leave (PTO, Holiday, Sick ...) and breaks
 * (Lunch), each paid or not, for everyone or some roles, with a daily limit, a note they need, and the one that
 * fills closure days in. In the order a timesheet offers them - moved up and down from a row's menu. Archived ones
 * keep the hours on them and take no more; one never used can be deleted. Handlers in admin/post/timesheet.php.
 */

// Default Column Sortby Filter - the order timesheets offer them in
$sort = "charge_code_order";
$order = "ASC";

require_once "includes/inc_all_admin.php";

$views = [
    '' => ['label' => 'In use', 'icon' => 'fa-check-circle', 'where' => 'charge_code_archived_at IS NULL', 'title' => 'Offered on timesheets'],
    'archived' => ['label' => 'Archived', 'icon' => 'fa-archive', 'where' => 'charge_code_archived_at IS NOT NULL', 'title' => 'Their hours kept, but they take no more'],
];
$show = (string) ($_GET['show'] ?? '');
$show = isset($views[$show]) ? $show : '';

$sortable_columns = [
    'charge_code_order' => "charge_code_order $order, charge_code_name ASC",
    'charge_code_name' => "charge_code_name $order",
    'charge_code_kind' => "charge_code_kind $order, charge_code_order ASC",
    'charge_code_paid' => "charge_code_paid $order, charge_code_order ASC",
    'entries' => "entries $order, charge_code_order ASC",
];
if (!isset($sortable_columns[$sort])) {
    $sort = 'charge_code_order';
}
$filters = "charge_code_name LIKE '%$q%'";

$sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS charge_code_id, charge_code_name, charge_code_kind, charge_code_paid, charge_code_color, charge_code_roles,
        charge_code_note_required, charge_code_daily_max, charge_code_closure_fill, charge_code_archived_at,
        (SELECT COUNT(*) FROM timesheet_entries WHERE timesheet_entry_charge_code_id = charge_code_id AND timesheet_entry_source = 'manual') AS entries
    FROM charge_codes WHERE $filters AND {$views[$show]['where']}
    ORDER BY {$sortable_columns[$sort]}
    LIMIT $record_from, $record_to");
$num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));
$view_counts = array_combine(array_keys($views), mysqli_fetch_row(mysqli_query($mysqli, "SELECT " . implode(', ', array_map(function ($view) {
    return "COALESCE(SUM({$view['where']}), 0)";
}, $views)) . " FROM charge_codes WHERE $filters")));

$roles = [];
$result = mysqli_query($mysqli, "SELECT role_id, role_name FROM user_roles");
while ($row = mysqli_fetch_row($result)) {
    $roles[intval($row[0])] = $row[1];
}
// Moved up and down: the ones in use, in their order, with nothing searched
$can_move = $show === '' && $sort === 'charge_code_order' && $order === 'ASC' && $q === '';
$csrf = $_SESSION['csrf_token'];
$pill_url = function ($view) {
    return '?' . http_build_query(array_filter(['q' => $_GET['q'] ?? '', 'show' => $view]));
};

?>

<?= adminNavGroupTabsHtml('timesheets') ?>

<div class="card">
    <div class="card-header bg-dark py-2">
        <h3 class="card-title mt-2"><i class="fas fa-fw fa-tags me-2"></i>Charge Codes</h3>
        <div class="card-tools">
            <button type="button" class="btn btn-primary ajax-modal" data-modal-url="modals/timesheet/charge_code_add.php">
                <i class="fas fa-plus"></i><span class="d-none d-lg-inline ms-2">New Charge Code</span>
            </button>
        </div>
    </div>
    <div class="card-header py-3">
        <form autocomplete="off">
            <?php if ($show !== '') { ?><input type="hidden" name="show" value="<?= escapeHtml($show) ?>"><?php } ?>
            <div class="row g-2 align-items-center">
                <div class="col-lg-4 col-md-6">
                    <div class="input-group">
                        <input type="search" class="form-control" name="q" value="<?= escapeHtml(stripslashes($q)) ?>" placeholder="Search charge codes..." title="Name">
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
                <th class="ps-3"><?= sortLink('charge_code_name', 'Charge Code') ?></th>
                <th class="d-none d-md-table-cell"><?= sortLink('charge_code_kind', 'Kind') ?></th>
                <th class="d-none d-sm-table-cell"><?= sortLink('charge_code_paid', 'Paid', 'DESC') ?></th>
                <th class="d-none d-lg-table-cell">Who</th>
                <th class="d-none d-lg-table-cell">Rules</th>
                <th class="text-end"><?= sortLink('entries', 'Used') ?></th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            <?php
            $position = $record_from - 1;
            while ($row = mysqli_fetch_assoc($sql)) {
                $position++;
                $code_id = intval($row['charge_code_id']);
                $name = escapeHtml($row['charge_code_name']);
                $code_roles = array_filter(array_map('intval', explode(',', (string) $row['charge_code_roles'])));
                $rules = array_filter([
                    intval($row['charge_code_note_required']) ? 'Needs a note' : '',
                    intval($row['charge_code_daily_max']) ? 'At most ' . timesheetHours($row['charge_code_daily_max'], false, 'decimal') . ' h a day' : '',
                    intval($row['charge_code_closure_fill']) ? 'Fills closure days' : '',
                ]);
                $entries = intval($row['entries']);
                $edit_url = "modals/timesheet/charge_code_edit.php?id=$code_id";
                ?>
                <tr>
                    <td class="ps-3">
                        <div class="d-flex align-items-center gap-2">
                            <span class="itflow-timesheet-dot" style="background: <?= escapeHtml(timesheetCodeColor($row)) ?>"></span>
                            <a class="ajax-modal fw-semibold text-body" href="#" data-modal-url="<?= $edit_url ?>" title="Edit <?= $name ?>"><?= $name ?></a>
                        </div>
                        <div class="d-md-none small text-body-secondary"><?= escapeHtml(TIMESHEET_KINDS[$row['charge_code_kind']] ?? $row['charge_code_kind']) ?></div>
                    </td>
                    <td class="d-none d-md-table-cell"><?= escapeHtml(TIMESHEET_KINDS[$row['charge_code_kind']] ?? $row['charge_code_kind']) ?></td>
                    <td class="d-none d-sm-table-cell"><?= intval($row['charge_code_paid']) ? 'Paid' : '<span class="badge text-bg-light border">Unpaid</span>' ?></td>
                    <td class="d-none d-lg-table-cell small"><?= $code_roles ? escapeHtml(implode(', ', array_map(function ($id) use ($roles) { return $roles[$id] ?? "Role $id"; }, $code_roles))) : '<span class="text-body-secondary">Everyone</span>' ?></td>
                    <td class="d-none d-lg-table-cell small"><?= $rules ? escapeHtml(implode(' · ', $rules)) : '<span class="text-body-tertiary">-</span>' ?></td>
                    <td class="text-end text-nowrap"><?= $entries ? number_format($entries) . ' entr' . ($entries === 1 ? 'y' : 'ies') : '<span class="text-body-tertiary">Not used yet</span>' ?></td>
                    <td class="text-end">
                        <div class="dropdown dropstart">
                            <button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>
                            <div class="dropdown-menu">
                                <a class="dropdown-item ajax-modal" href="#" data-modal-url="<?= $edit_url ?>"><i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit</a>
                                <?php if ($can_move && $position > 0) { ?>
                                    <a class="dropdown-item" href="post.php?move_charge_code=<?= $code_id ?>&direction=up&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-arrow-up text-secondary me-2"></i>Move Up</a>
                                <?php } ?>
                                <?php if ($can_move && $position < $num_rows[0] - 1) { ?>
                                    <a class="dropdown-item" href="post.php?move_charge_code=<?= $code_id ?>&direction=down&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-arrow-down text-secondary me-2"></i>Move Down</a>
                                <?php } ?>
                                <div class="dropdown-divider"></div>
                                <?php if ($row['charge_code_archived_at'] === null) { ?>
                                    <a class="dropdown-item text-danger confirm-link" href="post.php?archive_charge_code=<?= $code_id ?>&csrf_token=<?= $csrf ?>" data-confirm-text="The hours on it stay - it just takes no more."><i class="fas fa-fw fa-archive me-2"></i>Archive</a>
                                <?php } else { ?>
                                    <a class="dropdown-item" href="post.php?restore_charge_code=<?= $code_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-redo-alt text-secondary me-2"></i>Restore</a>
                                <?php } ?>
                                <?php if (!$entries) { ?>
                                    <a class="dropdown-item text-danger confirm-link" href="post.php?delete_charge_code=<?= $code_id ?>&csrf_token=<?= $csrf ?>"><i class="fas fa-fw fa-trash me-2"></i>Delete</a>
                                <?php } ?>
                            </div>
                        </div>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
    </div>
    <?php if ($can_move && $num_rows[0] > 1) { ?>
        <div class="small text-body-secondary px-3 py-2 border-top"><i class="fas fa-fw fa-sort me-1"></i>In the order timesheets offer them - move one from its menu.</div>
    <?php } ?>
    <?php
    $empty_state = [
        'thing' => 'charge codes',
        'icon' => 'fa-tags',
        'filtered' => $q !== '',
        'archived' => $show === 'archived',
        'views' => ['show'],
        'text' => 'What people put hours against besides ticket time - Admin, Training, PTO, Holiday, Lunch.',
        'actions' => [['label' => 'New Charge Code', 'modal' => 'modals/timesheet/charge_code_add.php']],
    ];
    require_once "../includes/filter_footer.php";
    ?>
</div>

<?php
require_once "../includes/footer.php";
