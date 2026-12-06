<?php
/*
 * The trips list's Bulk menu - shown once trips are ticked (js/bulk_actions.js).
 * Edit the driver, client, vehicle and billable of the ticked trips, pay one
 * driver's mileage, or delete them.
 */
isset($mysqli) || die("Direct file access is not allowed");
?>
<div class="dropdown" id="bulkActionButton" hidden>
    <button class="btn btn-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
        <i class="fas fa-fw fa-layer-group"></i><span class="d-none d-xxl-inline ms-1">Bulk</span> (<span id="selectedCount">0</span>)
    </button>
    <div class="dropdown-menu dropdown-menu-end">
        <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/trip/trip_bulk_edit.php" data-bulk="true"><i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit</a>
        <?php if (tripPayBackOn()) { ?>
            <div class="dropdown-divider"></div>
            <a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/trip/trip_claim.php" data-bulk="true"><i class="fas fa-fw fa-hand-holding-usd text-secondary me-2"></i>Pay Mileage</a>
        <?php } ?>
        <?php if (lookupUserPermission('module_financial') >= 3) { ?>
            <div class="dropdown-divider"></div>
            <a class="dropdown-item text-danger fw-bold ajax-modal" href="#" data-modal-url="modals/trip/trip_bulk_delete.php" data-bulk="true"><i class="fas fa-fw fa-trash me-2"></i>Delete</a>
        <?php } ?>
    </div>
</div>
