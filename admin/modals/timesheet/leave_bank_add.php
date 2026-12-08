<?php

/*
 * New leave bank (admin/leave_banks.php). The fields are leave_bank_form.php.
 */

require_once '../../includes/modal_header.php';

$bank = ['leave_bank_id' => 0, 'leave_bank_name' => '', 'codes' => [], 'leave_bank_method' => 'period', 'leave_bank_rate' => 0, 'leave_bank_per_worked' => 0, 'leave_bank_max' => null,
    'leave_bank_carryover_max' => null, 'leave_bank_year_start' => 'jan1', 'leave_bank_waiting_days' => 0, 'leave_bank_allow_negative' => 0];

ob_start();
?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-umbrella-beach me-2"></i>New Leave Bank</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <div class="modal-body">
        <?php require __DIR__ . '/leave_bank_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_leave_bank" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Create</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
