<?php

/*
 * Bulk - the industry and referral of the clients ticked. Each field left on
 * "No change" stays as it is (functions/bulk_edit.php). Posts
 * bulk_edit_clients.
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_client', 2);

$client_ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_GET['client_ids'] ?? [])))));
$count = count($client_ids);

// The industries in use, to pick from as they type
$industries = [];
$sql = mysqli_query($mysqli, "SELECT DISTINCT client_type FROM clients WHERE client_type != '' AND client_archived_at IS NULL" . clientScopeSql('client_id') . " ORDER BY client_type ASC LIMIT 200");
while ($row = mysqli_fetch_assoc($sql)) {
    $industries[] = $row['client_type'];
}

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-edit me-2"></i>Edit <span class="fw-normal text-white-50 ms-1"><?= $count ?> client<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($client_ids as $client_id) { ?><input type="hidden" name="client_ids[]" value="<?= $client_id ?>"><?php } ?>

    <div class="modal-body">

        <div class="mb-3">
            <?= bulkEditTextHtml('industry', 'Industry', 'fa-briefcase', ['maxlength' => 200, 'list' => 'clientBulkIndustries', 'hint' => 'Healthcare, Legal, Construction - left empty, each keeps its own.']) ?>
            <datalist id="clientBulkIndustries">
                <?php foreach ($industries as $industry) { ?>
                    <option value="<?= escapeHtml($industry) ?>"></option>
                <?php } ?>
            </datalist>
        </div>

        <div class="mb-0">
            <label class="form-label">Referral</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-link"></i></span>
                <select class="form-select select2" name="referral">
                    <?= bulkEditNoChangeOption() ?>
                    <option value="<?= BULK_EDIT_NONE ?>" data-icon="fas fa-times">- No referral -</option>
                    <?= categoryOptionsHtml('Referral') ?>
                </select>
                <?= categoryAddButtonHtml('Referral') ?>
            </div>
        </div>

    </div>

    <div class="modal-footer">
        <button type="submit" name="bulk_edit_clients" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
