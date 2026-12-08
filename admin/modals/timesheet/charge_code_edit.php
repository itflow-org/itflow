<?php

/*
 * Edit a charge code (admin/charge_codes.php). The fields are charge_code_form.php.
 */

require_once '../../includes/modal_header.php';

$code = timesheetCodes(true)[intval($_GET['id'] ?? 0)] ?? null;

ob_start();

if (!$code) { ?>
    <div class="modal-body text-center text-secondary py-5">That charge code is gone - it may have been deleted.</div>
<?php } else {
    $code_locked = timesheetCodeLocked($code['charge_code_id']); ?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-tags me-2"></i>Edit Charge Code <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($code['charge_code_name']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="charge_code_id" value="<?= intval($code['charge_code_id']) ?>">
    <div class="modal-body">
        <?php if ($code['charge_code_archived_at'] !== null) { ?>
            <div class="alert alert-secondary small py-2"><i class="fas fa-fw fa-archive me-1"></i>Archived - it takes no new hours, and the hours on it stay. Restore it from the list.</div>
        <?php } ?>
        <?php require __DIR__ . '/charge_code_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="edit_charge_code" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php }
require_once '../../../includes/modal_footer.php';
