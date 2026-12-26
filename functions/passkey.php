<?php

/*
 * ITFlow - signing in with a passkey (database 4.2.2, user_passkeys).
 *
 * Agents add passkeys in Your account > Security, client portal contacts in the portal's Your
 * account - each taking their password, as adding a way in should. A passkey then signs them in
 * on its own, from Sign in with a passkey (or the email box's autofill) on the sign-in page, and
 * counts as two-step sign-in: it is a device they have, unlocked with their PIN, fingerprint or
 * face (user verification is required, every time).
 *
 * The sign-in itself (login_passkey.php): the browser signs a challenge kept in the session, the
 * signature is checked against the passkey's public key here (report-uri/passkeys-php, libs/webauthn),
 * and login.php then signs them in through its usual path, as it does after a two-step code.
 *
 * The vault: an agent's copy of the vault key is sealed by their password, which a passkey sign-in
 * doesn't have. A passkey that supports the PRF extension gives the same secret every time it is
 * used here, and a copy of the vault key sealed by that is kept with it (passkey_vault, AES-256-GCM
 * under HKDF-SHA256 of the secret) - so signing in with it opens the vault too. One that doesn't
 * leaves the vault locked; the agent types their password once to open it (vaultUnlock()). A copy
 * of the vault's key from before a re-key (functions/security.php) is sealed again with the new
 * key the next time the passkey opens the vault (passkeyVaultOpen()).
 *
 * That copy is made when the passkey is added, if the browser gives the secret then - and some
 * don't, though the same passkey gives it at every sign-in after (Windows Hello before Chrome 147,
 * some password managers). So a passkey sign-in that gives the secret, with no copy that opens with
 * it, keeps the secret for the session (passkeySealKeep()) until the vault is opened - by their
 * password, or another passkey - and a copy is sealed to it then (passkeySealKept()). A sign-in
 * that didn't bring the secret (a phone's QR code, some autofill) can be followed by Unlock with a
 * passkey, which asks for one of theirs that opens the vault (vaultUnlockPasskey()).
 *
 * A hardware security key can be an agent's second step instead (database 4.9.5, passkey_second_step):
 * tapped after their password, in place of the code from their authenticator app. It takes only a tap -
 * no PIN - so it never signs them in by itself, and it is there only while MFA is on, with the app as
 * the way in when the key isn't to hand. A passkey of theirs can be used for the second step too
 * (passkeySecondStepOptions(), passkeySecondStep()).
 *
 * Passkeys are made for this install's address (config_base_url) - one made for another address
 * doesn't work here, and moving ITFlow to a new address means adding them again.
 */

require_once __DIR__ . '/../libs/webauthn/src/WebAuthn.php';

const PASSKEY_CHALLENGE_SECONDS = 300;
// A passkey's copy of a 256-bit vault key - and of one from setup, before the vault is re-keyed (functions/security.php)
const PASSKEY_VAULT_FORMAT = 'pk2:';
const PASSKEY_VAULT_FORMAT_V1 = 'pk1:';
const PASSKEY_PER_USER = 20;
// Said when one was made without checking the person - a security key with no PIN, in a browser that uses it with a touch alone
const PASSKEY_NEEDS_PIN = 'Your security key has no PIN set, or wasn\'t asked for it, so it can\'t be added. Set a PIN on it - with its maker\'s app, such as Yubico Authenticator - then add it again.';
const PASSKEY_NAME_MAX = 60;
const PASSKEY_SEAL_COOKIE = 'passkey_seal_key';

/*
 * Whether the database has passkeys yet (4.2.2), and security keys (4.9.5), and whether they can be used to sign in -
 * always, once it has (a switch in Admin > Settings > Security until 4.4.8). Read here rather than with every page's settings, so pages
 * still open before the update that adds them.
 */
function passkeySettings() {
    global $mysqli;
    static $settings = null;
    if ($settings === null) {
        $version = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1"))[0] ?? '0');
        $ready = version_compare($version, '4.2.2', '>=');
        $settings = ['ready' => $ready, 'on' => $ready && !settingsFoldedOff('config_login_passkeys'),
            'keys' => version_compare($version, '4.9.5', '>=')];
    }
    return $settings;
}

function passkeysReady() {
    return passkeySettings()['ready'];
}

function passkeysOn() {
    return passkeySettings()['on'];
}

/** Whether an agent can have a security key as their second step. */
function securityKeysOn() {
    return passkeysOn() && passkeySettings()['keys'];
}

/** SQL leaving security keys out of a user's passkeys - they don't sign anyone in by themselves. */
function passkeyOnlySql() {
    return passkeySettings()['keys'] ? ' AND passkey_second_step = 0' : '';
}

/** What one is called - a passkey, or a security key for the second step. */
function passkeyWord(array $passkey) {
    return intval($passkey['passkey_second_step'] ?? 0) ? 'security key' : 'passkey';
}

function passkeyB64url($binary) {
    return rtrim(strtr(base64_encode((string) $binary), '+/', '-_'), '=');
}

