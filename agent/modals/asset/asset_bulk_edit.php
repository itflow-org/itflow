<?php

/*
 * Bulk - who the assets ticked are assigned to, and their location, physical
 * location and status. Each field left on "No change" stays as it is
 * (functions/bulk_edit.php); a contact picked is assigned them as well as
 * whoever has them already. A contact and a location belong to a client, so
 * they are offered inside one client's assets only. Posts bulk_edit_assets.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$asset_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['asset_ids'] ?? [])))));
$count = count($asset_ids);

$client_id = intval($_GET['client_id'] ?? 0);
if ($client_id) {
    enforceClientAccess();
}

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= $count ?> asset<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($asset_ids as $asset_id) { ?><input type="hidden" name="asset_ids[]" value="<?= $asset_id ?>"><?php } ?>

    <div class="modal-body">

        <?php if ($client_id) { ?>
            <div class="mb-3">
                <label class="form-label">Assign to</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user-check"></i></span>
                    <select class="form-select select2" name="contact_id">
                        <?= bulkEditNoChangeOption() ?>
                        <?php
                        $sql = mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_client_id, contact_photo, contact_title FROM contacts WHERE contact_archived_at IS NULL AND contact_client_id = $client_id ORDER BY contact_name ASC");
                        while ($row = mysqli_fetch_assoc($sql)) { ?>
                            <option value="<?= intval($row['contact_id']) ?>"<?= selectOptionContact($row['contact_client_id'] ?? 0, $row['contact_name'], $row['contact_photo'] ?? '', $row['contact_title'] ?? '', $row['contact_id'] ?? 0) ?>><?= escapeHtml($row['contact_name']) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-text">Added to whoever each one is assigned to already.</div>
            </div>

            <div class="mb-3">
                <label class="form-label">Location</label>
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
            </div>
        <?php } ?>

        <div class="mb-3">
            <?= bulkEditTextHtml('physical_location', 'Where in the building', 'fa-door-open', ['maxlength' => 200, 'hint' => 'Floor 2, Closet B - left empty, each keeps its own.']) ?>
        </div>

        <div class="mb-0">
            <label class="form-label">Status</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-info-circle"></i></span>
                <select class="form-select select2" name="status">
                    <?= bulkEditNoChangeOption() ?>
                    <?= categoryOptionsHtml('asset_status') ?>
                </select>
                <?= categoryAddButtonHtml('asset_status') ?>
            </div>
        </div>

        <?php if (!$client_id) { ?>
            <div class="form-text mt-3">To set their contact or location, open the client's assets - those are per client.</div>
        <?php } ?>

    </div>

    <div class="modal-footer">
        <button type="submit" name="bulk_edit_assets" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
