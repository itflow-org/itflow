<?php

/*
 * Bulk - the agent, priority, category, billing and next run of the recurring
 * tickets ticked. Each field left on "No change" stays as it is
 * (functions/bulk_edit.php). Billing takes write access to Sales, with
 * Accounting on. Posts bulk_edit_recurring_tickets.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$recurring_ticket_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['recurring_ticket_ids'] ?? [])))));
$count = count($recurring_ticket_ids);
$can_bill = $config_module_enable_accounting && lookupUserPermission('module_sales') >= 2;

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= $count ?> recurring ticket<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($recurring_ticket_ids as $recurring_ticket_id) { ?><input type="hidden" name="recurring_ticket_ids[]" value="<?= $recurring_ticket_id ?>"><?php } ?>

    <div class="modal-body">

        <div class="mb-3">
            <label class="form-label">Agent</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                <select class="form-select select2" name="assign_to">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="0" data-icon="fas fa-user-slash">- Unassigned -</option>
                    <?php
                    $sql_users_select = mysqli_query($mysqli, "SELECT user_id, user_name, user_avatar FROM users
                        WHERE user_type = 1" . serviceAccountsOutSql() . "
                        AND user_status = 1
                        AND user_archived_at IS NULL
                        ORDER BY user_name ASC"
                    );
                    while ($row = mysqli_fetch_assoc($sql_users_select)) { ?>
                        <option value="<?= intval($row['user_id']) ?>"<?= selectOptionUser($row['user_id'], $row['user_name'], $row['user_avatar'] ?? '') ?>><?= escapeHtml($row['user_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Priority</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-thermometer-half"></i></span>
                <select class="form-select select2" name="priority">
                    <?= bulkEditNoChangeOption() ?>
                    <option data-color="var(--bs-info)">Low</option>
                    <option data-color="var(--bs-warning)">Medium</option>
                    <option data-color="var(--bs-danger)">High</option>
                    <option data-color="var(--bs-emphasis-color)">Urgent</option>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Category</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                <select class="form-select select2" name="category">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="0" data-icon="fas fa-times">- Not categorized -</option>
                    <?= categoryOptionsHtml('Ticket') ?>
                </select>
                <?= categoryAddButtonHtml('Ticket') ?>
            </div>
        </div>

        <?php if ($can_bill) { ?>
            <div class="mb-3">
                <label class="form-label">Billing</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-file-invoice-dollar"></i></span>
                    <select class="form-select select2" name="billable">
                        <?= bulkEditNoChangeOption() ?>
                        <option value="1" data-icon="fas fa-dollar-sign">Billable</option>
                        <option value="0" data-icon="fas fa-ban">Not billable</option>
                    </select>
                </div>
            </div>
        <?php } ?>

        <div class="mb-0">
            <label class="form-label">Next run</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-calendar-day"></i></span>
                <input class="form-control" type="date" name="next_run_date" min="<?= date('Y-m-d') ?>" max="2999-12-31">
            </div>
            <div class="form-text">Left empty, each keeps its own. A day picked is also the day of the month they run on from then.</div>
        </div>

    </div>

    <div class="modal-footer">
        <button type="submit" name="bulk_edit_recurring_tickets" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