/** Bytes from base64url - false when it isn't. */
function passkeyFromB64url($text) {
    $text = (string) $text;
    if ($text === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $text)) {
        return false;
    }
    return base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
}

/**
 * Who the passkeys are for - this install's address: the name the RP ID is (its host), the origins
 * a browser may sign from (https, or http on localhost, the only place a browser allows it), and
 * the address to name when someone is somewhere else.
 */
function passkeyRp() {
    global $config_base_url, $config_app_name;
    $base = preg_replace('#^https?://#i', '', trim((string) $config_base_url));
    $parts = parse_url('https://' . $base);
    $host = strtolower((string) ($parts['host'] ?? ''));
    $port = isset($parts['port']) ? ':' . intval($parts['port']) : '';
    $origins = ["https://$host$port"];
    if ($host === 'localhost') {
        $origins[] = "http://$host$port";
    }
    $name = trim((string) ($config_app_name ?? '')) !== '' ? (string) $config_app_name : 'ITFlow';
    return ['id' => $host, 'origins' => $origins, 'name' => $name, 'address' => "https://$host$port"];
}

function passkeyWebAuthn() {
    $rp = passkeyRp();
    return new \ReportUri\Passkeys\WebAuthn($rp['name'], $rp['id'], true);
}

/** The salt the PRF extension is asked to sign - the same for every passkey here; the secret it gives is each passkey's own. */
function passkeyPrfSalt() {
    return hash('sha256', 'ITFlow passkey vault key', true);
}

/** A new challenge for $purpose (sign_in, second_step, create, create_key, unlock), kept in the session - replacing any before it. */
function passkeyChallenge($purpose, $user_id = 0) {
    $challenge = random_bytes(32);
    $_SESSION['passkey_challenge'] = ['value' => passkeyB64url($challenge), 'purpose' => $purpose, 'user_id' => intval($user_id), 'created' => time()];
    return passkeyB64url($challenge);
}

/** The session's challenge for $purpose, used up - false when there is none, or it ran out. */
function passkeyChallengeTake($purpose, $user_id = 0) {
    $kept = $_SESSION['passkey_challenge'] ?? null;
    unset($_SESSION['passkey_challenge']);
    if (!is_array($kept) || ($kept['purpose'] ?? '') !== $purpose || intval($kept['user_id'] ?? 0) !== intval($user_id)
        || time() - intval($kept['created'] ?? 0) > PASSKEY_CHALLENGE_SECONDS) {
        return false;
    }
    return passkeyFromB64url($kept['value'] ?? '');
}

/** What the sign-in page asks the browser for - any passkey made for this address (the browser offers the person theirs). */
function passkeySignInOptions() {
    $rp = passkeyRp();
    return [
        'challenge' => passkeyChallenge('sign_in'),
        'rpId' => $rp['id'],
        'timeout' => 120000,
        'userVerification' => 'required',
        'allowCredentials' => [],
        'extensions' => ['prf' => ['eval' => ['first' => passkeyB64url(passkeyPrfSalt())]]],
        'address' => $rp['address'],
    ];
}

/** The random id a user's passkeys are made for - made the first time it is needed. */
function passkeyUserHandle($user_id) {
    global $mysqli;
    $user_id = intval($user_id);
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_passkey_handle FROM users WHERE user_id = $user_id"));
    $handle = (string) ($row[0] ?? '');
    if ($handle === '') {
        $handle = passkeyB64url(random_bytes(32));
        mysqli_query($mysqli, "UPDATE users SET user_passkey_handle = '" . escapeSql($handle) . "' WHERE user_id = $user_id AND (user_passkey_handle IS NULL OR user_passkey_handle = '')");
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_passkey_handle FROM users WHERE user_id = $user_id"));
        $handle = (string) ($row[0] ?? $handle);
    }
    return $handle;
}

/** Browser descriptors of these passkeys (passkeyList() rows) - for the ones it may use, or may not make again. */
function passkeyDescriptors(array $passkeys) {
    $items = [];
    foreach ($passkeys as $passkey) {
        $item = ['type' => 'public-key', 'id' => $passkey['passkey_credential_id']];
        if ($passkey['passkey_transports'] !== '') {
            $item['transports'] = explode(',', $passkey['passkey_transports']);
        }
        $items[] = $item;
    }
    return $items;
}

/**
 * What adding a passkey asks the browser for - one made for this user, and not one of theirs already here. A device that is
 * their security key can still be given a passkey, but not the other way round: a passkey does for the second step already.
 */
