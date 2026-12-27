<?php

/*
 * ITFlow - what the browser add-on calls (functions/browser_addon.php). Each call is a POST with an
 * action and the browser's token; the ones that open the vault also carry the secret of its unlocked
 * session, and says which version the add-on is. No cookie counts here, so a website can't make a call in an agent's name. The add-on sends
 * its fields as a file beside the post, as ITFlow's pages do (functions/request_fields.php), so a
 * firewall doesn't take a password for an attack.
 *
 *   hello       is this an ITFlow that takes the add-on?
 *   connect     code, key - trade a code from Your account > Security for a token, unlocked
 *   unlock      key - open the vault with the PIN's key
 *   lock        end the unlocked session
 *   pin         key, new_key - change the PIN
 *   disconnect  forget this browser
 *   list        the credentials and clients this agent can see, without passwords
 *   password    id - one username and password
 *   code        id - one 2FA code, and the seconds it has left
 *   check       ids, username, password - of those credentials, which have this username, and this password?
 *   save        client_id, name, username, password, uri, otp_secret, note - a new credential
 *   update      id, password - a new password on a credential
 *
 * Answers JSON: what was asked for, or {error, why} - why being what the add-on does about it: 'gone'
 * (connect again), 'locked' (ask for the PIN), 'pin' (wrong, with how many tries are 'left'), 'denied',
 * 'invalid' or 'setup'. Those are answers rather than failed requests, so they come with a 200: a few
 * 401s or 403s in a row get an address banned by the likes of CrowdSec and fail2ban.
 */

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../functions.php';
require_once __DIR__ . '/../../includes/inc_set_timezone.php';
require_once __DIR__ . '/../../includes/load_global_settings.php';
require_once __DIR__ . '/../../libs/totp/totp.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

// The vault's helpers read the session and its cookie - none from the browser count, and the vault is put in them below
$_SESSION = [];
$_COOKIE = [];

$addon_answer = function (array $answer) {
    echo json_encode($answer, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    exit;
};
$addon_refuse = function ($why, $error, array $more = []) use ($addon_answer) {
    $addon_answer(['error' => $error, 'why' => $why] + $more);
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    $addon_refuse('invalid', 'POST only.');
}

$addon_action = (string) ($_POST['action'] ?? '');

if ($addon_action === 'hello') {
    $addon_answer(['itflow' => true, 'ready' => browserAddonReady()]);
}

if ($config_https_only && ($_SERVER['HTTPS'] ?? '') !== 'on' && ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https') {
    $addon_refuse('setup', 'This ITFlow takes the add-on over https:// only.');
}
if (!browserAddonReady()) {
    $addon_refuse('setup', "ITFlow's database update has to run first - an administrator does that in Maintenance > Update.");
}

// A managed instance its manager has suspended takes nothing, and one made read-only takes no changes (functions/managed.php)
if (managedMode() === 'suspended' || in_array($addon_action, ['connect', 'save', 'update'], true)) {
    managedRequestGuard('api');
}

$session_ip = escapeSql(getIP());
$session_user_agent = escapeSql(mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250));
$session_user_id = 0;

$addon_connecting = $addon_action === 'connect';
$addon_token = $addon_connecting
    ? browserAddonSecret(preg_replace('/^' . BROWSER_ADDON_CODE_PREFIX . '/', '', trim((string) ($_POST['code'] ?? ''))))
    : browserAddonSecret($_POST['token'] ?? '');
$addon = browserAddonRow($addon_token, $addon_connecting);
if (!$addon) {
    $addon_refuse('gone', $addon_connecting ? 'That code has been used or has run out - get a new one in ITFlow.' : 'This browser is no longer connected to ITFlow.');
}

