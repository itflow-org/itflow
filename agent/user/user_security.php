<?php

/*
 * Your account > Security - your password, multi-factor authentication with
 * your security keys, your passkeys, the browsers connected with the ITFlow
 * add-on, and the ones that skip your MFA code. Changing the password, turning
 * MFA off, adding a passkey or a security key and connecting a browser take your
 * current password; you are emailed each time.
 */

require_once "includes/inc_all_user.php";

$me = userRow($session_user_id);
$has_mfa = trim((string) $me['user_token']) !== '';
$forced = intval($me['user_config_force_mfa']) === 1;
$browsers = userRememberedBrowsers($session_user_id);
$remember_days = max(1, intval($config_login_remember_me_expire));
// Passkeys, once the database has them (functions/passkey.php)
$passkeys_ready = passkeysReady();
$passkeys_on = $passkeys_ready && passkeysOn();
$passkeys = [];
// Security keys, tapped after the password in place of the code - with MFA on
$security_keys = [];
$security_keys_on = $has_mfa && securityKeysOn();
foreach ($passkeys_ready ? passkeyList($session_user_id) : [] as $passkey) {
    if (passkeyWord($passkey) === 'passkey') {
        $passkeys[] = $passkey;
    } else {
        $security_keys[] = $passkey;
    }
}

// Browsers with the ITFlow add-on (functions/browser_addon.php) - and the code for one just connected, shown the once
$addons_on = browserAddonReady() && moduleOn('itdoc') && credentialCan(1);
$addons = browserAddonList($session_user_id);
$addon_install = $addons_on ? browserAddonInstall($_SERVER['HTTP_USER_AGENT'] ?? '') : null;
$addon_code = (string) ($_SESSION['browser_addon_code'] ?? '');
unset($_SESSION['browser_addon_code']);

/** A passkey or security key in its card, with Rename and Remove. */
function securityPasskeyRow(array $passkey) {
    $word = passkeyWord($passkey);
    $passkey_id = intval($passkey['passkey_id']); ?>
    <li class="list-group-item d-flex align-items-center gap-3">
        <i class="fas fa-fw <?= $word === 'passkey' ? 'fa-fingerprint' : 'fa-key' ?> fa-lg text-body-secondary"></i>
        <div class="flex-grow-1 min-w-0">
            <div class="text-truncate"><?= escapeHtml($passkey['passkey_name']) ?></div>
            <div class="small text-body-secondary"><?= passkeyMetaHtml($passkey, $word === 'passkey') ?></div>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary ajax-modal" data-modal-url="modals/user_passkey_rename.php?id=<?= $passkey_id ?>">Rename</button>
        <a class="btn btn-sm btn-outline-danger confirm-link" data-confirm-title="Remove this <?= $word ?>?" href="post.php?delete_your_passkey=<?= $passkey_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="It no longer signs you in">Remove</a>
    </li>
    <?php
}

?>