function passkeyCreateOptions($user_id, $email, $name) {
    $rp = passkeyRp();
    $passkeys = array_values(array_filter(passkeyList($user_id), function ($passkey) { return !intval($passkey['passkey_second_step']); }));
    return [
        'challenge' => passkeyChallenge('create', $user_id),
        'rp' => ['id' => $rp['id'], 'name' => $rp['name']],
        'user' => ['id' => passkeyUserHandle($user_id), 'name' => (string) $email, 'displayName' => (string) $name],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'timeout' => 120000,
        'attestation' => 'none',
        'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
        'excludeCredentials' => passkeyDescriptors($passkeys),
        'extensions' => ['credProps' => true, 'prf' => ['eval' => ['first' => passkeyB64url(passkeyPrfSalt())]]],
        'address' => $rp['address'],
        'needs_pin' => PASSKEY_NEEDS_PIN,
    ];
}

/** What adding a security key asks the browser for - a hardware key, with a tap and no PIN, for the second step only. */
function securityKeyCreateOptions($user_id, $email, $name) {
    $options = passkeyCreateOptions($user_id, $email, $name);
    unset($options['extensions'], $options['needs_pin']);
    return array_merge($options, [
        'challenge' => passkeyChallenge('create_key', $user_id),
        'authenticatorSelection' => ['authenticatorAttachment' => 'cross-platform', 'residentKey' => 'discouraged', 'requireResidentKey' => false, 'userVerification' => 'discouraged'],
        'excludeCredentials' => passkeyDescriptors(passkeyList($user_id)),
    ]);
}

/** What the second step asks the browser for - a tap on one of $user_id's security keys, or a passkey of theirs. Null when they have neither. */
function passkeySecondStepOptions($user_id) {
    $passkeys = passkeyList($user_id);
    if (!$passkeys) {
        return null;
    }
    $rp = passkeyRp();
    return [
        'challenge' => passkeyChallenge('second_step', $user_id),
        'rpId' => $rp['id'],
        'timeout' => 120000,
        'userVerification' => 'discouraged',
        'allowCredentials' => passkeyDescriptors($passkeys),
        'address' => $rp['address'],
    ];
}

/** Check a security key or passkey used for $user_id's second step ($post as passkeyVerify()). [its passkeyWord() and name, or ''; why not, for the log]. */
function passkeySecondStep($user_id, array $post) {
    [$passkey, $why] = securityKeysOn() ? passkeyVerify($post, 'second_step', $user_id) : [false, 'security keys can\'t be used yet'];
    return [$passkey ? 'a ' . passkeyWord($passkey) . ' (' . $passkey['passkey_name'] . ')' : '', $why];
}

/** Whether the browser signed from this install's own address - exactly, not just a name ending in it. */
function passkeyOriginOk($client_data_json) {
    $client_data = json_decode((string) $client_data_json, true);
    return is_array($client_data) && in_array((string) ($client_data['origin'] ?? ''), passkeyRp()['origins'], true);
}

/** A user's passkeys and security keys (passkey_second_step), newest first. */
function passkeyList($user_id) {
    global $mysqli;
    $rows = [];
    $sql = mysqli_query($mysqli, "SELECT passkey_id, passkey_name, passkey_credential_id, passkey_transports, passkey_synced, passkey_vault <> '' AS passkey_opens_vault,
        " . (passkeySettings()['keys'] ? '' : '0 AS ') . "passkey_second_step, passkey_created_at, passkey_used_at FROM user_passkeys WHERE passkey_user_id = " . intval($user_id) . " ORDER BY passkey_created_at DESC, passkey_id DESC");
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $rows[] = $row;
    }
    return $rows;
}

/** How many passkeys a user has to sign in with - not counting security keys. */
function passkeyCount($user_id) {
    global $mysqli;
    $sql = mysqli_query($mysqli, "SELECT COUNT(*) FROM user_passkeys WHERE passkey_user_id = " . intval($user_id) . passkeyOnlySql());
    return $sql ? intval(mysqli_fetch_row($sql)[0]) : 0;
}

/** Rename one of a user's passkeys - [what it was called, what it is now, its passkeyWord()], or false when it isn't theirs or there is no name. */
function passkeyRename($user_id, $passkey_id, $name) {
    global $mysqli;
    $passkey = array_column(passkeyList($user_id), null, 'passkey_id')[intval($passkey_id)] ?? null;
    $name = mb_substr(trim(strip_tags(is_scalar($name) ? (string) $name : '')), 0, PASSKEY_NAME_MAX);
    if (!$passkey || $name === '') {
        return false;
    }
    mysqli_query($mysqli, "UPDATE user_passkeys SET passkey_name = '" . escapeSql($name) . "' WHERE passkey_id = " . intval($passkey['passkey_id']));
    return [(string) $passkey['passkey_name'], $name, passkeyWord($passkey)];
}

/** Take away one of a user's passkeys - [its name, its passkeyWord()] when it was theirs, false when it wasn't. */
function passkeyDelete($user_id, $passkey_id) {
    global $mysqli;
    $user_id = intval($user_id);
    $passkey_id = intval($passkey_id);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM user_passkeys WHERE passkey_id = $passkey_id AND passkey_user_id = $user_id"));
    if (!$row) {
        return false;
    }
    mysqli_query($mysqli, "DELETE FROM user_passkeys WHERE passkey_id = $passkey_id AND passkey_user_id = $user_id");
    return [(string) $row['passkey_name'], passkeyWord($row)];
}

