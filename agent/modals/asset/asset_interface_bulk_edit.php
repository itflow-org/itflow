<?php

/*
 * Bulk - the network, VLANs and type of the interfaces ticked on an asset's
 * Interfaces tab. Each field left on "No change" stays as it is
 * (functions/bulk_edit.php). One whose address is outside the network picked
 * is still moved, and said. Posts bulk_edit_asset_interfaces.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$client_id = intval($_GET['client_id'] ?? 0);
enforceClientAccess();
$interface_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['interface_ids'] ?? [])))));
$count = count($interface_ids);
$networks = interfaceNetworkOptions($client_id);

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= $count ?> interface<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($interface_ids as $interface_id) { ?><input type="hidden" name="interface_ids[]" value="<?= $interface_id ?>"><?php } ?>

    <div class="modal-body">

        <div class="mb-3">
            <label class="form-label">Network</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-network-wired"></i></span>
                <select class="form-select select2" name="network_id">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="0" data-icon="fas fa-times">- No network -</option>
                    <?php foreach ($networks as $network) { ?>
                        <option value="<?= intval($network['network_id']) ?>"<?= selectOptionNetwork($network) ?>><?= escapeHtml($network['network_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <?= bulkEditTextHtml('vlans', 'VLANs', 'fa-layer-group', ['maxlength' => 200, 'hint' => '20, or a trunk: Trunk 10, 20 (native 1), or Trunk all - left empty, each keeps its own.']) ?>
        </div>

        <div class="mb-0">
            <label class="form-label">Interface type</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-plug"></i></span>
                <select class="form-select select2" name="type">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="<?= BULK_EDIT_NONE ?>" data-icon="fas fa-times">- No type -</option>
                    <?= categoryOptionsHtml('network_interface') ?>
                </select>
                <?= categoryAddButtonHtml('network_interface') ?>
            </div>
        </div>

    </div>

    <div class="modal-footer">
        <button type="submit" name="bulk_edit_asset_interfaces" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
