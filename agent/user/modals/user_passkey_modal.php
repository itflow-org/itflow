<?php

/*
 * Add a passkey - from Your account > Security. js/passkey.js checks the password and has the
 * browser make the passkey, then posts it with this form to add_your_passkey
 * (agent/user/post/profile.php).
 */

?>

<div class="modal" id="addPasskeyModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-dark">
                <h5 class="modal-title"><i class="fas fa-fw fa-fingerprint me-2"></i>Add a Passkey</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="post.php" method="post" autocomplete="off" data-passkey-add data-options-url="/agent/ajax.php" data-csrf="<?= $_SESSION['csrf_token'] ?>" data-vault="1">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <input type="hidden" name="add_your_passkey" value="1">
                <input type="hidden" name="passkey_client_data" value="">
                <input type="hidden" name="passkey_attestation" value="">
                <input type="hidden" name="passkey_transports" value="">
                <input type="hidden" name="passkey_prf" value="">
                <div class="modal-body">
                    <p class="small text-body-secondary">Your browser asks where to keep it - this device, your phone, a security key or your password manager - and for your fingerprint, face or PIN.</p>
                    <div data-passkey-message></div>
                    <div class="mb-3">
                        <label class="form-label">Name</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                            <input type="text" class="form-control" name="passkey_name" maxlength="<?= PASSKEY_NAME_MAX ?>" placeholder="<?= escapeHtml(passkeyDefaultName($_SERVER['HTTP_USER_AGENT'] ?? '')) ?>">
                        </div>
                        <div class="form-text">To tell your passkeys apart - left empty, it's named for this device.</div>
                    </div>
                    <div>
                        <label class="form-label">Your password <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-lock"></i></span>
                            <input type="password" class="form-control" data-toggle="password" name="current_password" autocomplete="current-password" required>
                            <span class="input-group-text"><i class="fas fa-fw fa-eye"></i></span>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-primary fw-bold"><i class="fas fa-fingerprint me-2"></i>Add Passkey</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>
