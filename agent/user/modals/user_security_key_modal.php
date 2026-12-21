<?php

/*
 * Add a security key - from Your account > Security, once MFA is on. As adding a passkey (user_passkey_modal.php),
 * with second_step: the key is only tapped, with no PIN, and is for after the password alone.
 */

?>

<div class="modal" id="addSecurityKeyModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-dark">
                <h5 class="modal-title"><i class="fas fa-fw fa-key me-2"></i>Add a Security Key</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="post.php" method="post" autocomplete="off" data-passkey-add data-options-url="/agent/ajax.php" data-csrf="<?= $_SESSION['csrf_token'] ?>">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <input type="hidden" name="add_your_passkey" value="1">
                <input type="hidden" name="second_step" value="1">
                <input type="hidden" name="passkey_client_data" value="">
                <input type="hidden" name="passkey_attestation" value="">
                <input type="hidden" name="passkey_transports" value="">
                <input type="hidden" name="passkey_prf" value="">
                <div class="modal-body">
                    <p class="small text-body-secondary">Plug in your key, and tap it when your browser asks. After that you can tap it at sign in instead of entering a code - your authenticator app keeps working, for when the key isn't to hand.</p>
                    <div data-passkey-message></div>
                    <div class="mb-3">
                        <label class="form-label">Name</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                            <input type="text" class="form-control" name="passkey_name" maxlength="<?= PASSKEY_NAME_MAX ?>" placeholder="Security key">
                        </div>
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
                    <button type="submit" class="btn btn-primary fw-bold"><i class="fas fa-key me-2"></i>Add Security Key</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>
