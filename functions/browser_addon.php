<?php

/*
 * ITFlow - the browser add-on (database 4.9.6 and 4.9.7, browser_addons): an agent's credentials in
 * Firefox, Chrome and Edge - found by the site they are on, filled in, copied, and saved from a sign-in form.
 *
 * Connecting one. The add-on opens Your account > Security, where the agent types their password and
 * connects the browser (connect_your_browser_addon, agent/user/post/profile.php). That makes a code
 * (browserAddonCode()) that works once, for BROWSER_ADDON_CODE_MINUTES. The add-on takes it from the
 * page, asks for a PIN and trades the code for a token of its own (browserAddonConnect()).
 *
 * What is kept where. The vault key never leaves ITFlow: the add-on is given one username, password or
 * 2FA code at a time, by api/browser/addon.php, which checks the agent's role and clients each call.
 *
 *   - The add-on keeps its token and a random secret. From the secret and the PIN it works out the PIN
 *     key (PBKDF2-SHA256, 32 bytes), which it keeps in memory only while it does.
 *   - browser_addons keeps a digest of the token, and the vault key sealed under the PIN key
 *     (vaultKeySeal()). The database alone opens nothing, and neither does a copied browser profile:
 *     each try at the PIN has to be made here, and the BROWSER_ADDON_PIN_TRIES'th wrong one in a row
 *     disconnects the browser.
 *   - Unlocked, the add-on holds a session secret in memory for up to BROWSER_ADDON_SESSION_HOURS, and
 *     the row a second copy of the vault key sealed under that. Locking it empties both.
 *
 * What ends it: Disconnect, in either place, or by an admin in Admin > Users > Browser Add-on; a new password (userSessionStamp()); and resetting the
 * agent's MFA or archiving them (passkeysForget()). A disabled agent is turned away until enabled again.
 * After the vault is re-keyed, a browser's copy of the old key moves on the next time it is unlocked,
 * as an agent's does at sign-in - one that hasn't been by the time the old key is gone connects again.
 *
 * Where agents get it. Firefox installs a copy Mozilla has signed from any website, so ITFlow comes with
 * one, BROWSER_ADDON_FILE, and hands it out itself (api/browser/install.php), from Your account > Security.
 * Each answer tells the add-on what version that is, and it opens that page to update. Chrome and Edge only
 * take add-ons from their stores, which update them too - their listings' addresses go in the two below.
 * browser_addon/README.md has how to make and sign each.
 */

const BROWSER_ADDON_CODE_MINUTES = 10;
const BROWSER_ADDON_PIN_TRIES = 5;
const BROWSER_ADDON_SESSION_HOURS = 12;
const BROWSER_ADDON_NAME_MAX = 100;
const BROWSER_ADDON_CODE_PREFIX = 'itflow-';
const BROWSER_ADDON_ID = 'browser-addon@itflow.org';
const BROWSER_ADDON_FILE = 'browser_addon/itflow-browser-addon.xpi';
const BROWSER_ADDON_CHROME_STORE = '';
const BROWSER_ADDON_EDGE_STORE = ''; // empty sends Edge to Chrome's, which it can install from too

/** Is browser_addons there yet, as it is now (database update 4.9.7)? */
function browserAddonReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1"));
            $version = (string) ($row[0] ?? '0');
        }
        $ready = version_compare($version, '4.9.7', '>=');
    }
    return $ready;
}

/** The version the add-on says it is, or '' when that isn't one. */
function browserAddonVersion($text) {
    return is_string($text) && preg_match('/^\d{1,5}(\.\d{1,5}){1,3}$/D', $text) ? $text : '';
}

