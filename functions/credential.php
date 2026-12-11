<?php

/*
 * Credentials - a client's logins: the firewall admin, the Microsoft 365
 * break-glass account, the registrar, the Wi-Fi key.
 *
 * Usernames and passwords are encrypted with the vault key that opens with
 * the agent's session (functions/security.php); nothing here changes that.
 * Passwords and 2FA codes are only ever fetched when asked for, through
 * agent/ajax.php (get_credential_via_id, get_totp_token_via_id), which check
 * the module and the client and log the view - the HTML these helpers draw
 * carries the credential id, never the secret.
 *
 * A credential is linked to the assets and contacts it is for - as many of
 * each as share it - and to vendors, licenses and services, through link
 * tables (functions/links.php).
 *
 * A credential can keep its password in the client's own vault instead -
 * Bitwarden, 1Password, Keeper, Passbolt: ITFlow then has no password or 2FA
 * secret for it, only the link to the item there (credential_external_url),
 * which it opens. Everything else - the name, the username, what it is for,
 * the tags - is kept as for any other.
 */

/** How long a password can go unchanged before it is called stale - the same 90 days the rotation report uses. */
const CREDENTIAL_ROTATE_DAYS = 90;

/** Changed within this many days is fresh; between this and a year, due; over a year, overdue. */
const CREDENTIAL_OVERDUE_DAYS = 365;

/** How many earlier passwords each credential keeps - the newest. */
const CREDENTIAL_PASSWORD_HISTORY_KEEP = 10;

/**
 * Is credentials.credential_external_url there yet (database update 4.7.2)?
 * Until it is, every password is kept in ITFlow.
 */
function credentialExternalReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.7.2', '>=');
    }
    return $ready;
}

/** The vault link as a SELECT column - '' before the 4.7.2 update. $prefix is a table alias with its dot, or ''. */
function credentialExternalColumn($prefix = '') {
    return credentialExternalReady() ? "{$prefix}credential_external_url" : "'' AS credential_external_url";
}

/** SQL that is true for a credential whose password is kept in an external vault - never before the 4.7.2 update. */
function credentialExternalSql($prefix = '') {
    return credentialExternalReady() ? "COALESCE({$prefix}credential_external_url, '') <> ''" : '0';
}

/** Where its password is kept when that isn't ITFlow - the link to the item in the client's own vault - or ''. */
function credentialExternal($row) {
    return trim((string) ($row['credential_external_url'] ?? ''));
}

/** A vault link as it is saved - an http(s) address with a host, and no more than the column takes - or '' when it is not one. */
function credentialExternalUrl($input) {
    $url = trim((string) $input);
    if ($url === '' || mb_strlen($url) > 500 || preg_match('/\s/', $url)) {
        return '';
    }
    $parts = parse_url($url);
    return $parts && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && !empty($parts['host']) ? $url : '';
}

/** In place of the password and 2FA code: External, and the link that opens the item in the vault. Raw in. */
function credentialExternalHtml($url) {
    $host = (string) (parse_url($url, PHP_URL_HOST) ?: $url);
    return '<span class="badge rounded-pill bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle fw-normal" title="Its password is kept in the client\'s own vault, not in ITFlow">'
        . '<i class="fas fa-lock me-1"></i>External</span>'
        . '<a class="text-nowrap" href="' . escapeUrl($url) . '" target="_blank" rel="noopener noreferrer" title="Open it in the vault - ' . escapeHtml($url) . '">' . escapeHtml(truncate($host, 34))
        . '<i class="fas fa-external-link-alt ms-1 small"></i></a>';
}

/**
 * The password and 2FA code on asking (credentialPasswordHtml(),
 * credentialOtpHtml()) - or, kept in an external vault, that and its link
 * (credentialExternalHtml()). $row needs credential_id, and
 * credential_otp_secret and credential_external_url where it has them.
 */
function credentialSecretHtml(array $row) {
    $external = credentialExternal($row);
    if ($external !== '') {
        return credentialExternalHtml($external);
    }
    return credentialPasswordHtml($row['credential_id']) . credentialOtpHtml($row['credential_id'], trim((string) ($row['credential_otp_secret'] ?? '')) !== '');
}

/** A credential's password has gone to an external vault - none of it stays here, its earlier passwords included. */
function credentialPasswordHistoryForget($credential_id) {
    global $mysqli;
    if (credentialPasswordHistoryReady()) {
        mysqli_query($mysqli, "DELETE FROM password_history WHERE password_history_credential_id = " . intval($credential_id));
    }
}

/** May this agent do this with credentials? 1 is to see them (and reveal, copy and share), 2 to change them, 3 to delete them. */
function credentialCan($level) {
    return lookupUserPermission('module_credential') >= $level;
}

/** One credential by id with its client's name - raw, or null. */
function credentialRow($credential_id) {
    global $mysqli;
    $credential_id = intval($credential_id);
    if (!$credential_id) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT credentials.*, client_name
        FROM credentials
        LEFT JOIN clients ON client_id = credential_client_id
        WHERE credential_id = $credential_id
        LIMIT 1"));
    return $row ?: null;
}

