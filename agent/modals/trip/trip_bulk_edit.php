<?php

/*
 * Bulk - the driver, client, vehicle and billable of the ticked trips. Each
 * field left on "No change" stays as it is (functions/bulk_edit.php). A new
 * client takes the site and ticket off a trip that was another client's. A
 * trip paid back for keeps its driver and vehicle, one billed its client and
 * billable. Posts bulk_edit_trips with the fields picked and trip_ids[].
 */

require_once '../../../includes/modal_header.php';

// Trips switched off (Admin > Settings > Modules)
if (!moduleOn('trips')) {
    exit(json_encode(['error' => moduleOffText('trips')]));
}

enforceUserPermission('module_financial', 2);

$trip_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['trip_ids'] ?? [])))));
$count = count($trip_ids);
if (!$count) {
    echo json_encode(['error' => 'Tick the trips to change first.']);
    exit;
}

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= $count ?> trip<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($trip_ids as $trip_id) { ?>
        <input type="hidden" name="trip_ids[]" value="<?= $trip_id ?>">
    <?php } ?>
    <div class="modal-body">

        <div class="mb-3">
            <label class="form-label">Driver</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                <select class="form-select select2" name="driver">
                    <?= bulkEditNoChangeOption() ?>
                    <?php foreach (tripDrivers() as $user_id => $driver) { ?>
                        <option value="<?= $user_id ?>"<?= selectOptionUser($user_id, $driver['user_name'], $driver['user_avatar'] ?? '') ?>><?= escapeHtml($driver['user_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label">Vehicle</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-car-side"></i></span>
                <select class="form-select select2" name="vehicle">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="1">Their own vehicle - paid back for the distance</option>
                    <option value="0">A company vehicle</option>
                </select>
            </div>
            <div class="form-text">Trips paid back for already keep their driver and vehicle.</div>
        </div>

        <div class="mb-3">
            <label class="form-label">Client</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                <select class="form-select select2" name="client">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="0" data-icon="fas fa-times">- Our own - not for a client -</option>
                    <?php
                    $sql = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients WHERE client_archived_at IS NULL" . clientNotLeadSql() . clientNotOwnSql() . clientScopeSql('clients.client_id') . " ORDER BY client_name ASC");
                    while ($row = mysqli_fetch_assoc($sql)) { ?>
                        <option value="<?= intval($row['client_id']) ?>"<?= selectOptionClient($row['client_id'], $row['client_name'], $row['client_abbreviation'] ?? '') ?>><?= escapeHtml($row['client_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="form-text">A trip that was another client's loses its site and ticket - they were that client's. Trips billed already keep their client.</div>
        </div>

        <div class="mb-0">
            <label class="form-label">Billable</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-file-invoice-dollar"></i></span>
                <select class="form-select select2" name="billable">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="1">Bill the client for them</option>
                    <option value="0">Not billed - our cost</option>
                </select>
            </div>
            <div class="form-text">Only trips for a client are billed. Trips billed already stay as they are.</div>
        </div>

    </div>
    <div class="modal-footer">
        <button type="submit" name="bulk_edit_trips" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
