<?php

/*
 * Signing in through an identity provider - Microsoft 365, Google Workspace or Nextcloud
 * (functions/identity_provider.php) - for agents and client contacts alike.
 *
 * ?provider=N (a button on the sign-in page) starts it: a single-use state, kept in the session,
 * and a PKCE verifier go with them to the provider. It sends them back here with a code, which is
 * swapped for who they are, server to server. Then the account it signs in - an agent, a contact
 * with portal access, or, when the address is both, either - is handed to login.php
 * (?provider_login=) to finish, as a passkey is: its usual success path, with the provider's own
 * two-step sign-in standing in for ITFlow's.
 *
 * client/login_microsoft.php serves this page too, for the Microsoft Entra app the client portal
 * signed in with before: that is the address registered with it, and it stays its provider's.
 */

header("Content-Security-Policy: default-src 'self'");
header('Referrer-Policy: no-referrer');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/includes/session_init.php';
require_once __DIR__ . '/includes/inc_set_timezone.php';

// A managed instance its manager has suspended (functions/managed.php)
managedRequestGuard('login');

// What it needs of the settings - whether the client portal is on, for who a provider signs in (identityProviderFor())
$provider_settings = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_client_portal_enable FROM settings WHERE company_id = 1"));
$config_client_portal_enable = intval($provider_settings['config_client_portal_enable'] ?? 0);

$session_ip = escapeSql(getIP());
$session_user_agent = escapeSql(mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250));
$session_user_id = 0;

/** Back to the sign-in page, saying why. */
function identityProviderBack($message) {
    $_SESSION['login_message'] = $message;
    redirect('/login.php');
}

if (!identityProvidersReady()) {
    identityProviderBack('Signing in with a provider arrives with a database update - sign in with your password for now.');
}

// As login.php: an address with too many failed sign-ins waits
$failed = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(log_id) FROM logs WHERE log_ip = '$session_ip'
    AND log_type IN ('" . implode("', '", SIGN_IN_TYPES) . "') AND log_action IN ('" . implode("', '", SIGN_IN_FAILED) . "')
    AND log_created_at > (NOW() - INTERVAL " . SIGN_IN_WINDOW_MINUTES . " MINUTE)"));
if (intval($failed[0] ?? 0) >= SIGN_IN_LOCKOUT) {
    header("HTTP/1.1 429 Too Many Requests");
    exit('Your IP address has been blocked due to repeated failed login attempts. Please try again later.');
}

