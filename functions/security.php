<?php

// Cryptography, key management, credential encryption & token validation
// Split from the former monolithic functions.php


// Function to generate both crypto & URL safe random strings
function randomString(int $length = 16): string {
    $bytes = random_bytes(intval(ceil($length * 3 / 4)));
    return substr(
        rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='),
        0,
        $length
    );
}

// Generate a pronounceable password - readable enough to dictate down the phone, while
// still carrying real entropy. Every syllable is one of 90 consonant-vowel pairs, so the
// default three words of three syllables plus the two-digit suffix is roughly 65 bits.
// The floors are deliberate: this feeds real user and contact logins, so a caller asking
// for one short word must not walk away with a guessable password.
function generateReadablePassword(int $word_count = 3, int $syllables_per_word = 3): string {

    $consonants = 'bcdfghjklmnprstvwz';
    $vowels = 'aeiou';

    $word_count = max(2, $word_count);
    $syllables_per_word = max(2, $syllables_per_word);

    $words = [];

    for ($word_index = 0; $word_index < $word_count; $word_index++) {

        $word = '';

        for ($syllable_index = 0; $syllable_index < $syllables_per_word; $syllable_index++) {
            $word .= $consonants[random_int(0, strlen($consonants) - 1)];
            $word .= $vowels[random_int(0, strlen($vowels) - 1)];
        }

        $words[] = ucfirst($word);
    }

    return implode('-', $words) . '-' . random_int(10, 99);
}