/** The version of the Firefox add-on ITFlow comes with - '' when there is none, or Mozilla hasn't signed it and Firefox wouldn't take it. */
function browserAddonFirefoxVersion() {
    static $version = null;
    if ($version === null) {
        $version = '';
        $file = dirname(__DIR__) . '/' . BROWSER_ADDON_FILE;
        $zip = class_exists('ZipArchive') && is_file($file) ? new ZipArchive() : null;
        if ($zip && $zip->open($file) === true) {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            $signed = $zip->locateName('META-INF/mozilla.rsa') !== false || $zip->locateName('META-INF/cose.sig') !== false;
            if ($signed && ($manifest['browser_specific_settings']['gecko']['id'] ?? '') === BROWSER_ADDON_ID) {
                $version = browserAddonVersion($manifest['version'] ?? '');
            }
            $zip->close();
        }
    }
    return $version;
}

/** Where the browser that is asking gets the add-on - ['browser', 'url', 'store'] - or null when there is nowhere for it yet. */
function browserAddonInstall($user_agent) {
    $user_agent = (string) $user_agent;
    if (preg_match('/Android|Mobile|iPhone|iPad/i', $user_agent)) {
        return null;
    }
    if (str_contains($user_agent, 'Firefox/')) {
        $version = browserAddonFirefoxVersion();
        return $version === '' ? null : ['browser' => 'Firefox', 'url' => '/api/browser/install.php?v=' . $version, 'store' => false];
    }
    $edge = str_contains($user_agent, 'Edg/');
    $store = $edge && BROWSER_ADDON_EDGE_STORE !== '' ? BROWSER_ADDON_EDGE_STORE : BROWSER_ADDON_CHROME_STORE;
    return $store === '' || !str_contains($user_agent, 'Chrome/') ? null : ['browser' => $edge ? 'Edge' : 'Chrome', 'url' => $store, 'store' => true];
}

/** What a browser is called when no name is given - "Firefox on Windows". */
function browserAddonDefaultName($user_agent) {
    $browser = trim(strip_tags(getWebBrowser((string) $user_agent)));
    $os = trim(strip_tags(getOS((string) $user_agent)));
    return ($browser === '-' || $browser === '' ? 'Browser' : $browser) . ($os === '-' || $os === '' ? '' : " on $os");
}