/**
 * What kind of login it is, from where it opens and what it is called - an
 * icon and a tone for its tile: an admin account, Wi-Fi, a remote desktop,
 * a shell, a database, a mailbox, a web console, or a plain key.
 */
function credentialKind($row) {
    $uri = strtolower(trim((string) ($row['credential_uri'] ?? '')));
    $text = strtolower(($row['credential_name'] ?? '') . ' ' . ($row['credential_description'] ?? ''));
    $kinds = [
        ['/wi-?fi|wireless|ssid|psk/', '', 'fa-wifi', 'wireless'],
        ['/vpn/', '', 'fa-shield-alt', 'firewall'],
        ['/\b(admin|administrator|root|break ?glass|domain admin)\b/', '', 'fa-user-shield', 'firewall'],
        ['/database|\bsql\b|mysql|postgres/', '', 'fa-database', 'virtual'],
        ['/', '#^(rdp|vnc|rustdesk|anydesk|splashtop|connectwise)://#', 'fa-desktop', 'workstation'],
        ['/', '#^(ssh|telnet|sftp)://#', 'fa-terminal', 'server'],
        ['/', '#^(smb|file|dav|webdav|ftp|ftps)://#', 'fa-folder-open', 'peripheral'],
        ['/\b(mail|email|mailbox|365|exchange|workspace)\b/', '', 'fa-envelope', 'phone'],
        ['/', '#^https?://#', 'fa-globe', 'network'],
    ];
    foreach ($kinds as [$name_match, $uri_match, $icon, $tone]) {
        if ($uri_match !== '' && preg_match($uri_match, $uri)) {
            return ['icon' => $icon, 'tone' => $tone];
        }
        if ($uri_match === '' && $name_match !== '/' && preg_match($name_match, $text)) {
            return ['icon' => $icon, 'tone' => $tone];
        }
    }
    return ['icon' => 'fa-key', 'tone' => 'other'];
}

/** The credential's tile - its kind's icon on its tone. $size '' | 'sm' | 'lg'. */
function credentialTile($row, $size = '') {
    $kind = credentialKind($row);
    $size_class = in_array($size, ['sm', 'lg'], true) ? " itflow-asset-icon-$size" : '';
    return '<span class="itflow-asset-icon' . $size_class . ' itflow-asset-tone-' . $kind['tone'] . '" aria-hidden="true"><i class="fas fa-fw ' . $kind['icon'] . '"></i></span>';
}

/**
 * How old the password is: 'fresh' (changed in the last 90 days), 'due'
 * (90 days to a year) or 'overdue' (over a year), with the days and a line
 * to show. Null when it has never been recorded.
 */
function credentialAge($changed_at) {
    $changed_at = trim((string) $changed_at);
    if ($changed_at === '' || strpos($changed_at, '0000-00-00') === 0) {
        return null;
    }
    $changed = strtotime($changed_at);
    if (!$changed) {
        return null;
    }
    $days = max(0, intval(floor((time() - $changed) / 86400)));
    if ($days >= CREDENTIAL_OVERDUE_DAYS) {
        $state = 'overdue';
        $tone = 'danger';
    } elseif ($days >= CREDENTIAL_ROTATE_DAYS) {
        $state = 'due';
        $tone = 'warning';
    } else {
        $state = 'fresh';
        $tone = 'success';
    }
    $text = $days === 0 ? 'Changed today' : ($days === 1 ? 'Changed yesterday' : ($days < 60 ? "Changed $days days ago" : 'Changed ' . timeAgo(date('Y-m-d', $changed))));
    return ['state' => $state, 'tone' => $tone, 'days' => $days, 'text' => $text, 'date' => date('Y-m-d', $changed)];
}

/** The age as a soft pill - green, amber when due for rotation, red when overdue. '' when unknown. */
function credentialAgePill($age, $short = false) {
    if (!$age) {
        return '';
    }
    $tone = $age['tone'];
    $label = $short ? ($age['days'] < 60 ? $age['days'] . 'd' : ($age['days'] < 730 ? round($age['days'] / 30) . 'mo' : round($age['days'] / 365) . 'y')) : $age['text'];
    $title = $age['text'] . ($age['state'] === 'fresh' ? '' : ' - due for rotation');
    return '<span class="badge rounded-pill bg-' . $tone . '-subtle text-' . $tone . '-emphasis border border-' . $tone . '-subtle fw-normal" title="' . escapeHtml($title) . '">'
        . '<i class="fas fa-' . ($age['state'] === 'fresh' ? 'check' : 'history') . ' me-1"></i>' . escapeHtml($label) . '</span>';
}

/**
 * A 2FA seed as it is stored - the base32 secret, uppercase, without spaces
 * or dashes - from what was pasted: the secret as an app shows it ("abcd efgh
 * ...") or a whole otpauth:// link from the QR code. '' for nothing, false
 * when it is not a seed - real ones are 16 to about 64 characters, and over
 * 256 would not fit the column once encrypted.
 */
function credentialOtpSeed($input) {
    $input = trim((string) $input);
    if ($input === '') {
        return '';
    }
    if (stripos($input, 'otpauth://') === 0) {
        $query = [];
        parse_str((string) parse_url($input, PHP_URL_QUERY), $query);
        $input = (string) ($query['secret'] ?? '');
    }
    $seed = strtoupper(preg_replace('/[\s\-]+/', '', $input));
    $seed = rtrim($seed, '=');
    if ($seed === '' || !preg_match('/^[A-Z2-7]+$/', $seed) || strlen($seed) < 16 || strlen($seed) > 256) {
        return false;
    }
    return $seed;
}

