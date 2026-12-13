<?php

/*
 * Admin > Settings > Mail (admin/settings_mail.php). Each tab's form saves on
 * its own and comes back to its tab - Sending with the addresses and names
 * emails come from, which were a tab of their own until 26.12.7, as the tests
 * were; what changed is in the audit log, from
 * what to what - passwords, the OAuth secret and the refresh token only as
 * changed. Those are never sent to the page: left empty, they stay as saved.
 * A server that isn't a name, a port that isn't one, an address that isn't an
 * email address comes back to the tab saying so, and nothing is saved. Then
 * the tests, the previews, and connecting Microsoft 365
 * (admin/oauth_microsoft_mail_callback.php finishes that).
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

// Saves and tests return to the tab they were submitted from (see settings_mail.php) - a page
// open from before 26.12.7, on From Addresses or Tests, to Sending
$mail_tabs = ['sending', 'receiving', 'oauth', 'previews'];
$mail_tab_redirect = 'settings_mail.php';
$mail_tab_posted = in_array($_POST['tab'] ?? '', ['from', 'tests'], true) ? 'sending' : ($_POST['tab'] ?? '');
if (in_array($mail_tab_posted, $mail_tabs, true)) {
    $mail_tab_redirect .= '?tab=' . $mail_tab_posted;
}

/*
 * The addresses and names emails come from, as sent - an address that isn't
 * one comes back saying so; a name is kept as typed, bar line breaks and the
 * like. [before, after, errors], for what was sent.
 */
$mail_from_check = function (array $post) {
    $columns = [];
    foreach (['mail', 'invoice', 'ticket'] as $box) {
        if (array_key_exists("config_{$box}_from_email", $post) || array_key_exists("config_{$box}_from_name", $post)) {
            $columns[$box] = ["config_{$box}_from_email", "config_{$box}_from_name"];
        }
    }
    $before = $columns ? settingsCurrent(array_merge(...array_values($columns))) : [];
    $after = [];
    $errors = [];
    foreach ($columns as [$email_key, $name_key]) {
        $email = trim((string) ($post[$email_key] ?? $before[$email_key]));
        $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) ($post[$name_key] ?? $before[$name_key]))));
        if (($problem = settingsEmailProblem($email)) !== '') {
            $errors[$email_key] = $problem;
        } elseif (mb_strlen($email) > 200) {
            $errors[$email_key] = 'Up to 200 characters.';
        }
        if (mb_strlen($name) > 200) {
            $errors[$name_key] = 'Up to 200 characters.';
        }
        $after[$email_key] = $email;
        $after[$name_key] = $name;
    }
    return [$before, $after, $errors];
};

if (!defined('MICROSOFT_OAUTH_BASE_URL')) {
    define('MICROSOFT_OAUTH_BASE_URL', 'https://login.microsoftonline.com/');
}

if (isset($_POST['edit_mail_smtp_settings']) || isset($_POST['edit_mail_imap_settings'])) {

    validateCSRFToken();

    $server = isset($_POST['edit_mail_smtp_settings']) ? 'smtp' : 'imap';
    $before = settingsCurrent(array_map(function ($column) use ($server) {
        return "config_{$server}_$column";
    }, ['provider', 'host', 'port', 'encryption', 'username', 'password']));

    [$after, $errors] = settingsMailServerCheck($server, $before, $_POST);

    // Sending's pace - how many emails go out a minute (database 4.2.9, functions/mail_queue.php)
    if ($server === 'smtp' && mailQueuePaceReady() && isset($_POST['config_mail_send_per_minute'])) {
        $before += settingsCurrent(['config_mail_send_per_minute']);
        $after['config_mail_send_per_minute'] = $before['config_mail_send_per_minute'];
        $per_minute = trim((string) $_POST['config_mail_send_per_minute']);
        if (!ctype_digit($per_minute) || intval($per_minute) < 1 || intval($per_minute) > 1000) {
            $errors['config_mail_send_per_minute'] = 'A number from 1 to 1000.';
        } else {
            $after['config_mail_send_per_minute'] = intval($per_minute);
        }
    }

    // Sending's Sent from - the addresses and names emails come from
    if ($server === 'smtp') {
        [$from_before, $from_after, $from_errors] = $mail_from_check($_POST);
        $before += $from_before;
        $after += $from_after;
        $errors += $from_errors;
    }

    if ($errors) {
        settingsRefuse('mail', $errors, $mail_tab_redirect);
    }

    settingsSave('mail', $before, $after);

    redirect($mail_tab_redirect);

}

