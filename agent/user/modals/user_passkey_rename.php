<?php

/*
 * Rename a passkey or security key - from Your account > Security. Only what it is called here: it works as before, and what the
 * device or password manager keeping it calls it doesn't change. Posts rename_your_passkey (agent/user/post/profile.php).
 */

require_once '../../../includes/modal_header.php';

$passkey_id = intval($_GET['id'] ?? 0);
$passkey = array_column(passkeyList($session_user_id), null, 'passkey_id')[$passkey_id] ?? null;
if (!$passkey) {
    modalRefuse('That one is already gone.');
}

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw <?= passkeyWord($passkey) === 'passkey' ? 'fa-fingerprint' : 'fa-key' ?> me-2"></i>Rename <?= ucwords(passkeyWord($passkey)) ?></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="/agent/user/post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="passkey_id" value="<?= $passkey_id ?>">

    <div class="modal-body">
        <label class="form-label">Name <strong class="text-danger">*</strong></label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
            <input type="text" class="form-control" name="passkey_name" maxlength="<?= PASSKEY_NAME_MAX ?>" value="<?= escapeHtml($passkey['passkey_name']) ?>" required autofocus>
        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="rename_your_passkey" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
