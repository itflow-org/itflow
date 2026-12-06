<?php

/*
 * Admin > Settings > Security (admin/settings_security.php):
 * edit_security_settings saves the sign-in page's message, how long a browser
 * is remembered, whether client contacts must use two-step sign-in - those
 * without it set up are taken to Your account to do it
 * (client/includes/check_login.php) - shared links, and how long the links in
 * emails work once a ticket, invoice or quote is done. A time out of range is
 * refused, and nothing is saved then.
 * A choice not offered settles to the usual one.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_security_settings'])) {

    validateCSRFToken();

    $before = settingsCurrent(array_merge(['config_login_message', 'config_login_remember_me_expire',
        'config_share_max_hours', 'config_share_require_protection'],
        // Client contacts' two-step sign-in - on the page while the portal is in use
        moduleOn('portal') ? ['config_client_portal_require_mfa'] : [],
        // How long a done ticket's, invoice's or quote's link works (functions/guest_link.php)
        guestLinkReady() ? ['config_guest_link_days'] : []));

    // What was sent, and what is saved for anything that wasn't - a switch not sent is off
    $in = $_POST + array_map(function ($value) { return (string) $value; }, $before);

    $after = [
        'config_login_message' => rtrim(str_replace("\r\n", "\n", (string) $in['config_login_message'])),
        'config_login_remember_me_expire' => intval($in['config_login_remember_me_expire']),
        'config_share_max_hours' => intval($in['config_share_max_hours']),
        'config_share_require_protection' => empty($_POST['config_share_require_protection']) ? 0 : 1,
    ];
    if (array_key_exists('config_client_portal_require_mfa', $before)) {
        $after['config_client_portal_require_mfa'] = empty($_POST['config_client_portal_require_mfa']) ? 0 : 1;
    }
    if (array_key_exists('config_guest_link_days', $before)) {
        $after['config_guest_link_days'] = intval($in['config_guest_link_days']);
    }

    $errors = [];
    $days = $after['config_login_remember_me_expire'];
    if ($days !== intval($before['config_login_remember_me_expire']) && ($days < 1 || $days > 365)) {
        $errors['config_login_remember_me_expire'] = 'From 1 day to 365.';
    }
    // Choices from a list settle to one of them, as they always have
    if (!isset(shareMaxOptions()[$after['config_share_max_hours']])) {
        $after['config_share_max_hours'] = 720;
    }
    if (isset($after['config_guest_link_days']) && !isset(GUEST_LINK_DAYS_CHOICES[$after['config_guest_link_days']])) {
        $after['config_guest_link_days'] = GUEST_LINK_DAYS_DEFAULT;
    }
    if ($errors) {
        settingsRefuse('security', $errors);
    }

    settingsSave('security', $before, $after);

    redirect();

}