/** Take away an agent's security keys - with MFA off, there is no second step for them to be. */
function securityKeysForget($user_id) {
    global $mysqli;
    if (passkeySettings()['keys']) {
        mysqli_query($mysqli, "DELETE FROM user_passkeys WHERE passkey_user_id = " . intval($user_id) . " AND passkey_second_step = 1");
    }
}

/** Take away all of a user's passkeys, security keys and connected browsers - when two-step sign-in is reset, they are archived, or their account goes. How many passkeys. */
function passkeysForget($user_id) {
    global $mysqli;
    $user_id = intval($user_id);
    $count = passkeyCount($user_id);
    mysqli_query($mysqli, "DELETE FROM user_passkeys WHERE passkey_user_id = $user_id");
    browserAddonsForget($user_id);
    return $count;
}

/** A name for a new passkey when none is given - the device it is being added on. */
function passkeyDefaultName($user_agent) {
    $name = trim(strip_tags(userDeviceHtml((string) $user_agent)));
    return $name === '' || $name === 'Unknown device' ? 'Passkey' : mb_substr($name, 0, PASSKEY_NAME_MAX);
}

/** The vault key, sealed by a passkey's PRF secret - bound to that passkey (its credential hash). */
function passkeySealVault($master, $prf, $credential_hash) {
    $format = vaultKeyIsNew($master) ? PASSKEY_VAULT_FORMAT : PASSKEY_VAULT_FORMAT_V1;
    $key = hash_hkdf('sha256', (string) $prf, 32, 'ITFlow vault key', '');
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt((string) $master, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $format . $credential_hash);
    return $format . base64_encode($nonce . $tag . $ciphertext);
}

/** The vault key from a passkey's sealed copy and its PRF secret, as it was sealed - false when it doesn't open. */
function passkeyOpenVault($sealed, $prf, $credential_hash) {
    $sealed = (string) $sealed;
    $format = substr($sealed, 0, 4);
    if (($format !== PASSKEY_VAULT_FORMAT && $format !== PASSKEY_VAULT_FORMAT_V1) || strlen((string) $prf) < 16) {
        return false;
    }
    $raw = base64_decode(substr($sealed, 4), true);
    if ($raw === false || strlen($raw) < 29) {
        return false;
    }
    $key = hash_hkdf('sha256', (string) $prf, 32, 'ITFlow vault key', '');
    $master = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $format . $credential_hash);
    return is_string($master) && $master !== '' ? $master : false;
}

/*
 * The vault key to use from a passkey's copy ($passkey: its user_passkeys row) and the PRF secret
 * it gave - false when it doesn't open. A copy of the key from before a re-key gives the new one
 * (vaultKeyCurrent()) and is sealed again with it - checked to open, and only over the copy read.
 */