// Its agent, as includes/load_user_session.php loads one for a page
$session_user_id = intval($addon['addon_user_id']);
$session_name = escapeSql($addon['user_name']);
$session_email = $addon['user_email'];
$session_user_role = intval($addon['user_role_id']);
$session_is_admin = intval($addon['role_is_admin'] ?? 0) === 1;
$client_access_array = [];
$client_deny_array = [];
$sql_addon_clients = mysqli_query($mysqli, "SELECT client_id, permission_type FROM user_client_permissions WHERE user_id = $session_user_id");
while ($row = mysqli_fetch_assoc($sql_addon_clients)) {
    if ($row['permission_type'] === 'deny') {
        $client_deny_array[] = intval($row['client_id']);
    } else {
        $client_access_array[] = intval($row['client_id']);
    }
}
$addon_name = (string) $addon['addon_name'];
$addon_version = browserAddonVersion($_POST['version'] ?? '');

// A new password ends every sign-in made before it, this one too
if (!$addon_connecting && !hash_equals($addon['addon_stamp_now'], (string) $addon['addon_stamp'])) {
    browserAddonRemove($session_user_id, $addon['addon_id']);
    $addon_refuse('gone', 'Your ITFlow password has changed since this browser was connected - connect it again.');
}

if ($addon_action === 'disconnect') {
    browserAddonRemove($session_user_id, $addon['addon_id']);
    logAudit('User Account', 'Edit', "$session_name disconnected the browser add-on in " . escapeSql($addon_name));
    $addon_answer(['ok' => true]);
}
if ($addon_action === 'lock') {
    browserAddonSessionEnd($addon);
    $addon_answer(['ok' => true]);
}

$addon_problem = browserAddonAgentProblem($addon);
if ($addon_problem !== '') {
    $addon_refuse('denied', $addon_problem);
}
if (!moduleOn('itdoc')) {
    $addon_refuse('denied', moduleOffText('itdoc'));
}
if (!credentialCan(1)) {
    $addon_refuse('denied', permissionRefusedText('module_credential', 1, 0));
}

// What the add-on shows of who it is connected as, sent with each unlock
$addon_company = mysqli_fetch_row(mysqli_query($mysqli, "SELECT company_name FROM companies WHERE company_id = 1"));
$addon_about = [
    'user' => (string) $addon['user_name'],
    'company' => (string) ($addon_company[0] ?? ''),
    'browser' => $addon_name,
    'can_save' => credentialCan(2),
    'accent' => browserAddonAccent($config_theme ?? ''),
    'hours' => BROWSER_ADDON_SESSION_HOURS,
    'latest' => browserAddonFirefoxVersion(),
];

if ($addon_connecting) {
    $addon_key = browserAddonSecret($_POST['key'] ?? '');
    if ($addon_key === '') {
        $addon_refuse('invalid', 'The add-on sent no PIN.');
    }
    $token = browserAddonConnect($addon, $addon_token, $addon_key);
    if ($token === '') {
        $addon_refuse('gone', 'That code has been used or has run out - get a new one in ITFlow.');
    }
    $addon = browserAddonRow(browserAddonSecret($token));
    mysqli_query($mysqli, "UPDATE browser_addons SET addon_version = '$addon_version' WHERE addon_id = " . intval($addon['addon_id']));
    logAudit('User Account', 'Edit', "$session_name connected the browser add-on in " . escapeSql($addon_name));
    $addon_answer(['token' => $token, 'session' => browserAddonSessionStart($addon, browserAddonMaster($addon['addon_vault'], $addon_key))] + $addon_about);
}

