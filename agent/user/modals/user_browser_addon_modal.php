<?php

/*
 * Connect this browser with the ITFlow add-on - from Your account > Security, which the add-on opens at this window.
 * Posts connect_your_browser_addon (agent/user/post/profile.php), which comes back with the code the add-on takes.
 */

?>

<div class="modal" id="connectBrowserModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-dark">
                <h5 class="modal-title"><i class="fas fa-fw fa-puzzle-piece me-2"></i>Connect a Browser</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form action="post.php" method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="modal-body">
                    <p class="small text-body-secondary">The ITFlow add-on in this browser will be able to fill in and copy the credentials you can see, and save new ones if your role allows it. You choose a PIN for it next.</p>
                    <div class="mb-3">
                        <label class="form-label">Name</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-tag"></i></span>
                            <input type="text" class="form-control" name="addon_name" maxlength="<?= BROWSER_ADDON_NAME_MAX ?>" value="<?= escapeHtml(browserAddonDefaultName($_SERVER['HTTP_USER_AGENT'] ?? '')) ?>">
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
                    <button type="submit" name="connect_your_browser_addon" class="btn btn-primary fw-bold"><i class="fas fa-link me-2"></i>Connect</button>
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>