// Generate a cryptographically secure 32-char base32 secret for TOTP
function generateTotpSecret() {
    $chars = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
    $key = '';
    for ($i = 0; $i < 32; $i++) {
        $key .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $key;
}

/*
 * ---------- The credential vault ----------
 *
 * One master key encrypts what the vault keeps: each saved credential's username, password and 2FA
 * key, its past passwords, and the key to what a client sends back through a request link. Each
 * agent, API key and invite not yet accepted keeps a copy of the master key sealed under its
 * password (setupFirstUserSpecificKey()), a passkey that opens the vault one sealed under its PRF
 * secret (functions/passkey.php), and a signed-in session one sealed under a key in its cookie
 * (generateUserSessionKey()).
 *
 * The master key is VAULT_KEY_BYTES (32) random bytes, and a value is kept as VAULT_ENTRY_FORMAT
 * ('v3:') then base64 of a 12 byte nonce, the 16 byte GCM tag and the ciphertext - AES-256-GCM
 * under the key, the prefix as AAD (vaultEntrySeal()).
 *
 * An install set up before 26.12.9 has the key setup made then: 16 characters (96 bits), with each
 * value a 16 character IV then base64 of AES-128-CBC. It works that way until an admin re-keys the
 * vault in Admin > Backup (vaultRekey()): a new 256-bit key, and every value encrypted again under
 * it in one transaction. settings.config_vault_key_version says which it has - 1 the key from
 * setup, 2 a 256-bit one (database 4.5.7; 1 before it).
 *
 * The re-key leaves the copies of the old key working. settings.config_vault_new_key keeps the new
 * key sealed under the old one, so a copy that opens to the old key gives the new one
 * (vaultKeyCurrent()) and is sealed again with it at its next use - an agent's sign-in, an API
 * key's call, a passkey's sign-in, an invite accepted. config_vault_old_key keeps the old key
 * sealed under the new one, for a value written with the old key while the re-key ran. Once no copy
 * of the old key is left - each moved on, or retired in Admin > Backup - both are emptied
 * (vaultRekeyFinish()), and the old key is gone.
 *
 * config_vault_key_check says which 256-bit key is the vault's (vaultKeyCheck()), so a session
 * holding another - signed in before a backup with another key was restored - is locked rather
 * than writing credentials no one could read; and a session holding a 256-bit key while the vault
 * has the key from setup is locked too (vaultKeyCurrent()). The check is set by the re-key, and on
 * a new install by the first copy opened (vaultKeyCheckSet()).
 */

const VAULT_KEY_BYTES = 32;
define('VAULT_ENTRY_FORMAT', 'v3:');

/*
 * A copy of the master key sealed under a password: a prefix, then base64 of a 16 byte salt, a 12
 * byte nonce, the 16 byte GCM tag and the ciphertext - AES-256-GCM under PBKDF2-SHA256 of the
 * password at VAULT_WRAP_ITERATIONS with its full 32 bytes, the prefix as AAD. VAULT_WRAP_FORMAT
 * for a copy of a 256-bit key, VAULT_WRAP_FORMAT_V2 for a copy of the key from setup. A copy
 * without a prefix was made before 26.12.2 (16 hex characters of a 100,000 round PBKDF2 under
 * AES-128-CBC - 64 bits): it still opens, and is sealed again at its next use.
 */
define('VAULT_WRAP_FORMAT', 'v3:');
define('VAULT_WRAP_FORMAT_V2', 'v2:');
define('VAULT_WRAP_ITERATIONS', 600000);

/* How recent a backup has to be for the vault to be re-keyed (Admin > Backup). */
const VAULT_REKEY_BACKUP_MINUTES = 60;

/** A new master key - VAULT_KEY_BYTES random bytes. */
function vaultNewKey() {
    return random_bytes(VAULT_KEY_BYTES);
}

/** Is this a 256-bit master key - not the 16 characters of one setup made before 26.12.9, or nothing? */
function vaultKeyIsNew($key) {
    return is_string($key) && strlen($key) === VAULT_KEY_BYTES;
}

/** A master key as a person copies it - base64 for a 256-bit one (44 characters), the 16 characters as they are for one from setup. */
function vaultKeyText($key) {
    return vaultKeyIsNew($key) ? base64_encode($key) : (string) $key;
}

/** A master key from what was typed (vaultKeyText()) - false when it is neither shape. */
function vaultKeyFromText($text) {
    $text = trim((string) $text);
    if (strlen($text) === 16) {
        return $text;
    }
    $key = base64_decode($text, true);
    return vaultKeyIsNew($key) ? $key : false;
}

/*
 * Where the vault stands (settings, database 4.5.7): its version - 1 for the key from setup, 2 for
 * a 256-bit one - and the two keys kept while a re-key's copies move on. Read once a request;
 * $fresh reads it again. Before the update: version 1, nothing kept.
 */
function vaultState($fresh = false) {
    global $mysqli;
    static $state = null;
    if ($state === null || $fresh) {
        $state = ['ready' => false, 'version' => 1, 'new_key' => '', 'old_key' => '', 'check' => ''];
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1"));
        if (version_compare((string) ($row[0] ?? '0'), '4.5.7', '>=')) {
            $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_vault_key_version, config_vault_new_key, config_vault_old_key, config_vault_key_check FROM settings WHERE company_id = 1"));
            $state = [
                'ready' => true,
                'version' => intval($row['config_vault_key_version'] ?? 1),
                'new_key' => (string) ($row['config_vault_new_key'] ?? ''),
                'old_key' => (string) ($row['config_vault_old_key'] ?? ''),
                'check' => (string) ($row['config_vault_key_check'] ?? ''),
            ];
        }
    }
    return $state;
}

/** What says a key is the vault's (config_vault_key_check) - an HMAC-SHA256 of it, 32 hex characters. */
function vaultKeyCheck($key) {
    return substr(hash_hmac('sha256', 'ITFlow vault key check', (string) $key), 0, 32);
}

/** Is $key the vault's key - or is there nothing yet to say which is? */
function vaultKeyMatches($key) {
    $check = vaultState()['check'];
    return $check === '' || hash_equals($check, vaultKeyCheck($key));
}

/** A copy just opened to $key, on an install with a 256-bit key and no check for it yet (a new one): this is it. */
function vaultKeyCheckSet($key) {
    global $mysqli;
    $state = vaultState();
    if (!$state['ready'] || $state['version'] < 2 || $state['check'] !== '' || !vaultKeyIsNew($key)) {
        return;
    }
    mysqli_query($mysqli, "UPDATE settings SET config_vault_key_check = '" . vaultKeyCheck($key) . "' WHERE company_id = 1 AND config_vault_key_check = ''");
    vaultState(true);
}

/** Has the vault a 256-bit key - re-keyed, or set up since 26.12.9? */
function vaultRekeyed() {
    return vaultState()['version'] >= 2;
}

/** Is the key from before the re-key still kept - copies of it not all moved on? */
function vaultOldKeyKept() {
    $state = vaultState();
    return $state['version'] >= 2 && ($state['new_key'] !== '' || $state['old_key'] !== '');
}

/*
 * The master key to use, from the one a copy opened to: a 256-bit key is it, once the vault has
 * one. The key from setup is it until the vault is re-keyed - after, it gives the new one through
 * config_vault_new_key while that is kept. False when it gives nothing: a copy of the old key once
 * the old key is gone, or a 256-bit key while the vault has the key from setup (a session from
 * before a backup from before the re-key was restored).
 */
function vaultKeyCurrent($key) {
    if (!is_string($key) || $key === '') {
        return false;
    }
    $state = vaultState();
    if (vaultKeyIsNew($key)) {
        return $state['version'] >= 2 ? $key : false;
    }
    if ($state['version'] < 2) {
        return $key;
    }
    $new = vaultKeyUnseal($state['new_key'], $key, 'new');
    return vaultKeyIsNew($new) ? $new : false;
}

/** One master key sealed under another, for the re-key ($which: 'new' or 'old') - 'k1:' then base64 of the nonce, tag and ciphertext, AES-256-GCM under HKDF-SHA256 of $under. */
function vaultKeySeal($key, $under, $which) {
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt((string) $key, 'aes-256-gcm', hash_hkdf('sha256', (string) $under, 32, "ITFlow vault $which key"), OPENSSL_RAW_DATA, $nonce, $tag, "k1:$which");
    return 'k1:' . base64_encode($nonce . $tag . $ciphertext);
}

/** The key vaultKeySeal() sealed - '' when it doesn't open with $under. */
function vaultKeyUnseal($sealed, $under, $which) {
    $sealed = (string) $sealed;
    if (!str_starts_with($sealed, 'k1:') || !is_string($under) || $under === '') {
        return '';
    }
    $raw = base64_decode(substr($sealed, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        return '';
    }
    $key = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash_hkdf('sha256', $under, 32, "ITFlow vault $which key"), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), "k1:$which");
    return is_string($key) ? $key : '';
}

/** The key from before the re-key, opened with the new one - '' once it's gone, or with no re-key. */
function vaultOldKey($new) {
    static $opened = [];
    if (!vaultKeyIsNew($new)) {
        return '';
    }
    $sealed = vaultState()['old_key'];
    if ($sealed === '') {
        return '';
    }
    $memo = hash('sha256', $new . "\0" . $sealed);
    return $opened[$memo] ??= vaultKeyUnseal($sealed, $new, 'old');
}