<div class="row g-3">

    <!-- Password -->
    <div class="col-xl-6">
        <div class="card h-100 mb-0">
            <div class="card-header bg-dark">
                <h3 class="card-title"><i class="fas fa-fw fa-key me-2"></i>Password</h3>
            </div>
            <form action="post.php" method="post" autocomplete="off" id="passwordForm" data-autofill>
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label">Current password <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-lock"></i></span>
                            <input type="password" class="form-control" data-toggle="password" name="current_password" autocomplete="current-password" required>
                            <span class="input-group-text"><i class="fas fa-fw fa-eye"></i></span>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">New password <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-key"></i></span>
                            <input type="password" class="form-control" data-toggle="password" name="new_password" placeholder="At least <?= USER_PASSWORD_MIN ?> characters" minlength="<?= USER_PASSWORD_MIN ?>" autocomplete="new-password" required data-password-new>
                            <span class="input-group-text"><i class="fas fa-fw fa-eye"></i></span>
                        </div>
                    </div>
                    <div>
                        <label class="form-label">New password, again <strong class="text-danger">*</strong></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fas fa-fw fa-check-double"></i></span>
                            <input type="password" class="form-control" name="confirm_password" minlength="<?= USER_PASSWORD_MIN ?>" autocomplete="new-password" required data-password-confirm>
                        </div>
                        <div class="form-text" data-password-match>You're signed out once it's changed, to sign in with the new one.</div>
                    </div>
                </div>
                <div class="card-footer">
                    <button type="submit" name="edit_your_user_password" class="btn btn-primary"><i class="fas fa-check me-2"></i>Change Password</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MFA -->
    <div class="col-xl-6">
        <div class="card h-100 mb-0">
            <div class="card-header bg-dark">
                <h3 class="card-title"><i class="fas fa-fw fa-mobile-alt me-2"></i>Multi-factor authentication</h3>
            </div>
            <div class="card-body">
                <div class="d-flex align-items-start gap-3">
                    <span class="itflow-mfa-state <?= $has_mfa ? 'is-on' : 'is-off' ?>"><i class="fas <?= $has_mfa ? 'fa-lock' : 'fa-unlock' ?>"></i></span>
                    <div class="min-w-0">
                        <div class="fw-semibold"><?= $has_mfa ? 'On' : 'Off' ?><?= $forced ? ' <span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis fw-normal ms-1">Required by your administrator</span>' : '' ?></div>
                        <div class="small text-body-secondary">
                            <?php if ($has_mfa) { ?>
                                Signing in takes your password and a code from your authenticator app<?= $security_keys ? ', or a tap on your security key' : '' ?>.
                            <?php } else { ?>
                                Signing in takes only your password. With MFA it also takes a code from an app on your phone - so a stolen password alone doesn't get anyone in.
                            <?php } ?>
                        </div>
                    </div>
                </div>

                <?php if ($has_mfa && !$forced) { ?>
                    <div class="collapse mt-3" id="disableMfa">
                        <form action="post.php" method="post" autocomplete="off" class="border rounded p-3">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <label class="form-label">Your password <strong class="text-danger">*</strong></label>
                            <div class="input-group mb-2">
                                <span class="input-group-text"><i class="fas fa-fw fa-lock"></i></span>
                                <input type="password" class="form-control" data-toggle="password" name="current_password" placeholder="To turn MFA off" autocomplete="current-password" required>
                                <span class="input-group-text"><i class="fas fa-fw fa-eye"></i></span>
                            </div>
                            <?php if ($security_keys) { ?>
                                <div class="form-text mb-2">Your security keys are removed with it.</div>
                            <?php } ?>
                            <button type="submit" name="disable_your_mfa" class="btn btn-danger btn-sm"><i class="fas fa-unlock me-2"></i>Turn MFA Off</button>
                        </form>
                    </div>
                <?php } ?>
            </div>
            <?php if ($security_keys_on) { ?>
                <!-- Security keys - for the second step only -->
                <ul class="list-group list-group-flush border-top">
                    <?php array_map('securityPasskeyRow', $security_keys); ?>
                    <li class="list-group-item d-flex align-items-center gap-3">
                        <div class="flex-grow-1 small text-body-secondary"><?= $security_keys ? 'Add a second key as a spare.' : 'Have a hardware security key, such as a YubiKey? Tap it in place of the code.' ?></div>
                        <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" data-bs-toggle="modal" data-bs-target="#addSecurityKeyModal"><i class="fas fa-plus me-2"></i>Add a Security Key</button>
                    </li>
                </ul>
            <?php } ?>
            <div class="card-footer">
                <?php if (!$has_mfa) { ?>
                    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#enableMFAModal"><i class="fas fa-lock me-2"></i>Turn On MFA</button>
                <?php } elseif (!$forced) { ?>
                    <button type="button" class="btn btn-outline-danger" data-bs-toggle="collapse" data-bs-target="#disableMfa" aria-expanded="false"><i class="fas fa-unlock me-2"></i>Turn Off</button>
                    <span class="small text-body-secondary ms-2">New phone? Turn it off, then on again with the new one.</span>
                <?php } else { ?>
                    <span class="small text-body-secondary">New phone? Ask an administrator to reset your MFA - you set it up again at your next sign in.</span>
                <?php } ?>
            </div>
        </div>
    </div>

    <?php if ($passkeys_ready && ($passkeys_on || $passkeys)) { ?>
        <!-- Passkeys -->
        <div class="col-12">
            <div class="card mb-0">
                <div class="card-header bg-dark py-2">
                    <h3 class="card-title my-2"><i class="fas fa-fw fa-fingerprint me-2"></i>Passkeys</h3>
                    <?php if ($passkeys_on) { ?>
                        <div class="card-tools">
                            <button type="button" class="btn btn-outline-light" data-bs-toggle="modal" data-bs-target="#addPasskeyModal"><i class="fas fa-plus me-2"></i>Add a Passkey</button>
                        </div>
                    <?php } ?>
                </div>
                <?php if ($passkeys) { ?>
                    <ul class="list-group list-group-flush">
                        <?php array_map('securityPasskeyRow', $passkeys); ?>
                    </ul>
                    <?php if (!$passkeys_on) { ?>
                        <div class="card-footer small text-body-secondary">Your administrator has turned passkeys off, so these don't sign you in for now.</div>
                    <?php } ?>
                <?php } else { ?>
                    <div class="card-body small text-body-secondary">
                        None yet. A passkey signs you in with your fingerprint, face or PIN instead of your password - kept on this device, your phone, a security key or your password manager. It counts as multi-factor authentication, and where it can, it opens your credentials too.
                    </div>
                <?php } ?>
            </div>
        </div>
    <?php } ?>

    <?php if ($addons_on || $addons) { ?>
        <!-- Browsers with the ITFlow add-on -->
        <div class="col-12" id="browserAddon">
            <div class="card mb-0">
                <div class="card-header bg-dark py-2">
                    <h3 class="card-title my-2"><i class="fas fa-fw fa-puzzle-piece me-2"></i>Browser add-on</h3>
                    <?php if ($addons_on) { ?>
                        <div class="card-tools">
                            <?php if ($addon_install) { ?>
                                <a class="btn btn-outline-light me-1" href="<?= escapeHtml($addon_install['url']) ?>"<?= $addon_install['store'] ? ' target="_blank" rel="noopener"' : '' ?> title="Install the ITFlow add-on in this browser"><i class="fas fa-fw fa-download"></i><span class="d-none d-md-inline ms-2">Get It for <?= escapeHtml($addon_install['browser']) ?></span></a>
                            <?php } ?>
                            <button type="button" class="btn btn-outline-light" data-bs-toggle="modal" data-bs-target="#connectBrowserModal"><i class="fas fa-plus me-2"></i>Connect a Browser</button>
                        </div>
                    <?php } ?>
                </div>
                <?php if ($addon_code !== '') { ?>
                    <!-- The add-on reads the code from data-itflow-addon-code in the tab it opened -->
                    <div class="card-body border-bottom">
                        <label class="form-label" for="browserAddonCode">Your code</label>
                        <div class="input-group" style="max-width: 36rem;">
                            <span class="input-group-text"><i class="fas fa-fw fa-link"></i></span>
                            <input type="text" class="form-control font-monospace" id="browserAddonCode" value="<?= escapeHtml($addon_code) ?>" data-itflow-addon-code="<?= escapeHtml($addon_code) ?>" readonly>
                            <button type="button" class="btn btn-outline-secondary clipboardjs" title="Copy code" data-clipboard-text="<?= escapeHtml($addon_code) ?>"><i class="far fa-copy"></i></button>
                        </div>
                        <div class="form-text">The add-on takes it by itself when it opened this page. If it doesn't, paste it there - it works once, for <?= BROWSER_ADDON_CODE_MINUTES ?> minutes.</div>
                    </div>
                <?php } ?>
                <?php if (isset($_GET['update_addon']) && $addon_install && !$addon_install['store']) { ?>
                    <!-- Opened by the add-on, when ITFlow has a newer one. Firefox takes it from a link that is clicked, and from nowhere else -->
                    <div class="card-body border-bottom d-flex flex-wrap flex-md-nowrap align-items-center gap-3">
                        <div class="flex-grow-1 min-w-0">
                            <strong>Version <?= escapeHtml(browserAddonFirefoxVersion()) ?> is ready</strong>
                            <div class="small text-body-secondary">Firefox asks you to allow this site, then to add it. This browser stays connected, with the same PIN.</div>
                        </div>
                        <a class="btn btn-primary fw-bold" href="<?= escapeHtml($addon_install['url']) ?>" autofocus><i class="fas fa-download me-2"></i>Update</a>
                    </div>
                <?php } ?>
                <?php if ($addons) { ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($addons as $addon) { ?>
                            <li class="list-group-item d-flex align-items-center gap-3">
                                <i class="fas fa-fw fa-puzzle-piece fa-lg text-body-secondary"></i>
                                <div class="flex-grow-1 min-w-0">
                                    <div class="text-truncate"><?= escapeHtml($addon['addon_name']) ?></div>
                                    <div class="small text-body-secondary">
                                        Connected <?= escapeHtml(date('M j, Y', strtotime($addon['addon_created_at']))) ?>
                                        <?php if ($addon['addon_used_at']) { ?>
                                            · used <span title="<?= formatDateTime($addon['addon_used_at']) ?>"><?= escapeHtml(timeAgo($addon['addon_used_at'])) ?></span> from <span class="font-monospace"><?= escapeHtml($addon['addon_used_ip']) ?></span>
                                        <?php } ?>
                                    </div>
                                </div>
                                <a class="btn btn-sm btn-outline-danger confirm-link" data-confirm-title="Disconnect this browser?" href="post.php?disconnect_your_browser_addon=<?= intval($addon['addon_id']) ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" title="Its add-on can no longer open your credentials">Disconnect</a>
                            </li>
                        <?php } ?>
                    </ul>
                <?php } elseif ($addon_code === '') { ?>
                    <div class="card-body small text-body-secondary">
                        None yet. With the ITFlow add-on in your browser, your credentials are filled in on the sites they are for, and new logins are saved to the client they belong to. <?= $addon_install ? 'Get it for ' . escapeHtml($addon_install['browser']) . ' above, then' : 'Install it, then' ?> follow its page - it brings you back here to connect.
                    </div>
                <?php } ?>
            </div>
        </div>
    <?php } ?>

    <!-- Remembered browsers -->
    <div class="col-12">
        <div class="card mb-0">
            <div class="card-header bg-dark">
                <h3 class="card-title"><i class="fas fa-fw fa-laptop me-2"></i>Remembered browsers</h3>
                <?php if (count($browsers) > 1) { ?>
                    <div class="card-tools">
                        <form action="post.php" method="post">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <button type="submit" name="revoke_your_2fa_remember_tokens" class="btn btn-sm btn-outline-light"><i class="fas fa-times me-2"></i>Forget All</button>
                        </form>
                    </div>
                <?php } ?>
            </div>
            <?php if ($browsers) { ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($browsers as $browser) {
                        $login = $browser['login'];
                        ?>
                        <li class="list-group-item d-flex align-items-center gap-3">
                            <i class="fas fa-fw fa-laptop fa-lg text-body-secondary"></i>
                            <div class="flex-grow-1 min-w-0">
                                <div>
                                    <?= $login ? userDeviceHtml($login['log_user_agent']) : '<span class="text-body-secondary">A browser</span>' ?>
                                    <?php if ($browser['is_current']) { ?><span class="badge rounded-pill bg-primary-subtle text-primary-emphasis fw-normal ms-1">This browser</span><?php } ?>
                                </div>
                                <div class="small text-body-secondary">
                                    Remembered <span title="<?= formatDateTime($browser['remember_token_created_at']) ?>"><?= escapeHtml(timeAgo($browser['remember_token_created_at'])) ?></span>
                                    <?php if ($login) { ?> from <span class="font-monospace"><?= escapeHtml($login['log_ip']) ?></span><?php } ?>
                                    · skips the code until <?= escapeHtml(date('M j', strtotime($browser['remember_token_expires_at']))) ?>
                                </div>
                            </div>
                            <form action="post.php" method="post">
                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                <button type="submit" name="revoke_your_remember_token" value="<?= intval($browser['remember_token_id']) ?>" class="btn btn-sm btn-outline-secondary" title="It asks for your code at the next sign in">Forget</button>
                            </form>
                        </li>
                    <?php } ?>
                </ul>
            <?php } else { ?>
                <div class="card-body small text-body-secondary">
                    <?php if ($has_mfa) { ?>
                        None. Tick <strong>Remember me</strong> when you enter your code at sign in, and that browser skips the code for <?= $remember_days ?> days.
                    <?php } else { ?>
                        None - browsers are remembered once MFA is on, so you're not asked for a code every time.
                    <?php } ?>
                </div>
            <?php } ?>
        </div>
    </div>

