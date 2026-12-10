<?php

/*
 * Change a contact at a vendor (?id=).
 */

require_once '../../../includes/modal_header.php';

$vendor_contact = vendorContactRow($_GET['id'] ?? 0);
$vendor = $vendor_contact ? vendorRow($vendor_contact['vendor_contact_vendor_id']) : null;
if (!$vendor) {
    echo json_encode(['error' => 'That contact is no longer on the vendor.']);
    exit;
}
vendorEnforce($vendor['vendor_client_id'], 2);

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-user-edit me-2"></i>Edit Contact <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($vendor['vendor_name']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="vendor_contact_id" value="<?= intval($vendor_contact['vendor_contact_id']) ?>">

    <div class="modal-body">
        <?php require 'vendor_contact_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="edit_vendor_contact" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