/*
 * A value for the vault to keep, under $key: AES-256-GCM (VAULT_ENTRY_FORMAT) under a 256-bit key,
 * or under the key from setup a 16 character IV then base64 of AES-128-CBC, as it was before. False
 * with no key.
 */
function vaultEntrySeal($plain, $key) {
    if (!is_string($key) || $key === '') {
        return false;
    }
    $plain = (string) $plain;
    if (vaultKeyIsNew($key)) {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, VAULT_ENTRY_FORMAT);
        return $ciphertext === false ? false : VAULT_ENTRY_FORMAT . base64_encode($nonce . $tag . $ciphertext);
    }
    $iv = randomString();
    $ciphertext = openssl_encrypt($plain, 'aes-128-cbc', $key, 0, $iv);
    return $ciphertext === false ? false : $iv . $ciphertext;
}

/*
 * A value the vault keeps, opened with $key - false when it doesn't open. One from before the
 * re-key, with a 256-bit key, opens with the old key while it is kept (vaultOldKey()).
 */
function vaultEntryOpen($stored, $key) {
    $stored = (string) $stored;
    if (!is_string($key) || $key === '') {
        return false;
    }
    if (str_starts_with($stored, VAULT_ENTRY_FORMAT)) {
        $raw = base64_decode(substr($stored, strlen(VAULT_ENTRY_FORMAT)), true);
        if (!vaultKeyIsNew($key) || $raw === false || strlen($raw) < 28) {
            return false;
        }
        return openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), VAULT_ENTRY_FORMAT);
    }
    if (vaultKeyIsNew($key)) {
        $key = vaultOldKey($key);
    }
    if ($key === '' || strlen($stored) <= 16) {
        return false;
    }
    return openssl_decrypt(substr($stored, 16), 'aes-128-cbc', $key, 0, substr($stored, 0, 16));
}

// Called during initial setup, for new users, invites and when moving a copy on
// Seals the master key under the user's password
function setupFirstUserSpecificKey($user_password, $site_encryption_master_key) {
    $format = vaultKeyIsNew($site_encryption_master_key) ? VAULT_WRAP_FORMAT : VAULT_WRAP_FORMAT_V2;
    $salt = random_bytes(16);
    $nonce = random_bytes(12);
    $key = hash_pbkdf2('sha256', (string) $user_password, $salt, VAULT_WRAP_ITERATIONS, 32, true);
    $tag = '';
    $ciphertext = openssl_encrypt((string) $site_encryption_master_key, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $format);
    return $format . base64_encode($salt . $nonce . $tag . $ciphertext);
}

/*
 * For additional users / password changes (and now the API)
 * New Users: Requires the admin setting up their account have a Specific/Session key configured
 * Password Changes: Will use the current info in the session.
 * False when this session's vault doesn't open - a copy of nothing would lock them out of it.
*/
function encryptUserSpecificKey($user_password) {
    $site_encryption_master_key = vaultSessionMaster();
    if ($site_encryption_master_key === false) {
        return false;
    }
    return setupFirstUserSpecificKey($user_password, $site_encryption_master_key);
}

/*
 * Given a copy of the master key and the user's (or API key's) password, the master key to use -
 * the new one when the copy holds the key from before a re-key (vaultKeyCurrent()). False when it
 * doesn't open. Ran at login, to facilitate generateUserSessionKey - and on API calls, once a call
 * (each key is slow to derive by design).
 */
function decryptUserSpecificKey($user_encryption_ciphertext, $user_password) {
    static $opened = [];
    $user_encryption_ciphertext = (string) $user_encryption_ciphertext;
    $memo = hash('sha256', $user_encryption_ciphertext . "\0" . $user_password);
    if (isset($opened[$memo])) {
        return $opened[$memo];
    }

    $format = substr($user_encryption_ciphertext, 0, 3);
    if ($format === VAULT_WRAP_FORMAT || $format === VAULT_WRAP_FORMAT_V2) {
        $raw = base64_decode(substr($user_encryption_ciphertext, 3), true);
        if ($raw === false || strlen($raw) < 45) {
            return false;
        }
        $key = hash_pbkdf2('sha256', (string) $user_password, substr($raw, 0, 16), VAULT_WRAP_ITERATIONS, 32, true);
        $master = openssl_decrypt(substr($raw, 44), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 16, 12), substr($raw, 28, 16), $format);
    } else {
        //Get the IV, salt and ciphertext
        $salt = substr($user_encryption_ciphertext, 0, 16);
        $iv = substr($user_encryption_ciphertext, 16, 16);
        $ciphertext = substr($user_encryption_ciphertext, 32);
        if (strlen($iv) !== 16 || $ciphertext === '') {
            return false;
        }

        //Generate 128-bit (16 byte/char) kdhash of the users password
        $user_password_kdhash = hash_pbkdf2('sha256', (string) $user_password, $salt, 100000, 16);

        //Use this hash to get the original/master key
        $master = openssl_decrypt($ciphertext, 'aes-128-cbc', $user_password_kdhash, 0, $iv);
    }

    // A master key is 16 characters or 32 bytes - a wrong password can decrypt the old way to rubbish of another length
    $master = is_string($master) && (strlen($master) === 16 || vaultKeyIsNew($master)) ? vaultKeyCurrent($master) : false;
    if ($master !== false) {
        $opened[$memo] = $master;
        vaultKeyCheckSet($master);
    }
    return $master;
}

