<?php

require_once '../../../includes/modal_header.php';

$asset_ids = array_map('intval', $_GET['asset_ids'] ?? []);
$count = count($asset_ids);

$client_id = intval($_GET['client_id'] ?? 0);
if ($client_id) {
    $client_select_query = "AND client_id != $client_id";
} else {
    $client_select_query = '';
}

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-exchange-alt me-2"></i>Transfer to Client <span class="fw-normal text-white-50 ms-1"><?= $count ?> asset<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($asset_ids as $asset_id) { ?><input type="hidden" name="asset_ids[]" value="<?= $asset_id ?>"><?php } ?>

    <div class="modal-body">

        <div class="mb-3">
            <label class="form-label">Client <strong class="text-danger">*</strong></label>
            <div class="input-group">
                    <span class="input-group-text"><i class="fas fa-fw fa-user"></i></span>
                <select class="form-select select2" name="bulk_client_id" required>
                    <option value="">- Select a client -</option>
                    <?php
                        $clients_sql = mysqli_query($mysqli, "SELECT client_id, client_name, client_abbreviation FROM clients WHERE client_archived_at IS NULL $client_select_query" . clientNotLeadSql() . clientScopeSql('client_id') . " ORDER BY client_name ASC");

                        while ($row = mysqli_fetch_assoc($clients_sql)) {
                            $client_id_select = intval($row["client_id"]);
                            $client_name_select = escapeHtml($row["client_name"]);
                        ?>
                        <option value='<?= $client_id_select ?>'<?= selectOptionClient($row['client_id'], $row['client_name'], $row['client_abbreviation'] ?? '') ?>><?= $client_name_select ?></option>
                        <?php
                        }
                    ?>
                </select>
            </div>
        </div>

        <div class="alert alert-dark" role="alert">
            <i>The current asset will be archived and content copied to a new asset.</i>
        </div>

    </div>

    <div class="modal-footer">
        <button type="submit" name="bulk_transfer_client_asset" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Transfer to Client</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
