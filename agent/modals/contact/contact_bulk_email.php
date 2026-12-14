<?php

require_once '../../../includes/modal_header.php';

$contact_ids = array_map('intval', $_GET['contact_ids'] ?? []);

$count = count($contact_ids);

// Those picked who are left out - marked Email bounced, or unsubscribed (emailBulkRecipients())
$left_out = ['bounced' => 0, 'unsubscribed' => 0];
if ($contact_ids) {
    $sql = mysqli_query($mysqli, "SELECT contact_email, " . contactBounceColumns() . ", " . contactUnsubscribeColumns() . " FROM contacts
        WHERE contact_id IN (" . implode(',', $contact_ids) . ") AND contact_archived_at IS NULL");
    $picked_rows = mysqli_fetch_all($sql, MYSQLI_ASSOC);
    $left = contactUnsubscribedAddresses(array_column($picked_rows, 'contact_email'));
    foreach ($picked_rows as $row) {
        if (contactUnsubscribed($row) !== null || isset($left[strtolower(trim((string) $row['contact_email']))])) {
            $left_out['unsubscribed']++;
        } elseif (contactBounce($row) !== null) {
            $left_out['bounced']++;
        }
    }
}
$left_out_text = implode(' and ', array_filter([
    $left_out['bounced'] ? $left_out['bounced'] . ' marked Email bounced' : '',
    $left_out['unsubscribed'] ? $left_out['unsubscribed'] . ' unsubscribed' : '',
]));

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-envelope-open me-2"></i>Send Email <span class="fw-normal text-white-50 ms-1"><?= $count ?> contact<?= $count === 1 ? '' : 's' ?> ticked</span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php foreach ($contact_ids as $contact_id) { ?><input type="hidden" name="contact_ids[]" value="<?= $contact_id ?>"><?php } ?>
    <div class="modal-body">
        <?php if ($left_out_text !== '') { ?>
            <div class="alert alert-info py-2 small" data-bulk-left-out><i class="fas fa-fw fa-user-slash me-2"></i>Left out: <?= escapeHtml($left_out_text) ?>.</div>
        <?php } ?>
        <?php require __DIR__ . '/../../includes/bulk_email_fields.php'; ?>
    </div>

    <div class="modal-footer">
        <button type="submit" name="send_bulk_mail_now" class="btn btn-primary fw-bold"<?= emailReady() ? '' : ' disabled' ?>><i class="fas fa-paper-plane me-2"></i>Send</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