function passkeyVaultOpen(array $passkey, $prf) {
    global $mysqli;
    $sealed = (string) ($passkey['passkey_vault'] ?? '');
    $hash = (string) ($passkey['passkey_credential_hash'] ?? '');
    $opened = passkeyOpenVault($sealed, $prf, $hash);
    $master = vaultKeyCurrent($opened);
    if ($master === false || $master === $opened) {
        return $master;
    }
    $resealed = passkeySealVault($master, $prf, $hash);
    if (passkeyOpenVault($resealed, $prf, $hash) === $master) {
        mysqli_query($mysqli, "UPDATE user_passkeys SET passkey_vault = '" . escapeSql($resealed) . "'
            WHERE passkey_id = " . intval($passkey['passkey_id'] ?? 0) . " AND passkey_vault = BINARY '" . escapeSql($sealed) . "'");
        if (mysqli_affected_rows($mysqli) > 0) {
            vaultRekeyFinishIfDone($master);
        }
    }
    return $master;
}

/**
 * Add a passkey for a user, from what the browser made ($post: client_data, attestation, transports,
 * prf - all base64url but transports) - checked against the challenge given them, this address,
 * and that it verified the person. $master is the vault key, for an agent, to seal with the
 * passkey's PRF secret when it gave one. With $second_step it is a security key, made with a tap
 * alone, for the second step only. [passkey id or false, message].
 */
function passkeyRegister($user_id, $name, array $post, $master = null, $second_step = false) {
    global $mysqli;
    $user_id = intval($user_id);
    $what = $second_step ? 'security key' : 'passkey';
    $challenge = passkeyChallengeTake($second_step ? 'create_key' : 'create', $user_id);
    if ($challenge === false) {
        return [false, "That took too long - add the $what again."];
    }
    if (count(passkeyList($user_id)) >= PASSKEY_PER_USER) {
        return [false, 'You have ' . PASSKEY_PER_USER . ' passkeys and security keys already - remove one you no longer use first.'];
    }
    $client_data = passkeyFromB64url($post['client_data'] ?? '');
    $attestation = passkeyFromB64url($post['attestation'] ?? '');
    if ($client_data === false || $attestation === false) {
        return [false, "The browser did not send a $what - add it again."];
    }
    if (!passkeyOriginOk($client_data)) {
        return [false, ucfirst($what) . 's are added at ' . passkeyRp()['address'] . ' - open ITFlow there and add it again.'];
    }
    try {
        $made = passkeyWebAuthn()->processCreate($client_data, $attestation, $challenge, !$second_step, true);
    } catch (\Throwable $e) {
        return [false, $e->getCode() === \ReportUri\Passkeys\WebAuthnException::USER_VERIFICATED ? PASSKEY_NEEDS_PIN : "That $what could not be checked (" . $e->getMessage() . ') - add it again.'];
    }
    $credential_id = (string) $made->credentialId;
    $hash = hash('sha256', $credential_id);
    if (mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM user_passkeys WHERE passkey_credential_hash = '$hash'"))) {
        return [false, "That $what is already added."];
    }

    $transports = [];
    foreach (explode(',', (string) ($post['transports'] ?? '')) as $transport) {
        $transport = trim($transport);
        if (preg_match('/^[a-z-]{2,20}$/', $transport) && !in_array($transport, $transports, true)) {
            $transports[] = $transport;
        }
    }
    $vault = '';
    $prf = passkeyFromB64url($post['prf'] ?? '');
    if (is_string($master) && $master !== '' && $prf !== false && strlen($prf) >= 32) {
        $vault = passkeySealVault($master, $prf, $hash);
        if (passkeyOpenVault($vault, $prf, $hash) !== $master) {
            $vault = '';
        }
    }
    $aaguid = '';
    if (is_string($made->AAGUID ?? null) && strlen($made->AAGUID) === 16 && trim($made->AAGUID, "\0") !== '') {
        $aaguid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($made->AAGUID), 4));
    }
    $name = mb_substr(trim((string) $name), 0, PASSKEY_NAME_MAX);

    mysqli_query($mysqli, "INSERT INTO user_passkeys SET passkey_user_id = $user_id, passkey_name = '" . escapeSql($name !== '' ? $name : 'Passkey') . "',
        passkey_credential_id = '" . escapeSql(passkeyB64url($credential_id)) . "', passkey_credential_hash = '$hash',
        passkey_public_key = '" . escapeSql((string) $made->credentialPublicKey) . "', passkey_sign_count = " . max(0, intval($made->signatureCounter ?? 0)) . ",
        passkey_aaguid = '$aaguid', passkey_transports = '" . escapeSql(implode(',', $transports)) . "',
        passkey_synced = " . (!empty($made->isBackupEligible) ? 1 : 0) . ", passkey_vault = '" . escapeSql($vault) . "'" . ($second_step ? ', passkey_second_step = 1' : ''));
    return [intval(mysqli_insert_id($mysqli)), $vault !== '' ? 'opens' : 'added'];
}

/**
 * Check a passkey sign-in ($post: id, client_data, authenticator_data, signature, user_handle - base64url)
 * against the challenge given this session, the passkey's public key, this address, and that the
 * person was verified. [the passkey and its user, or false; why not, for the log; the user it was, if known].
 */
function passkeyVerifySignIn(array $post) {
    return passkeyVerify($post, 'sign_in');
}

/**
 * Check a passkey's answer to the challenge given this session for $purpose - sign_in (any passkey
 * added here), unlock (one of $user_id's), or second_step (one of theirs, or a security key, after their
 * password - the one that takes a tap alone, without checking the person). As passkeyVerifySignIn().
 */
