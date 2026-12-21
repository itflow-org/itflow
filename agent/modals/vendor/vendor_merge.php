<?php

/*
 * Merge vendors into one - the same one added twice - from a vendor's Merge into Another Vendor, or Bulk Action on the
 * ticked ones (functions/vendor.php vendorMerge(), merge_vendors). All on one list - ours, or one client's. Everything they
 * have goes to the one kept, and the rest are left archived.
 */

require_once '../../../includes/modal_header.php';

$merging = [];
foreach (array_unique(array_map('intval', array_filter((array) ($_GET['vendor_ids'] ?? []), 'is_scalar'))) as $vendor_id) {
    if ($row = vendorRow($vendor_id)) {
        vendorEnforce($row['vendor_client_id'], 3);
        $merging[$vendor_id] = $row;
    }
}
$lists = array_unique(array_map(function ($row) { return vendorClientId($row['vendor_client_id']); }, $merging));
if (count($lists) !== 1) {
    modalRefuse($merging ? "Vendors on one list can be merged - your own, or one client's." : 'Those vendors are gone - they may have been deleted already.');
}
$one = count($merging) === 1;

// What they can go into: one of them (when there are several, the one with the most first), or another on the list - one
// with the same name is picked to start with, when there is just one
$counts = vendorKeptCounts(array_keys($merging));
$into = array_column(mysqli_fetch_all(mysqli_query($mysqli, "SELECT vendor_id, vendor_name, vendor_description, vendor_created_at, vendor_name = '" . escapeSql(reset($merging)['vendor_name']) . "' AS same_name FROM vendors
    WHERE " . vendorForClientSql(reset($lists)) . " AND vendor_archived_at IS NULL AND vendor_id NOT IN (" . implode(',', array_keys($merging)) . ") ORDER BY same_name DESC, vendor_name ASC"), MYSQLI_ASSOC), null, 'vendor_id');
$current = array_filter($merging, function ($row) { return !$row['vendor_archived_at']; });
if (!$one && $current) {
    ksort($current);
    $keep_id = vendorToKeep(array_keys($current), $counts);
    $into = [$keep_id => $current[$keep_id]] + $current + $into;
} else {
    $keep_id = count(array_filter(array_column($into, 'same_name'))) === 1 ? intval(array_key_first($into)) : 0;
}
if (!$into) {
    modalRefuse("There's no other vendor to merge it into yet.");
}
$on = function ($row) use ($counts) {
    $has = vendorKeptText($counts[intval($row['vendor_id'])] ?? []);
    return 'Added ' . formatDate($row['vendor_created_at']) . ($has !== '' ? " - $has" : '');
};

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-compress-alt me-2"></i><?= $one ? 'Merge into Another Vendor' : 'Merge into One Vendor <span class="fw-normal text-white-50 ms-1">' . count($merging) . ' vendors ticked</span>' ?></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>

<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($merging as $vendor_id => $row) { ?>
        <input type="hidden" name="vendor_ids[]" value="<?= $vendor_id ?>">
    <?php } ?>

    <div class="modal-body">
        <label class="form-label">Merging</label>
        <ul class="list-unstyled mb-3">
            <?php foreach ($merging as $row) { ?>
                <li class="d-flex align-items-center gap-2 mb-2"><?= vendorTile($row['vendor_name'], 'sm') ?>
                    <span class="min-w-0"><span class="fw-semibold"><?= escapeHtml($row['vendor_name']) ?></span> <span class="d-block small text-body-secondary"><?= escapeHtml($on($row)) ?></span></span></li>
            <?php } ?>
        </ul>

        <div class="mb-3">
            <label class="form-label">Into <strong class="text-danger">*</strong></label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-building"></i></span>
                <select class="form-select select2" name="into_vendor_id" required>
                    <option value="">- The vendor to keep -</option>
                    <?php foreach ($into as $into_id => $row) {
                        // One of these, or with the same name, is told apart by when it was added ?>
                        <option value="<?= intval($into_id) ?>" <?= intval($into_id) === $keep_id ? 'selected' : '' ?><?= selectOptionVendor($row['vendor_name'], isset($merging[$into_id]) || $row['same_name'] ? $on($row) : $row['vendor_description']) ?>><?= escapeHtml($row['vendor_name']) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <p class="small text-body-secondary">Everything booked and linked to <?= $one ? 'it' : 'them' ?> moves to the one you keep, with <?= $one ? 'its' : 'their' ?> contacts and tags, and <?= $one ? 'it is' : 'the others are' ?> left archived. The kept one's details stay as they are. Blank ones are filled, and where the two differ, the other's go in its notes - except a PIN.</p>

        <div class="form-check">
            <input class="form-check-input" type="checkbox" id="vendorMergeSure" required>
            <label class="form-check-label" for="vendorMergeSure">I understand this can't be undone</label>
        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="merge_vendors" class="btn btn-danger fw-bold"><i class="fas fa-compress-alt me-2"></i>Merge</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
