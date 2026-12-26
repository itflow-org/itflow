<?php

/*
 * ITFlow - GET/POST request handler for an agent's own account
 *
 * Their details, picture and signature; their password and MFA; their
 * preferences. Changing what signs them in - the email, the password - and
 * turning MFA off take their current password, so a session left open is not
 * enough to take the account over; the old address gets a notice when the email
 * changes, and they are emailed when the password changes or MFA goes off.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

/** Is this the signed in agent's current password? */
function userCurrentPasswordOk($password) {
    global $mysqli, $session_user_id;
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_password FROM users WHERE user_id = " . intval($session_user_id)));
    return $row && password_verify((string) $password, $row['user_password']);
}

if (isset($_POST['edit_your_user_details'])) {

    validateCSRFToken();

    $me = userRow($session_user_id);

    $error = '';
    $identity = userCheckIdentity($_POST, $session_user_id, $error);
    if (!$identity) {
        flashAlert($error, 'error');
        redirect();
    }
    [$name, $email] = $identity;

    $email_changed = strcasecmp($email, $me['user_email']) !== 0;
    if ($email_changed && !userCurrentPasswordOk($_POST['current_password'] ?? '')) {
        flashAlert('Your email signs you in - enter your current password to change it', 'error');
        redirect();
    }

    // An admin's own contact on your own company's record, as on Edit User - refused before anything else is saved (functions/user_contact.php)
    $contact_error = '';
    $contact_change = $session_is_admin ? userContactSave($session_user_id, $_POST, $contact_error) : '';
    if ($contact_error !== '') {
        flashAlert($contact_error, 'error');
        redirect();
    }

    // The signature goes on emailed replies - kept to HTML that is safe to send
    $signature = mysqli_real_escape_string($mysqli, documentHtmlPurify((string) ($_POST['signature'] ?? '')));

    mysqli_query($mysqli, "UPDATE users SET user_name = '" . escapeSql($name) . "', user_email = '" . escapeSql($email) . "' WHERE user_id = $session_user_id");
    mysqli_query($mysqli, "INSERT INTO user_settings SET user_id = $session_user_id, user_config_signature = '$signature' ON DUPLICATE KEY UPDATE user_config_signature = '$signature'");

    $changes = [];
    if ($email_changed) {
        userNotifyChange($name, $me['user_email'], 'its email address is now ' . $email);
        $changes[] = 'email changed';
    }
    if ($contact_change !== '') {
        $changes[] = $contact_change;
    }
    $avatar_error = '';
    if (!empty($_POST['remove_avatar'])) {
        userRemoveAvatar($session_user_id);
        $changes[] = 'picture removed';
    } elseif (!empty($_FILES['avatar']['tmp_name']) && userSaveAvatar($session_user_id, $_FILES['avatar'], $avatar_error)) {
        $changes[] = 'picture updated';
    }

    logAudit("User Account", "Edit", "$session_name edited their account" . ($changes ? ' - ' . escapeSql(implode(', ', $changes)) : ''));

    flashAlert("Your details are saved" . ($avatar_error ? " - $avatar_error" : ''), $avatar_error ? 'warning' : 'success');

    redirect();

}

if (isset($_GET['clear_your_user_avatar'])) {

    validateCSRFToken();

    userRemoveAvatar($session_user_id);

    logAudit("User Account", "Edit", "$session_name cleared their avatar");

    flashAlert("Picture removed");

    redirect();

}

if (isset($_POST['edit_your_user_password'])) {

    validateCSRFToken();

    $new_password = (string) ($_POST['new_password'] ?? '');

    if (!userCurrentPasswordOk($_POST['current_password'] ?? '')) {
        flashAlert('That is not your current password - nothing was changed', 'error');
        redirect('user_security.php');
    }
    if ($problem = userPasswordProblem($new_password)) {
        flashAlert($problem, 'error');
        redirect('user_security.php');
    }
    if ($new_password !== (string) ($_POST['confirm_password'] ?? '')) {
        flashAlert('The new password and its confirmation are not the same', 'error');
        redirect('user_security.php');
    }

    $me = userRow($session_user_id);
    if (!userSetPassword($session_user_id, $new_password, (string) ($_POST['current_password'] ?? ''))) {
        flashAlert('Your password was not changed - your copy of the vault key does not open with your current password, so a new one would lose you your credentials. Ask an administrator to set it.', 'error');
        redirect('user_security.php');
    }
    userNotifyChange($me['user_name'], $me['user_email'], 'its password was changed');

    logAudit("User Account", "Edit", "$session_name changed their password");

    flashAlert("Your password was changed - sign in with the new one");

    redirect('post.php?logout');
}

