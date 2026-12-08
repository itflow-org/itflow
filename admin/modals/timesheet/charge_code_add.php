<?php

/*
 * New charge code (admin/charge_codes.php). The fields are charge_code_form.php.
 */

require_once '../../includes/modal_header.php';

$code = ['charge_code_name' => '', 'charge_code_kind' => 'work', 'charge_code_paid' => 1, 'charge_code_color' => '#0d6efd', 'charge_code_roles' => '',
    'charge_code_note_required' => 0, 'charge_code_daily_max' => null, 'charge_code_closure_fill' => 0];
$code_locked = false;

ob_start();
?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-tags me-2"></i>New Charge Code</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <div class="modal-body">
        <?php require __DIR__ . '/charge_code_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_charge_code" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Create</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
