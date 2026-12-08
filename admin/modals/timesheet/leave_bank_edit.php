<?php

/*
 * Edit a leave bank (admin/leave_banks.php). The fields are leave_bank_form.php.
 */

require_once '../../includes/modal_header.php';

$bank = leaveBanks(true)[intval($_GET['id'] ?? 0)] ?? null;

ob_start();

if (!$bank) { ?>
    <div class="modal-body text-center text-secondary py-5">That leave bank is gone.</div>
<?php } else { ?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-umbrella-beach me-2"></i>Edit Leave Bank <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($bank['leave_bank_name']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="leave_bank_id" value="<?= intval($bank['leave_bank_id']) ?>">
    <div class="modal-body">
        <?php require __DIR__ . '/leave_bank_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="edit_leave_bank" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php }
require_once '../../../includes/modal_footer.php';