if (isset($_POST['edit_your_user_preferences'])) {

    validateCSRFToken();

    $dark_mode = intval($_POST['dark_mode'] ?? 0) === 1 ? 1 : 0;

    // Rows on a list is set from the bottom of any list (post/misc.php), the day weeks start on by the company's language (calendarFirstDay())
    mysqli_query($mysqli, "INSERT INTO user_settings SET user_id = $session_user_id, user_config_theme_dark = $dark_mode
        ON DUPLICATE KEY UPDATE user_config_theme_dark = $dark_mode");
    if (compactRowsReady()) {
        $compact_rows = intval($_POST['compact_rows'] ?? 0) === 1 ? 1 : 0;
        mysqli_query($mysqli, "UPDATE user_settings SET user_config_compact_rows = $compact_rows WHERE user_id = $session_user_id");
    }
    calendarAgentColorSave($session_user_id, $_POST);
    timezoneSave($session_user_id, $_POST);
    if (calendarRemindersReady() && array_key_exists('booking_reminder', $_POST)) {
        $booking_reminder = calendarReminderFromInput($_POST['booking_reminder']);
        $reminder_email = intval($_POST['reminder_email'] ?? 0) === 1 ? 1 : 0;
        mysqli_query($mysqli, "UPDATE user_settings SET user_config_booking_reminder = " . ($booking_reminder === null ? 'NULL' : $booking_reminder) . ", user_config_reminder_email = $reminder_email WHERE user_id = $session_user_id");
    }

    // Where you open ITFlow, and your ticket timer - yours from the 4.5.0 update (functions/user.php). A page that
    // isn't one keeps the one you had, and says so
    $start_page_problem = '';
    if (settingsMovedReady()) {
        $sets = [];
        if (array_key_exists('start_page', $_POST)) {
            $start_page = trim((string) $_POST['start_page']);
            $start_page_problem = settingsStartPageProblem($start_page);
            if ($start_page_problem === '') {
                $sets[] = "user_config_start_page = '" . escapeSql($start_page) . "'";
            }
        }
        if (array_key_exists('timer_autostart', $_POST)) {
            $sets[] = 'user_config_timer_autostart = ' . (intval($_POST['timer_autostart']) === 1 ? 1 : 0);
        }
        if ($sets) {
            mysqli_query($mysqli, "UPDATE user_settings SET " . implode(', ', $sets) . " WHERE user_id = $session_user_id");
        }
    }

    // The emails about your tickets - yours from the 4.5.1 update (functions/user.php)
    if (userTicketPreferencesReady()) {
        $sets = [];
        foreach (['notify_assigned_email' => 'user_config_notify_assigned_email', 'notify_helper_replies' => 'user_config_notify_helper_replies'] as $field => $column) {
            if (array_key_exists($field, $_POST)) {
                $sets[] = "$column = " . (intval($_POST[$field]) === 1 ? 1 : 0);
            }
        }
        if ($sets) {
            mysqli_query($mysqli, "UPDATE user_settings SET " . implode(', ', $sets) . " WHERE user_id = $session_user_id");
        }
    }

    // The weekly summary - an admin's own from the 4.5.2 update (functions/weekly_summary.php)
    if (!empty($session_is_admin) && weeklySummaryPersonalReady() && array_key_exists('weekly_summary', $_POST)) {
        $weekly_summary = intval($_POST['weekly_summary']) === 1 ? 1 : 0;
        mysqli_query($mysqli, "INSERT INTO user_settings (user_id, user_config_weekly_summary) VALUES ($session_user_id, $weekly_summary)
            ON DUPLICATE KEY UPDATE user_config_weekly_summary = $weekly_summary");
    }

    // Reminders to fill in your timesheet (functions/timesheets.php)
    if (moduleOn('timesheets') && array_key_exists('timesheet_reminders', $_POST)) {
        $timesheet_reminders = intval($_POST['timesheet_reminders']) === 1 ? 1 : 0;
        mysqli_query($mysqli, "INSERT INTO user_settings (user_id, user_config_timesheet_reminders) VALUES ($session_user_id, $timesheet_reminders)
            ON DUPLICATE KEY UPDATE user_config_timesheet_reminders = $timesheet_reminders");
    }

    // Your desk phone - its calls pop up (functions/phone.php)
    if (phoneTablesReady() && array_key_exists('phone_line', $_POST)) {
        $phone_line = phoneLineValue($_POST['phone_line']);
        mysqli_query($mysqli, "UPDATE user_settings SET user_config_phone_line = " . ($phone_line === '' ? 'NULL' : "'" . escapeSql($phone_line) . "'") . " WHERE user_id = $session_user_id");
    }

    logAudit("User Account", "Edit", "$session_name updated their preferences");

    flashAlert($start_page_problem !== '' ? "Your preferences are saved, but not the start page: " . escapeHtml($start_page_problem) : "Your preferences are saved", $start_page_problem !== '' ? 'error' : 'success');

    redirect();

}

if (isset($_POST['send_weekly_summary_now'])) {

    // The weekly summary for the seven days to yesterday, to the admin asking - to see what it looks like
    validateCSRFToken();

    if (empty($session_is_admin)) {
        flashAlert('The weekly summary is for admins', 'error');
        redirect();
    }
    if (!weeklySummaryReady() || !filter_var($session_email ?? '', FILTER_VALIDATE_EMAIL)) {
        flashAlert('There is nowhere to send it - your account has no email address', 'error');
        redirect();
    }
    $sent = weeklySummarySend([['email' => $session_email, 'name' => $session_name]], date('Y-m-d'));
    flashAlert($sent ? 'The weekly summary is on its way to <strong>' . escapeHtml($session_email) . '</strong>' : 'It could not be queued - check Admin &gt; Mail Queue', $sent ? 'success' : 'error');
    redirect();

}

if (isset($_POST['enable_mfa'])) {

    validateCSRFToken();

    // Setting it up again over one that is on would skip the password that turning it off asks for
    if (trim((string) $session_token) !== '') {
        flashAlert("Multi-factor authentication is already on - turn it off first to set it up again", 'error');
        redirect("user_security.php");
    }

    require_once "../../libs/totp/totp.php";

    // Grab the code from the user
    $verify_code = preg_replace('/\s+/', '', (string) ($_POST['verify_code'] ?? ''));
    if (!preg_match('/^[0-9]{6}$/', $verify_code)) {
        $verify_code = '';
    }

    // Grab the secret from the session
    $token = $_SESSION['mfa_token'] ?? '';
    $from_enforcement = isset($_SERVER['HTTP_REFERER']) && basename(parse_url($_SERVER['HTTP_REFERER'], PHP_URL_PATH)) === 'mfa_enforcement.php';

    if ($token !== '' && $verify_code !== '' && TokenAuth6238::verify($token, $verify_code, 1)) {

        mysqli_query($mysqli, "UPDATE users SET user_token = '" . escapeSql($token) . "' WHERE user_id = $session_user_id");

        // Delete any existing MFA tokens - these browsers should be re-validated
        mysqli_query($mysqli, "DELETE FROM remember_tokens WHERE remember_token_user_id = $session_user_id");

        logAudit("User Account", "Edit", "$session_name enabled MFA on their account");

        // Setting MFA up needs only the password, so whoever holds it can do it - the email
        // is how the real owner finds out an authenticator was added (the portal sends one too)
        $me = userRow($session_user_id);
        userNotifyChange($me['user_name'], $me['user_email'], 'multi-factor authentication was turned on');

        flashAlert("Multi-factor authentication is on - you will be asked for a code when you sign in");

        // Clear the mfa_token from the session to avoid re-use.
        unset($_SESSION['mfa_token']);

        if ($from_enforcement) {
            redirect("../$config_start_page");
        }

    } else {

        flashAlert("That code did not match - check the time on your phone, and try the newest code", 'error');

        // Open the set up again, with the same secret
        $_SESSION['show_mfa_modal'] = true;

        if ($from_enforcement) {
            redirect();
        }
    }

    redirect("user_security.php");

}

if (isset($_POST['disable_your_mfa'])) {

    validateCSRFToken();

    if ($session_user_config_force_mfa) {
        flashAlert("Your administrator requires multi-factor authentication on your account - it cannot be turned off", 'error');
        redirect("user_security.php");
    }
    if (!userCurrentPasswordOk($_POST['current_password'] ?? '')) {
        flashAlert('That is not your current password - MFA is still on', 'error');
        redirect("user_security.php");
    }

    $me = userRow($session_user_id);
    userResetMfa($session_user_id);
    userNotifyChange($me['user_name'], $me['user_email'], 'multi-factor authentication was turned off');

    logAudit("User Account", "Edit", "$session_name disabled MFA on their account");

    flashAlert("Multi-factor authentication is off", 'error');

    redirect("user_security.php");

}

if (isset($_POST['revoke_your_2fa_remember_tokens'])) {

    validateCSRFToken();

    mysqli_query($mysqli, "DELETE FROM remember_tokens WHERE remember_token_user_id = $session_user_id");

    logAudit("User Account", "Edit", "$session_name revoked all their remember-me tokens");

    flashAlert("Every remembered browser is forgotten - each asks for your code at the next sign in");

    redirect("user_security.php");

}

if (isset($_POST['revoke_your_remember_token'])) {

    validateCSRFToken();

    $token_id = intval($_POST['revoke_your_remember_token']);
    mysqli_query($mysqli, "DELETE FROM remember_tokens WHERE remember_token_id = $token_id AND remember_token_user_id = $session_user_id");

    if (mysqli_affected_rows($mysqli)) {
        logAudit("User Account", "Edit", "$session_name revoked a remember-me token");
        flashAlert("That browser is forgotten - it asks for your code at the next sign in");
    }

    redirect("user_security.php");

}

/*
 * Passkeys (functions/passkey.php) - adding one takes their password, checked again here, and the
 * passkey the browser made (js/passkey.js). Their vault key - from this session, or their copy with
 * the password - is sealed with the passkey's PRF secret when it gave one, so it opens the vault too.
 * With second_step it is a security key, tapped after their password in place of the code from their app.
 */
if (isset($_POST['add_your_passkey'])) {

    validateCSRFToken();

    if (!passkeysOn()) {
        flashAlert('Passkeys are turned off - ask an administrator', 'error');
        redirect("user_security.php");
    }

    $second_step = !empty($_POST['second_step']);
    if ($second_step && (!securityKeysOn() || trim((string) $session_token) === '')) {
        flashAlert('Turn on multi-factor authentication first - a security key takes the place of its code', 'error');
        redirect("user_security.php");
    }

    $password = (string) ($_POST['current_password'] ?? '');
    [$password_ok, $password_message, $me] = passkeyPasswordCheck($session_user_id, $password, $second_step ? 'add a security key' : 'add a passkey');
    if (!$password_ok) {
        flashAlert($password_message, 'error');
        redirect("user_security.php");
    }

    $master = vaultSessionMaster();
    if ($master === false && trim((string) $me['user_specific_encryption_ciphertext']) !== '') {
        $master = decryptUserSpecificKey($me['user_specific_encryption_ciphertext'], $password);
    }

    $name = trim((string) ($_POST['passkey_name'] ?? ''));
    if ($name === '') {
        $name = $second_step ? 'Security key' : passkeyDefaultName($_SERVER['HTTP_USER_AGENT'] ?? '');
    }
    $name = mb_substr($name, 0, PASSKEY_NAME_MAX);

    [$passkey_id, $how] = passkeyRegister($session_user_id, $name, [
        'client_data' => $_POST['passkey_client_data'] ?? '',
        'attestation' => $_POST['passkey_attestation'] ?? '',
        'transports' => $_POST['passkey_transports'] ?? '',
        'prf' => $_POST['passkey_prf'] ?? '',
    ], is_string($master) && !$second_step ? $master : null, $second_step);

    if (!$passkey_id) {
        flashAlert(escapeHtml($how), 'error');
        redirect("user_security.php");
    }

    if ($second_step) {
        logAudit("User Account", "Edit", "$session_name added a security key (" . escapeSql($name) . ")");
        userNotifyChange($me['user_name'], $me['user_email'], "a security key ($name) was added - it can be used after your password, in place of your code");

        flashAlert("Security key <strong>" . escapeHtml($name) . "</strong> added - tap it after your password, in place of the code");

        redirect("user_security.php");
    }

    logAudit("User Account", "Edit", "$session_name added a passkey (" . escapeSql($name) . ")" . ($how === 'opens' ? ' that opens their credentials' : ''));
    userNotifyChange($me['user_name'], $me['user_email'], "a passkey ($name) was added - it signs you in without your password");

    flashAlert("Passkey <strong>" . escapeHtml($name) . "</strong> added - " . ($how === 'opens'
        ? 'it signs you in and opens your credentials'
        : 'it signs you in. The first time you sign in with it, unlock your credentials with your password - from then on it opens them too, if the passkey can'));

    redirect("user_security.php");

}

if (isset($_POST['rename_your_passkey'])) {

    validateCSRFToken();

    $renamed = passkeyRename($session_user_id, $_POST['passkey_id'] ?? 0, $_POST['passkey_name'] ?? '');
    if (!$renamed) {
        flashAlert('It was not renamed - give it a name, and check it is still there', 'error');
        redirect("user_security.php");
    }
    [$old_name, $name, $word] = $renamed;
    if ($name !== $old_name) {
        logAudit("User Account", "Edit", "$session_name renamed a $word from " . escapeSql($old_name) . " to " . escapeSql($name));
    }

    flashAlert(ucfirst($word) . " renamed to <strong>" . escapeHtml($name) . "</strong>");

    redirect("user_security.php");

}

if (isset($_GET['delete_your_passkey'])) {

    validateCSRFToken();

    $removed = passkeyDelete($session_user_id, intval($_GET['delete_your_passkey']));
    if ($removed === false) {
        flashAlert('That one is already gone', 'error');
        redirect("user_security.php");
    }
    [$name, $word] = $removed;

    $me = userRow($session_user_id);
    logAudit("User Account", "Edit", "$session_name removed a $word (" . escapeSql($name) . ")");
    userNotifyChange($me['user_name'], $me['user_email'], "a $word ($name) was removed");

    flashAlert(ucfirst($word) . " <strong>" . escapeHtml($name) . "</strong> removed - it no longer signs you in", 'error');

    redirect("user_security.php");

}

/*
 * The browser add-on (functions/browser_addon.php) - connecting a browser takes their password, as
 * adding a passkey does, and goes back with the code the add-on trades in for its own way in.
 */
if (isset($_POST['connect_your_browser_addon'])) {

    validateCSRFToken();

    enforceUserPermission('module_credential');

    if (!browserAddonReady() || !moduleOn('itdoc')) {
        flashAlert('The browser add-on can\'t be connected right now - ask an administrator', 'error');
        redirect("user_security.php");
    }

    $password = (string) ($_POST['current_password'] ?? '');
    [$password_ok, $password_message, $me] = passkeyPasswordCheck($session_user_id, $password, 'connect a browser');
    if (!$password_ok) {
        flashAlert($password_message, 'error');
        redirect("user_security.php?connect_addon=1");
    }

    // The vault key - from this session, or their copy with the password when a passkey or provider sign-in left it locked
    $master = vaultSessionMaster();
    if ($master === false && trim((string) $me['user_specific_encryption_ciphertext']) !== '') {
        $master = decryptUserSpecificKey($me['user_specific_encryption_ciphertext'], $password);
    }
    if (!is_string($master)) {
        flashAlert('Your copy of the vault key did not open, so there would be no credentials to show - ask an administrator to set your password again', 'error');
        redirect("user_security.php");
    }

    $name = mb_substr(trim(strip_tags((string) ($_POST['addon_name'] ?? ''))), 0, BROWSER_ADDON_NAME_MAX);
    if ($name === '') {
        $name = browserAddonDefaultName($_SERVER['HTTP_USER_AGENT'] ?? '');
    }
    $_SESSION['browser_addon_code'] = browserAddonCode($session_user_id, $name, $master);

    logAudit("User Account", "Edit", "$session_name made a code to connect the browser add-on in " . escapeSql($name));
    userNotifyChange($me['user_name'], $me['user_email'], "a browser ($name) was let in to your credentials with the ITFlow add-on");

    redirect("user_security.php#browserAddon");

}

if (isset($_GET['disconnect_your_browser_addon'])) {

    validateCSRFToken();

    $name = browserAddonRemove($session_user_id, $_GET['disconnect_your_browser_addon']);
    if ($name === '') {
        flashAlert('That one is already gone', 'error');
        redirect("user_security.php");
    }

    logAudit("User Account", "Edit", "$session_name disconnected the browser add-on in " . escapeSql($name));

    flashAlert("<strong>" . escapeHtml($name) . "</strong> disconnected - its add-on can no longer open your credentials", 'error');

    redirect("user_security.php");

}
