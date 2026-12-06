<?php

/*
 * Admin > Settings > Security (admin/settings_security.php):
 * edit_security_settings saves the sign-in page's message and login key - a
 * key set is required, none is no key - how long a browser is remembered,
 * whether the API takes a key in the address, shared links, and how long the
 * links in emails work once a ticket, invoice or quote is done. A key that
 * couldn't be typed into an address, or a time out of range, is refused.
 * Nothing is saved then.
 * A choice not offered settles to the usual one.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_security_settings'])) {

    validateCSRFToken();

    $before = settingsCurrent(array_merge(['config_login_message', 'config_login_key_secret', 'config_login_remember_me_expire',
        'config_api_key_in_address', 'config_share_max_hours', 'config_share_require_protection'],
        // How long a done ticket's, invoice's or quote's link works (functions/guest_link.php)
        guestLinkReady() ? ['config_guest_link_days'] : []));

    // What was sent, and what is saved for anything that wasn't - a switch not sent is off
    $in = $_POST + array_map(function ($value) { return (string) $value; }, $before);

    $after = [
        'config_login_message' => rtrim(str_replace("\r\n", "\n", (string) $in['config_login_message'])),
        'config_login_key_secret' => trim((string) $in['config_login_key_secret']),
        'config_login_remember_me_expire' => intval($in['config_login_remember_me_expire']),
        'config_api_key_in_address' => empty($_POST['config_api_key_in_address']) ? 0 : 1,
        'config_share_max_hours' => intval($in['config_share_max_hours']),
        'config_share_require_protection' => empty($_POST['config_share_require_protection']) ? 0 : 1,
    ];
    if (array_key_exists('config_guest_link_days', $before)) {
        $after['config_guest_link_days'] = intval($in['config_guest_link_days']);
    }

    $errors = [];
    if ($after['config_login_key_secret'] !== '' && !preg_match('/^\w{3,99}$/', $after['config_login_key_secret'])) {
        $errors['config_login_key_secret'] = '3 to 99 letters, numbers and underscores - it goes in the address.';
    }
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
    // Until the 4.4.8 update, a switch required the login key - kept in step with whether there is one
    settingsFoldedSync(['config_login_key_required' => $after['config_login_key_secret'] !== '']);

    redirect();

}