function passkeyVerify(array $post, $purpose, $user_id = 0) {
    global $mysqli;
    $user_id = intval($user_id);
    $challenge = passkeyChallengeTake($purpose, $user_id);
    if ($challenge === false) {
        return [false, 'the sign-in took too long', $user_id];
    }
    $id = passkeyFromB64url($post['id'] ?? '');
    $client_data = passkeyFromB64url($post['client_data'] ?? '');
    $authenticator_data = passkeyFromB64url($post['authenticator_data'] ?? '');
    $signature = passkeyFromB64url($post['signature'] ?? '');
    if ($id === false || $client_data === false || $authenticator_data === false || $signature === false) {
        return [false, 'the browser sent no passkey', $user_id];
    }
    $hash = hash('sha256', $id);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_passkeys.*, users.user_id, users.user_email, users.user_name, users.user_type, users.user_passkey_handle
        FROM user_passkeys JOIN users ON users.user_id = user_passkeys.passkey_user_id WHERE passkey_credential_hash = '$hash'"));
    if (!$row) {
        return [false, 'the passkey is not one added here - it may have been removed', $user_id];
    }
    if ($user_id && intval($row['user_id']) !== $user_id) {
        return [false, 'the passkey is someone else\'s', $user_id];
    }
    if ($purpose !== 'second_step' && passkeyWord($row) !== 'passkey') {
        return [false, 'it is a security key, for use after their password', intval($row['user_id'])];
    }
    $user_id = intval($row['user_id']);
    $handle = passkeyFromB64url($post['user_handle'] ?? '');
    if ($handle !== false && !hash_equals(passkeyB64url($handle), (string) $row['user_passkey_handle'])) {
        return [false, 'the passkey is not this account\'s', $user_id];
    }
    if (!passkeyOriginOk($client_data)) {
        return [false, 'the browser was not at ' . passkeyRp()['address'], $user_id];
    }
    try {
        passkeyWebAuthn()->processGet($client_data, $authenticator_data, $signature, $row['passkey_public_key'], $challenge, intval($row['passkey_sign_count']), $purpose !== 'second_step', true);
    } catch (\Throwable $e) {
        return [false, 'the passkey did not check out (' . $e->getMessage() . ')', $user_id];
    }
    // The signature count, when the passkey keeps one (synced ones don't - always 0)
    $count = strlen($authenticator_data) >= 37 ? unpack('N', substr($authenticator_data, 33, 4))[1] : 0;
    mysqli_query($mysqli, "UPDATE user_passkeys SET passkey_used_at = NOW()" . ($count > 0 ? ", passkey_sign_count = " . intval($count) : '') . "
        WHERE passkey_id = " . intval($row['passkey_id']));
    return [$row, '', $user_id];
}

/** The passkeys card's details for one - when added and last used, and what it does. Raw in, HTML out. */
function passkeyMetaHtml(array $passkey, $vault = true) {
    $bits = ['Added ' . escapeHtml(date('M j, Y', strtotime($passkey['passkey_created_at'])))];
    $bits[] = $passkey['passkey_used_at'] ? 'used <span title="' . formatDateTime($passkey['passkey_used_at']) . '">' . escapeHtml(timeAgo($passkey['passkey_used_at'])) . '</span>' : 'not used yet';
    if (intval($passkey['passkey_synced'])) {
        $bits[] = 'synced between your devices';
    }
    if ($vault) {
        $bits[] = intval($passkey['passkey_opens_vault']) ? 'opens your credentials' : 'credentials take your password';
    }
    return implode(' · ', $bits);
}

/* ------------------------------------------------------------ The vault, after a passkey sign-in that didn't open it */

/**
 * Is this agent's vault locked - they have a copy of the vault key, but this session's vault
 * doesn't open (a passkey sign-in that couldn't open it)? Unlocked with their password (vaultUnlock()),
 * or a passkey of theirs that opens it (vaultUnlockPasskey()).
 */
function vaultLocked() {
    global $mysqli, $session_user_id;
    static $locked = null;
    if ($locked !== null) {
        return $locked;
    }
    $user_id = intval($session_user_id ?? 0);
    if (!$user_id || vaultSessionOpens()) {
        return $locked = false;
    }
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_specific_encryption_ciphertext FROM users WHERE user_id = $user_id AND user_type = 1"));
    return $locked = trim((string) ($row[0] ?? '')) !== '';
}

/*
 * Their password, for adding a passkey or unlocking the vault - five wrong ones in ten minutes and
 * it waits (each logged, as Login / Password Failed). [ok, message, the user's row].
 */
function passkeyPasswordCheck($user_id, #[\SensitiveParameter] $password, $for) {
    global $mysqli;
    $user_id = intval($user_id);
    $failed = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(log_id) FROM logs WHERE log_user_id = $user_id AND log_type IN ('Login', 'Client Login')
        AND log_action = 'Password Failed' AND log_created_at > (NOW() - INTERVAL 10 MINUTE)"));
    if (intval($failed[0] ?? 0) >= 5) {
        return [false, 'Too many wrong passwords - wait 10 minutes and try again.', null];
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_id, user_name, user_email, user_type, user_password, user_specific_encryption_ciphertext FROM users WHERE user_id = $user_id"));
    if (!$row || (string) $password === '' || !password_verify((string) $password, (string) $row['user_password'])) {
        $client_id = 0;
        if ($row && intval($row['user_type']) === 2) {
            $client_id = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT contact_client_id FROM contacts WHERE contact_user_id = $user_id"))[0] ?? 0);
        }
        logAudit($row && intval($row['user_type']) === 2 ? 'Client Login' : 'Login', 'Password Failed', escapeSql(($row['user_name'] ?? 'Someone') . " typed a wrong password to $for"), $client_id, $user_id);
        return [false, 'That is not your password.', null];
    }
    return [true, '', $row];
}

/** Open a locked vault with the agent's password - sealing it to a passkey kept for that (passkeySealKept()). [ok, message]. */
function vaultUnlock($user_id, #[\SensitiveParameter] $password) {
    [$ok, $message, $row] = passkeyPasswordCheck($user_id, $password, 'unlock their credentials');
    if (!$ok) {
        return [false, $message];
    }
    if (intval($row['user_type']) !== 1 || !vaultSignIn(intval($user_id), $row['user_specific_encryption_ciphertext'], $password)) {
        return [false, 'Your copy of the vault key did not open - ask an administrator to set your password again.'];
    }
    // The vault key vaultSignIn() just opened - remembered from there, not worked out again
    $sealed = passkeySealKept($user_id, decryptUserSpecificKey($row['user_specific_encryption_ciphertext'], $password));
    logAudit('Login', 'Unlock', escapeSql($row['user_name']) . ' unlocked their credentials with their password'
        . ($sealed !== '' ? ' - their passkey (' . escapeSql($sealed) . ') opens them from now on' : ''), 0, intval($user_id));
    return [true, ''];
}

/*
 * Open a locked vault with a passkey (Unlock, js/passkey.js) - one of theirs with a copy of the vault
 * key, and the PRF secret it gives. One whose copy doesn't open with the secret it gave keeps that
 * secret, for their password to seal a copy that does (passkeySealKept()). [ok, message].
 */
function vaultUnlockPasskey($user_id, array $post) {
    global $mysqli;
    $user_id = intval($user_id);
    [$passkey, $why] = passkeyVerify($post, 'unlock', $user_id);
    if (!$passkey) {
        $name = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_name FROM users WHERE user_id = $user_id"))[0] ?? 'Someone');
        logAudit('Login', 'Unlock Failed', escapeSql("$name couldn't unlock their credentials with a passkey - $why"), 0, $user_id);
        return [false, str_starts_with($why, 'the sign-in took too long') ? 'That took too long - try again.'
            : 'That passkey didn\'t unlock them - try again, or type your password.'];
    }
    $prf = passkeyFromB64url($post['prf'] ?? '');
    if ($prf === false || strlen($prf) < 32) {
        return [false, 'Your passkey didn\'t give what opens your credentials in this browser - type your password instead.'];
    }
    $master = $passkey['passkey_vault'] !== '' ? passkeyVaultOpen($passkey, $prf) : false;
    if ($master === false) {
        passkeySealKeep($passkey, $prf);
        return [false, 'That passkey didn\'t open them - type your password, and it will from your next sign-in.'];
    }
    generateUserSessionKey($master);
    $sealed = passkeySealKept($user_id, $master);
    logAudit('Login', 'Unlock', escapeSql($passkey['user_name']) . ' unlocked their credentials with a passkey (' . escapeSql($passkey['passkey_name']) . ')'
        . ($sealed !== '' ? ' - their passkey (' . escapeSql($sealed) . ') opens them from now on' : ''), 0, $user_id);
    return [true, ''];
}

/** What Unlock asks the browser for - one of $user_id's passkeys that opens the vault, and its PRF secret. Null when none of theirs does. */
function passkeyUnlockOptions($user_id) {
    global $mysqli;
    $allow = [];
    $sql = mysqli_query($mysqli, "SELECT passkey_credential_id, passkey_transports FROM user_passkeys WHERE passkey_user_id = " . intval($user_id) . " AND passkey_vault <> ''");
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $item = ['type' => 'public-key', 'id' => $row['passkey_credential_id']];
        if ($row['passkey_transports'] !== '') {
            $item['transports'] = explode(',', $row['passkey_transports']);
        }
        $allow[] = $item;
    }
    if (!$allow) {
        return null;
    }
    $rp = passkeyRp();
    return [
        'challenge' => passkeyChallenge('unlock', $user_id),
        'rpId' => $rp['id'],
        'timeout' => 120000,
        'userVerification' => 'required',
        'allowCredentials' => $allow,
        'extensions' => ['prf' => ['eval' => ['first' => passkeyB64url(passkeyPrfSalt())]]],
        'address' => $rp['address'],
    ];
}

/** How many of $user_id's passkeys open the vault - for Unlock to offer them. 0 while passkeys are off or not in the database yet. */
function passkeyVaultCount($user_id) {
    global $mysqli;
    if (!passkeysReady() || !passkeysOn()) {
        return 0;
    }
    $sql = mysqli_query($mysqli, "SELECT COUNT(*) FROM user_passkeys WHERE passkey_user_id = " . intval($user_id) . " AND passkey_vault <> ''");
    return $sql ? intval(mysqli_fetch_row($sql)[0]) : 0;
}

/*
 * A passkey's PRF secret, kept for this session until the vault opens (passkeySealKept()) - from a
 * sign-in (login_passkey.php) or Unlock that gave it, where the passkey has no copy of the vault key
 * that opens with it. Encrypted, with its key in a cookie, as the vault session is (generateUserSessionKey()),
 * so neither the session store nor the browser has it alone.
 */
function passkeySealKeep(array $passkey, #[\SensitiveParameter] $prf) {
    $key = random_bytes(32);
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt((string) $prf, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, 'ITFlow passkey seal');
    $_SESSION['passkey_seal'] = [
        'user_id' => intval($passkey['passkey_user_id']),
        'passkey_id' => intval($passkey['passkey_id']),
        'hash' => (string) $passkey['passkey_credential_hash'],
        'name' => (string) $passkey['passkey_name'],
        'secret' => base64_encode($nonce . $tag . $ciphertext),
    ];
    passkeySealCookie(base64_encode($key));
}

/** The name of the passkey whose secret is kept for $user_id, waiting for the vault to open - '' when there is none. */
function passkeySealPending($user_id) {
    $kept = $_SESSION['passkey_seal'] ?? null;
    return is_array($kept) && intval($kept['user_id'] ?? 0) === intval($user_id) && !empty($_COOKIE[PASSKEY_SEAL_COOKIE]) ? (string) $kept['name'] : '';
}

/*
 * The vault just opened with $master, the vault key: seal a copy of it to the passkey kept for that
 * (passkeySealKeep()), so the passkey opens the vault itself from then on - checked to open before
 * it is written. The kept secret is dropped either way. The passkey's name, or '' when nothing was sealed.
 */
function passkeySealKept($user_id, #[\SensitiveParameter] $master) {
    global $mysqli;
    $kept = $_SESSION['passkey_seal'] ?? null;
    $key = base64_decode((string) ($_COOKIE[PASSKEY_SEAL_COOKIE] ?? ''), true);
    unset($_SESSION['passkey_seal']);
    if (isset($_COOKIE[PASSKEY_SEAL_COOKIE])) {
        passkeySealCookie('');
    }
    if (!is_array($kept) || intval($kept['user_id'] ?? 0) !== intval($user_id) || !is_string($master) || strlen($master) < 16 || !is_string($key) || strlen($key) !== 32) {
        return '';
    }
    $raw = base64_decode((string) ($kept['secret'] ?? ''), true);
    $prf = is_string($raw) && strlen($raw) > 28
        ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'ITFlow passkey seal') : false;
    if (!is_string($prf) || strlen($prf) < 32) {
        return '';
    }
    $hash = (string) $kept['hash'];
    $sealed = passkeySealVault($master, $prf, $hash);
    if (passkeyOpenVault($sealed, $prf, $hash) !== $master) {
        return '';
    }
    mysqli_query($mysqli, "UPDATE user_passkeys SET passkey_vault = '" . escapeSql($sealed) . "'
        WHERE passkey_id = " . intval($kept['passkey_id']) . " AND passkey_user_id = " . intval($user_id) . " AND passkey_credential_hash = '" . escapeSql($hash) . "'");
    return mysqli_affected_rows($mysqli) > 0 ? (string) $kept['name'] : '';
}

/** The cookie with the key to a kept secret (passkeySealKeep()) - set as the vault session's is (generateUserSessionKey()), or cleared with ''. */
function passkeySealCookie($value) {
    global $config_https_only;
    if (!isset($config_https_only)) {
        include __DIR__ . '/../config.php';
    }
    $options = ['path' => '/', 'httponly' => true, 'expires' => $value === '' ? time() - 3600 : 0];
    if ($config_https_only) {
        $options += ['secure' => true, 'samesite' => 'None'];
    } else {
        $options['samesite'] = 'Lax';
    }
    if (!headers_sent()) {
        setcookie(PASSKEY_SEAL_COOKIE, (string) $value, $options);
    }
    if ($value === '') {
        unset($_COOKIE[PASSKEY_SEAL_COOKIE]);
    }
}

/*
 * Why the vault is locked, as it is said to the agent - how they signed in without the password
 * that opens it (login.php): a passkey sign-in that didn't, an identity provider, or their mail password.
 */
function vaultLockedReason() {
    $via = trim((string) ($_SESSION['signed_in_via'] ?? ''));
    return [
        'provider' => 'you signed in with ' . ($via !== '' ? $via : 'an identity provider') . ', which can\'t open them',
        'imap' => 'you signed in with your mail password, which can\'t open them',
    ][$_SESSION['signed_in_with'] ?? ''] ?? 'your passkey sign-in didn\'t open them';
}

/** The note in a credential window while the vault is locked - with the button that unlocks it (js/credentials.js). */
function vaultLockedAlertHtml() {
    return '<div class="alert alert-warning small d-flex align-items-center gap-2"><i class="fas fa-lock"></i>'
        . '<span class="flex-grow-1">Your credentials are locked - ' . escapeHtml(vaultLockedReason()) . '.</span>'
        . '<button type="button" class="btn btn-sm btn-warning text-nowrap" data-vault-unlock><i class="fas fa-unlock me-1"></i>Unlock</button></div>';
}

/** How many passkeys each user has to sign in with - [user id => count], for lists. Empty before the database has them. */
function passkeyCounts() {
    global $mysqli;
    if (!passkeysReady()) {
        return [];
    }
    $counts = [];
    $sql = mysqli_query($mysqli, "SELECT passkey_user_id, COUNT(*) FROM user_passkeys WHERE 1 = 1" . passkeyOnlySql() . " GROUP BY passkey_user_id");
    while ($row = mysqli_fetch_row($sql)) {
        $counts[intval($row[0])] = intval($row[1]);
    }
    return $counts;
}