/*
 * The OAuth app - its ID, secret and tenant and the permissions it has
 * (Microsoft only; kept as saved while Microsoft isn't picked), and the refresh
 * token. No ID forgets the app: its secret and token go too. A changed app or
 * token makes what ITFlow last signed in with useless, so that is fetched
 * afresh when next needed. Another app's ID needs its secret too - the one
 * saved is the old app's.
 * Connect Microsoft 365 saves the same way, then goes to Microsoft to sign in,
 * asking for the permissions The app has says (functions/mail_graph.php).
 */
if (isset($_POST['edit_mail_oauth_settings']) || isset($_POST['oauth_connect_microsoft_mail'])) {

    validateCSRFToken();

    $before = settingsCurrent(['config_mail_oauth_client_id', 'config_mail_oauth_client_secret', 'config_mail_oauth_tenant_id', 'config_mail_oauth_refresh_token',
        'config_mail_oauth_access_token', 'config_mail_oauth_access_token_expires_at', 'config_mail_oauth_permissions']);

    $client_id = trim((string) ($_POST['config_mail_oauth_client_id'] ?? $before['config_mail_oauth_client_id']));
    $secret = trim((string) ($_POST['config_mail_oauth_client_secret'] ?? ''));
    $tenant = trim((string) ($_POST['config_mail_oauth_tenant_id'] ?? $before['config_mail_oauth_tenant_id']));
    // A token pasted in with line breaks is still one token
    $refresh_token = preg_replace('/\s+/', '', (string) ($_POST['config_mail_oauth_refresh_token'] ?? ''));

    $errors = [];
    if (preg_match('/\s/', $client_id)) {
        $errors['config_mail_oauth_client_id'] = 'No spaces in it - copy it again from the app.';
    } elseif (mb_strlen($client_id) > 255) {
        $errors['config_mail_oauth_client_id'] = 'Up to 255 characters.';
    }
    $client_id_before = trim((string) $before['config_mail_oauth_client_id']);
    if (mb_strlen($secret) > 255) {
        $errors['config_mail_oauth_client_secret'] = 'Up to 255 characters.';
    } elseif ($secret === '' && $client_id !== '' && strcasecmp($client_id, $client_id_before) !== 0) {
        // A new app's ID with the saved secret kept - the secret is the old app's, and Microsoft refuses it (AADSTS7000215)
        $errors['config_mail_oauth_client_secret'] = $client_id_before === '' ? 'The app\'s secret too.'
            : 'The new app\'s secret too - the one saved belongs to the app this replaces.';
    }
    if ($tenant !== '' && (mb_strlen($tenant) > 255 || !preg_match('/^[A-Za-z0-9.-]+$/', $tenant))) {
        $errors['config_mail_oauth_tenant_id'] = 'The Directory (tenant) ID, as 00000000-0000-0000-0000-000000000000 - or your domain, as example.onmicrosoft.com.';
    } elseif ($tenant === '' && $client_id !== '' && isset($_POST['config_mail_oauth_tenant_id'])) {
        // Only asked while Sending or Receiving is on Microsoft 365
        $errors['config_mail_oauth_tenant_id'] = 'Microsoft 365 needs it - the Directory (tenant) ID, from the app registration\'s Overview.';
    }
    if ($errors) {
        settingsRefuse('mail', $errors, $mail_tab_redirect);
    }

    $after = [
        'config_mail_oauth_client_id' => $client_id,
        'config_mail_oauth_client_secret' => $client_id === '' ? '' : ($secret !== '' ? $secret : (string) $before['config_mail_oauth_client_secret']),
        'config_mail_oauth_tenant_id' => $tenant,
        'config_mail_oauth_refresh_token' => $client_id === '' ? '' : ($refresh_token !== '' ? $refresh_token : (string) $before['config_mail_oauth_refresh_token']),
    ];
    foreach ($after as $column => $value) {
        if (!settingsSame($before[$column], $value)) {
            $after['config_mail_oauth_access_token'] = '';
            $after['config_mail_oauth_access_token_expires_at'] = null;
            break;
        }
    }
    // What Connect asks Microsoft for - changing it changes nothing ITFlow signs in with
    $after['config_mail_oauth_permissions'] = ($_POST['config_mail_oauth_permissions'] ?? $before['config_mail_oauth_permissions']) === 'exchange' ? 'exchange' : 'graph';

    $changed = settingsWrite('settings', $before, $after);
    // Graph is asked again too - the app may now have its permissions, or be another app (functions/mail_graph.php)
    if (array_key_exists('config_mail_oauth_access_token', $after)) {
        mailGraphForget();
    }
    // What it signed in with is only ever fetched - not something anyone changed
    unset($changed['config_mail_oauth_access_token'], $changed['config_mail_oauth_access_token_expires_at']);
    $lines = settingsChangeLines($before, $changed);

    if (isset($_POST['edit_mail_oauth_settings'])) {
        settingsSaid('mail', $lines);
        redirect($mail_tab_redirect);
    }

    // ---- Connect Microsoft 365 ----
    if ($lines) {
        settingsSaid('mail', $lines);
    }

    // The providers as saved - they are on the other tabs' forms
    if ($config_imap_provider !== 'microsoft_oauth' && $config_smtp_provider !== 'microsoft_oauth') {
        flashAlert("Set Sending or Receiving to Microsoft 365 and save it, then connect.", 'error');
        redirect($mail_tab_redirect);
    }

    $config_mail_oauth_client_id = $after['config_mail_oauth_client_id'];
    $config_mail_oauth_client_secret = mailSecretOpen($after['config_mail_oauth_client_secret']);
    $config_mail_oauth_tenant_id = $after['config_mail_oauth_tenant_id'];
    if ($config_mail_oauth_client_id === '' || $config_mail_oauth_client_secret === '' || $config_mail_oauth_tenant_id === '') {
        flashAlert("The app's client ID, secret and tenant ID first - then connect.", 'error');
        redirect($mail_tab_redirect);
    }

    if (defined('BASE_URL') && !empty(BASE_URL)) {
        $base_url = rtrim((string) BASE_URL, '/');
    } else {
        $base_url = 'https://' . rtrim((string) $config_base_url, '/');
    }

    $redirect_uri = $base_url . '/admin/oauth_microsoft_mail_callback.php';

    try {
        $state = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        $state = sha1(uniqid((string) mt_rand(), true));
    }

    // Graph's permissions or Exchange's, as the app was given - the callback redeems the sign-in for the same
    $way = $after['config_mail_oauth_permissions'];

    $_SESSION['mail_oauth_state'] = $state;
    $_SESSION['mail_oauth_state_expires_at'] = time() + 600;
    $_SESSION['mail_oauth_way'] = $way;

    $scope = mailMicrosoftConnectScope($way);

    $authorize_url = MICROSOFT_OAUTH_BASE_URL . rawurlencode($config_mail_oauth_tenant_id) . '/oauth2/v2.0/authorize?'
        . http_build_query([
            'client_id' => $config_mail_oauth_client_id,
            'response_type' => 'code',
            'redirect_uri' => $redirect_uri,
            'response_mode' => 'query',
            'scope' => $scope,
            'state' => $state,
            // Which account to sign in as - not the consent screen, which a mailbox that may not approve apps can't get past even when an admin has
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);

    logAudit("Settings", "Edit", "$session_name started connecting Microsoft 365 for mail" . ($way === 'graph' ? ' through Microsoft Graph' : ' by SMTP and IMAP'));

    redirect($authorize_url);
}

// From Addresses' own Save, on a page open from before 26.12.7 - saved as Sending saves them
if (isset($_POST['edit_mail_from_settings'])) {

    validateCSRFToken();

    [$before, $after, $errors] = $mail_from_check($_POST);
    if ($errors) {
        settingsRefuse('mail', $errors, $mail_tab_redirect);
    }

    settingsSave('mail', $before, $after);

    redirect($mail_tab_redirect);

}

// A copy of one of the previews (Admin > Mail > Previews), to the admin asking
if (isset($_POST['send_email_preview'])) {

    validateCSRFToken();

    $key = (string) ($_POST['email'] ?? '');
    $catalog = emailPreviewCatalog();
    if (!isset($catalog[$key])) {
        flashAlert('There is no such email', 'error');
        redirect('settings_mail.php?tab=previews');
    }
    if (!emailReady()) {
        flashAlert('Set up how mail is sent first, then send yourself a copy', 'error');
        redirect('settings_mail.php?tab=previews&email=' . rawurlencode($key));
    }
    if (emailPreviewSendCopy($key, $session_email, stripslashes($session_name))) {
        logAudit("Settings", "Edit", "$session_name sent themselves a preview of the " . escapeSql($catalog[$key]['group'] . ' - ' . $catalog[$key]['label']) . " email");
        flashAlert('A copy of <strong>' . escapeHtml($catalog[$key]['label']) . '</strong> is queued to ' . escapeHtml($session_email));
    } else {
        flashAlert('The copy could not be sent - check your own email address in Your account', 'error');
    }
    redirect('settings_mail.php?tab=previews&email=' . rawurlencode($key));

}

if (isset($_POST['test_email_smtp'])) {

    validateCSRFToken();

    $test_email = intval($_POST['test_email']);

    // From the mailbox picked - the system's, billing's or tickets' (emailTestSend(), functions/email.php)
    $mailbox = [1 => 'system', 2 => 'invoice'][$test_email] ?? 'ticket';
    $to = trim((string) ($_POST['email_to'] ?? ''));

    if (!emailReady()) {
        flashAlert('Set up how mail is sent first, then send the test', 'error');
        redirect($mail_tab_redirect);
    }

    $sent = emailTestSend($to, $mailbox);

    if ($sent) {
        flashAlert('Test email queued - it goes within a minute. Watch it go in <strong>Maintenance &gt; Mail Queue</strong>');
    } else {
        flashAlert(escapeHtml($to) . " isn't an email address - nothing was queued", 'error');
    }

    redirect($mail_tab_redirect);

}

if (isset($_POST['test_email_imap'])) {

    validateCSRFToken();

    $provider = escapeSql($config_imap_provider ?? '');

    // Read through Microsoft Graph, the mailbox is tested that way - as the email parser reads it (functions/mail_graph.php)
    if ($provider === 'microsoft_oauth' && ($graph_test = mailGraphMailboxTest($config_imap_username ?? '')) !== null) {
        flashAlert($graph_test['ok'] ? escapeHtml($graph_test['message']) : '<strong>Mailbox test failed:</strong> ' . escapeHtml($graph_test['message']), $graph_test['ok'] ? 'success' : 'error');
        redirect($mail_tab_redirect);
    }

    $host       = $config_imap_host;
    $port       = intval($config_imap_port);
    $encryption = strtolower(trim($config_imap_encryption)); // e.g. "ssl", "tls", "none"
    $username   = $config_imap_username;
    $password   = $config_imap_password;

    // Shared OAuth fields
    $config_mail_oauth_client_id               = $config_mail_oauth_client_id ?? '';
    $config_mail_oauth_client_secret           = $config_mail_oauth_client_secret ?? '';
    $config_mail_oauth_tenant_id               = $config_mail_oauth_tenant_id ?? '';
    $config_mail_oauth_refresh_token           = $config_mail_oauth_refresh_token ?? '';
    $config_mail_oauth_access_token            = $config_mail_oauth_access_token ?? '';
    $config_mail_oauth_access_token_expires_at = $config_mail_oauth_access_token_expires_at ?? '';

    $is_oauth = ($provider === 'google_oauth' || $provider === 'microsoft_oauth');

    // Override, don't default - a leftover standard-IMAP host from before the
    // switch to OAuth would otherwise make this test fail against the old server
    // while the cron parser (which overrides unconditionally) connects fine.
    if ($provider === 'google_oauth') {
        $host       = 'imap.gmail.com';
        $port       = 993;
        $encryption = 'ssl';
    } elseif ($provider === 'microsoft_oauth') {
        $host       = 'outlook.office365.com';
        $port       = 993;
        $encryption = 'ssl';
    }

    if (empty($host) || empty($port) || empty($username)) {
        flashAlert("<strong>IMAP connection failed:</strong> Missing host, port, or username.", 'error');
        redirect($mail_tab_redirect);
    }

    $token_is_expired = function (?string $expires_at): bool {
        if (empty($expires_at)) {
            return true;
        }

        $ts = strtotime($expires_at);

        if ($ts === false) {
            return true;
        }

        return ($ts - 60) <= time();
    };

    $http_form_post = function (string $url, array $fields): array {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields, '', '&'));
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);

        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        return [
            'ok' => ($raw !== false && $code >= 200 && $code < 300),
            'body' => $raw,
            'code' => $code,
            'err' => $err,
        ];
    };

    if ($is_oauth) {
        if (!empty($config_mail_oauth_access_token) && !$token_is_expired($config_mail_oauth_access_token_expires_at)) {
            $password = $config_mail_oauth_access_token;
        } else {
            if (empty($config_mail_oauth_client_id) || empty($config_mail_oauth_client_secret) || empty($config_mail_oauth_refresh_token)) {
                flashAlert("<strong>IMAP OAuth failed:</strong> Missing OAuth client credentials or refresh token.", 'error');
                redirect($mail_tab_redirect);
            }

            if ($provider === 'google_oauth') {
                $response = $http_form_post('https://oauth2.googleapis.com/token', [
                    'client_id' => $config_mail_oauth_client_id,
                    'client_secret' => $config_mail_oauth_client_secret,
                    'refresh_token' => $config_mail_oauth_refresh_token,
                    'grant_type' => 'refresh_token',
                ]);
            } else {
                if (empty($config_mail_oauth_tenant_id)) {
                    flashAlert("<strong>IMAP OAuth failed:</strong> Microsoft tenant ID is required.", 'error');
                    redirect($mail_tab_redirect);
                }

                $token_url = MICROSOFT_OAUTH_BASE_URL . rawurlencode($config_mail_oauth_tenant_id) . "/oauth2/v2.0/token";
                $response = $http_form_post($token_url, [
                    'client_id' => $config_mail_oauth_client_id,
                    'client_secret' => $config_mail_oauth_client_secret,
                    'refresh_token' => $config_mail_oauth_refresh_token,
                    'grant_type' => 'refresh_token',
                    'scope' => MAIL_MICROSOFT_EXCHANGE_SCOPE,
                ]);
            }

            if (!$response['ok']) {
                flashAlert("<strong>IMAP OAuth failed:</strong> Could not refresh access token.", 'error');
                redirect($mail_tab_redirect);
            }

            $json = json_decode($response['body'], true);
            if (!is_array($json) || empty($json['access_token'])) {
                flashAlert("<strong>IMAP OAuth failed:</strong> Token response did not include an access token.", 'error');
                redirect($mail_tab_redirect);
            }

            $password = $json['access_token'];
            $expires_at = date('Y-m-d H:i:s', time() + intval($json['expires_in'] ?? 3600));
            $refresh_token_to_save = $json['refresh_token'] ?? null;

            $expires_at_esc = mysqli_real_escape_string($mysqli, $expires_at);

            // Sealed (functions/mail_secret.php)
            $refresh_sql = !empty($refresh_token_to_save) ? ', ' . mailSecretSql('config_mail_oauth_refresh_token', $refresh_token_to_save) : '';

            mysqli_query($mysqli, "UPDATE settings SET " . mailSecretSql('config_mail_oauth_access_token', $password) . ", config_mail_oauth_access_token_expires_at = '{$expires_at_esc}'{$refresh_sql} WHERE company_id = 1");
        }
    }

    // Build remote socket (implicit SSL vs plain TCP)
    require_once $_SERVER['DOCUMENT_ROOT'] . '/libs/vendor/autoload.php'; // ImapEngine (composer)

    // Map the stored encryption value to an ImapEngine transport (matches the cron sync)
    $imap_transport = match ($encryption) {
        'ssl'      => 'ssl',       // implicit TLS (993)
        'tls'      => 'starttls',  // STARTTLS upgrade (143) - Webklex semantics
        'starttls' => 'starttls',
        default    => '',          // 'none' / plain TCP
    };

    try {
        // Same ImapEngine client the cron sync uses, so a passing test predicts a
        // working sync. Typed errors instead of raw banners; host validated at save.
        $mailbox = new \DirectoryTree\ImapEngine\Mailbox([
            'host'           => $host,
            'port'           => $port,
            'encryption'     => $imap_transport,
            'validate_cert'  => true,
            'username'       => $username,
            'password'       => $password,          // access token when OAuth
            'authentication' => $is_oauth ? 'oauth' : 'plain',
        ]);

        $mailbox->connect();
        $mailbox->inbox(); // confirm auth + mailbox access, like the sync does

        flashAlert($is_oauth ? "Connected successfully using OAuth" : "Connected successfully");
    } catch (\Throwable $e) {
        flashAlert("<strong>IMAP connection failed.</strong> Check the host, port, encryption, and credentials.", 'error');
    }

    redirect($mail_tab_redirect);
}


