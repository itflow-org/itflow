<?php

/*
 * Admin > Settings > Security - the sign-in page's message, how long two-step
 * sign-in remembers a device, whether client contacts must use it, shared
 * links and the links in emails (one Links section since 26.12.7). Saved by edit_security_settings
 * (admin/post/settings_security.php). Two-step sign-in for the portal was on
 * a Client Portal page of its own until 26.12.
 */

require_once "includes/inc_all_admin.php";
// Passkeys, once the database has them (functions/passkey.php)
$passkeys_ready = passkeysReady();
$passkey_address = passkeyRp()['address'];

echo settingsPageStart('security');

?>

<form action="post.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?= settingsSectionStart('sign-in', 'The sign-in page', 'Agents and client contacts sign in on the same page.') ?>
                <?= settingsTextarea('config_login_message', $config_login_message, ['rows' => 3, 'maxlength' => 65000, 'placeholder' => 'Authorized users only',
                    'help' => 'Shown above the sign-in form - plain text, each new line kept.']) ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('two-step', 'Two-step sign-in', 'An agent giving their code can have the browser remembered, and isn\'t asked for one in it again until this runs out.'
                . ($passkeys_ready ? ' A passkey signs an agent or a client contact in with their fingerprint, face or PIN instead of their password, and counts as two-step sign-in. Each adds their own from their account, with their password. An agent can add a hardware security key too, to tap after their password in place of their code. Both are made for ' . escapeHtml($passkey_address) . ' - moving ITFlow to another address means adding them again.' : '')) ?>
                <?= settingsInput('config_login_remember_me_expire', intval($config_login_remember_me_expire), ['icon' => 'fa-clock', 'type' => 'number', 'min' => 1, 'max' => 365, 'required' => true,
                    'suffix' => 'days', 'help' => 'Each agent can see and forget their remembered browsers in their own Security settings.']) ?>
                <?php if (moduleOn('portal')) { ?>
                    <?= settingsSwitch('config_client_portal_require_mfa', $config_client_portal_require_mfa, ['label' => 'Client contacts must use it',
                        'help' => 'Contacts who sign in to the client portal with a password are asked for a code from an authenticator app too, and anyone without it set up is taken to set it up before anything else. A sign-in through an identity provider is left to it, but a mail password (IMAP) is asked for a code too.']) ?>
                <?php } ?>
                <div class="itflow-settings-note mt-2" data-failed-sign-ins><i class="fas fa-fw fa-bell me-1 text-body-secondary"></i>After <?= SIGN_IN_ALERT_FAILURES ?> failed sign-ins in <?= SIGN_IN_WINDOW_MINUTES ?> minutes, from one address or against one account, each admin gets a notification and an email. An address is turned away after <?= SIGN_IN_LOCKOUT ?>.</div>
            <?= settingsSectionEnd() ?>

            <?php // Shared links and Links in emails - one section since 26.12.7
            $guest_links = guestLinkReady(); ?>
            <?= settingsSectionStart('shares', 'Links', 'How long a link outside ITFlow keeps working. When an agent shares a credential, note, document or file with someone outside ITFlow, they pick how long its link lasts, up to the longest below.'
                . ($guest_links ? ' The link in an email about a ticket, an invoice or a quote opens it without signing in - for anyone the email reaches, forwarded or kept for years. Once it is done, the link can stop working.' : '')) ?>
                <?= settingsSelect('config_share_max_hours', intval($config_share_max_hours), shareMaxOptions(), ['icon' => 'fa-hourglass-half',
                    'help' => 'The longest an agent can pick - a link stops working then, or sooner.']) ?>
                <?= settingsSwitch('config_share_require_protection', $config_share_require_protection, ['help' => 'A shared password or secure note opens only with a passphrase the agent gives, or a code emailed to the person it is for.']) ?>
                <?php if ($guest_links) { ?>
                    <?= settingsSelect('config_guest_link_days', guestLinkDays(), GUEST_LINK_DAYS_CHOICES, ['icon' => 'fa-link', 'label' => 'Links in emails stop working',
                        'help' => 'This long after a ticket is closed, an invoice paid in full, or a quote accepted, declined, invoiced or run out. Open tickets, unpaid invoices and quotes still waiting always work, a ticket reopened works again, and emailing an invoice or quote again counts from then. The client portal always shows them.']) ?>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSaveBar('edit_security_settings') ?>
        </div>
    </div>
</form>

<?php
require_once "../includes/footer.php";
