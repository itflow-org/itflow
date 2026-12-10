<?php

/*
 * A new contact at a vendor (?vendor_id=) - the account manager, a support
 * engineer, billing. The first one is the vendor's main contact.
 */

require_once '../../../includes/modal_header.php';

$vendor = vendorRow($_GET['vendor_id'] ?? 0);
if (!$vendor) {
    echo json_encode(['error' => 'That vendor no longer exists.']);
    exit;
}
vendorEnforce($vendor['vendor_client_id'], 2);
$vendor_id = intval($vendor['vendor_id']);
$vendor_contact = [];

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-user-plus me-2"></i>New Contact <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($vendor['vendor_name']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="vendor_id" value="<?= $vendor_id ?>">

    <div class="modal-body">
        <?php require 'vendor_contact_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_vendor_contact" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Add</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