if (isset($_POST['test_oauth_token_refresh'])) {

    validateCSRFToken();

    $provider = escapeSql($_POST['oauth_provider'] ?? '');

    if ($provider !== 'google_oauth' && $provider !== 'microsoft_oauth') {
        flashAlert("OAuth token test failed: unsupported provider.", 'error');
        redirect($mail_tab_redirect);
    }

    $oauth_client_id = escapeSql($config_mail_oauth_client_id ?? '');
    $oauth_client_secret = escapeSql($config_mail_oauth_client_secret ?? '');
    $oauth_tenant_id = escapeSql($config_mail_oauth_tenant_id ?? '');
    $oauth_refresh_token = escapeSql($config_mail_oauth_refresh_token ?? '');

    if (empty($oauth_client_id) || empty($oauth_client_secret) || empty($oauth_refresh_token)) {
        flashAlert("OAuth token test failed: missing client ID, client secret, or refresh token.", 'error');
        redirect($mail_tab_redirect);
    }

    if ($provider === 'microsoft_oauth' && empty($oauth_tenant_id)) {
        flashAlert("OAuth token test failed: Microsoft tenant ID is required.", 'error');
        redirect($mail_tab_redirect);
    }

    // Microsoft 365: through Graph for what the app has its permission for, SMTP and IMAP only for the rest (functions/mail_graph.php)
    if ($provider === 'microsoft_oauth') {
        $check = mailMicrosoftCheck($config_smtp_provider === 'microsoft_oauth', $config_imap_provider === 'microsoft_oauth');
        logAudit("Settings", "Edit", "$session_name tested OAuth token refresh for Microsoft 365 mail settings");
        flashAlert(($check['ok'] ? 'OAuth token refresh successful for Microsoft 365. ' : '<strong>OAuth token test failed:</strong> ') . escapeHtml($check['message']), $check['ok'] ? 'success' : 'error');
        redirect($mail_tab_redirect);
    }

    $token_url = 'https://oauth2.googleapis.com/token';

    $post_fields = http_build_query([
        'client_id' => $oauth_client_id,
        'client_secret' => $oauth_client_secret,
        'refresh_token' => $oauth_refresh_token,
        'grant_type' => 'refresh_token',
    ]);

    $ch = curl_init($token_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    $raw_body = curl_exec($ch);
    $curl_err = curl_error($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw_body === false || $http_code < 200 || $http_code >= 300) {
        $err_msg = !empty($curl_err) ? $curl_err : "HTTP $http_code";
        flashAlert("OAuth token test failed: $err_msg", 'error');
        redirect($mail_tab_redirect);
    }

    $json = json_decode($raw_body, true);

    if (!is_array($json) || empty($json['access_token'])) {
        flashAlert("OAuth token test failed: access token missing in provider response.", 'error');
        redirect($mail_tab_redirect);
    }

    $new_access_token = (string) $json['access_token'];
    $new_expires_at = date('Y-m-d H:i:s', time() + intval($json['expires_in'] ?? 3600));
    $new_refresh_token = !empty($json['refresh_token']) ? (string) $json['refresh_token'] : '';

    $new_expires_at_esc = mysqli_real_escape_string($mysqli, $new_expires_at);

    // Sealed (functions/mail_secret.php) - and as Microsoft or Google sent them: escapeSql() then mysqli_real_escape_string() escaped them twice
    $refresh_sql = $new_refresh_token !== '' ? ', ' . mailSecretSql('config_mail_oauth_refresh_token', $new_refresh_token) : '';

    mysqli_query($mysqli, "UPDATE settings SET " . mailSecretSql('config_mail_oauth_access_token', $new_access_token) . ", config_mail_oauth_access_token_expires_at = '$new_expires_at_esc'$refresh_sql WHERE company_id = 1");

    logAudit("Settings", "Edit", "$session_name tested OAuth token refresh for Google Workspace mail settings");

    flashAlert("OAuth token refresh successful for Google Workspace. Access token expires at " . formatDateTime($new_expires_at) . ".");
    redirect($mail_tab_redirect);
}