/*
 * A 2FA key is kept encrypted with the vault, as the username and password are: this, then what
 * encryptCredentialEntry() gives. A key without it was saved before they were
 * encrypted - it still works, and credentialOtpVaultStored() encrypts it. Nothing a key can be
 * (base32, or an otpauth:// link) starts with this.
 */
define('CREDENTIAL_OTP_VAULT', 'vault:');

/** A 2FA key to store - '' for none, false when the vault is not open with this session. */
function credentialOtpEncrypt($seed) {
    $seed = (string) $seed;
    if ($seed === '') {
        return '';
    }
    $ciphertext = encryptCredentialEntry($seed);
    return $ciphertext === false ? false : CREDENTIAL_OTP_VAULT . $ciphertext;
}

/** The same with an API key's decrypt password (api/v1/credentials) - false when that doesn't open the vault. */
function apiCredentialOtpEncrypt($seed, $api_key_decrypt_hash, #[\SensitiveParameter]$api_key_decrypt_password) {
    $seed = (string) $seed;
    if ($seed === '') {
        return '';
    }
    $ciphertext = apiEncryptCredentialEntry($seed, $api_key_decrypt_hash, $api_key_decrypt_password);
    return $ciphertext === false ? false : CREDENTIAL_OTP_VAULT . $ciphertext;
}

/**
 * A stored 2FA key as it was saved - decrypted with this session's vault, or as it is when it
 * was saved before keys were encrypted. '' for none, or when it will not decrypt.
 */
function credentialOtpSecret($stored) {
    $stored = (string) $stored;
    if (strpos($stored, CREDENTIAL_OTP_VAULT) !== 0) {
        return $stored;
    }
    $seed = decryptCredentialEntry(substr($stored, strlen(CREDENTIAL_OTP_VAULT)));
    return is_string($seed) ? $seed : '';
}

/** The same with an API key's decrypt password. */
function apiCredentialOtpSecret($stored, $api_key_decrypt_hash, #[\SensitiveParameter]$api_key_decrypt_password) {
    $stored = (string) $stored;
    if (strpos($stored, CREDENTIAL_OTP_VAULT) !== 0) {
        return $stored;
    }
    $seed = apiDecryptCredentialEntry(substr($stored, strlen(CREDENTIAL_OTP_VAULT)), $api_key_decrypt_hash, $api_key_decrypt_password);
    return is_string($seed) ? $seed : '';
}

/*
 * Encrypt the 2FA keys saved before keys were encrypted, with this session's vault - $limit at a
 * time, from includes/check_login.php, once a session until there are none left. A session whose
 * vault doesn't open (vaultSessionOpens()) leaves them for the next agent. Each is tidied as a
 * new one is (credentialOtpSeed() - or kept as it is when it isn't a seed), written only when it
 * decrypts back to that, and only over the key it read, so two sessions at once can't both do one.
 */
