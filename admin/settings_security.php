<?php

/*
 * Admin > Settings > Security - the sign-in page (its message, and a login
 * key agents need in its address), how long two-step sign-in remembers a
 * device, whether the API takes a key in the address, and shared links. Saved by
 * edit_security_settings (admin/post/settings_security.php).
 */

require_once "includes/inc_all_admin.php";

// Read here rather than with every page's settings, so a page still opens before the update that adds it
$config_api_key_in_address = apiKeyInAddressAccepted() ? 1 : 0;
// Passkeys, once the database has them (functions/passkey.php)
$passkeys_ready = passkeysReady();
$passkey_address = passkeyRp()['address'];

$login_url = rtrim('https://' . preg_replace('#^https?://#', '', (string) $config_base_url), '/') . '/login.php?key=';
$login_key_shown = (string) settingsValue('config_login_key_secret', $config_login_key_secret);

echo settingsPageStart('security');

?>

<form action="post.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?= settingsSectionStart('sign-in', 'The sign-in page', 'Agents and client contacts sign in on the same page. A login key keeps the agents\' way in out of sight - without the key in its address, the page is for client contacts only.') ?>
                <?= settingsTextarea('config_login_message', $config_login_message, ['rows' => 3, 'maxlength' => 65000, 'placeholder' => 'Authorized users only',
                    'help' => 'Shown above the sign-in form - plain text, each new line kept.']) ?>
                <?= settingsInput('config_login_key_secret', $config_login_key_secret, ['icon' => 'fa-key', 'maxlength' => 99, 'pattern' => '\w{3,99}',
                    'title' => '3 to 99 letters, numbers and underscores', 'placeholder' => 'None', 'autocomplete' => 'off', 'label' => 'Login key',
                    'help' => '3 to 99 letters, numbers and underscores - easy for your agents to remember. Set, agents sign in only from the address with the key in it. Empty, there is no key.']) ?>
                <div class="itflow-settings-note mt-2 text-break" data-login-url<?= $login_key_shown === '' ? ' hidden' : '' ?>>Agents sign in at <span class="font-monospace"><?= escapeHtml($login_url) ?><span data-login-url-key><?= escapeHtml($login_key_shown) ?></span></span></div>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('two-step', 'Two-step sign-in', 'An agent giving their code can have the browser remembered, and isn\'t asked for one in it again until this runs out.'
                . ($passkeys_ready ? ' A passkey signs an agent or a client contact in with their fingerprint, face or PIN instead of their password, and counts as two-step sign-in. Each adds their own from their account, with their password. Passkeys are made for ' . escapeHtml($passkey_address) . ' - moving ITFlow to another address means adding them again.' : '')) ?>
                <?= settingsInput('config_login_remember_me_expire', intval($config_login_remember_me_expire), ['icon' => 'fa-clock', 'type' => 'number', 'min' => 1, 'max' => 365, 'required' => true,
                    'suffix' => 'days', 'help' => 'Each agent can see and forget their remembered browsers in their own Security settings.']) ?>
                <div class="itflow-settings-note mt-2" data-failed-sign-ins><i class="fas fa-fw fa-bell me-1 text-body-secondary"></i>After <?= SIGN_IN_ALERT_FAILURES ?> failed sign-ins in <?= SIGN_IN_WINDOW_MINUTES ?> minutes, from one address or against one account, each admin gets a notification and an email. An address is turned away after <?= SIGN_IN_LOCKOUT ?>.</div>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('api', 'API keys', 'Older scripts send their key in the address - and your web server\'s access log keeps every address it\'s sent, key and all. A key in the X-API-Key header isn\'t logged.') ?>
                <?= settingsSwitch('config_api_key_in_address', $config_api_key_in_address, ['help' => 'Off, a key in the address is turned away. <a href="api_keys.php">API Keys</a> flags each key that still comes that way - move them to the header first.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('shares', 'Shared links', 'When an agent shares a login, note, document or file with someone outside ITFlow.') ?>
                <?= settingsSelect('config_share_max_hours', intval($config_share_max_hours), shareMaxOptions(), ['icon' => 'fa-hourglass-half',
                    'help' => 'The longest an agent can pick - a link stops working then, or sooner.']) ?>
                <?= settingsSwitch('config_share_require_protection', $config_share_require_protection, ['help' => 'A shared password or secure note opens only with a passphrase the agent gives, or a code emailed to the person it is for.']) ?>
            <?= settingsSectionEnd() ?>

            <?php if (guestLinkReady()) { ?>
                <?= settingsSectionStart('guest-links', 'Links in emails', 'The link in an email about a ticket, an invoice or a quote opens it without signing in - for anyone the email reaches, forwarded or kept for years. Once it is done, the link can stop working.') ?>
                    <?= settingsSelect('config_guest_link_days', guestLinkDays(), GUEST_LINK_DAYS_CHOICES, ['icon' => 'fa-link',
                        'help' => 'This long after a ticket is closed, an invoice paid in full, or a quote accepted, declined, invoiced or run out. Open tickets, unpaid invoices and quotes still waiting always work, a ticket reopened works again, and emailing an invoice or quote again counts from then. The client portal always shows them.']) ?>
                <?= settingsSectionEnd() ?>
            <?php } ?>

            <?= settingsSaveBar('edit_security_settings') ?>
        </div>
    </div>
</form>

<script>
(function () {
    // The address agents sign in at, as the key is typed
    var input = document.querySelector('[name="config_login_key_secret"]');
    var out = document.querySelector('[data-login-url-key]');
    if (!input || !out) {
        return;
    }
    function draw() {
        out.textContent = input.value;
        out.closest('[data-login-url]').hidden = input.value.trim() === '';
    }
    input.addEventListener('input', draw);
    input.form.addEventListener('settings:reset', draw);
})();
</script>

<?php
require_once "../includes/footer.php";
