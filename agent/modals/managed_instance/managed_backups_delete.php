<?php

/*
 * Managed Instances - Delete Backups: which of an instance's backups it deletes - of one type or
 * any, of any age or older than a day, a week, 30 or 90 days. The newest finished backup of each
 * type is always kept, and none waiting or being made is touched (managedRunCommand(),
 * functions/managed.php). It deletes them at its next check-in, in its own audit log. Posts
 * managed_delete_backups (agent/post/managed_instances.php) - Support full access.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 3);

$row = managerEnabled() ? managedInstanceRow(intval($_GET['id'] ?? 0)) : null;
if (!$row || (intval($row['managed_instance_client_id']) && !hasClientAccess($row['managed_instance_client_id']))) {
    echo json_encode(['error' => 'That instance is gone - it may have been deleted.']);
    exit;
}
$instance_id = intval($row['managed_instance_id']);

// The types it has backups of, as its last report has them
$types = [];
foreach ((array) (managedInstanceReport($row)['backup']['list'] ?? []) as $backup) {
    if (is_array($backup) && in_array($backup['type'] ?? '', backupAllTypes(), true)) {
        $types[$backup['type']] = ($types[$backup['type']] ?? 0) + 1;
    }
}

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-trash-alt me-2"></i>Delete Backups</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="modal-body">
        <p class="text-body-secondary small">On <strong><?= escapeHtml($row['managed_instance_name']) ?></strong> - it deletes them at its next check-in, and puts that in its audit log. The newest finished backup of each type is always kept; delete that one from the list if you mean to.</p>

        <div class="mb-3">
            <label class="form-label" for="managedBackupsType">Delete</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-box-open"></i></span>
                <select class="form-select select2" name="type" id="managedBackupsType">
                    <option value="">Every type</option>
                    <?php foreach (backupAllTypes() as $type) { ?>
                        <option value="<?= $type ?>"<?= selectOptionData(['description' => isset($types[$type]) ? $types[$type] . ' there' : '']) ?>><?= escapeHtml(backupTypeLabel($type)) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div>
            <label class="form-label" for="managedBackupsDays">Made</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-calendar-alt"></i></span>
                <select class="form-select select2" name="days" id="managedBackupsDays">
                    <?php foreach (MANAGED_CLEAR_DAYS as $days => $label) { ?>
                        <option value="<?= intval($days) ?>" <?= intval($days) === 30 ? 'selected' : '' ?>><?= escapeHtml($label) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="managed_delete_backups" value="<?= $instance_id ?>" class="btn btn-danger fw-bold"><i class="fas fa-trash-alt me-2"></i>Delete</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>
<?php
require_once '../../../includes/modal_footer.php';