function credentialOtpVaultStored($limit = 500) {
    global $mysqli;
    if (!empty($_SESSION['credential_otp_vaulted'])) {
        return;
    }
    // Once a session either way - done, or no vault to do it with
    $_SESSION['credential_otp_vaulted'] = true;
    if (!vaultSessionOpens()) {
        return;
    }
    $prefix = escapeSql(CREDENTIAL_OTP_VAULT);
    $sql = mysqli_query($mysqli, "SELECT credential_id, credential_otp_secret FROM credentials
        WHERE credential_otp_secret <> '' AND credential_otp_secret NOT LIKE '$prefix%' LIMIT " . intval($limit));
    $done = 0;
    while ($row = mysqli_fetch_assoc($sql)) {
        $stored = (string) $row['credential_otp_secret'];
        $seed = credentialOtpSeed($stored);
        $seed = is_string($seed) ? $seed : trim($stored);
        $sealed = credentialOtpEncrypt($seed);
        if ($sealed === false || ($seed !== '' && credentialOtpSecret($sealed) !== $seed)) {
            return;
        }
        mysqli_query($mysqli, "UPDATE credentials SET credential_otp_secret = '" . escapeSql($sealed) . "'
            WHERE credential_id = " . intval($row['credential_id']) . " AND credential_otp_secret = '" . escapeSql($stored) . "'");
        $done += mysqli_affected_rows($mysqli) > 0 ? 1 : 0;
    }
    if ($done) {
        logAudit("Credential", "Encrypt", "Encrypted $done 2FA key" . ($done === 1 ? '' : 's') . " saved before 2FA keys were kept encrypted");
    }
    // More than one batch - the next page does the next
    if (mysqli_num_rows($sql) >= $limit) {
        unset($_SESSION['credential_otp_vaulted']);
    }
}

/**
 * The credential fields a New / Edit form posts, as a SQL SET list - the
 * username, password and 2FA seed encrypted (the seed tidied first). With
 * storage 'external' (and external_url, the link to the vault item) it keeps
 * no password or 2FA seed at all. The assets and contacts it is for are
 * links, set after (linkSet()). Null with $error set when it cannot be saved:
 * no name, a field too long, a 2FA seed that is not one, a vault link that
 * is not a web address, or a vault that did not open with this session
 * (encrypting would otherwise write nothing over the password).
 */
function credentialFormSet($post, $client_id, &$error = '') {
    $error = '';
    if (trim((string) ($post['name'] ?? '')) === '') {
        $error = 'A credential needs a name.';
        return null;
    }
    if ($too_long = checkCredentialLengths($post)) {
        $error = "The $too_long is too long to store.";
        return null;
    }
    // Kept in the client's own vault - nothing of the password or 2FA here, just where it is
    $external = credentialExternalReady() && ($post['storage'] ?? '') === 'external';
    $external_url = $external ? credentialExternalUrl($post['external_url'] ?? '') : '';
    if ($external && $external_url === '') {
        $error = 'Paste the link to the login in the vault - its https:// address.';
        return null;
    }
    $otp = $external ? '' : credentialOtpSeed($post['otp_secret'] ?? '');
    if ($otp === false) {
        $error = "That 2FA secret is not one - paste the key the site shows under \"can't scan the code\", or the otpauth:// link.";
        return null;
    }
    $username = encryptCredentialEntry(trim((string) ($post['username'] ?? '')));
    $password = $external ? '' : encryptCredentialEntry(trim((string) ($post['password'] ?? '')));
    $otp = $external ? '' : credentialOtpEncrypt($otp);
    if ($username === false || $password === false || $otp === false) {
        $error = vaultLocked() ? 'Your credentials are locked - ' . vaultLockedReason() . '. Unlock them (the lock beside a username), then save again.'
            : 'Your vault session has expired, so the login could not be encrypted - sign out and back in, then try again.';
        return null;
    }
    $text = function ($field, $length) use ($post) {
        return "'" . escapeSql(mb_substr(trim((string) ($post[$field] ?? '')), 0, $length)) . "'";
    };
    $fields = [
        'credential_name' => $text('name', 200),
        'credential_description' => $text('description', 500),
        'credential_uri' => $text('uri', 500),
        'credential_uri_2' => $text('uri_2', 500),
        'credential_username' => "'" . escapeSql($username) . "'",
        'credential_password' => "'" . escapeSql($password) . "'",
        'credential_otp_secret' => "'" . escapeSql($otp) . "'",
        'credential_note' => "'" . escapeSql(trim((string) ($post['note'] ?? ''))) . "'",
        'credential_favorite' => intval($post['favorite'] ?? 0) ? 1 : 0,
    ];
    if (credentialExternalReady()) {
        $fields['credential_external_url'] = "'" . escapeSql($external_url) . "'";
    }
    $set = [];
    foreach ($fields as $column => $value) {
        $set[] = "$column = $value";
    }
    return implode(', ', $set);
}

/** Replace a credential's tags with these - credential tags only, and an admin can type a new one in (tagSetForRecord()). */
function credentialSetTags($credential_id, $tag_ids) {
    tagSetForRecord('credential', $credential_id, (array) $tag_ids);
}

/** The username as stored, decrypted - '' when there is none or the vault is closed. */
function credentialUsername($row) {
    $ciphertext = (string) ($row['credential_username'] ?? '');
    if ($ciphertext === '') {
        return '';
    }
    $plain = decryptCredentialEntry($ciphertext);
    return $plain === false ? '' : (string) $plain;
}

/** The username with its copy button, or a dash. Raw in. */
function credentialUsernameHtml($username, $empty = '-') {
    $username = escapeHtml($username);
    if ($username === '' && vaultLocked()) {
        // Signed in with a passkey that didn't open the vault - their password, or a passkey that opens it, unlocks it (js/credentials.js)
        return '<a href="#" class="text-body-secondary text-decoration-none" data-vault-unlock data-vault-locked title="Unlock your credentials"><i class="fas fa-lock me-1"></i>Locked</a>';
    }
    if ($username === '') {
        return '<span class="text-body-secondary">' . $empty . '</span>';
    }
    return '<span class="itflow-credential-user text-truncate">' . $username . '</span><button type="button" class="itflow-copy clipboardjs" title="Copy username" data-clipboard-text="' . $username . '"><i class="far fa-copy"></i></button>';
}

/**
 * The password as dots, with an eye that fetches and shows it for a little
 * while and a copy button that fetches and copies it - both logged as a view
 * by agent/ajax.php. Nothing secret is in the page until asked for. The same
 * for an earlier password, given its password_history id.
 */
function credentialPasswordHtml($credential_id, $history_id = 0) {
    $credential_id = intval($credential_id);
    $history_id = intval($history_id);
    // Copying is the point here, so its copy button shows all the time (.itflow-copy-always).
    // With $history_id it is one of the credential's earlier passwords (credentialPasswordHistory())
    return '<span class="itflow-credential-pw itflow-copy-always" data-credential-id="' . $credential_id . '"' . ($history_id ? ' data-credential-history="' . $history_id . '"' : '') . '>'
        . '<span class="itflow-credential-pw-mask" aria-hidden="true">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</span>'
        . '<span class="itflow-credential-pw-value font-monospace" hidden></span>'
        . '<button type="button" class="itflow-credential-reveal" title="Show password" aria-label="Show password" aria-pressed="false"><i class="fas fa-eye"></i></button>'
        . '<button type="button" class="itflow-copy itflow-credential-copy" title="Copy password"><i class="far fa-copy"></i></button>'
        . '</span>';
}

/**
 * The current 2FA code, fetched when clicked, with how long it has left - it
 * follows on to the next code while it is on show, and a second click
 * copies it. '' when the credential has no 2FA.
 */
function credentialOtpHtml($credential_id, $has_otp) {
    if (!$has_otp) {
        return '';
    }
    $credential_id = intval($credential_id);
    return '<button type="button" class="itflow-credential-otp" data-credential-otp="' . $credential_id . '" title="Show the 2FA code">'
        . '<i class="far fa-clock me-1"></i><span class="itflow-credential-otp-code">2FA</span><span class="itflow-credential-otp-time"></span></button>';
}

/** Where the login is used - the link, opening in a new tab, and a copy button. '' without one. Raw in. */
function credentialUriHtml($uri, $max = 34) {
    $uri = trim((string) $uri);
    if ($uri === '') {
        return '';
    }
    $href = escapeUrl($uri);
    $label = escapeHtml(truncate(preg_replace('#^https?://#i', '', $uri), $max));
    return '<a href="' . $href . '" target="_blank" rel="noopener noreferrer" title="' . escapeHtml($uri) . '">' . $label . '<i class="fas fa-external-link-alt ms-1 small"></i></a>'
        . '<button type="button" class="itflow-copy clipboardjs" title="Copy link" data-clipboard-text="' . escapeHtml($uri) . '"><i class="far fa-copy"></i></button>';
}

/** A credential in a picker - its kind's icon and a quieter line under it (functions/format.php selectOptionData). */
function selectOptionCredential($row, $description = '') {
    return selectOptionData(['icon' => 'fas ' . credentialKind($row)['icon'], 'description' => $description, 'keywords' => $row['credential_uri'] ?? '']);
}

/**
 * Credentials to list somewhere - an asset's, a contact's, a vendor's or a
 * license's - each with its client's name like credentialRow(),
 * favorites first then by name, keyed by id. $where is SQL the caller built
 * from intval'd ids. Archived ones are left out unless asked for.
 */
function credentialRows($where, $include_archived = false) {
    global $mysqli;
    $sql = mysqli_query($mysqli, "SELECT credentials.*, client_name
        FROM credentials
        LEFT JOIN clients ON client_id = credential_client_id
        WHERE ($where)" . ($include_archived ? '' : ' AND credential_archived_at IS NULL') . "
        ORDER BY credential_favorite DESC, credential_name ASC
        LIMIT 500");
    $rows = [];
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $rows[intval($row['credential_id'])] = $row;
    }
    return $rows;
}

/**
 * What a credential is linked to (credentialLinks()), each as a small link,
 * the first $show of them and "+N more" opening its quick look - HTML, or ''
 * when there is nothing.
 */
function credentialLinksHtml(array $links, $credential_id, $show = 3) {
    $html = '';
    foreach (array_slice($links, 0, $show) as [$type, $id, $name, $extra]) {
        $open = function ($modal, $size = 'lg') use ($id, $name) {
            return '<a class="ajax-modal text-truncate" href="#" data-modal-size="' . $size . '" data-modal-url="modals/' . $modal . '.php?id=' . intval($id) . '">' . escapeHtml($name) . '</a>';
        };
        if ($type === 'asset') {
            $html .= '<span class="itflow-contact-ref"><span class="itflow-asset-icon itflow-asset-icon-sm itflow-vendor-tile-xs itflow-asset-tone-' . assetTypeTone($extra['asset_type']) . '" aria-hidden="true"><i class="fas fa-fw fa-' . getAssetIcon($extra['asset_type']) . '"></i></span>' . $open('asset/asset') . '</span>';
        } elseif ($type === 'contact') {
            $html .= contactLink(intval($extra['contact_client_id']), $id, $name, $extra['contact_photo']);
        } elseif ($type === 'vendor') {
            $html .= vendorLink($id, $name);
        } else {
            $html .= '<span class="itflow-contact-ref"><i class="fas fa-fw fa-' . ($type === 'software' ? 'cube' : 'stream') . ' text-body-secondary"></i>' . $open($type === 'software' ? 'software/software' : 'service/service') . '</span>';
        }
    }
    if (count($links) > $show) {
        $html .= '<a class="ajax-modal text-body-secondary" href="#" data-modal-url="modals/credential/credential.php?id=' . intval($credential_id) . '">+' . (count($links) - $show) . ' more</a>';
    }
    return $html;
}

/**
 * Credentials as a table, the same wherever they are listed outside the
 * credentials page - an asset's or contact's tab, a vendor's logins, a
 * license's: the credential (opening its quick look), the login with the
 * password and 2FA code on asking, how old the password is, and the actions.
 * Options: 'for' adds the assets and contacts it is for under its name
 * (on a vendor's or license's list, where that differs); 'unlink' is a function
 * of the row giving the URL that unlinks it from this page's record ('' for
 * none).
 */
function credentialTableHtml(array $rows, array $options = []) {
    $can_edit = credentialCan(2);
    $can_share = shareCanMake('Credential');
    $show_for = !empty($options['for']);
    $unlink = $options['unlink'] ?? null;
    $csrf = $_SESSION['csrf_token'] ?? '';
    $links = $show_for ? credentialLinks(array_keys($rows)) : [];
    $html = '<div class="table-responsive"><table class="table table-hover align-middle mb-0 itflow-credential-table">'
        . '<thead class="text-nowrap table-light"><tr><th>Credential</th><th>Login</th><th>Changed</th><th></th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $id = intval($row['credential_id']);
        $name = escapeHtml($row['credential_name']);
        $description = escapeHtml($row['credential_description']);
        $archived = !empty($row['credential_archived_at']);
        $quick = "modals/credential/credential.php?id=$id";
        $external = credentialExternal($row) !== '';

        $html .= '<tr><td class="itflow-credential-name-cell"><div class="d-flex align-items-center gap-2">' . credentialTile($row, 'sm') . '<div class="min-w-0">'
            . '<a class="fw-semibold text-body ajax-modal" href="#" data-modal-url="' . $quick . '">' . $name . '</a>'
            . (intval($row['credential_favorite']) ? '<i class="fas fa-star text-warning small ms-1" title="Favorite"></i>' : '')
            . ($description !== '' ? '<div class="small text-body-secondary text-truncate itflow-asset-desc" title="' . $description . '">' . $description . '</div>' : '');
        $owners = $show_for ? credentialLinksHtml(array_values(array_filter($links[$id] ?? [], function ($link) {
            return in_array($link[0], ['asset', 'contact'], true);
        })), $id) : '';
        if ($owners !== '') {
            $html .= '<div class="small d-flex flex-wrap column-gap-3 row-gap-1 mt-1 itflow-credential-owners">' . $owners . '</div>';
        }
        $html .= '</div></div></td>';

        $html .= '<td><div class="d-flex align-items-center small"><i class="fas fa-fw fa-user text-body-secondary me-1"></i>' . credentialUsernameHtml(credentialUsername($row)) . '</div>'
            . '<div class="d-flex align-items-center flex-wrap gap-2 mt-1 small">' . credentialSecretHtml($row) . '</div>';
        foreach (array_filter([$row['credential_uri'] ?? '', $row['credential_uri_2'] ?? '']) as $uri) {
            $html .= '<div class="small text-nowrap mt-1">' . credentialUriHtml($uri, 34) . '</div>';
        }
        $html .= '</td>';

        $html .= '<td class="text-nowrap">' . (($external ? '' : credentialAgePill(credentialAge($row['credential_password_changed_at']), true)) ?: '<span class="text-body-secondary">-</span>') . '</td>';

        // Its name opens the quick look - the menu has the rest, where there is any
        $actions = '';
        if ($can_edit && !$archived) {
            $actions .= '<a class="dropdown-item ajax-modal" href="#" data-modal-size="lg" data-modal-url="modals/credential/credential_edit.php?id=' . $id . '"><i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit</a>';
        }
        if ($can_share && !$archived && !$external) {
            $actions .= '<a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/share/share_add.php?type=Credential&amp;id=' . $id . '"><i class="fas fa-fw fa-share-alt text-secondary me-2"></i>Share</a>';
        }
        $unlink_url = $unlink ? (string) $unlink($row) : '';
        $tail = '';
        if ($unlink_url !== '') {
            $tail .= '<a class="dropdown-item" href="' . escapeHtml($unlink_url) . '"><i class="fas fa-fw fa-unlink text-secondary me-2"></i>Unlink</a>';
        }
        if ($can_edit && !$archived) {
            $tail .= '<a class="dropdown-item text-danger" href="post.php?archive_credential=' . $id . '&amp;csrf_token=' . escapeHtml($csrf) . '"><i class="fas fa-fw fa-archive me-2"></i>Archive</a>';
        }
        $actions .= ($actions !== '' && $tail !== '' ? '<div class="dropdown-divider"></div>' : '') . $tail;
        $html .= '<td class="text-end">' . ($actions !== '' ? '<div class="dropdown dropstart"><button class="btn btn-sm btn-light" title="More actions" type="button" data-bs-toggle="dropdown"><i class="fas fa-fw fa-ellipsis-v"></i></button>'
            . '<div class="dropdown-menu">' . $actions . '</div></div>' : '') . '</td></tr>';
    }
    return $html . '</tbody></table></div>';
}

/**
 * Credentials as a short list for the quick looks (an asset's, a contact's):
 * each one's tile and name opening its own quick look, the login with the
 * password and 2FA code on asking, and how old the password is. Rows from
 * credentialRows().
 */
function credentialListHtml(array $rows) {
    $html = '<ul class="list-unstyled mb-0 itflow-links">';
    foreach ($rows as $row) {
        $link_row = $row + ['id' => $row['credential_id'], 'name' => $row['credential_name']];
        $html .= '<li class="itflow-link-row">' . linkRowHtml('credential', $link_row, $row['credential_client_id'])
            . (credentialExternal($row) !== '' ? '' : credentialAgePill(credentialAge($row['credential_password_changed_at']), true)) . '</li>';
    }
    return $html . '</ul>';
}

/**
 * What each credential is linked to - assets, contacts, vendors, licenses and
 * services, in that order, leaving out archived ones - for the whole page at
 * once: [credential_id => [['type', 'id', 'name', extra], ...]], extra being
 * what draws an asset's icon or a contact's avatar.
 */
function credentialLinks(array $credential_ids) {
    global $mysqli;
    $credential_ids = array_values(array_unique(array_filter(array_map('intval', $credential_ids))));
    $links = array_fill_keys($credential_ids, []);
    if (!$credential_ids) {
        return $links;
    }
    $in = implode(',', $credential_ids);
    $sources = [
        'asset' => "SELECT l.credential_id, a.asset_id, a.asset_name, a.asset_type FROM asset_credentials l JOIN assets a ON a.asset_id = l.asset_id AND a.asset_archived_at IS NULL WHERE l.credential_id IN ($in) ORDER BY a.asset_name",
        'contact' => "SELECT l.credential_id, c.contact_id, c.contact_name, c.contact_title, c.contact_photo, c.contact_client_id FROM contact_credentials l JOIN contacts c ON c.contact_id = l.contact_id AND c.contact_archived_at IS NULL WHERE l.credential_id IN ($in) ORDER BY c.contact_name",
        'vendor' => "SELECT l.credential_id, v.vendor_id, v.vendor_name FROM vendor_credentials l JOIN vendors v ON v.vendor_id = l.vendor_id AND v.vendor_archived_at IS NULL WHERE l.credential_id IN ($in) ORDER BY v.vendor_name",
        'software' => "SELECT l.credential_id, s.software_id, s.software_name FROM software_credentials l JOIN software s ON s.software_id = l.software_id AND s.software_archived_at IS NULL WHERE l.credential_id IN ($in) ORDER BY s.software_name",
        'service' => "SELECT l.credential_id, s.service_id, s.service_name FROM service_credentials l JOIN services s ON s.service_id = l.service_id AND s.service_archived_at IS NULL WHERE l.credential_id IN ($in) ORDER BY s.service_name",
    ];
    foreach ($sources as $type => $query) {
        $sql = mysqli_query($mysqli, $query);
        while ($row = mysqli_fetch_assoc($sql)) {
            $values = array_values($row);
            $links[intval($values[0])][] = [$type, intval($values[1]), $values[2], array_slice($row, 3)];
        }
    }
    return $links;
}

/** The share links still open for each credential, for the whole page at once: [credential_id => [share rows]]. */
function credentialShares(array $credential_ids) {
    global $mysqli;
    $credential_ids = array_values(array_unique(array_filter(array_map('intval', $credential_ids))));
    $shares = array_fill_keys($credential_ids, []);
    if (!$credential_ids) {
        return $shares;
    }
    $sql = mysqli_query($mysqli, "SELECT item_id, item_related_id, item_recipient, item_note, item_views, item_view_limit, item_created_at, item_expire_at
        FROM shared_items
        WHERE item_type = 'Credential' AND " . shareOpenSql() . "
        AND item_related_id IN (" . implode(',', $credential_ids) . ")
        ORDER BY item_expire_at ASC");
    while ($row = mysqli_fetch_assoc($sql)) {
        $shares[intval($row['item_related_id'])][] = $row;
    }
    return $shares;
}

/**
 * Who did what with a credential - its audit log entries (views, 2FA code
 * views, edits, rotations, links, shares), newest first.
 */
function credentialHistory($credential_id, $limit = 50) {
    global $mysqli;
    $credential_id = intval($credential_id);
    $limit = max(1, intval($limit));
    $sql = mysqli_query($mysqli, "SELECT log_action, log_description, log_created_at, user_name FROM logs
        LEFT JOIN users ON user_id = log_user_id
        WHERE log_type = 'Credential' AND log_entity_id = $credential_id
        ORDER BY log_id DESC LIMIT $limit");
    $rows = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $rows[] = $row;
    }
    return $rows;
}

/** The last time someone looked at the password or the 2FA code, and who - or null. */
function credentialLastViewed($credential_id) {
    global $mysqli;
    $credential_id = intval($credential_id);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT log_created_at, user_name FROM logs
        LEFT JOIN users ON user_id = log_user_id
        WHERE log_type = 'Credential' AND log_entity_id = $credential_id AND log_action IN ('View', 'View TOTP')
        ORDER BY log_id DESC LIMIT 1"));
    return $row ?: null;
}

/** Deleting a credential for good - its open share links go with it. Links and tags cascade. */
function credentialDeleteForGood($credential_id) {
    global $mysqli;
    $credential_id = intval($credential_id);
    mysqli_query($mysqli, "DELETE FROM shared_items WHERE item_type = 'Credential' AND item_related_id = $credential_id");
    mysqli_query($mysqli, "DELETE FROM credentials WHERE credential_id = $credential_id");
}

/**
 * Is password_history there yet (database update 4.0.4)? Until it is, no
 * earlier passwords are kept or shown.
 */
function credentialPasswordHistoryReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.0.4', '>=');
    }
    return $ready;
}