mysqli_query($mysqli, "UPDATE browser_addons SET addon_used_at = NOW(), addon_used_ip = '$session_ip', addon_version = '$addon_version' WHERE addon_id = " . intval($addon['addon_id']) . "
    AND (addon_used_at IS NULL OR addon_used_at < NOW() - INTERVAL 1 MINUTE OR addon_used_ip <> '$session_ip' OR addon_version <> '$addon_version')");

if ($addon_action === 'unlock' || $addon_action === 'pin') {
    $addon_key = browserAddonSecret($_POST['key'] ?? '');
    $addon_new_key = $addon_action === 'pin' ? browserAddonSecret($_POST['new_key'] ?? '') : $addon_key;
    if ($addon_key === '' || $addon_new_key === '') {
        $addon_refuse('invalid', 'The add-on sent no PIN.');
    }
    [$master, $left] = browserAddonPin($addon, $addon_key);
    if ($left === 0) {
        logAudit('User Account', 'Edit', "The browser add-on in " . escapeSql($addon_name) . " was disconnected after " . BROWSER_ADDON_PIN_TRIES . " wrong PINs");
        userNotifyChange($addon['user_name'], $addon['user_email'], "the browser add-on in $addon_name was disconnected after " . BROWSER_ADDON_PIN_TRIES . ' wrong PINs');
        $addon_refuse('gone', BROWSER_ADDON_PIN_TRIES . ' wrong PINs - this browser has been disconnected. Connect it again with your ITFlow password.');
    }
    if ($left < BROWSER_ADDON_PIN_TRIES) {
        logAudit('User Account', 'PIN Failed', "$session_name typed a wrong PIN in the browser add-on in " . escapeSql($addon_name));
        $addon_refuse('pin', 'That is not the PIN for this browser - ' . $left . ($left === 1 ? ' try' : ' tries') . ' left.', ['left' => $left]);
    }
    if ($master === false) {
        // The right PIN, but its copy of the vault key is from before a re-key that is done with, or from another vault
        browserAddonRemove($session_user_id, $addon['addon_id']);
        $addon_refuse('gone', "ITFlow's credential vault has a new key since this browser was last unlocked - connect it again.");
    }
    if ($addon_action === 'pin' || vaultKeyUnseal($addon['addon_vault'], $addon_key, 'addon') !== $master) {
        browserAddonReseal($addon, $master, $addon_new_key);
    }
    if ($addon_action === 'pin') {
        logAudit('User Account', 'Edit', "$session_name changed the PIN of the browser add-on in " . escapeSql($addon_name));
    }
    $addon_answer(['session' => browserAddonSessionStart($addon, $master)] + $addon_about);
}

// Everything else takes the vault, opened in place of a signed-in session's (vaultSessionMaster())
$master = browserAddonSessionMaster($addon, browserAddonSecret($_POST['session'] ?? ''));
if ($master === false) {
    $addon_refuse('locked', 'Locked - type your PIN.');
}
$addon_vault_key = random_bytes(32);
vaultSessionStore($master, $addon_vault_key);
$_COOKIE['user_encryption_session_key'] = base64_encode($addon_vault_key);

if ($addon_action === 'list') {
    $credentials = browserAddonCredentials();
    $addon_answer(['credentials' => $credentials, 'clients' => browserAddonClients($credentials)] + $addon_about);
}

/** The credential a call names, when this agent can see it - refused otherwise, the same whether it isn't theirs or isn't there. */
$addon_credential = function ($credential_id) use ($addon_refuse) {
    $row = credentialRow($credential_id);
    if (!$row || !empty($row['credential_archived_at']) || (intval($row['credential_client_id']) && !hasClientAccess($row['credential_client_id']))) {
        $addon_refuse('invalid', 'That credential no longer exists.');
    }
    return $row;
};

if ($addon_action === 'password') {
    $row = $addon_credential($_POST['id'] ?? 0);
    if (credentialExternal($row) !== '') {
        $addon_refuse('invalid', "Its password is kept in the client's own vault, not in ITFlow.");
    }
    $password = (string) $row['credential_password'] === '' ? '' : decryptCredentialEntry($row['credential_password']);
    if ($password === false) {
        $addon_refuse('invalid', "That password didn't open - look at it in ITFlow.");
    }
    mysqli_query($mysqli, "UPDATE credentials SET credential_accessed_at = NOW(), credential_updated_at = credential_updated_at WHERE credential_id = " . intval($row['credential_id']));
    browserAddonLogView($row, 'View', $addon_name);
    $addon_answer(['username' => credentialUsername($row), 'password' => $password]);
}

if ($addon_action === 'code') {
    $row = $addon_credential($_POST['id'] ?? 0);
    $seed = credentialOtpSeed(credentialOtpSecret($row['credential_otp_secret']));
    if (!$seed) {
        $addon_refuse('invalid', 'That credential has no 2FA code.');
    }
    browserAddonLogView($row, 'View TOTP', $addon_name);
    $addon_answer(['code' => (string) TokenAuth6238::getTokenCode($seed), 'left' => 30 - time() % 30]);
}

// A login just typed into a site, against the ones kept for it - nothing is shown, so nothing is logged
if ($addon_action === 'check') {
    $username = mb_strtolower(trim((string) ($_POST['username'] ?? '')));
    $password = trim((string) ($_POST['password'] ?? ''));
    $matches = [];
    foreach (array_slice(array_unique(array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? ''))))), 0, 100) as $credential_id) {
        $row = credentialRow($credential_id);
        if (!$row || !empty($row['credential_archived_at']) || (intval($row['credential_client_id']) && !hasClientAccess($row['credential_client_id'])) || credentialExternal($row) !== '') {
            continue;
        }
        $kept = decryptCredentialEntry($row['credential_password']);
        $same = is_string($kept) && $password !== '' && hash_equals($kept, $password);
        if ($username === '' ? $same : mb_strtolower(trim(credentialUsername($row))) === $username) {
            $matches[] = ['id' => $credential_id, 'same' => $same];
        }
    }
    $addon_answer(['matches' => $matches]);
}