// The path the provider sends people back to - this page, or client/login_microsoft.php
$script_path = '/' . ltrim(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/login_provider.php')), '/');

// ---- Back from the provider, with a code or an error ----
if (isset($_GET['code']) || isset($_GET['error'])) {

    $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
    $pending = $state !== '' ? ($_SESSION['identity_provider_states'][$state] ?? null) : null;
    // Single use, whether or not it is right
    if ($state !== '') {
        unset($_SESSION['identity_provider_states'][$state]);
    }
    if (!$pending || time() > intval($pending['expires'] ?? 0)) {
        identityProviderBack('That sign-in took too long or was started somewhere else - try again.');
    }

    $row = identityProviderRow($pending['provider_id']);
    if (!$row || intval($row['identity_provider_enabled']) !== 1 || !identityProviderKind($row)) {
        identityProviderBack('That way of signing in has been turned off.');
    }
    $provider_name = (string) $row['identity_provider_name'];
    $provider_name_sql = escapeSql($provider_name);

    if (!empty($_GET['error'])) {
        // They cancelled, or the provider turned them away - nothing of theirs to log against
        $why = mb_substr(preg_replace('/[^\w .,:()\'-]/u', '', (string) ($_GET['error_description'] ?? $_GET['error'])), 0, 200);
        logAudit('Login', 'Provider', "A sign-in with $provider_name_sql came back without signing in - " . escapeSql($why));
        identityProviderBack("$provider_name didn't sign you in. Try again, or sign in another way.");
    }

    $who = identityProviderIdentity($row, $pending['endpoints'], (string) $_GET['code'], (string) $pending['verifier']);
    if (isset($who['error'])) {
        logApp('Identity Provider', 'warning', "Signing in with $provider_name failed - " . $who['error']);
        identityProviderBack("Something went wrong signing in with $provider_name - try again. If it keeps happening, tell your administrator.");
    }
    $email = $who['email'];
    $email_sql = escapeSql($email);

    $accounts = identityProviderAccounts($row, $email);
    if (!$accounts['agent'] && !$accounts['client']) {
        // Why, against the account when there is one - as a failed password is
        $why = signInFailureReason($email);
        $reason = !identityProviderCovers($row, $email) ? "$email isn't on a domain it signs in" : $why['reason'];
        signInLogFailure($why['type'], 'Failed', "Failed sign in as $email_sql with $provider_name_sql - " . escapeSql($reason), $why['user_id'], $why['client_id']);
        identityProviderBack("$provider_name signed you in as $email, but there's no account here it can sign in for that address.");
    }

    identityProviderUsed($row['identity_provider_id']);

    // Over to login.php, which signs them in as it does after a password or a passkey
    $token = bin2hex(random_bytes(32));
    $_SESSION['pending_provider_login'] = [
        'email' => $email,
        'agent_user_id' => $accounts['agent'],
        'client_user_id' => $accounts['client'],
        'provider_id' => intval($row['identity_provider_id']),
        'provider_name' => $provider_name,
        'token' => $token,
        'created' => time(),
    ];
    $query = ['provider_login' => $token];
    if (!empty($pending['key'])) {
        $query['key'] = $pending['key'];
    }
    if (!empty($pending['last_visited'])) {
        $query['last_visited'] = $pending['last_visited'];
    }
    redirect('/login.php?' . http_build_query($query));
}

// ---- Off to the provider ----
$provider_id = intval($_GET['provider'] ?? 0);
if (!$provider_id) {
    // An old link to client/login_microsoft.php - its provider is the one that sends people back there
    foreach (identityProvidersOn() as $candidate) {
        if (($candidate['identity_provider_redirect_path'] ?? '') === $script_path && identityProviderKind($candidate)['oauth']) {
            $provider_id = intval($candidate['identity_provider_id']);
            break;
        }
    }
}
$row = $provider_id ? identityProviderRow($provider_id) : null;
$kind = $row ? identityProviderKind($row) : null;
if (!$row || !$kind || !$kind['oauth'] || intval($row['identity_provider_enabled']) !== 1 || ($row['identity_provider_redirect_path'] ?: '/login_provider.php') !== $script_path) {
    identityProviderBack('That way of signing in is not set up.');
}
if (!identityProviderFor($row, 1) && !identityProviderFor($row, 2)) {
    identityProviderBack('That way of signing in is not set up.');
}

[$endpoints, $error] = identityProviderEndpoints($row);
if (!$endpoints) {
    logApp('Identity Provider', 'warning', 'Could not start signing in with ' . $row['identity_provider_name'] . " - $error");
    identityProviderBack('Something went wrong signing in with ' . $row['identity_provider_name'] . ' - try again. If it keeps happening, tell your administrator.');
}

[$verifier, $challenge] = identityProviderPkce();
$state = bin2hex(random_bytes(32));
$states = $_SESSION['identity_provider_states'] ?? [];
// Only the few most recent - a tab left open still works, a pile never grows
$states = array_slice(array_filter($states, function ($pending) {
    return time() <= intval($pending['expires'] ?? 0);
}), -4, null, true);
$states[$state] = [
    'provider_id' => intval($row['identity_provider_id']),
    'verifier' => $verifier,
    'endpoints' => $endpoints,
    'expires' => time() + 600,
    'key' => is_string($_GET['key'] ?? null) ? mb_substr($_GET['key'], 0, 200) : '',
    'last_visited' => is_string($_GET['last_visited'] ?? null) ? mb_substr($_GET['last_visited'], 0, 1000) : '',
];
$_SESSION['identity_provider_states'] = $states;

header('Location: ' . identityProviderAuthorizeUrl($row, $endpoints, $state, $challenge));
exit;
