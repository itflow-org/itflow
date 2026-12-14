<?php

/*
 * Bulk - the agent, priority, category and project of the tickets ticked, on
 * the tickets list or a project's tickets. Each field left on "No change" stays
 * as it is (functions/bulk_edit.php). The projects are the internal ones and
 * those of the ticked tickets' clients - a ticket only goes on its own client's
 * or an internal one. Posts bulk_edit_tickets.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$ticket_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['ticket_ids'] ?? [])))));
$count = count($ticket_ids);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= $count ?> ticket<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($ticket_ids as $ticket_id) { ?><input type="hidden" name="ticket_ids[]" value="<?= $ticket_id ?>"><?php } ?>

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
            <div class="form-text">Closed tickets keep who closed them.</div>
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

        <div class="mb-0">
            <label class="form-label">Project</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-project-diagram"></i></span>
                <select class="form-select select2" name="project_id">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="0" data-icon="fas fa-times">- No project -</option>
                    <?php
                    // Open projects of the tickets' clients, and internal ones - the only ones they can go on
                    $bulk_ticket_ids = implode(',', array_merge([0], $ticket_ids));
                    $bulk_client_ids = [];
                    $sql_bulk_clients = mysqli_query($mysqli, "SELECT DISTINCT ticket_client_id FROM tickets WHERE ticket_id IN ($bulk_ticket_ids)");
                    while ($row = mysqli_fetch_row($sql_bulk_clients)) {
                        $bulk_client_ids[] = intval($row[0]);
                    }
                    ?>
                    <?= projectTicketPickOptionsHtml(projectTicketPickRows($bulk_client_ids)) ?>
                </select>
            </div>
            <div class="form-text">A ticket only goes on its own client's project or an internal one - the others are skipped.</div>
        </div>

        <?php
        // When they are all on one project with phases - which of its phases they are in
        $bulk_project_ids = [];
        $sql_bulk_projects = mysqli_query($mysqli, "SELECT DISTINCT ticket_project_id FROM tickets WHERE ticket_id IN ($bulk_ticket_ids)");
        while ($row = mysqli_fetch_row($sql_bulk_projects)) {
            $bulk_project_ids[] = intval($row[0]);
        }
        $bulk_project = count($bulk_project_ids) === 1 && $bulk_project_ids[0] ? projectRow($bulk_project_ids[0]) : null;
        if ($bulk_project && projectPhases($bulk_project['project_id'])) { ?>
            <div class="mb-3">
                <label class="form-label">Phase</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
                    <select class="form-select select2" name="project_phase_id">
                        <?= bulkEditNoChangeOption() ?>
                        <option value="0" data-icon="fas fa-times">- No phase -</option>
                        <?= projectPhaseOptionsHtml($bulk_project['project_id']) ?>
                    </select>
                </div>
                <div class="form-text">The phases of <?= escapeHtml(projectReference($bulk_project) . ' - ' . $bulk_project['project_name']) ?>, the project they're on.</div>
            </div>
        <?php } ?>

    </div>

    <div class="modal-footer">
        <button type="submit" name="bulk_edit_tickets" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
