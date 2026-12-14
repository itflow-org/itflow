<?php

/*
 * Bulk - a location the contacts ticked work at, and their phone number,
 * department and roles. Each field left on "No change" stays as it is
 * (functions/bulk_edit.php); a location picked is added to where each works
 * already. A location belongs to a client, so it is offered inside one
 * client's contacts only. Posts bulk_edit_contacts.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_client', 2);

$contact_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['contact_ids'] ?? [])))));
$count = count($contact_ids);

$client_id = intval($_GET['client_id'] ?? 0);
if ($client_id) {
    enforceClientAccess();
}

$roles = [
    'important' => ['Important', 'fa-star', 'An important person - pinned to the top of the contact list'],
    'billing' => ['Billing', 'fa-file-invoice-dollar', 'Gets invoices and receipts, and has billing in the portal'],
    'technical' => ['Technical', 'fa-wrench', 'The one to contact for technical things - sees all tickets and documents in the portal'],
];

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= $count ?> contact<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($contact_ids as $contact_id) { ?><input type="hidden" name="contact_ids[]" value="<?= $contact_id ?>"><?php } ?>

    <div class="modal-body">

        <?php if ($client_id) { ?>
            <div class="mb-3">
                <label class="form-label">Works at</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-map-marker-alt"></i></span>
                    <select class="form-select select2" name="location_id">
                        <?= bulkEditNoChangeOption() ?>
                        <?php
                        $sql = mysqli_query($mysqli, "SELECT location_id, location_name, location_primary FROM locations WHERE location_archived_at IS NULL AND location_client_id = $client_id ORDER BY location_primary DESC, location_name ASC");
                        while ($row = mysqli_fetch_assoc($sql)) { ?>
                            <option value="<?= intval($row['location_id']) ?>" data-icon="fas fa-<?= intval($row['location_primary']) ? 'building' : 'map-marker-alt' ?>"><?= escapeHtml($row['location_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-text">Added to wherever each one works already.</div>
            </div>
        <?php } ?>

        <div class="mb-3">
            <?= bulkEditTextHtml('phone', 'Phone', 'fa-phone', ['type' => 'tel', 'maxlength' => 200]) ?>
        </div>

        <div class="mb-3">
            <?= bulkEditTextHtml('department', 'Department / group', 'fa-sitemap', ['maxlength' => 200]) ?>
        </div>

        <?php foreach ($roles as $role => [$label, $icon, $hint]) { ?>
            <div class="mb-3">
                <label class="form-label"><?= $label ?></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw <?= $icon ?>"></i></span>
                    <select class="form-select select2" name="<?= $role ?>">
                        <?= bulkEditNoChangeOption() ?>
                        <option value="1" data-icon="fas fa-check">Yes</option>
                        <option value="0" data-icon="fas fa-times">No</option>
                    </select>
                </div>
                <div class="form-text"><?= $hint ?></div>
            </div>
        <?php } ?>

        <?php if (!$client_id) { ?>
            <div class="form-text">To set their location, open the client's contacts - locations are per client.</div>
        <?php } ?>

    </div>

    <div class="modal-footer">
        <button type="submit" name="bulk_edit_contacts" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