/*
 * Is this copy of the master key old - sealed the way from before 26.12.2, or since the re-key a
 * copy of the old key? Moved on at its next use, or retired in Admin > Backup. '' is no copy at all.
 */
function vaultWrapIsOld($ciphertext) {
    $ciphertext = (string) $ciphertext;
    return $ciphertext !== '' && !str_starts_with($ciphertext, vaultRekeyed() ? VAULT_WRAP_FORMAT : VAULT_WRAP_FORMAT_V2);
}

/*
 * Signing in, with the password in hand: open the user's copy of the master key, seal it again
 * when it is old - written only once the new copy is checked to open, and only over the copy it
 * read - and start the vault session (generateUserSessionKey()). Whether the vault opened.
 */
function vaultSignIn($user_id, $ciphertext, $password) {
    global $mysqli;
    if (empty($ciphertext)) {
        return false;
    }
    $master = decryptUserSpecificKey($ciphertext, $password);
    if ($master === false) {
        return false;
    }
    if (vaultWrapIsOld($ciphertext)) {
        $rewrapped = setupFirstUserSpecificKey($password, $master);
        if (decryptUserSpecificKey($rewrapped, $password) === $master) {
            mysqli_query($mysqli, "UPDATE users SET user_specific_encryption_ciphertext = '" . escapeSql($rewrapped) . "'
                WHERE user_id = " . intval($user_id) . " AND user_specific_encryption_ciphertext = BINARY '" . escapeSql($ciphertext) . "'");
            if (mysqli_affected_rows($mysqli) > 0) {
                vaultRekeyFinishIfDone($master);
            }
        }
    }
    generateUserSessionKey($master);
    return true;
}

/*
 * The copies of the master key (Admin > Backup), with the old ones (vaultWrapIsOld()) by kind:
 * 'users' (id, name, email) and 'keys' (API keys: id, name), and once the vault is re-keyed
 * 'passkeys' (id, name, its agent's name) and 'invites' not yet accepted (id, email) holding the old
 * key. How many there are in all, how many are current, and how many old.
 */
function vaultCopies() {
    global $mysqli;
    $rekeyed = vaultRekeyed();
    $prefix = escapeSql($rekeyed ? VAULT_WRAP_FORMAT : VAULT_WRAP_FORMAT_V2);
    $copies = ['users' => [], 'keys' => [], 'passkeys' => [], 'invites' => [], 'total' => 0, 'current' => 0, 'old' => 0];
    $count = function ($kind, $sql) use (&$copies) {
        while ($sql && $row = mysqli_fetch_assoc($sql)) {
            $copies['total']++;
            if (intval($row['current'])) {
                $copies['current']++;
            } else {
                $copies[$kind][] = $row;
                $copies['old']++;
            }
        }
    };
    $count('users', mysqli_query($mysqli, "SELECT user_id, user_name, user_email, user_specific_encryption_ciphertext LIKE '$prefix%' AS current FROM users
        WHERE user_type = 1 AND user_specific_encryption_ciphertext <> '' ORDER BY user_name"));
    $count('keys', mysqli_query($mysqli, "SELECT api_key_id, api_key_name, api_key_decrypt_hash LIKE '$prefix%' AS current FROM api_keys WHERE api_key_decrypt_hash <> '' ORDER BY api_key_name"));
    if ($rekeyed && passkeysReady()) {
        $count('passkeys', mysqli_query($mysqli, "SELECT passkey_id, passkey_name, user_name, passkey_vault LIKE '" . escapeSql(PASSKEY_VAULT_FORMAT) . "%' AS current
            FROM user_passkeys JOIN users ON users.user_id = passkey_user_id WHERE passkey_vault <> '' ORDER BY user_name, passkey_name"));
    }
    if ($rekeyed && userInvitesReady()) {
        $count('invites', mysqli_query($mysqli, "SELECT invite_id, invite_email, invite_vault LIKE '$prefix%' AS current FROM user_invites
            WHERE invite_vault <> '' AND invite_accepted_at IS NULL AND invite_cancelled_at IS NULL AND invite_expires_at > NOW() ORDER BY invite_email"));
    }
    return $copies;
}

/*
 * Every value the vault keeps that is under $old, encrypted again under $new - each checked to
 * open, and written only over the value read. One that doesn't open with $old is left as it is.
 * Run inside the caller's transaction. What was done: how many values in credentials, past
 * passwords and request links, and how many didn't open.
 */
function vaultReencrypt($old, $new) {
    global $mysqli;
    $report = ['credentials' => 0, 'history' => 0, 'requests' => 0, 'unreadable' => 0];
    $entry = escapeSql(VAULT_ENTRY_FORMAT);
    // Table, its id, the column, what's before the value in it, what it counts as, and anything the UPDATE has to keep
    $columns = [
        ['credentials', 'credential_id', 'credential_username', '', 'credentials', ', credential_updated_at = credential_updated_at'],
        ['credentials', 'credential_id', 'credential_password', '', 'credentials', ', credential_updated_at = credential_updated_at'],
        ['credentials', 'credential_id', 'credential_otp_secret', CREDENTIAL_OTP_VAULT, 'credentials', ', credential_updated_at = credential_updated_at'],
        ['password_history', 'password_history_id', 'password_history_password', '', 'history', ''],
        ['shared_items', 'item_id', 'item_vault_key', '', 'requests', ''],
    ];
    foreach ($columns as [$table, $id, $column, $before, $kind, $keep]) {
        $before_sql = escapeSql($before);
        $after = 0;
        do {
            $rows = mysqli_fetch_all(mysqli_query($mysqli, "SELECT $id, $column FROM $table
                WHERE $id > $after AND $column LIKE '{$before_sql}_%' AND $column NOT LIKE '$before_sql$entry%' ORDER BY $id LIMIT 500"), MYSQLI_ASSOC);
            foreach ($rows as $row) {
                $after = intval($row[$id]);
                $stored = (string) $row[$column];
                $plain = vaultEntryOpen(substr($stored, strlen($before)), $old);
                if (!is_string($plain)) {
                    $report['unreadable']++;
                    continue;
                }
                $sealed = vaultEntrySeal($plain, $new);
                if (!is_string($sealed) || vaultEntryOpen($sealed, $new) !== $plain) {
                    throw new RuntimeException("a value in $table didn't open again once encrypted");
                }
                mysqli_query($mysqli, "UPDATE $table SET $column = '" . escapeSql($before . $sealed) . "'$keep WHERE $id = $after AND $column = BINARY '" . escapeSql($stored) . "'");
                $report[$kind] += mysqli_affected_rows($mysqli) > 0 ? 1 : 0;
            }
        } while (count($rows) === 500);
    }
    return $report;
}

/*
 * Re-key the vault (Admin > Backup): a new 256-bit master key, with every value under $old - the
 * key from setup, opened from the admin's own copy with $password - encrypted again under it
 * (vaultReencrypt()), the admin's copy sealed with it under $password, and the two keys kept for
 * the copies of the old one - in one transaction, so nothing changes unless all of it does. The
 * new key, or false with $error. $report is vaultReencrypt()'s.
 */
function vaultRekey($old, $user_id, #[\SensitiveParameter] $password, &$report = [], &$error = '') {
    global $mysqli;
    $report = [];
    $state = vaultState(true);
    if (!$state['ready']) {
        $error = 'The database update to 4.5.7 has to run first (Maintenance > Update).';
        return false;
    }
    if ($state['version'] >= 2) {
        $error = 'The vault has been re-keyed already.';
        return false;
    }
    if (!is_string($old) || $old === '' || vaultKeyIsNew($old)) {
        $error = 'Your copy of the vault key did not open.';
        return false;
    }
    $new = vaultNewKey();
    $copy = setupFirstUserSpecificKey($password, $new);

    mysqli_begin_transaction($mysqli);
    try {
        // The settings row first - a second re-key started at the same time waits here, then finds this one done
        $version = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_vault_key_version FROM settings WHERE company_id = 1 FOR UPDATE"));
        if (intval($version[0] ?? 1) >= 2) {
            mysqli_rollback($mysqli);
            $error = 'The vault has been re-keyed already.';
            return false;
        }
        $report = vaultReencrypt($old, $new);
        mysqli_query($mysqli, "UPDATE users SET user_specific_encryption_ciphertext = '" . escapeSql($copy) . "' WHERE user_id = " . intval($user_id));
        mysqli_query($mysqli, "UPDATE settings SET config_vault_key_version = 2, config_vault_new_key = '" . escapeSql(vaultKeySeal($new, $old, 'new')) . "',
            config_vault_old_key = '" . escapeSql(vaultKeySeal($old, $new, 'old')) . "', config_vault_key_check = '" . vaultKeyCheck($new) . "' WHERE company_id = 1");
        mysqli_commit($mysqli);
    } catch (\Throwable $e) {
        mysqli_rollback($mysqli);
        $report = [];
        $error = 'Nothing was changed - ' . $e->getMessage() . '.';
        return false;
    }
    vaultState(true);
    return $new;
}

/*
 * The re-key done with: what is still under the old key (written with it while the re-key ran)
 * encrypted again under $new, invites still holding a copy of the old key emptied, and both kept
 * keys emptied - the old key is gone. Run once no copy of the old key is left (vaultRekeyFinishIfDone()),
 * and by Retire the Old Copies once it has emptied them. False when $new isn't the vault's key or
 * it couldn't be done; $report is vaultReencrypt()'s.
 */
function vaultRekeyFinish($new, &$report = []) {
    global $mysqli;
    $report = [];
    $state = vaultState(true);
    if ($state['version'] < 2 || !vaultKeyIsNew($new)) {
        return false;
    }
    if ($state['new_key'] === '' && $state['old_key'] === '') {
        return true;
    }
    // $new is the vault's key when the old key it opens gives it back
    $old = vaultOldKey($new);
    if ($old === '' || !hash_equals(vaultKeyUnseal($state['new_key'], $old, 'new'), $new)) {
        return false;
    }
    mysqli_begin_transaction($mysqli);
    try {
        $report = vaultReencrypt($old, $new);
        if (userInvitesReady()) {
            mysqli_query($mysqli, "UPDATE user_invites SET invite_vault = '' WHERE invite_vault <> '' AND invite_vault NOT LIKE '" . escapeSql(VAULT_WRAP_FORMAT) . "%'");
        }
        mysqli_query($mysqli, "UPDATE settings SET config_vault_new_key = '', config_vault_old_key = '' WHERE company_id = 1");
        mysqli_commit($mysqli);
    } catch (\Throwable $e) {
        mysqli_rollback($mysqli);
        $report = [];
        return false;
    }
    vaultState(true);
    $moved = $report['credentials'] + $report['history'] + $report['requests'];
    logAudit("Master Key", "Re-key", "The vault's key from before the re-key is gone - no copy of it is left" . ($moved ? " ($moved value" . ($moved === 1 ? '' : 's') . " written with it encrypted again with the new key)" : ''));
    return true;
}

/* A copy of the old key just moved on: when it was the last, the re-key is done with (vaultRekeyFinish()). */
function vaultRekeyFinishIfDone($new) {
    if (!vaultOldKeyKept() || !vaultKeyIsNew($new) || vaultCopies()['old'] > 0) {
        return;
    }
    vaultRekeyFinish($new);
}

/*
 * The newest backup a re-key can follow - a Full or Database Only backup finished in the last
 * VAULT_REKEY_BACKUP_MINUTES - or null.
 */
function vaultRekeyBackup() {
    global $mysqli;
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT backup_type, COALESCE(backup_completed_at, backup_created_at) AS backup_at FROM backups
        WHERE backup_status = 'Complete' AND backup_type IN ('" . BACKUP_TYPE_FULL . "', '" . BACKUP_TYPE_DATABASE . "')
        ORDER BY COALESCE(backup_completed_at, backup_created_at) DESC LIMIT 1"));
    return $row && strtotime($row['backup_at']) >= strtotime('-' . VAULT_REKEY_BACKUP_MINUTES . ' minutes') ? $row : null;
}

/*
Generates what is probably best described as a session key (ephemeral-ish)
- Allows us to store the master key on the server whilst the user is using the application, without prompting to type their password everytime they want to decrypt a credential
- Ciphertext is stored on the server in the users' session, encryption key is controlled/provided by the user as a cookie
- Only the user can decrypt their session ciphertext to get the master key
- Encryption key never hits the disk in cleartext

*/
function generateUserSessionKey($site_encryption_master_key) {
    $user_encryption_session_key = random_bytes(32);
    vaultSessionStore($site_encryption_master_key, $user_encryption_session_key);
    $_COOKIE['user_encryption_session_key'] = base64_encode($user_encryption_session_key);

    // Give the user "their" key as a cookie - by config.php's own path, as this also runs from agent/ (vaultUnlock())
    global $config_https_only;
    if (!isset($config_https_only)) {
        include __DIR__ . '/../config.php';
    }

    if ($config_https_only) {
        setcookie("user_encryption_session_key", base64_encode($user_encryption_session_key), ['path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'None']);
    } else {
        // Not secure without HTTPS, but still out of reach of page scripts
        setcookie("user_encryption_session_key", base64_encode($user_encryption_session_key), ['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        flashAlert("Unencrypted connection flag set: Using non-secure cookies.", 'warning');
    }
}

/*
 * The vault session's copy of the master key: VAULT_ENTRY_FORMAT and base64 of the nonce, tag and
 * ciphertext, AES-256-GCM under HKDF-SHA256 of the key in the cookie ($cookie_key).
 */
function vaultSessionStore($master, $cookie_key) {
    $nonce = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt((string) $master, 'aes-256-gcm', hash_hkdf('sha256', (string) $cookie_key, 32, 'ITFlow vault session'), OPENSSL_RAW_DATA, $nonce, $tag, VAULT_ENTRY_FORMAT);
    $_SESSION['user_encryption_session_ciphertext'] = VAULT_ENTRY_FORMAT . base64_encode($nonce . $tag . $ciphertext);
    unset($_SESSION['user_encryption_session_iv']);
}

/*
 * This session's master key - false when the vault isn't open, or the key isn't the vault's
 * (vaultKeyMatches()). A session holding the key from before a re-key is given the new one
 * (vaultKeyCurrent()), and one kept the way from before 26.12.9 (AES-128-CBC, with its IV in the
 * session) is kept the current way, under the same cookie.
 */
function vaultSessionMaster() {
    static $opened = [];
    $stored = (string) ($_SESSION['user_encryption_session_ciphertext'] ?? '');
    $cookie = base64_decode((string) ($_COOKIE['user_encryption_session_key'] ?? ''));
    if ($stored === '' || !is_string($cookie) || $cookie === '') {
        return false;
    }
    $memo = hash('sha256', $stored . "\0" . $cookie);
    if (array_key_exists($memo, $opened)) {
        return $opened[$memo];
    }
    if (str_starts_with($stored, VAULT_ENTRY_FORMAT)) {
        $raw = base64_decode(substr($stored, strlen(VAULT_ENTRY_FORMAT)), true);
        $master = $raw !== false && strlen($raw) > 28 ? openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash_hkdf('sha256', $cookie, 32, 'ITFlow vault session'),
            OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), VAULT_ENTRY_FORMAT) : false;
    } else {
        $iv = base64_decode((string) ($_SESSION['user_encryption_session_iv'] ?? ''));
        $master = strlen($iv) === 16 ? openssl_decrypt($stored, 'aes-128-cbc', $cookie, 0, $iv) : false;
    }
    // A cookie that doesn't match the old way's can decrypt to rubbish - a master key is one of two lengths. A key
    // that isn't the vault's is one from before a backup with another key was restored: locked, rather than writing with it
    $current = is_string($master) && (strlen($master) === 16 || vaultKeyIsNew($master)) ? vaultKeyCurrent($master) : false;
    if ($current !== false && !vaultKeyMatches($current)) {
        $current = false;
    }
    if ($current !== false && ($current !== $master || !str_starts_with($stored, VAULT_ENTRY_FORMAT))) {
        vaultSessionStore($current, $cookie);
        $opened[hash('sha256', $_SESSION['user_encryption_session_ciphertext'] . "\0" . $cookie)] = $current;
    }
    return $opened[$memo] = $current;
}

/*
 * Does this session's vault open? A session cookie that doesn't match decrypts to nothing, and
 * anything encrypted under that could never be read back. For work on many credentials at once
 * (credentialOtpVaultStored()), which is left undone rather than risked.
 */
function vaultSessionOpens() {
    return vaultSessionMaster() !== false;
}

/*
 * A secret an integration keeps - an RMM's API key, an identity provider's client secret - sealed
 * with this install's key (backupEncryptionKey(), in config.php), so the database alone doesn't
 * give it away and a backup restored with the key reads it. AES-256-GCM, 'enc1:' then base64 of
 * IV, tag and ciphertext; $purpose keeps each kind's key apart. '' when the install has no key
 * and config.php can't be written to make one.
 */
function secretSeal(#[\SensitiveParameter] string $plain, string $purpose): string
{
    $key = secretSealKey($purpose);
    if ($key === '' || $plain === '') {
        return '';
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    return $cipher === false ? '' : 'enc1:' . base64_encode($iv . $tag . $cipher);
}

/** A secret as typed, from what secretSeal() kept - one saved before it was sealed is read as it is. '' when it can't be read: config.php's key was changed. */
function secretOpen(string $stored, string $purpose): string
{
    if (!str_starts_with($stored, 'enc1:')) {
        return $stored;
    }
    $raw = base64_decode(substr($stored, 5), true);
    $key = secretSealKey($purpose);
    if ($raw === false || strlen($raw) < 29 || $key === '') {
        return '';
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}

/** The key secretSeal() uses for $purpose - from this install's key. */
function secretSealKey(string $purpose): string
{
    $install = function_exists('backupEncryptionKey') ? backupEncryptionKey() : '';
    return $install === '' ? '' : hash('sha256', "itflow-$purpose-secrets|$install", true);
}

// Decrypts an encrypted password (website/asset credentials), returns it as a string - false when the vault isn't open or it doesn't decrypt
function decryptCredentialEntry($credential_password_ciphertext) {
    $site_encryption_master_key = vaultSessionMaster();
    if ($site_encryption_master_key === false) {
        return false;
    }
    return vaultEntryOpen($credential_password_ciphertext, $site_encryption_master_key);
}

// Encrypts a website/asset credential password - false when the vault isn't open with this session
function encryptCredentialEntry($credential_password_cleartext) {
    $site_encryption_master_key = vaultSessionMaster();

    // Never write a credential under an empty key if the session didn't open
    if ($site_encryption_master_key === false) {
        return false;
    }

    return vaultEntrySeal($credential_password_cleartext, $site_encryption_master_key);
}

function apiDecryptCredentialEntry($credential_ciphertext, $api_key_decrypt_hash, #[\SensitiveParameter]$api_key_decrypt_password)
{
    // Decrypt the api hash to get the master key
    $site_encryption_master_key = decryptUserSpecificKey($api_key_decrypt_hash, $api_key_decrypt_password);
    if ($site_encryption_master_key === false) {
        return false;
    }

    // Decrypt the credential password using the master key
    return vaultEntryOpen($credential_ciphertext, $site_encryption_master_key);
}

/**
 * Does this decrypt password open the API key's copy of the master key? A
 * wrong one decrypts to nothing (or rubbish), and a credential saved under
 * that could never be read again.
 */
function apiDecryptPasswordOpens($api_key_decrypt_hash, #[\SensitiveParameter]$api_key_decrypt_password) {
    global $mysqli;
    $key = decryptUserSpecificKey((string) $api_key_decrypt_hash, (string) $api_key_decrypt_password);
    if ($key === false) {
        return false;
    }
    // The key's copy of the master key, when it's old - sealed again now its password is here,
    // once the new copy is checked to open, and only over the copy it read
    if (vaultWrapIsOld($api_key_decrypt_hash)) {
        $rewrapped = setupFirstUserSpecificKey((string) $api_key_decrypt_password, $key);
        if (decryptUserSpecificKey($rewrapped, (string) $api_key_decrypt_password) === $key) {
            mysqli_query($mysqli, "UPDATE api_keys SET api_key_decrypt_hash = '" . escapeSql($rewrapped) . "' WHERE api_key_decrypt_hash = BINARY '" . escapeSql((string) $api_key_decrypt_hash) . "'");
            if (mysqli_affected_rows($mysqli) > 0) {
                vaultRekeyFinishIfDone($key);
            }
        }
    }
    return true;
}

function apiEncryptCredentialEntry(#[\SensitiveParameter]$credential_cleartext, $api_key_decrypt_hash, #[\SensitiveParameter]$api_key_decrypt_password) {
    // Decrypt the api hash to get the master key
    $site_encryption_master_key = decryptUserSpecificKey($api_key_decrypt_hash, $api_key_decrypt_password);

    // Encrypt the credential using the master key
    return vaultEntrySeal($credential_cleartext, $site_encryption_master_key);
}

/*
 * Longest cleartext a credential username or password may be.
 * Both encrypt functions above return either a 16-char IV followed by base64 AES-128-CBC
 * ciphertext (488 characters for 350 bytes) or, once the vault is re-keyed, 'v3:' and base64 of
 * the nonce, tag and AES-256-GCM ciphertext (507 for 350) - the varchar(600) columns hold both
 * (database 4.5.7). Keep in step with the maxlength on the credential/asset forms.
 */
define('CREDENTIAL_ENTRY_MAX_LENGTH', 350);

/*
 * Checks a credential's cleartext fields against what the columns can actually store.
 * Form maxlength is client-side only, so the CSV import, the API and any hand-rolled POST
 * reach the INSERT with nothing stopping an overlong value - and MySQL rejects it outright
 * rather than truncating, taking the request down with it.
 *
 * Returns the name of the first field that is too long, or an empty string when they all
 * fit. Only keys actually present are checked, so partial updates are fine.
 */
function checkCredentialLengths(array $fields) {

    // Encrypted before storage - ciphertext size follows the BYTE length of the cleartext.
    $byte_limits = [
        'username'    => CREDENTIAL_ENTRY_MAX_LENGTH,
        'password'    => CREDENTIAL_ENTRY_MAX_LENGTH,
    ];

    // Stored as given - MySQL measures varchar in CHARACTERS, not bytes.
    $char_limits = [
        'name'        => 200,
        'description' => 500,
        'uri'         => 500,
        'uri_2'       => 500,
        'otp_secret'  => 200,
    ];

    foreach ($byte_limits as $field => $limit) {
        if (isset($fields[$field]) && strlen($fields[$field]) > $limit) {
            return $field;
        }
    }

    foreach ($char_limits as $field => $limit) {
        if (!isset($fields[$field]) || strlen($fields[$field]) <= $limit) {
            continue; // byte length caps character count, so this already fits
        }
        // Only worth counting characters once the cheap check fails. preg keeps this
        // free of an mbstring dependency, which nothing else in the tree relies on.
        if (preg_match_all('/./us', $fields[$field]) > $limit) {
            return $field;
        }
    }

    return '';
}

// Cross-Site Request Forgery check for sensitive functions
// Validates the CSRF token provided matches the one in the users session
function validateCSRFToken(?string $token = null) {
    // Read the token straight from the request when the caller doesn't pass one
    $token ??= $_POST['csrf_token'] ?? $_GET['csrf_token'] ?? '';

    if ($token !== '' && hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        return true;
    }

    // 403 rather than a redirect. A 302 to index.php means anything following
    // redirects - browsers, curl -L, security scanners - records a final 200
    // and reports the request as accepted.
    if (!headers_sent()) {
        http_response_code(403);
        header("Content-Type: text/html; charset=UTF-8");
        header("X-Content-Type-Options: nosniff");
        header("Cache-Control: no-store");
    }

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        . '<title>403 Forbidden</title></head><body>'
        . '<h1>403 Forbidden</h1>'
        . '<p>CSRF token verification failed. Your session may have expired.</p>'
        . '<p><a href="/">Return to ITFlow</a> and try again.</p>'
        . '</body></html>';

    exit();
}

function validateWhitelabelKey($key) {
    $public_key = "-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAr0k+4ZJudkdGMCFLx5b9
H/sOozvWphFJsjVIF0vPVx9J0bTdml65UdS+32JagIHfPtEUTohaMnI3IAxxCDzl
655qmtjL7RHHdx9UMIKCmtAZOtd2u6rEyZH7vB7cKA49ysKGIaQSGwTQc8DCgsrK
uxRuX04xq9T7T+zuzROw3Y9WjFy9RwrONqLuG8LqO0j7bk5LKYeLAV7u3E/QiqNx
lEljN2UVJ3FZ/LkXeg8ORkV+IHs/toRIfPs/4VQnjEwk5BU6DX2STOvbeZnTqwP3
zgjRYR/zGN5l+az6RB3+0mJRdZdv/y2aRkBlwTxx2gOrPbQAco4a/IOmkE3EbHe7
6wIDAQAP
-----END PUBLIC KEY-----";

    if (openssl_public_decrypt(base64_decode($key), $decrypted, $public_key)) {
        $key_info = json_decode($decrypted, true);
        if ($key_info['expires'] > date('Y-m-d H:i:s', strtotime('-7 day'))) {
            return $key_info;
        }
    }

    return false;
}

// Atomically claim one view against a shared item's view limit.
// Returns true only if this request won the view; false means the share is
// inactive, expired, or out of views. The UPDATE is the claim, so concurrent
// requests cannot all pass - call this before any shared content is disclosed.
function claimSharedItemView($item_id) {
    global $mysqli;

    $item_id = intval($item_id);

    mysqli_query($mysqli, "UPDATE shared_items
        SET item_views = item_views + 1
        WHERE item_id = $item_id
        AND item_active = 1
        AND item_expire_at > NOW()
        AND (COALESCE(item_view_limit, 0) = 0 OR item_views < item_view_limit)"
    );

    // -1 (query error) and 0 (limit reached / revoked / expired) both deny
    return mysqli_affected_rows($mysqli) === 1;
}