if (in_array($addon_action, ['save', 'update'], true) && !credentialCan(2)) {
    $addon_refuse('denied', permissionRefusedText('module_credential', 2, 1));
}

if ($addon_action === 'save') {
    $client_id = intval($_POST['client_id'] ?? 0);
    $client = $client_id ? mysqli_fetch_row(mysqli_query($mysqli, "SELECT client_name FROM clients WHERE client_id = $client_id AND client_archived_at IS NULL")) : null;
    if (!$client || !hasClientAccess($client_id)) {
        $addon_refuse('invalid', 'Pick the client this credential is for.');
    }
    $fields = [];
    foreach (['name', 'username', 'password', 'uri', 'otp_secret', 'note'] as $field) {
        $fields[$field] = (string) ($_POST[$field] ?? '');
    }
    $set = credentialFormSet($fields, $client_id, $error);
    if ($set === null) {
        $addon_refuse('invalid', $error);
    }
    mysqli_query($mysqli, "INSERT INTO credentials SET $set, credential_password_changed_at = NOW(), credential_client_id = $client_id");
    $credential_id = mysqli_insert_id($mysqli);
    logAudit('Credential', 'Create', "$session_name created credential " . escapeSql(trim($fields['name'])) . ' in the browser add-on (' . escapeSql($addon_name) . ')', $client_id, $credential_id);
    $addon_answer(['id' => $credential_id]);
}

if ($addon_action === 'update') {
    $row = $addon_credential($_POST['id'] ?? 0);
    $credential_id = intval($row['credential_id']);
    $password = trim((string) ($_POST['password'] ?? ''));
    if (credentialExternal($row) !== '') {
        $addon_refuse('invalid', "Its password is kept in the client's own vault - change it there.");
    }
    if ($password === '') {
        $addon_refuse('invalid', 'Type the new password.');
    }
    if (checkCredentialLengths(['password' => $password]) !== '') {
        $addon_refuse('invalid', 'The password is too long to store.');
    }
    $sealed = encryptCredentialEntry($password);
    if ($sealed === false) {
        $addon_refuse('locked', 'Locked - type your PIN.');
    }
    $old = (string) $row['credential_password'] === '' ? '' : decryptCredentialEntry($row['credential_password']);
    if ($old !== $password) {
        // The one it had goes under Earlier passwords, as it does when it is changed in ITFlow
        credentialPasswordKeep($row);
        mysqli_query($mysqli, "UPDATE credentials SET credential_password = '" . escapeSql($sealed) . "', credential_password_changed_at = NOW() WHERE credential_id = $credential_id");
        logAudit('Credential', 'Edit', "$session_name edited credential " . escapeSql($row['credential_name']) . ' and changed its password in the browser add-on (' . escapeSql($addon_name) . ')', intval($row['credential_client_id']), $credential_id);
    }
    $addon_answer(['id' => $credential_id]);
}

$addon_refuse('invalid', "This ITFlow doesn't know what the add-on asked for - update ITFlow.");
