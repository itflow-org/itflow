<?php

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$rack_id = intval($_GET['id']);

$sql = mysqli_query($mysqli, "SELECT rack_client_id, rack_name, rack_units, rack_units_descending FROM racks WHERE rack_id = $rack_id LIMIT 1");

$row = mysqli_fetch_assoc($sql);
if (!$row) {
    echo json_encode(['error' => 'That rack no longer exists.']);
    exit;
}
$rack_name = escapeHtml($row['rack_name']);
$rack_units = intval($row['rack_units']);
$rack_units_descending = intval($row['rack_units_descending']);
$client_id = intval($row['rack_client_id']);

enforceClientAccess();

// A new item. Clicking an empty U on the rack page passes where it was - an
// empty slot in a holder passes the holder and the slot.
$unit_id = 0;
$unit_asset_id = 0;
$unit_device = '';
$unit_type = 'Device';
$unit_start = min($rack_units, max(0, intval($_GET['u'] ?? 0)));
$unit_height = 1;
$unit_face = ($_GET['face'] ?? '') === 'rear' ? 'rear' : 'front';
$unit_full_depth = 1;
$unit_power_watts = 0;
$unit_notes = '';
$unit_holder_id = intval($_GET['holder'] ?? 0);
$unit_slot = max(0, intval($_GET['slot'] ?? 0));
$unit_slots = 0;

// "Rack it" on the rack page, or an asset dragged onto it, passes the asset - start from what that kind of kit usually is
$unit_asset_id = intval($_GET['asset_id'] ?? 0);
if ($unit_asset_id) {
    $preset = rackAssetDefaults(getFieldById('assets', $unit_asset_id, 'asset_type'));
    $unit_height = $preset['height'];
    $unit_full_depth = $preset['full_depth'];
}

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-server me-2"></i>Add Item <span class="fw-normal text-white-50 ms-1"><?= $rack_name ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="rack_id" value="<?= $rack_id ?>">

    <div class="modal-body">
        <?php require 'rack_device_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_rack_unit" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Add to Rack</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
