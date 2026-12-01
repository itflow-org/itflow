<?php

/*
 * New Ignored Sender, and Edit - an address or a domain whose email the ticket mailbox sets aside
 * (functions/mail_ignore.php), and why. One that takes contacts' or a client's email says so here, and again on saving.
 * Saved by add_ignored_sender and edit_ignored_sender (admin/post/email_ignored_sender.php).
 */

require_once '../../includes/modal_header.php';

if (!mailIgnoreReady()) {
    echo json_encode(['error' => 'Ignored senders need the database update.']);
    exit;
}

$id = intval($_GET['id'] ?? 0);
$row = $id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM email_ignored_senders WHERE ignored_sender_id = $id")) : null;
if ($id && !$row) {
    echo json_encode(['error' => "That ignored sender isn't there any more."]);
    exit;
}
$match = (string) ($row['ignored_sender_match'] ?? '');
$reach = $row ? mailIgnoreReachText(mailIgnoreReach($match)) : '';

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-eye-slash me-2"></i><?= $row ? 'Ignored Sender' : 'New Ignored Sender' ?></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <?php if ($row) { ?><input type="hidden" name="ignored_sender_id" value="<?= $id ?>"><?php } ?>
    <div class="modal-body">

        <?php if ($reach !== '') { ?>
            <div class="alert alert-warning small py-2" data-ignored-reach><i class="fas fa-fw fa-exclamation-triangle me-1"></i><?= $reach ?></div>
        <?php } ?>

        <div class="mb-3">
            <label class="form-label" for="ignoredSenderMatch">Address or domain <strong class="text-danger">*</strong></label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-at"></i></span>
                <input type="text" class="form-control" id="ignoredSenderMatch" name="ignored_sender_match" maxlength="255" required
                    value="<?= escapeHtml($match) ?>" placeholder="alerts@vendor.example, or vendor.example" <?= $row ? '' : 'autofocus' ?>>
            </div>
            <div class="form-text">An address sets aside only its email. A domain - <code>vendor.example</code> - sets aside everyone there, and at its subdomains.</div>
        </div>

        <div class="mb-3">
            <label class="form-label" for="ignoredSenderNote">Why</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-sticky-note"></i></span>
                <input type="text" class="form-control" id="ignoredSenderNote" name="ignored_sender_note" maxlength="255"
                    value="<?= escapeHtml($row['ignored_sender_note'] ?? '') ?>" placeholder="Newsletter, spam, a noisy system">
            </div>
        </div>

    </div>
    <div class="modal-footer">
        <button type="submit" name="<?= $row ? 'edit_ignored_sender' : 'add_ignored_sender' ?>" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i><?= $row ? 'Save' : 'Ignore' ?></button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