</div>

<?php if (!$has_mfa) {
    require_once "modals/user_mfa_modal.php";
} ?>

<?php if ($passkeys_on) {
    require_once "modals/user_passkey_modal.php";
    if ($security_keys_on) {
        require_once "modals/user_security_key_modal.php";
    } ?>
    <script src="<?= staticFileUrl('/js/passkey.js') ?>"></script>
<?php } ?>

<?php if ($addons_on) {
    require_once "modals/user_browser_addon_modal.php";
    // Opened by the add-on, to connect this browser
    if (isset($_GET['connect_addon']) && $addon_code === '') { ?>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('connectBrowserModal')).show();
            });
        </script>
    <?php }
} ?>

<script>
(function () {
    // The new password, typed twice - said as soon as they match, or don't
    var form = document.getElementById('passwordForm');
    var next = form.querySelector('[data-password-new]');
    var again = form.querySelector('[data-password-confirm]');
    var hint = form.querySelector('[data-password-match]');
    var hintText = hint.textContent;
    function check() {
        var differs = again.value !== '' && again.value !== next.value;
        again.setCustomValidity(differs ? 'The two new passwords are not the same' : '');
        again.classList.toggle('is-invalid', differs);
        again.classList.toggle('is-valid', again.value !== '' && !differs && next.value.length >= <?= USER_PASSWORD_MIN ?>);
        hint.textContent = differs ? 'Not the same as the new password above.' : hintText;
        hint.classList.toggle('text-danger', differs);
    }
    next.addEventListener('input', check);
    again.addEventListener('input', check);
})();
</script>

<?php
// A code that didn't match - open the set up again, with the same secret
if (!empty($_SESSION['show_mfa_modal']) && !$has_mfa) { ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            bootstrap.Modal.getOrCreateInstance(document.getElementById('enableMFAModal')).show();
        });
    </script>
<?php }
unset($_SESSION['show_mfa_modal']);

require_once "../../includes/footer.php";