/** Clear out codes nobody used in time, and browsers a new password ended - one agent's, or everyone's. */
function browserAddonsTidy($user_id = 0) {
    global $mysqli;
    $user_id = intval($user_id);
    mysqli_query($mysqli, "DELETE FROM browser_addons WHERE addon_pending = 1 AND addon_created_at < NOW() - INTERVAL " . BROWSER_ADDON_CODE_MINUTES . " MINUTE");
    $sql = mysqli_query($mysqli, "SELECT DISTINCT addon_user_id, user_password FROM browser_addons LEFT JOIN users ON user_id = addon_user_id
        WHERE addon_pending = 0" . ($user_id ? " AND addon_user_id = $user_id" : ''));
    while ($row = mysqli_fetch_assoc($sql)) {
        $stamp = escapeSql(userSessionStamp((string) $row['user_password']));
        mysqli_query($mysqli, "DELETE FROM browser_addons WHERE addon_user_id = " . intval($row['addon_user_id']) . " AND addon_pending = 0 AND addon_stamp <> '$stamp'");
    }
}

/** An agent's connected browsers, last used first. */
function browserAddonList($user_id) {
    global $mysqli;
    if (!browserAddonReady()) {
        return [];
    }
    $user_id = intval($user_id);
    browserAddonsTidy($user_id);
    $rows = [];
    $sql = mysqli_query($mysqli, "SELECT addon_id, addon_name, addon_created_at, addon_used_at, addon_used_ip FROM browser_addons
        WHERE addon_user_id = $user_id AND addon_pending = 0 ORDER BY COALESCE(addon_used_at, addon_created_at) DESC, addon_id DESC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $rows[] = $row;
    }
    return $rows;
}

/** Disconnect one of an agent's browsers - its name, or '' when it was gone already. */
function browserAddonRemove($user_id, $addon_id) {
    global $mysqli;
    $addon_id = intval($addon_id);
    $user_id = intval($user_id);
    if (!browserAddonReady()) {
        return '';
    }
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT addon_name FROM browser_addons WHERE addon_id = $addon_id AND addon_user_id = $user_id"));
    if (!$row) {
        return '';
    }
    mysqli_query($mysqli, "DELETE FROM browser_addons WHERE addon_id = $addon_id AND addon_user_id = $user_id");
    return (string) $row[0];
}

/** Disconnect all of a user's browsers - when their two-step sign-in is reset, they are archived, or their account goes. */
function browserAddonsForget($user_id) {
    global $mysqli;
    if (browserAddonReady()) {
        mysqli_query($mysqli, "DELETE FROM browser_addons WHERE addon_user_id = " . intval($user_id));
    }
}

/*
 * The code that connects a browser, once the agent has typed their password: $master, the vault key,
 * is sealed under it until the add-on trades it in. Only its digest is kept.
 */
function browserAddonCode($user_id, $name, $master) {
    global $mysqli;
    $secret = random_bytes(32);
    $name = mb_substr(trim((string) $name), 0, BROWSER_ADDON_NAME_MAX);
    mysqli_query($mysqli, "INSERT INTO browser_addons SET addon_user_id = " . intval($user_id) . ", addon_name = '" . escapeSql($name !== '' ? $name : 'Browser') . "', addon_pending = 1,
        addon_token = '" . hash('sha256', $secret) . "', addon_vault = '" . escapeSql(vaultKeySeal($master, $secret, 'addon')) . "'");
    return BROWSER_ADDON_CODE_PREFIX . passkeyB64url($secret);
}

/** A key, token or session secret as the add-on sends it - 32 bytes in base64url. '' when it isn't one. */
function browserAddonSecret($text) {
    $bytes = is_string($text) ? passkeyFromB64url($text) : false;
    return is_string($bytes) && strlen($bytes) === 32 ? $bytes : '';
}

/** The browser a code or token belongs to, with its agent - or null. */
function browserAddonRow($secret, $pending = false) {
    global $mysqli;
    if ($secret === '') {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT browser_addons.*, addon_session_expires_at > NOW() AS addon_session_open,
            addon_created_at > NOW() - INTERVAL " . BROWSER_ADDON_CODE_MINUTES . " MINUTE AS addon_code_open,
            user_name, user_email, user_type, user_status, user_archived_at, user_password, user_role_id, role_is_admin" . (serviceAccountsReady() ? ', user_service_account' : '') . "
        FROM browser_addons JOIN users ON user_id = addon_user_id LEFT JOIN user_roles ON role_id = user_role_id
        WHERE addon_token = '" . hash('sha256', $secret) . "' AND addon_pending = " . ($pending ? 1 : 0)));
    if (!$row || ($pending && !intval($row['addon_code_open']))) {
        return null;
    }
    $row['addon_stamp_now'] = userSessionStamp($row['user_password']);
    unset($row['user_password']);
    return $row;
}

/** Why this browser's agent can't use it - '' when they can. Plain text. */
function browserAddonAgentProblem(array $row) {
    if (intval($row['user_type']) !== 1 || $row['user_archived_at'] !== null || !empty($row['user_service_account'])) {
        return 'Your ITFlow account is closed.';
    }
    return intval($row['user_status']) !== 1 ? 'Your ITFlow account is disabled - ask an administrator.' : '';
}

/*
 * Trade a code for a token, once: the vault key goes from under the code to under the PIN key.
 * The new token as the add-on keeps it, or '' when the code was used meanwhile or didn't open it.
 */
function browserAddonConnect(array $row, $code_secret, $pin_key) {
    global $mysqli;
    $master = browserAddonMaster($row['addon_vault'], $code_secret);
    if ($master === false) {
        return '';
    }
    $token = random_bytes(32);
    mysqli_query($mysqli, "UPDATE browser_addons SET addon_pending = 0, addon_token = '" . hash('sha256', $token) . "', addon_stamp = '" . escapeSql($row['addon_stamp_now']) . "',
            addon_vault = '" . escapeSql(vaultKeySeal($master, $pin_key, 'addon')) . "', addon_created_at = NOW()
        WHERE addon_id = " . intval($row['addon_id']) . " AND addon_pending = 1");
    return mysqli_affected_rows($mysqli) === 1 ? passkeyB64url($token) : '';
}

/** The vault key to use from a copy sealed for the add-on - false when it doesn't open, or is no longer the vault's. */
function browserAddonMaster($sealed, $under) {
    $master = vaultKeyUnseal($sealed, $under, 'addon');
    $master = strlen($master) === 16 || vaultKeyIsNew($master) ? vaultKeyCurrent($master) : false;
    return $master !== false && vaultKeyMatches($master) ? $master : false;
}

/*
 * Open the vault with the PIN key. The try is counted before it is made, so tries made at once can't
 * share one, and a right PIN clears the count. [the vault key or false, how many tries are left] -
 * with none left the browser is disconnected.
 */
function browserAddonPin(array $row, $pin_key) {
    global $mysqli;
    $addon_id = intval($row['addon_id']);
    mysqli_query($mysqli, "UPDATE browser_addons SET addon_tries = addon_tries + 1 WHERE addon_id = $addon_id AND addon_tries < " . BROWSER_ADDON_PIN_TRIES);
    $counted = mysqli_affected_rows($mysqli) === 1;
    $tries = mysqli_fetch_row(mysqli_query($mysqli, "SELECT addon_tries FROM browser_addons WHERE addon_id = $addon_id"));
    if ($counted && $tries && $pin_key !== '' && vaultKeyUnseal($row['addon_vault'], $pin_key, 'addon') !== '') {
        mysqli_query($mysqli, "UPDATE browser_addons SET addon_tries = 0 WHERE addon_id = $addon_id");
        return [browserAddonMaster($row['addon_vault'], $pin_key), BROWSER_ADDON_PIN_TRIES];
    }
    $left = $counted && $tries ? max(0, BROWSER_ADDON_PIN_TRIES - intval($tries[0])) : 0;
    if ($left === 0) {
        mysqli_query($mysqli, "DELETE FROM browser_addons WHERE addon_id = $addon_id");
    }
    return [false, $left];
}

/** Seal the vault key under another PIN key - a new PIN, or the vault's new key after a re-key. */
function browserAddonReseal(array $row, $master, $pin_key) {
    global $mysqli;
    mysqli_query($mysqli, "UPDATE browser_addons SET addon_vault = '" . escapeSql(vaultKeySeal($master, $pin_key, 'addon')) . "' WHERE addon_id = " . intval($row['addon_id']));
}

/** Start the unlocked session - its secret, for the add-on to keep in memory. One a browser: unlocking again ends the last. */
function browserAddonSessionStart(array $row, $master) {
    global $mysqli;
    $session = random_bytes(32);
    mysqli_query($mysqli, "UPDATE browser_addons SET addon_session = '" . hash('sha256', $session) . "', addon_session_vault = '" . escapeSql(vaultKeySeal($master, $session, 'addon')) . "',
            addon_session_expires_at = NOW() + INTERVAL " . BROWSER_ADDON_SESSION_HOURS . " HOUR
        WHERE addon_id = " . intval($row['addon_id']));
    return passkeyB64url($session);
}

/** The vault key from an unlocked session - false when it is locked: ended, another one's, or past its hours. */
function browserAddonSessionMaster(array $row, $session) {
    if ($session === '' || !intval($row['addon_session_open'] ?? 0) || !hash_equals((string) $row['addon_session'], hash('sha256', $session))) {
        return false;
    }
    return browserAddonMaster($row['addon_session_vault'], $session);
}

/** Lock it - the session and its copy of the vault key are gone. */
function browserAddonSessionEnd(array $row) {
    global $mysqli;
    mysqli_query($mysqli, "UPDATE browser_addons SET addon_session = '', addon_session_vault = '', addon_session_expires_at = NULL WHERE addon_id = " . intval($row['addon_id']));
}

/** The theme's color, for the add-on's buttons - Admin > Settings > Company details. As css/itflow_custom.css has them. */
function browserAddonAccent($theme) {
    return [
        'black' => '#000000', 'blue' => '#0d6efd', 'cyan' => '#0dcaf0', 'fuchsia' => '#f012be', 'gray' => '#6c757d', 'green' => '#198754', 'indigo' => '#6610f2',
        'lightblue' => '#3c8dbc', 'maroon' => '#d81b60', 'navy' => '#001f3f', 'olive' => '#3d9970', 'orange' => '#fd7e14', 'pink' => '#d63384', 'purple' => '#6f42c1',
        'red' => '#dc3545', 'teal' => '#20c997', 'yellow' => '#ffc107',
    ][(string) $theme] ?? '#0d6efd';
}

/*
 * The credentials this agent can see, for the add-on to find by site and search - names, usernames and
 * addresses, whether there is a 2FA code, and the link of one kept in an external vault. No passwords
 * or 2FA keys: those are asked for one at a time. Archived ones, and archived clients', are left out.
 */
function browserAddonCredentials() {
    global $mysqli;
    $credentials = [];
    $sql = mysqli_query($mysqli, "SELECT credential_id, credential_client_id, credential_name, credential_description, credential_uri, credential_uri_2, credential_username, credential_favorite,
            COALESCE(credential_otp_secret, '') <> '' AS credential_has_otp, " . credentialExternalColumn() . "
        FROM credentials LEFT JOIN clients ON client_id = credential_client_id
        WHERE credential_archived_at IS NULL AND client_archived_at IS NULL" . clientScopeSql('credential_client_id') . "
        ORDER BY credential_favorite DESC, credential_name ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $credentials[] = [
            'id' => intval($row['credential_id']),
            'client' => intval($row['credential_client_id']),
            'name' => (string) $row['credential_name'],
            'about' => (string) $row['credential_description'],
            'username' => credentialUsername($row),
            'sites' => array_values(array_filter([trim((string) $row['credential_uri']), trim((string) $row['credential_uri_2'])], 'strlen')),
            'favorite' => intval($row['credential_favorite']) === 1,
            'otp' => intval($row['credential_has_otp']) === 1,
            'external' => credentialExternal($row),
        ];
    }
    return $credentials;
}

/** The clients this agent can see, by name - [['id', 'name'], ...]. A lead is left out, unless it has one of $credentials (browserAddonCredentials()). */
function browserAddonClients(array $credentials) {
    global $mysqli;
    $clients = [];
    $with = array_unique(array_column($credentials, 'client'));
    $sql = mysqli_query($mysqli, "SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL" . clientNotLeadSql($with) . clientScopeSql('clients.client_id') . " ORDER BY client_name ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $clients[] = ['id' => intval($row['client_id']), 'name' => (string) $row['client_name']];
    }
    return $clients;
}

/** Log a password or 2FA code given to the add-on, as a view on its page is - not again within 5 minutes (agent/ajax.php). */
function browserAddonLogView(array $credential, $action, $browser) {
    global $mysqli, $session_user_id, $session_name;
    $credential_id = intval($credential['credential_id']);
    $what = "$session_name " . ($action === 'View TOTP' ? 'viewed credential TOTP code for ' : 'viewed credential ') . escapeSql($credential['credential_name']) . ' in the browser add-on (' . escapeSql($browser) . ')';
    $recent = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(log_id) FROM logs WHERE log_type = 'Credential' AND log_action = '$action' AND log_user_id = " . intval($session_user_id) . "
        AND log_entity_id = $credential_id AND log_description = '" . logSqlText($what, 1000) . "' AND log_created_at > (NOW() - INTERVAL 5 MINUTE)"));
    if (!intval($recent[0])) {
        logAudit('Credential', $action, $what, intval($credential['credential_client_id']), $credential_id);
    }
}