/**
 * A credential's password is about to be replaced - keep the one it has as
 * an earlier password: the encrypted value as it is stored (it stays
 * encrypted, with the same vault key) and when it was set, with who replaced
 * it. Only the newest CREDENTIAL_PASSWORD_HISTORY_KEEP are kept. $row is the
 * credential as it is now (credentialRow()); call this before the update, and
 * only when the password really changes and was not empty.
 */
function credentialPasswordKeep(array $row) {
    global $mysqli;
    $credential_id = intval($row['credential_id'] ?? 0);
    $ciphertext = (string) ($row['credential_password'] ?? '');
    if (!$credential_id || $ciphertext === '' || !credentialPasswordHistoryReady()) {
        return;
    }
    $set_at = trim((string) ($row['credential_password_changed_at'] ?? ''));
    $set_sql = $set_at !== '' && strpos($set_at, '0000-00-00') !== 0 ? "'" . escapeSql($set_at) . "'" : 'NULL';
    $user_id = intval($GLOBALS['session_user_id'] ?? 0);

    mysqli_query($mysqli, "INSERT INTO password_history SET password_history_password = '" . escapeSql($ciphertext) . "',
        password_history_set_at = $set_sql, password_history_user_id = $user_id, password_history_credential_id = $credential_id");

    // The oldest past the ones kept go
    $keep = CREDENTIAL_PASSWORD_HISTORY_KEEP;
    $oldest_kept = mysqli_fetch_row(mysqli_query($mysqli, "SELECT password_history_id FROM password_history
        WHERE password_history_credential_id = $credential_id
        ORDER BY password_history_id DESC LIMIT 1 OFFSET " . ($keep - 1)));
    if ($oldest_kept) {
        mysqli_query($mysqli, "DELETE FROM password_history WHERE password_history_credential_id = $credential_id AND password_history_id < " . intval($oldest_kept[0]));
    }
}

/**
 * A credential's earlier passwords, newest first: each one's id, when it was
 * set and replaced, and who replaced it. The passwords stay encrypted - they
 * are fetched one at a time when asked for (agent/ajax.php), like the current
 * one. [] before the update.
 */
function credentialPasswordHistory($credential_id) {
    global $mysqli;
    $credential_id = intval($credential_id);
    if (!$credential_id || !credentialPasswordHistoryReady()) {
        return [];
    }
    $sql = mysqli_query($mysqli, "SELECT password_history_id, password_history_set_at, password_history_replaced_at, user_name
        FROM password_history
        LEFT JOIN users ON user_id = password_history_user_id AND password_history_user_id > 0
        WHERE password_history_credential_id = $credential_id
        ORDER BY password_history_id DESC");
    $rows = [];
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $rows[] = $row;
    }
    return $rows;
}

/** One earlier password with its credential's id and client - raw, or null. */
function credentialPasswordHistoryRow($history_id) {
    global $mysqli;
    $history_id = intval($history_id);
    if (!$history_id || !credentialPasswordHistoryReady()) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT password_history.*, credential_id, credential_name, credential_client_id, credential_archived_at
        FROM password_history
        JOIN credentials ON credential_id = password_history_credential_id
        WHERE password_history_id = $history_id
        LIMIT 1"));
    return $row ?: null;
}

/**
 * Which credentials share their password with another of the same client's:
 * [credential_id => [other credential_id => its name, ...]], only for the
 * ones that do. It compares the passwords themselves, so it decrypts each one
 * in $where with the agent's vault key - nothing is kept, logged or put in
 * the page but which ones match. Archived credentials and empty passwords are
 * left out. $where is SQL on credentials that the caller built: the client,
 * the agent's client scope. [] when the vault did not open.
 */
function credentialReusedPasswords($where) {
    global $mysqli;
    $groups = [];
    $sql = mysqli_query($mysqli, "SELECT credential_id, credential_name, credential_client_id, credential_password FROM credentials
        WHERE credential_archived_at IS NULL AND credential_password IS NOT NULL AND credential_password <> '' AND ($where)");
    while ($sql && $row = mysqli_fetch_assoc($sql)) {
        $password = decryptCredentialEntry($row['credential_password']);
        if ($password === false || $password === '') {
            continue;
        }
        $groups[intval($row['credential_client_id']) . ':' . hash('sha256', $password)][intval($row['credential_id'])] = $row['credential_name'];
    }
    unset($password);
    $reused = [];
    foreach ($groups as $group) {
        if (count($group) < 2) {
            continue;
        }
        foreach ($group as $id => $name) {
            $others = $group;
            unset($others[$id]);
            $reused[$id] = $others;
        }
    }
    return $reused;
}

/** "Same password as Firewall admin and 2 more" - a reused-password pill for a credential, '' when it isn't. $others from credentialReusedPasswords(). */
function credentialReusedPill(array $others) {
    if (!$others) {
        return '';
    }
    $names = array_values($others);
    $title = 'Same password as ' . (count($names) <= 3 ? implode(', ', $names) : implode(', ', array_slice($names, 0, 3)) . ' and ' . (count($names) - 3) . ' more') . ' - change one of them';
    return '<span class="badge rounded-pill bg-danger-subtle text-danger-emphasis border border-danger-subtle fw-normal" title="' . escapeHtml($title) . '" data-credential-reused>'
        . '<i class="fas fa-clone me-1"></i>Reused</span>';
}
