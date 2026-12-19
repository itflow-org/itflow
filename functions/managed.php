<?php

/*
 * ITFlow - Managed mode: one ITFlow managing others
 *
 * Any ITFlow can be a MANAGER (Managed Instances, under Support) and any can be MANAGED
 * (Admin > Managed By) - or both, for a reseller managed by its provider.
 *
 * The instance does all the talking. Connecting it uses a one-time code from the manager;
 * from then on its Manager Check-in cron job calls the manager every minute with a health
 * report, and gets back what the manager sets for it (seat limit, white-label key, updates,
 * active, read-only or suspended) and anything it has asked (update now, check for updates).
 * The manager never has to reach an instance, so instances can sit behind NAT and firewalls.
 *
 * Support sign-in is the one thing that goes the other way, through the browser: the manager
 * signs a two-minute link with its own key (managerSign()) and the instance checks it with the
 * public half it was given when it connected - so an instance's database can't be used to sign
 * anyone into any other instance. The person signs in as the instance's support user, which
 * takes no seat, has no password and can't open the credential vault.
 *
 * On a managed instance, what the manager sets is locked: seat limit, white label and updates.
 * Everything else stays the instance's own. $config_manager_required = true in config.php
 * stops its admins disconnecting it - for a provider hosting it.
 *
 * Both sides are off until config.php turns them on (managerEnabled(), managedEnabled()), and
 * a side that's off isn't there at all - no pages, menu entries, cron jobs or endpoints, nothing
 * locked and no support sign-in.
 */

/* What each mode means - read-only lets people look, suspended shuts the doors */
const MANAGED_MODES = ['active' => 'Active', 'read_only' => 'Read-only', 'suspended' => 'Suspended'];

/* A connection code works for a week */
const MANAGED_ENROLL_DAYS = 7;

/* No check-in for this long and the manager calls an instance offline */
const MANAGED_OFFLINE_MINUTES = 10;

// How long a problem lasts before it opens a ticket - so a blip doesn't (managerIssueTickets())
const MANAGED_ISSUE_GRACE_MINUTES = 10;

// The usage figures an instance counts each day (managedUsage()), each a managed_instance_stats column
const MANAGED_USAGE_FIGURES = ['tickets_opened', 'tickets_email', 'tickets_resolved', 'replies', 'invoices', 'payments',
    'agent_signins', 'portal_signins', 'emails_sent', 'emails_failed', 'api_calls'];

/* A support sign-in link works this long; the session it opens, this long */
const MANAGED_SUPPORT_LINK_SECONDS = 120;
const MANAGED_SUPPORT_SESSION_HOURS = 2;

/*
 * How a check-in's report can travel: as one base64url string of its JSON, for a manager that
 * says it reads that (report_encoding in its answers). A web application firewall in front of a
 * manager - ModSecurity's Core Rule Set, say - reads the plain report's cron command
 * (/usr/bin/php ... cron.php) and any error text in it as an attack and answers 403.
 */
const MANAGED_REPORT_ENCODING = 'base64url';

/*
 * An instance's errors go to a manager that asks for them (send_errors in its answers) in full,
 * at most this many at each check-in - a backlog bigger than MANAGED_ERRORS_BACKLOG is cut to
 * its newest. The manager keeps them MANAGED_ERRORS_KEEP_DAYS, and no more than
 * MANAGED_ERRORS_KEEP of an instance's (cron/managed_instances.php).
 */
const MANAGED_ERRORS_PER_CHECKIN = 50;
const MANAGED_ERRORS_BACKLOG = 1000;
const MANAGED_ERRORS_KEEP_DAYS = 90;
const MANAGED_ERRORS_KEEP = 10000;

/* What a manager can ask of an instance - each one managedRunCommand() knows */
const MANAGED_COMMANDS = ['update_now', 'check_updates', 'clear_logs', 'delete_backups'];

/* An instance's backups, set from its manager (managedBackupPolicy()) - '' leaves them to its own admins */
const MANAGED_BACKUP_SCHEDULES = ['' => 'Its admins decide', 'nightly' => 'Every night', 'off' => 'Off - none on a schedule'];

/* Clear Errors - what it clears (managedClearLogsOptions()) */
const MANAGED_CLEAR_WHAT = ['errors' => 'Errors', 'problems' => 'Errors and warnings', 'all' => 'Every entry'];
const MANAGED_CLEAR_DAYS = [0 => 'Any age', 1 => 'Older than a day', 7 => 'Older than a week', 30 => 'Older than 30 days', 90 => 'Older than 90 days'];

/* The cron jobs that keep running while an instance is read-only or suspended */
const MANAGED_KEEP_JOBS = [
    'read_only' => ['manager_checkin', 'update_check', 'app_update', 'backup', 'mail_queue'],
    'suspended' => ['manager_checkin', 'update_check', 'app_update', 'backup'],
];

/* ------------------------------------------------------------------- Both sides */

/*
 * Whether config.php turns each side on - both are off unless it does:
 *
 *   $config_enable_managed_instances = true;   this ITFlow manages others (Managed Instances, under Support,
 *                                              api/managed/, the Managed Instances cron job)
 *   $config_enable_managed_by = true;          another ITFlow can manage this one (Admin > Managed By,
 *                                              the Manager Check-in cron job, support sign-in, locks)
 *
 * $config_manager_required = true (managedRequired()) turns the second on as well. Turning a side
 * off keeps what it holds: an instance stays connected but stops checking in, and its manager's
 * locks, read-only and suspended lift; a manager keeps its instances, which are told it isn't
 * answering and keep trying.
 */
function managerEnabled(): bool
{
    global $config_enable_managed_instances;
    return !empty($config_enable_managed_instances);
}

function managedEnabled(): bool
{
    global $config_enable_managed_by;
    return !empty($config_enable_managed_by) || managedRequired();
}

function managedBase64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function managedBase64UrlDecode(string $data): string
{
    return (string) base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
}

/* A random UUID (v4) - an instance's name to its manager */
function managedUuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}

/*
 * This install's address - config.php's $config_base_url, over https unless config.php allows
 * plain http and this request came that way. Kept by the instance when it connects, because
 * cron has no request.
 */
function managedRequestBaseUrl(): string
{
    global $config_base_url, $config_https_only;

    $https = !isset($config_https_only) || $config_https_only
        || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https';

    return ($https ? 'https' : 'http') . '://' . rtrim((string) $config_base_url, '/');
}

/* POST JSON and read JSON back - ['ok', 'code', 'json', 'err'] */
function managedHttpJson(string $url, array $body, array $headers = []): array
{
    // Development mode: a copy doesn't talk to a manager as the ITFlow it was copied from (functions/dev_mode.php)
    if (devModeOn()) {
        return ['ok' => false, 'code' => 0, 'json' => [], 'err' => 'Development mode - this server doesn\'t talk to a manager'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT => 'ITFlow managed mode',
        // An http address moved to https still gets the POST, not a GET
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_POSTREDIR => CURL_REDIR_POST_ALL,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    curl_close($ch);

    $json = is_string($raw) ? json_decode($raw, true) : null;

    return ['ok' => $raw !== false && $code >= 200 && $code < 300 && is_array($json), 'code' => $code, 'json' => is_array($json) ? $json : [], 'err' => $err];
}

/* ------------------------------------------------- Managed instance (this ITFlow) */

/*
 * What this ITFlow knows about its manager (settings.config_managed) - [] when it isn't
 * managed, or its database hasn't caught up with managed mode yet. Read once a request.
 *
 *   manager_url, manager_name, public_key  who manages it, and the key it signs with
 *   uuid, secret                            how it identifies itself when it checks in
 *   self_url                                its own address, as it was when it connected
 *   state                                   what the manager last set (managedState())
 *   support_user_id                         the user support signs in as
 *   last_checkin_at, last_error             how the last check-in went
 *   report_encoding                         how the manager reads a report - 'base64url', or '' for plain JSON
 *   acks                                    answers to commands, sent with the next check-in
 *   metrics                                 disk and database size, measured every half hour
 *   usage                                   how much it was used today and yesterday, counted every ten minutes (managedUsage())
 *   white_label_applied                     the key the manager put in, if it did
 *   nonces                                  support links already used, until they expire
 */
function managedConfig(bool $refresh = false): array
{
    global $mysqli;
    static $config = null;

    if ($config === null || $refresh) {
        $config = [];
        try {
            $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_managed FROM settings WHERE company_id = 1"));
            $decoded = json_decode((string) ($row[0] ?? ''), true);
            $config = is_array($decoded) ? $decoded : [];
        } catch (Throwable $e) {
            // The column arrives with a migration - before it, nothing is managed
            $config = [];
        }
    }

    return $config;
}

function managedConfigSave(array $config): void
{
    global $mysqli;

    $json = $config ? mysqli_real_escape_string($mysqli, (string) json_encode($config)) : '';
    mysqli_query($mysqli, "UPDATE settings SET config_managed = " . ($json === '' ? 'NULL' : "'$json'") . " WHERE company_id = 1");
    managedConfig(true);
}

/* Managed - connected to a manager, with config.php's Managed By on (managedEnabled()) */
function managedIsManaged(): bool
{
    return managedEnabled() && managedConnected();
}

/* Connected to a manager, whether or not config.php has Managed By on */
function managedConnected(): bool
{
    $config = managedConfig();
    return !empty($config['manager_url']) && !empty($config['uuid']) && !empty($config['secret']);
}

/* What the manager set, with nothing missing */
function managedState(): array
{
    $state = managedIsManaged() ? (array) (managedConfig()['state'] ?? []) : [];

    return [
        'mode' => isset(MANAGED_MODES[$state['mode'] ?? '']) ? $state['mode'] : 'active',
        'message' => (string) ($state['message'] ?? ''),
        'seat_limit' => max(0, intval($state['seat_limit'] ?? 0)),
        'white_label_key' => isset($state['white_label_key']) && is_string($state['white_label_key']) ? $state['white_label_key'] : null,
        // White-labelled because the manager is - its own key, checked at each check-in and never kept here (managedCheckin())
        'white_label_passed' => !isset($state['white_label_key']) && managedIsManaged() && !empty(managedConfig()['white_label_until'])
            && strtotime((string) managedConfig()['white_label_until']) > strtotime('-7 days'),
        'update_policy' => ($state['update_policy'] ?? '') === 'auto' ? 'auto' : 'manual',
        'update_delay_days' => max(0, intval($state['update_delay_days'] ?? 7)),
        'backup' => managedBackupPolicy($state['backup'] ?? null),
        'manager_name' => (string) ($state['manager_name'] ?? (managedConfig()['manager_name'] ?? '')),
        'contact' => (string) ($state['contact'] ?? ''),
    ];
}

/* active, read_only or suspended - active unless a manager says otherwise */
function managedMode(): string
{
    return managedState()['mode'];
}

function managedManagerName(): string
{
    $name = managedState()['manager_name'];
    return $name !== '' ? $name : 'its manager';
}

/* Whether config.php keeps this install managed - its admins can't disconnect it */
function managedRequired(): bool
{
    global $config_manager_required;
    return !empty($config_manager_required);
}

/* The seat limit the manager set - 0 for none, when config.php's applies (getAgentUserLimit()) */
function managedSeatLimit(): int
{
    return managedState()['seat_limit'];
}

/* What the manager has locked here */
function managedLocks(): array
{
    $managed = managedIsManaged();
    $state = managedState();

    return [
        'seat_limit' => $managed && $state['seat_limit'] > 0,
        'white_label' => $managed && ($state['white_label_key'] !== null || $state['white_label_passed']),
        'updates' => $managed,
        'backups' => $managed && $state['backup'] !== null,
    ];
}

/*
 * Backups as a manager sets them, made safe - nightly or off, the time of the nightly one (HH:MM,
 * the instance's own), whether it is full or the database only, and how many of each type are
 * kept - or null, when they're left to the instance's own admins
 */
function managedBackupPolicy($backup): ?array
{
    if (!is_array($backup) || !in_array($backup['schedule'] ?? '', ['nightly', 'off'], true)) {
        return null;
    }
    $time = (string) ($backup['time'] ?? '');
    return [
        'schedule' => $backup['schedule'],
        'time' => preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time) ? $time : '02:00',
        'type' => ($backup['type'] ?? '') === 'database' ? 'database' : 'full',
        'keep' => min(100000, max(1, intval($backup['keep'] ?? 5))),
    ];
}

/* Backups as set, in words - "a full backup every night at 2:00 AM, keeping the last 5 of each type" */
function managedBackupPolicyText(array $policy): string
{
    $keep = 'keeping the last ' . intval($policy['keep']) . ' of each type';
    if ($policy['schedule'] !== 'nightly') {
        return "none on a schedule, $keep";
    }
    return ($policy['type'] === 'database' ? 'a database-only backup' : 'a full backup') . ' every night at ' . formatTime($policy['time']) . ", $keep";
}

/* The support user - while connected, even with Managed By off, so it never takes a seat */
function managedSupportUserId(): int
{
    return managedConnected() ? intval(managedConfig()['support_user_id'] ?? 0) : 0;
}

/* A manager's connection code - ITFLOW-MANAGE:<base64url {"u": manager address, "t": token}> - read, or null */
function managedParseCode(string $code): ?array
{
    $code = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^ITFLOW-MANAGE:([A-Za-z0-9_-]+)$/', $code, $match)) {
        return null;
    }
    $data = json_decode(managedBase64UrlDecode($match[1]), true);
    if (!is_array($data) || !is_string($data['u'] ?? null) || !is_string($data['t'] ?? null)
        || !preg_match('#^https?://[^\s/]+(/[^\s]*)?$#', $data['u']) || !preg_match('/^[a-f0-9]{64}$/', $data['t'])) {
        return null;
    }
    return ['manager_url' => rtrim($data['u'], '/'), 'token' => $data['t']];
}

/*
 * Connect this ITFlow to the manager a code is from. The code works once: the manager hands
 * back this instance's id and secret, its name and the public key it signs support sign-ins
 * with. Then a first check-in, so the page shows the answer straight away.
 */
function managedEnroll(string $code, string $self_url, &$error = ''): bool
{
    global $mysqli;

    if (!managedEnabled()) {
        $error = 'Managed By is off - add $config_enable_managed_by = true; to config.php first.';
        return false;
    }

    $parsed = managedParseCode($code);
    if (!$parsed) {
        $error = "That isn't a connection code - copy it again from the manager's Managed Instances page. It starts ITFLOW-MANAGE:";
        return false;
    }

    require_once __DIR__ . '/../includes/app_version.php';

    $company = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT company_name FROM companies WHERE company_id = 1"))[0] ?? '');
    $response = managedHttpJson($parsed['manager_url'] . '/api/managed/enroll.php', [
        'token' => $parsed['token'],
        'url' => $self_url,
        'company' => $company,
        'version' => APP_VERSION,
    ]);

    if (!$response['ok']) {
        $error = $response['json']['error'] ?? ($response['code'] ? "The manager answered " . $response['code'] . "." : "The manager couldn't be reached - " . ($response['err'] ?: 'no answer') . '.');
        return false;
    }

    $json = $response['json'];
    if (!preg_match('/^[a-f0-9-]{36}$/', (string) ($json['uuid'] ?? '')) || !preg_match('/^[a-f0-9]{64}$/', (string) ($json['secret'] ?? ''))
        || !str_contains((string) ($json['manager']['public_key'] ?? ''), 'BEGIN PUBLIC KEY')) {
        $error = "The manager's answer didn't make sense - is it running the same version of ITFlow?";
        return false;
    }

    managedConfigSave([
        'manager_url' => $parsed['manager_url'],
        'manager_name' => (string) ($json['manager']['name'] ?? ''),
        'public_key' => (string) $json['manager']['public_key'],
        'uuid' => $json['uuid'],
        'secret' => $json['secret'],
        'self_url' => rtrim($self_url, '/'),
        'connected_at' => date('Y-m-d H:i:s'),
        'state' => is_array($json['state'] ?? null) ? $json['state'] : [],
        // So the first check-in, just below, is already sent the way the manager reads it
        'report_encoding' => ($json['report_encoding'] ?? '') === MANAGED_REPORT_ENCODING ? MANAGED_REPORT_ENCODING : '',
    ]);
    managedApplyState();

    managedCheckin();

    return true;
}

/*
 * Leave the manager. Its support user is archived, which ends any support session, and a
 * white-label key the manager put in comes out. The manager is told, best effort.
 */
function managedDisconnect(string $why = 'disconnected'): void
{
    global $mysqli;

    $config = managedConfig();
    if (!$config) {
        return;
    }

    if ($why === 'disconnected' && !empty($config['manager_url'])) {
        managedHttpJson($config['manager_url'] . '/api/managed/checkin.php', ['disconnect' => true, 'auth' => ($config['uuid'] ?? '') . ':' . ($config['secret'] ?? '')],
            ['Authorization: Bearer ' . ($config['uuid'] ?? '') . ':' . ($config['secret'] ?? '')]);
    }

    $support_user_id = intval($config['support_user_id'] ?? 0);
    if ($support_user_id) {
        mysqli_query($mysqli, "UPDATE users SET user_archived_at = NOW(), user_status = 0 WHERE user_id = $support_user_id AND user_archived_at IS NULL");
    }

    if (($config['white_label_applied'] ?? '') === 'manager') {
        managedWhiteLabelOwn();
    } elseif (!empty($config['white_label_applied'])) {
        $applied = mysqli_real_escape_string($mysqli, (string) $config['white_label_applied']);
        mysqli_query($mysqli, "UPDATE settings SET config_whitelabel_key = '', config_whitelabel_enabled = 0 WHERE company_id = 1 AND config_whitelabel_key = '$applied'");
    }

    managedConfigSave([]);
}

/*
 * A restore and the manager. The connection is this install's, not its data's: a backup
 * carries settings.config_managed as it was where and when the backup was made - another
 * install's, this one's before it was given a new code, or none - so a restore puts back the
 * one this install had (backupRestoreArchive()). Connected before, it stays connected, with
 * what its manager set; not connected before, a backup doesn't connect it.
 *
 * Before the database is replaced: this install's connection, or [] when it has none.
 */
function managedRestoreKeep(): array
{
    managedConfig(true);
    return managedConnected() ? managedConfig() : [];
}

/*
 * After the database is replaced: the backup's connection goes the way a disconnect takes it -
 * its support user archived, its white label off - without telling its manager, as it belongs
 * to another install, or to this one, still in use. Then the connection kept goes back in.
 * Its support user is found again by its address, as the backup's users have their own ids,
 * and its white label and backups are put back as its manager set them - now, or at the next
 * check-in for a backup from before this version. What happened, for the restore to say; ''
 * for nothing.
 */
function managedRestorePut(array $kept): string
{
    global $mysqli;

    $restored = managedConfig(true);
    if ($restored) {
        managedDisconnect('restored');
    }

    if (!$kept) {
        return $restored ? 'This ITFlow was not managed before the restore, so the backup\'s connection to ' . managedManagerNameFrom($restored) . ' was left out' : '';
    }

    // A backup from before managed mode - its column, as that database update adds it
    if (!settingsColumnExists($mysqli, 'config_managed')) {
        $after = settingsColumnExists($mysqli, 'config_manager_keys') ? ' AFTER `config_manager_keys`' : '';
        mysqli_query($mysqli, "ALTER TABLE `settings` ADD `config_managed` MEDIUMTEXT DEFAULT NULL$after");
    }

    $email = mysqli_real_escape_string($mysqli, managedSupportEmail($kept));
    $support_user_id = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_email = '$email' AND user_type = 1 ORDER BY user_id DESC LIMIT 1"))[0] ?? 0);
    if ($support_user_id) {
        $kept['support_user_id'] = $support_user_id;
        // Active while it is managed - taking the backup's connection off just now may have archived it
        mysqli_query($mysqli, "UPDATE users SET user_status = 1, user_archived_at = NULL WHERE user_id = $support_user_id");
    } else {
        unset($kept['support_user_id']);
    }

    // The backup's settings are what's in effect now - nothing of the manager's is applied yet
    unset($kept['white_label_applied']);

    managedConfigSave($kept);

    try {
        managedApplyState();
    } catch (Throwable $e) {
        // A backup from before this version - its next check-in does it, once the database is updated
    }

    return 'Kept this ITFlow\'s connection to ' . managedManagerNameFrom($kept);
}

/* White label back to this ITFlow's own key, once its manager's isn't passed down - on while that key holds */
function managedWhiteLabelOwn(): void
{
    global $mysqli;

    $own = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_whitelabel_key FROM settings WHERE company_id = 1"))[0] ?? '');
    mysqli_query($mysqli, "UPDATE settings SET config_whitelabel_enabled = " . ($own !== '' && validateWhitelabelKey($own) ? 1 : 0) . " WHERE company_id = 1");
}

/*
 * Put what the manager set into effect where it lives elsewhere. The seat limit and mode are
 * read from managedState() where they're used; a white-label key set for this ITFlow goes where
 * Admin > Settings > Company keeps it, as it is the manager's, and the manager's own white label,
 * passed down, turns white label on without a key here.
 */
function managedApplyState(): void
{
    global $mysqli;

    $config = managedConfig();
    $state = managedState();
    $key = $state['white_label_key'];
    // A key the manager set for this ITFlow, or 'manager' for its own white label passed down
    $applied = $config['white_label_applied'] ?? null;

    if ($key !== null && $key !== $applied) {
        $valid = $key !== '' && validateWhitelabelKey($key);
        $key_sql = mysqli_real_escape_string($mysqli, $key);
        mysqli_query($mysqli, "UPDATE settings SET config_whitelabel_key = '$key_sql', config_whitelabel_enabled = " . ($valid ? 1 : 0) . " WHERE company_id = 1");
        $config['white_label_applied'] = $key;
        managedConfigSave($config);
    } elseif ($key === null) {
        // The manager stopped setting one - its key comes out, and the field is the instance's again
        if ($applied !== null && $applied !== 'manager') {
            $applied_sql = mysqli_real_escape_string($mysqli, (string) $applied);
            mysqli_query($mysqli, "UPDATE settings SET config_whitelabel_key = '', config_whitelabel_enabled = 0 WHERE company_id = 1 AND config_whitelabel_key = '$applied_sql'");
            unset($config['white_label_applied']);
            $applied = null;
            managedConfigSave($config);
        }
        if ($state['white_label_passed']) {
            // White-labelled as its manager is - on, whatever key of its own it has, which stays as it is
            mysqli_query($mysqli, "UPDATE settings SET config_whitelabel_enabled = 1 WHERE company_id = 1 AND config_whitelabel_enabled <> 1");
            if ($applied !== 'manager') {
                $config['white_label_applied'] = 'manager';
                managedConfigSave($config);
            }
        } elseif ($applied === 'manager') {
            managedWhiteLabelOwn();
            unset($config['white_label_applied']);
            managedConfigSave($config);
        }
    }

    // Backups, as the manager sets them - the Backup job's switch and time, what it makes and how
    // many are kept. Put back whenever they differ, so a change made here some other way doesn't last
    $backup = managedState()['backup'];
    if ($backup !== null) {
        $enabled = $backup['schedule'] === 'nightly' ? 1 : 0;
        $time = $backup['time'] . ':00';
        mysqli_query($mysqli, "UPDATE cron_jobs SET cron_job_enabled = $enabled, cron_job_schedule = 'Daily', cron_job_daily_at = '$time'
            WHERE cron_job_name = 'backup' AND (cron_job_enabled <> $enabled OR cron_job_schedule <> 'Daily' OR cron_job_daily_at IS NULL OR cron_job_daily_at <> '$time')");
        $changed = mysqli_affected_rows($mysqli) > 0;
        mysqli_query($mysqli, "UPDATE settings SET config_backup_retention_count = " . $backup['keep'] . ", config_backup_cron_type = '" . $backup['type'] . "'
            WHERE company_id = 1 AND (config_backup_retention_count <> " . $backup['keep'] . " OR config_backup_cron_type <> '" . $backup['type'] . "')");
        $changed = mysqli_affected_rows($mysqli) > 0 || $changed;
        if ($changed) {
            logAudit("Backup", "Edit", escapeSql(managedManagerName() . " set the backups - " . managedBackupPolicyText($backup)));
        }
    }
}

/*
 * A time from this install's clock, with its offset (2026-11-05T14:55:00-05:00) - the manager
 * may keep another time zone, and reads it right either way. null stays null.
 */
function managedIsoTime($datetime): ?string
{
    $time = $datetime ? strtotime((string) $datetime) : false;
    return $time ? date('c', $time) : null;
}

/* A directory's size in MB - du when it can be run, else walked */
function managedDirMb(string $dir): float
{
    if (!is_dir($dir)) {
        return 0.0;
    }
    if (function_exists('shellCommandsAvailable') && shellCommandsAvailable()) {
        $out = trim((string) shell_exec('du -sk ' . escapeshellarg($dir) . ' 2>/dev/null'));
        if (preg_match('/^(\d+)/', $out, $match)) {
            return round(intval($match[1]) / 1024, 1);
        }
    }
    $bytes = 0;
    try {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $bytes += $file->getSize();
        }
    } catch (Throwable $e) {
        // Unreadable in part - what was read is still something
    }
    return round($bytes / 1048576, 1);
}

/*
 * How much this ITFlow was used today and yesterday, by its own date - counts only, never what
 * any of it says: tickets opened (and those by email) and resolved, agents' replies, invoices
 * made, payments recorded, agents who signed in (not the support user) and client portal
 * sign-ins, emails sent and failed, and API calls - in all, and under each key's name. With
 * them, how many agents signed in over the last 30 days. ['days' => [date => counts],
 * 'agents_30d' => n] - each part that can't be counted (a table not there yet) left out.
 */
function managedUsage(): array
{
    global $mysqli;

    $since = date('Y-m-d', strtotime('-1 day'));
    $days = [date('Y-m-d') => [], $since => []];
    $support = managedSupportUserId();
    $not_support = $support ? " AND log_user_id <> $support" : '';
    // Each count, by day - a query giving the day and its figures, each figure under its key
    $count = function (string $sql, array $keys) use ($mysqli, &$days) {
        try {
            $result = mysqli_query($mysqli, $sql);
            while ($result && ($row = mysqli_fetch_row($result))) {
                if (isset($days[$row[0]])) {
                    foreach ($keys as $i => $key) {
                        $days[$row[0]][$key] = intval($row[$i + 1]);
                    }
                }
            }
            // A day with none is 0, not missing
            foreach ($days as $day => $figures) {
                foreach ($keys as $key) {
                    $days[$day][$key] = $days[$day][$key] ?? 0;
                }
            }
        } catch (Throwable $e) {
            // Not counted - left out
        }
    };
    $count("SELECT DATE(ticket_created_at) d, COUNT(*), SUM(ticket_source = 'Email') FROM tickets WHERE ticket_created_at >= '$since' GROUP BY d", ['tickets_opened', 'tickets_email']);
    $count("SELECT DATE(ticket_resolved_at) d, COUNT(*) FROM tickets WHERE ticket_resolved_at >= '$since' GROUP BY d", ['tickets_resolved']);
    $count("SELECT DATE(ticket_reply_created_at) d, COUNT(*) FROM ticket_replies WHERE ticket_reply_by > 0 AND ticket_reply_type <> 'Client' AND ticket_reply_created_at >= '$since' GROUP BY d", ['replies']);
    $count("SELECT DATE(invoice_created_at) d, COUNT(*) FROM invoices WHERE invoice_created_at >= '$since' GROUP BY d", ['invoices']);
    $count("SELECT DATE(payment_created_at) d, COUNT(*) FROM payments WHERE payment_created_at >= '$since' GROUP BY d", ['payments']);
    $count("SELECT DATE(log_created_at) d, COUNT(DISTINCT log_user_id) FROM logs WHERE log_type = 'Login' AND log_action = 'Success' AND log_created_at >= '$since'$not_support GROUP BY d", ['agent_signins']);
    $count("SELECT DATE(log_created_at) d, COUNT(*) FROM logs WHERE log_type = 'Client Login' AND log_action = 'Success' AND log_created_at >= '$since' GROUP BY d", ['portal_signins']);
    $count("SELECT DATE(email_sent_at) d, COUNT(*) FROM email_queue WHERE email_status = 3 AND email_sent_at >= '$since' GROUP BY d", ['emails_sent']);
    $count("SELECT DATE(email_failed_at) d, COUNT(*) FROM email_queue WHERE email_status = 2 AND email_failed_at >= '$since' GROUP BY d", ['emails_failed']);

    // API calls, in all and under each key's name - the ten most used
    try {
        $result = mysqli_query($mysqli, "SELECT api_key_usage_date, COALESCE(api_key_name, 'A deleted key'), SUM(api_key_usage_calls) AS calls FROM api_key_usage
            LEFT JOIN api_keys ON api_key_id = api_key_usage_key_id WHERE api_key_usage_date >= '$since' GROUP BY api_key_usage_date, api_key_usage_key_id ORDER BY calls DESC");
        foreach ($days as $day => $figures) {
            $days[$day]['api_calls'] = 0;
            $days[$day]['api_keys'] = [];
        }
        while ($result && ($row = mysqli_fetch_row($result))) {
            if (isset($days[$row[0]])) {
                $days[$row[0]]['api_calls'] += intval($row[2]);
                if (count($days[$row[0]]['api_keys']) < 10) {
                    $name = mb_substr((string) $row[1], 0, 100);
                    $days[$row[0]]['api_keys'][$name] = ($days[$row[0]]['api_keys'][$name] ?? 0) + intval($row[2]);
                }
            }
        }
        foreach ($days as $day => $figures) {
            $days[$day]['api_keys'] = (object) $days[$day]['api_keys'];
        }
    } catch (Throwable $e) {
        // No API usage table yet - left out
    }

    $agents_30d = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(DISTINCT log_user_id) FROM logs
        WHERE log_type = 'Login' AND log_action = 'Success' AND log_created_at > NOW() - INTERVAL 30 DAY$not_support"))[0] ?? 0);

    return ['days' => $days, 'agents_30d' => $agents_30d];
}

/*
 * How this ITFlow is doing, for its manager - versions, updates, cron, backups, errors,
 * agents against the seat limit and who they are, disk and database size (measured every
 * half hour, as walking the uploads folder isn't free), and how much it is used (counted every
 * ten minutes - managedUsage()). Times carry their offset (managedIsoTime()).
 */
function managedReport(): array
{
    global $mysqli;

    require_once __DIR__ . '/../includes/app_version.php';
    require_once __DIR__ . '/../includes/database_version.php';

    $config = managedConfig();
    $settings = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_current_database_version, config_enable_cron, config_cron_last_dispatch_at,
        config_update_latest_commit, config_update_pending_commits, config_update_checked_at, config_update_details FROM settings WHERE company_id = 1")) ?: [];

    $current_commit = gitCurrentCommit();
    $latest_commit = (string) ($settings['config_update_latest_commit'] ?? '');
    $details = json_decode((string) ($settings['config_update_details'] ?? ''), true) ?: [];
    $pending = json_decode((string) ($settings['config_update_pending_commits'] ?? ''), true) ?: [];
    $security = false;
    foreach ((array) ($details['changelog'] ?? []) as $section) {
        if (is_array($section) && preg_match('/^###\s+Security/mi', (string) ($section[1] ?? ''))) {
            $security = true;
        }
    }
    $release = (string) ($details['version'] ?? '');

    $app_update = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT cron_job_last_status, cron_job_last_finished_at, cron_job_last_error, cron_job_last_error_at
        FROM cron_jobs WHERE cron_job_name = 'app_update' LIMIT 1")) ?: [];
    $backup = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT backup_status, backup_created_at, backup_completed_at FROM backups
        WHERE backup_status IN ('Complete', 'Failed') ORDER BY backup_created_at DESC LIMIT 1")) ?: [];
    $backup_ok = mysqli_fetch_row(mysqli_query($mysqli, "SELECT MAX(backup_completed_at) FROM backups WHERE backup_status = 'Complete'"))[0] ?? null;
    $backup_job = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT cron_job_enabled, cron_job_daily_at FROM cron_jobs WHERE cron_job_name = 'backup' LIMIT 1")) ?: [];
    $backup_settings = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_backup_retention_count, config_backup_cron_type, config_whitelabel_enabled FROM settings WHERE company_id = 1")) ?: [];
    $white_label_on = intval($backup_settings['config_whitelabel_enabled'] ?? 0) === 1;
    $backup_schedule = [
        'on' => intval($backup_job['cron_job_enabled'] ?? 0) === 1,
        'time' => substr((string) ($backup_job['cron_job_daily_at'] ?? ''), 0, 5),
        'type' => (string) ($backup_settings['config_backup_cron_type'] ?? ''),
        'keep' => intval($backup_settings['config_backup_retention_count'] ?? 0),
    ];
    $backup_list = [];
    $result = mysqli_query($mysqli, "SELECT backup_id, backup_type, backup_status, backup_size, backup_source, backup_created_by, backup_created_at, backup_completed_at, backup_error
        FROM backups ORDER BY backup_created_at DESC, backup_id DESC LIMIT 100");
    while ($result && ($made = mysqli_fetch_assoc($result))) {
        $backup_list[] = [
            'id' => intval($made['backup_id']),
            'type' => (string) $made['backup_type'],
            'status' => (string) $made['backup_status'],
            'size' => intval($made['backup_size']),
            'source' => (string) $made['backup_source'],
            'by' => mb_substr((string) $made['backup_created_by'], 0, 100),
            'created_at' => managedIsoTime($made['backup_created_at']),
            'completed_at' => managedIsoTime($made['backup_completed_at']),
            'error' => $made['backup_status'] === 'Failed' ? mb_substr((string) $made['backup_error'], 0, 300) : '',
        ];
    }
    $errors = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM app_logs WHERE app_log_type = 'error' AND app_log_created_at > NOW() - INTERVAL 1 DAY"))[0] ?? 0);
    // The categories they were logged under, the most first - the errors themselves go in full to
    // a manager that asks for them (managedReportErrors())
    $error_categories = [];
    if ($errors) {
        $result = mysqli_query($mysqli, "SELECT COALESCE(app_log_category, '') AS category, COUNT(*) AS logged FROM app_logs
            WHERE app_log_type = 'error' AND app_log_created_at > NOW() - INTERVAL 1 DAY GROUP BY category ORDER BY logged DESC, category ASC LIMIT 10");
        while ($category = mysqli_fetch_assoc($result)) {
            $error_categories[mb_substr((string) $category['category'], 0, 100)] = intval($category['logged']);
        }
    }
    $clients = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM clients WHERE client_archived_at IS NULL AND client_lead = 0"))[0] ?? 0);

    // Who holds the seats - the active agents (not the support user, which takes none), then the
    // invites waiting in date - as getAgentSeatsTaken() counts them. API / service accounts are
    // listed with 'service' set, and take none either (functions/service_account.php)
    $agent_list = [];
    $support_user_id = managedSupportUserId();
    $service = function_exists('serviceAccountsReady') && serviceAccountsReady();
    $result = mysqli_query($mysqli, "SELECT user_name, user_email, user_token, role_name" . ($service ? ', user_service_account' : '') . ",
            (SELECT MAX(log_created_at) FROM logs WHERE log_user_id = users.user_id AND log_type = 'Login' AND log_action = 'Success') AS last_login
        FROM users LEFT JOIN user_roles ON role_id = user_role_id
        WHERE user_type = 1 AND user_status = 1 AND user_archived_at IS NULL" . ($support_user_id ? " AND user_id <> $support_user_id" : '') . "
        ORDER BY user_name ASC LIMIT 500");
    while ($user = mysqli_fetch_assoc($result)) {
        $agent_list[] = [
            'name' => mb_substr((string) $user['user_name'], 0, 120),
            'email' => mb_substr((string) $user['user_email'], 0, 200),
            'role' => mb_substr((string) ($user['role_name'] ?? ''), 0, 100),
            'mfa' => trim((string) ($user['user_token'] ?? '')) !== '',
            'service' => !empty($user['user_service_account']),
            'last_login' => managedIsoTime($user['last_login']),
        ];
    }
    if (function_exists('userInvitesReady') && userInvitesReady()) {
        $result = mysqli_query($mysqli, "SELECT invite_name, invite_email, role_name, invite_expires_at FROM user_invites LEFT JOIN user_roles ON role_id = invite_role_id
            WHERE invite_accepted_at IS NULL AND invite_cancelled_at IS NULL AND invite_expires_at > NOW() ORDER BY invite_created_at ASC LIMIT 500");
        while ($invite = mysqli_fetch_assoc($result)) {
            $agent_list[] = [
                'name' => mb_substr((string) $invite['invite_name'], 0, 120),
                'email' => mb_substr((string) $invite['invite_email'], 0, 200),
                'role' => mb_substr((string) ($invite['role_name'] ?? ''), 0, 100),
                'invited' => true,
                'expires_at' => managedIsoTime($invite['invite_expires_at']),
            ];
        }
    }
    $company = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT company_name FROM companies WHERE company_id = 1"))[0] ?? '');

    // Disk and database size, every half hour
    $metrics = (array) ($config['metrics'] ?? []);
    if (empty($metrics['measured_at']) || strtotime($metrics['measured_at']) < strtotime('-30 minutes')) {
        $db_mb = mysqli_fetch_row(mysqli_query($mysqli, "SELECT ROUND(SUM(data_length + index_length) / 1048576, 1) FROM information_schema.TABLES WHERE table_schema = DATABASE()"))[0] ?? 0;
        $metrics = ['uploads_mb' => managedDirMb(dirname(__DIR__) . '/uploads'), 'db_mb' => floatval($db_mb), 'measured_at' => date('Y-m-d H:i:s')];
        $config['metrics'] = $metrics;
        managedConfigSave($config);
    }

    // How much it's used - today and yesterday, by its own date - every ten minutes
    $usage = (array) ($config['usage'] ?? []);
    if (empty($usage['measured_at']) || strtotime($usage['measured_at']) < strtotime('-10 minutes')) {
        $usage = managedUsage() + ['measured_at' => date('Y-m-d H:i:s')];
        $config['usage'] = $usage;
        managedConfigSave($config);
    }

    return [
        'url' => (string) ($config['self_url'] ?? ''),
        'company' => $company,
        'reported_at' => date('c'),
        'timezone' => date_default_timezone_get(),
        'app' => [
            'version' => APP_VERSION,
            'commit' => substr($current_commit, 0, 7),
            'branch' => getRepoBranch(),
            'db_version' => (string) ($settings['config_current_database_version'] ?? ''),
            'db_latest' => LATEST_DATABASE_VERSION,
            'php' => PHP_VERSION,
        ],
        'update' => [
            'checked_at' => managedIsoTime($settings['config_update_checked_at'] ?? null),
            'available' => $latest_commit !== '' && $current_commit !== '' && $latest_commit !== $current_commit,
            'release' => $release !== '' && version_compare($release, APP_VERSION, '>') ? $release : '',
            'latest_commit' => substr($latest_commit, 0, 7),
            'commits' => count($pending),
            'security' => $security,
            'last' => [
                'status' => (string) ($app_update['cron_job_last_status'] ?? ''),
                'finished_at' => managedIsoTime($app_update['cron_job_last_finished_at'] ?? null),
                'error' => ($app_update['cron_job_last_status'] ?? '') === 'Failed' ? (string) ($app_update['cron_job_last_error'] ?? '') : '',
            ],
        ],
        'cron' => [
            'enabled' => !empty($settings['config_enable_cron']),
            'last_dispatch_at' => managedIsoTime($settings['config_cron_last_dispatch_at'] ?? null),
            // Its cron job - with the PHP that runs this when that's the command line (setup, or cron itself)
            'command' => (PHP_SAPI === 'cli' && PHP_BINARY !== '' && !preg_match('/\s/', PHP_BINARY) ? PHP_BINARY : 'php') . ' ' . dirname(__DIR__) . '/cron/cron.php',
        ],
        'backup' => [
            'last_status' => (string) ($backup['backup_status'] ?? ''),
            'last_at' => managedIsoTime($backup['backup_completed_at'] ?? ($backup['backup_created_at'] ?? null)),
            'last_ok_at' => managedIsoTime($backup_ok),
            // How they're set here, and the backups there are - never where they are
            'schedule' => $backup_schedule,
            'list' => $backup_list,
        ],
        'errors_24h' => $errors,
        // An object even when empty - {} rather than []
        'errors_by_category' => (object) $error_categories,
        'agents' => [
            'active' => getActiveAgentUserCount(),
            'invites' => function_exists('userInvitesHoldingSeats') ? userInvitesHoldingSeats() : 0,
            'limit' => getAgentUserLimit(),
            'list' => $agent_list,
        ],
        'clients' => $clients,
        'disk' => ['measured_at' => managedIsoTime($metrics['measured_at'] ?? null)] + $metrics,
        // An object even when empty - {} rather than []
        'usage' => ['days' => (object) ($usage['days'] ?? []), 'agents_30d' => intval($usage['agents_30d'] ?? 0), 'measured_at' => managedIsoTime($usage['measured_at'] ?? null)],
        'mode' => managedMode(),
        // What the manager can ask of it
        'commands' => MANAGED_COMMANDS,
        // Whether it's white-labelled, and whether that's its manager's - saying so tells the manager
        // it can take the manager's own key without keeping it
        'white_label' => ['on' => !empty($white_label_on), 'from_manager' => managedState()['white_label_passed']],
    ];
}

/*
 * The errors logged since the last check-in that sent them, in full - for a manager that asks
 * for them. Oldest first, MANAGED_ERRORS_PER_CHECKIN at a time; the first time, the last day's.
 * A backlog bigger than MANAGED_ERRORS_BACKLOG is cut to its newest, and a log cleared or
 * restored to before the last one sent starts again from the last day.
 * [errors, the app log id to send after next time].
 */
function managedReportErrors(array $config): array
{
    global $mysqli;

    $after = intval($config['errors_sent_id'] ?? 0);
    $newest = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT MAX(app_log_id) FROM app_logs"))[0] ?? 0);
    if ($after > $newest) {
        $after = 0;
    }
    $where = "app_log_type = 'error' AND " . ($after ? "app_log_id > $after" : "app_log_created_at > NOW() - INTERVAL 1 DAY");

    $waiting = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM app_logs WHERE $where"))[0] ?? 0);
    if ($waiting > MANAGED_ERRORS_BACKLOG) {
        $cut = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT app_log_id FROM app_logs WHERE $where ORDER BY app_log_id DESC LIMIT 1 OFFSET " . MANAGED_ERRORS_BACKLOG))[0] ?? 0);
        $where = "app_log_type = 'error' AND app_log_id > $cut";
    }

    $errors = [];
    $last = 0;
    if ($waiting) {
        $result = mysqli_query($mysqli, "SELECT app_log_id, app_log_category, app_log_details, app_log_created_at FROM app_logs
            WHERE $where ORDER BY app_log_id ASC LIMIT " . MANAGED_ERRORS_PER_CHECKIN);
        while ($error = mysqli_fetch_assoc($result)) {
            $last = intval($error['app_log_id']);
            $errors[] = [
                'id' => $last,
                'at' => managedIsoTime($error['app_log_created_at']),
                'category' => mb_substr((string) $error['app_log_category'], 0, 200),
                'details' => mb_substr((string) $error['app_log_details'], 0, 1000),
            ];
        }
    }

    return [$errors, $errors ? $last : max($after, $newest)];
}

/*
 * Check in with the manager - the Manager Check-in job's work, and done once on connecting.
 * Sends the report and the answers to last time's commands; takes back what the manager sets
 * and anything it asks. A manager that has removed this instance answers 410, and the
 * instance lets go. ['ok', 'error', 'commands' => how many it ran].
 */
function managedCheckin(): array
{
    $config = managedConfig();
    if (!managedIsManaged()) {
        return ['ok' => false, 'error' => 'Not managed', 'commands' => 0];
    }

    $report = managedReport();
    $config = managedConfig(true);
    $report['acks'] = array_values((array) ($config['acks'] ?? []));
    // Its errors in full, to a manager that has asked for them
    $errors_sent_id = null;
    if (!empty($config['send_errors'])) {
        [$report['errors'], $errors_sent_id] = managedReportErrors($config);
    }
    // To a manager that reads it, the report goes as one base64url string, which a firewall in
    // front of the manager has nothing to read as an attack (MANAGED_REPORT_ENCODING)
    $body = ($config['report_encoding'] ?? '') === MANAGED_REPORT_ENCODING
        ? ['report' => managedBase64UrlEncode((string) json_encode($report))]
        : $report;
    // In the body as well as the header - some web servers drop Authorization before PHP sees it
    $body['auth'] = $config['uuid'] . ':' . $config['secret'];

    $response = managedHttpJson($config['manager_url'] . '/api/managed/checkin.php', $body,
        ['Authorization: Bearer ' . $config['uuid'] . ':' . $config['secret']]);

    if ($response['code'] === 410 && !empty($response['json']['released'])) {
        managedDisconnect('released');
        appNotify("Management", "This ITFlow is no longer managed - " . escapeSql(managedManagerNameFrom($config)) . " removed it", "/admin/managed_by.php");
        logAudit("Management", "Release", "The manager removed this instance, so it is no longer managed");
        return ['ok' => true, 'error' => '', 'commands' => 0];
    }

    if (!$response['ok']) {
        $config['last_error'] = $response['json']['error'] ?? ($response['code'] ? "The manager answered " . $response['code'] : "The manager couldn't be reached - " . ($response['err'] ?: 'no answer'));
        $config['last_error_at'] = date('Y-m-d H:i:s');
        managedConfigSave($config);
        return ['ok' => false, 'error' => $config['last_error'], 'commands' => 0];
    }

    $json = $response['json'];
    $was_mode = managedMode();
    // The manager's own white-label key, when it passes it down - checked here, and only how long it
    // lasts is kept, so the key itself is never stored on this ITFlow
    if (is_array($json['state'] ?? null)) {
        $passed = is_string($json['state']['manager_white_label'] ?? null) ? validateWhitelabelKey($json['state']['manager_white_label']) : false;
        unset($json['state']['manager_white_label']);
        $config['white_label_until'] = $passed ? (string) ($passed['expires'] ?? '') : '';
    }
    $config['state'] = is_array($json['state'] ?? null) ? $json['state'] : ($config['state'] ?? []);
    if (!empty($config['state']['manager_name'])) {
        $config['manager_name'] = $config['state']['manager_name'];
    }
    $config['last_checkin_at'] = date('Y-m-d H:i:s');
    // How the manager reads the next report - a manager that stops saying gets plain JSON again
    $config['report_encoding'] = ($json['report_encoding'] ?? '') === MANAGED_REPORT_ENCODING ? MANAGED_REPORT_ENCODING : '';
    // Whether it wants the errors in full - and, if it was sent them and kept them, how far they got
    $config['send_errors'] = !empty($json['send_errors']);
    if ($errors_sent_id !== null && $config['send_errors']) {
        $config['errors_sent_id'] = $errors_sent_id;
    }
    unset($config['last_error'], $config['last_error_at']);
    $config['acks'] = [];
    managedConfigSave($config);
    managedApplyState();

    $now_mode = managedMode();
    if ($now_mode !== $was_mode) {
        logAudit("Management", "Mode", escapeSql(managedManagerName() . " set this ITFlow " . strtolower(MANAGED_MODES[$now_mode])));
    }

    // Commands - each answered on the next check-in
    $ran = 0;
    $acks = [];
    foreach ((array) ($json['commands'] ?? []) as $command) {
        if (!is_array($command) || !intval($command['id'] ?? 0)) {
            continue;
        }
        $acks[] = ['id' => intval($command['id'])] + managedRunCommand((string) ($command['command'] ?? ''), is_array($command['options'] ?? null) ? $command['options'] : []);
        $ran++;
    }
    if ($acks) {
        $config = managedConfig(true);
        $config['acks'] = $acks;
        managedConfigSave($config);
    }

    return ['ok' => true, 'error' => '', 'commands' => $ran];
}

function managedManagerNameFrom(array $config): string
{
    $name = (string) ($config['state']['manager_name'] ?? ($config['manager_name'] ?? ''));
    return $name !== '' ? $name : 'its manager';
}

/*
 * Do what the manager asked - ['ok', 'message']. The update goes through the same queue as
 * Maintenance > Update's button, so cron/app_update.php runs it in its own process and the
 * outcome shows in the next report. Clear Errors clears the app log entries $options says
 * (managedClearLogsOptions()), in the audit log.
 */
function managedRunCommand(string $command, array $options = []): array
{
    global $mysqli;

    switch ($command) {
        case 'update_now':
            if (!settingsColumnExists($mysqli, 'config_update_queued_at')) {
                return ['ok' => false, 'message' => 'This install has to be updated from a shell once - its database is too far behind to queue updates'];
            }
            mysqli_query($mysqli, "UPDATE settings SET config_update_queued_at = '" . date('Y-m-d H:i:s') . "' WHERE company_id = 1");
            mysqli_query($mysqli, "UPDATE cron_jobs SET cron_job_run_now = 1 WHERE cron_job_name = 'app_update'");
            logAudit("App", "Update", escapeSql(managedManagerName() . " queued an update to be applied by cron"));
            return ['ok' => true, 'message' => 'Update started'];
        case 'check_updates':
            mysqli_query($mysqli, "UPDATE cron_jobs SET cron_job_run_now = 1 WHERE cron_job_name = 'update_check'");
            return ['ok' => true, 'message' => 'Checked for updates'];
        case 'clear_logs':
            $options = managedClearLogsOptions($options);
            $sql = ['errors' => "app_log_type = 'error'", 'problems' => "app_log_type IN ('error', 'warning')", 'all' => '1 = 1'][$options['what']];
            if ($options['days']) {
                $sql .= " AND app_log_created_at < NOW() - INTERVAL " . $options['days'] . " DAY";
            }
            if ($options['category'] !== '') {
                $sql .= " AND app_log_category = '" . mysqli_real_escape_string($mysqli, $options['category']) . "'";
            }
            mysqli_query($mysqli, "DELETE FROM app_logs WHERE $sql");
            $cleared = mysqli_affected_rows($mysqli);
            $what = managedClearLogsText($options);
            if ($cleared > 0) {
                logAudit("App Log", "Delete", escapeSql(managedManagerName() . " cleared $cleared app log " . ($cleared === 1 ? 'entry' : 'entries') . " - $what"));
            }
            return ['ok' => true, 'message' => $cleared > 0 ? "Cleared $cleared - $what" : "Nothing to clear - $what"];
        case 'delete_backups':
            // The ones picked - or those of a type and age, but never one being made, one waiting,
            // or the newest finished one of each type
            $options = managedDeleteBackupsOptions($options);
            $where = "backup_status <> 'Running'";
            if ($options['ids']) {
                $where .= " AND backup_id IN (" . implode(', ', $options['ids']) . ")";
            } else {
                $where .= " AND backup_status <> 'Pending'";
                if ($options['type'] !== '') {
                    $where .= " AND backup_type = '" . $options['type'] . "'";
                }
                if ($options['days']) {
                    $where .= " AND COALESCE(backup_completed_at, backup_created_at) < NOW() - INTERVAL " . $options['days'] . " DAY";
                }
                foreach (backupAllTypes() as $type) {
                    $newest = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT backup_id FROM backups WHERE backup_status = 'Complete' AND backup_type = '$type'
                        ORDER BY backup_created_at DESC, backup_id DESC LIMIT 1"))[0] ?? 0);
                    if ($newest) {
                        $where .= " AND backup_id <> $newest";
                    }
                }
            }
            $deleted = 0;
            $bytes = 0;
            $what = managedDeleteBackupsText($options);
            $result = mysqli_query($mysqli, "SELECT backup_id, backup_type, backup_size, backup_created_at FROM backups WHERE $where");
            while ($backup = mysqli_fetch_assoc($result)) {
                if (backupDeleteById($mysqli, intval($backup['backup_id']))) {
                    $deleted++;
                    $bytes += intval($backup['backup_size']);
                    // The one picked, by name
                    if (count($options['ids']) === 1) {
                        $what = 'the ' . backupTypeLabel($backup['backup_type']) . ' from ' . date('M j, Y g:i A', strtotime($backup['backup_created_at']));
                    }
                }
            }
            if (!$deleted) {
                return ['ok' => true, 'message' => "Nothing to delete - $what"];
            }
            $text = "$deleted backup" . ($deleted === 1 ? '' : 's') . ($bytes > 0 ? ', ' . backupFormatBytes($bytes) : '');
            logAudit("Backup", "Delete", escapeSql(managedManagerName() . " deleted $text - $what"));
            appNotify("Backup", escapeSql(managedManagerName() . " deleted $text"), "/admin/backup.php");
            return ['ok' => true, 'message' => "Deleted $text - $what"];
    }

    return ['ok' => false, 'message' => "Not something this version of ITFlow can do ($command)"];
}

/*
 * A support sign-in link's payload, checked - signed by the manager, for this instance, in
 * date and not used before - or null, with $error.
 */
function managedVerifySupportToken(string $token, &$error = ''): ?array
{
    $config = managedConfig();
    if (!managedEnabled()) {
        $error = 'This ITFlow takes no support sign-ins - managed mode is off here.';
        return null;
    }
    if (!managedIsManaged() || empty($config['public_key'])) {
        $error = 'This ITFlow is not managed, so it takes no support sign-ins.';
        return null;
    }

    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        $error = "That isn't a support sign-in link.";
        return null;
    }
    [$body, $signature] = $parts;
    $public_key = openssl_pkey_get_public((string) $config['public_key']);
    if (!$public_key || openssl_verify($body, managedBase64UrlDecode($signature), $public_key, OPENSSL_ALGO_SHA256) !== 1) {
        $error = "That link wasn't signed by this ITFlow's manager.";
        return null;
    }

    $payload = json_decode(managedBase64UrlDecode($body), true);
    if (!is_array($payload) || ($payload['i'] ?? '') !== $config['uuid']) {
        $error = 'That link is for another ITFlow.';
        return null;
    }
    $expires = intval($payload['x'] ?? 0);
    // A minute's grace either way, for two servers' clocks
    if ($expires < time() - 60 || $expires > time() + MANAGED_SUPPORT_LINK_SECONDS + 60) {
        $error = 'That link has run out - sign in from the manager again.';
        return null;
    }
    $nonce = (string) ($payload['j'] ?? '');
    $nonces = array_filter((array) ($config['nonces'] ?? []), function ($until) {
        return $until > time();
    });
    if (!preg_match('/^[a-f0-9]{32}$/', $nonce) || isset($nonces[$nonce])) {
        $error = 'That link has been used - sign in from the manager again.';
        return null;
    }

    $nonces[$nonce] = $expires + 120;
    $config['nonces'] = $nonces;
    managedConfigSave($config);

    // A page to land on instead of the start page - one of this ITFlow's own, as a path
    $page = (string) ($payload['p'] ?? '');

    return [
        'name' => mb_substr(trim((string) ($payload['n'] ?? '')), 0, 120),
        'email' => mb_substr(trim((string) ($payload['e'] ?? '')), 0, 200),
        'page' => preg_match('#^(admin|agent)/[a-z0-9_]+\.php(\?[a-z0-9_=&%.+-]*)?$#i', $page) ? $page : '',
    ];
}

/* The support user's address for a manager - managed-support@<its host>.invalid, which no mail reaches */
function managedSupportEmail(array $config): string
{
    $host = preg_replace('/[^a-z0-9.-]/', '', strtolower((string) parse_url((string) ($config['manager_url'] ?? ''), PHP_URL_HOST))) ?: 'manager';
    return "managed-support@$host.invalid";
}

/*
 * The user support signs in as - made on the first sign-in, and kept an active admin while
 * the instance is managed (signing in again undoes an archive). No password anyone knows, no
 * MFA (the manager's own sign-in stands for it), no seat. Its id, or 0.
 */
function managedSupportUser(): int
{
    global $mysqli;

    $config = managedConfig();
    $manager = managedManagerNameFrom($config);
    $user_id = intval($config['support_user_id'] ?? 0);
    $role_id = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT role_id FROM user_roles WHERE role_is_admin = 1 AND role_archived_at IS NULL ORDER BY role_id ASC LIMIT 1"))[0] ?? 0);
    if (!$role_id) {
        return 0;
    }

    $name = mysqli_real_escape_string($mysqli, mb_substr("Support - $manager", 0, 200));
    $email = mysqli_real_escape_string($mysqli, managedSupportEmail($config));

    // By its id and its address both - an id alone, carried over from another database, could be anyone's
    $exists = $user_id ? mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_id = $user_id AND user_email = '$email' AND user_type = 1")) : null;
    if (!$exists) {
        // Connected again after a disconnect - the support user from before, rather than a second one
        $exists = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_email = '$email' AND user_type = 1 ORDER BY user_id DESC LIMIT 1"));
        $user_id = intval($exists[0] ?? 0);
        if ($user_id) {
            $config['support_user_id'] = $user_id;
            managedConfigSave($config);
        }
    }
    if ($exists) {
        mysqli_query($mysqli, "UPDATE users SET user_name = '$name', user_status = 1, user_archived_at = NULL, user_role_id = $role_id WHERE user_id = $user_id");
    } else {
        $password = mysqli_real_escape_string($mysqli, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT));
        mysqli_query($mysqli, "INSERT INTO users SET user_name = '$name', user_email = '$email', user_password = '$password', user_auth_method = 'local', user_type = 1, user_status = 1, user_role_id = $role_id");
        $user_id = intval(mysqli_insert_id($mysqli));
        $config['support_user_id'] = $user_id;
        managedConfigSave($config);
    }
    mysqli_query($mysqli, "INSERT INTO user_settings SET user_id = $user_id, user_config_force_mfa = 0 ON DUPLICATE KEY UPDATE user_config_force_mfa = 0");

    return $user_id;
}

/*
 * The guard on every request of a managed instance - called where each kind of request starts:
 *
 *   agent    includes/check_login.php, once the agent's session is loaded
 *   portal   client/includes/check_login.php
 *   public   includes/load_global_settings.php - which nearly every page loads, so guest links,
 *            signing up, joining and password resets are covered without each page asking
 *   api      api/v1/validate_api_key.php (and public, for an /api/ page loading the settings)
 *   login    login.php - signing in isn't a change, so only suspended applies
 *
 * Read-only: anything that would change something is turned away - the pages still open, and
 * exports and downloads still work. Suspended: nothing opens but the notice. Signing out
 * always works, and so does a support session from the manager, which has to get in either
 * way - it lasts two hours, and the support user can sign in no other way.
 */
function managedRequestGuard(string $surface): void
{
    if (!managedIsManaged()) {
        // Not managed, or Managed By turned off in config.php - a support session has nothing
        // left to stand on, so it ends here rather than outliving the two hours unchecked
        if (!empty($_SESSION['managed_support']) && session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
            session_destroy();
            redirect('/login.php');
        }
        return;
    }

    $support_id = managedSupportUserId();
    $agent_id = !empty($_SESSION['logged']) ? intval($_SESSION['user_id'] ?? 0) : 0;
    if (!empty($_SESSION['managed_support'])) {
        if (!$support_id || ($agent_id && $agent_id !== $support_id)
            || intval($_SESSION['managed_support']['started'] ?? 0) < time() - MANAGED_SUPPORT_SESSION_HOURS * 3600) {
            session_unset();
            session_destroy();
            redirect('/login.php');
        }
        // A support session can't open the credential vault - that takes a user's own password.
        // So nothing that seals the vault's key for someone, or needs a password of its own, is
        // done in one: a password set for an agent, or the key sealed under it, would be sealed
        // empty, and they'd lose the vault
        $sealing = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (trim((string) ($_POST['password'] ?? '')) !== ''
            || trim((string) ($_POST['new_password'] ?? '')) !== '' || isset($_POST['ir_reset_user_password'])
            || isset($_POST['add_api_key']) || isset($_POST['getting_started_team']));
        if ($sealing) {
            flashAlert("A support session can't open this ITFlow's saved passwords, so it can't set or use passwords, or make API keys - invite people instead, or ask one of its admins", 'error');
            redirect();
        }
        return;
    }
    if ($support_id && $agent_id === $support_id) {
        session_unset();
        session_destroy();
        redirect('/login.php');
    }

    $mode = managedMode();
    if ($mode === 'active') {
        return;
    }

    $leaving = isset($_GET['logout']) || isset($_POST['logout']) || isset($_GET['exit_view_as']);
    if ($leaving) {
        return;
    }

    $state = managedState();
    $message = $state['message'] !== '' ? $state['message'] : ($mode === 'suspended'
        ? 'Access has been suspended by ' . managedManagerName() . '.'
        : 'Nothing can be changed for now - ' . managedManagerName() . ' has made this read-only.');
    $signout = !empty($_SESSION['logged']) ? '/agent/post.php?logout' : (!empty($_SESSION['client_logged_in']) ? '/client/post.php?logout' : '');

    if ($mode === 'suspended') {
        if ($surface === 'api') {
            http_response_code(503);
            header('Content-Type: application/json');
            exit(json_encode(['success' => 'False', 'message' => $message]));
        }
        managedBlockedPage(503, 'Suspended', $message, $state['contact'], $signout, '');
    }

    // Read-only. Signing in isn't a change
    if ($surface === 'login') {
        return;
    }
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $writing = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || $script === 'post.php' || $script === 'guest_post.php';
    // Let through: the MFA set-up a user can't get past, taking things out (what read-only is
    // for), and asking the manager straight away whether it's still read-only
    $keys = array_keys($_GET + $_POST);
    $allowed = isset($_POST['enable_mfa']) || isset($_POST['verify_code']) || isset($_POST['portal_mfa_enable'])
        || preg_grep('/^(export|download)/', $keys) || isset($_POST['managed_checkin_now']);
    if (!$writing || $allowed) {
        return;
    }

    $ajax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') || $surface === 'api';
    if ($ajax) {
        http_response_code(403);
        header('Content-Type: application/json');
        exit(json_encode(['success' => false, 'error' => $message, 'message' => $message]));
    }

    // Someone signed in hears it on the page they came from; anyone else, here
    if (session_status() === PHP_SESSION_ACTIVE && $signout !== '') {
        flashAlert(escapeHtml($message), 'error');
        redirect();
    }
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $referer_host = (string) parse_url($referer, PHP_URL_HOST) . (parse_url($referer, PHP_URL_PORT) ? ':' . parse_url($referer, PHP_URL_PORT) : '');
    $back = $referer !== '' && $referer_host === ($_SERVER['HTTP_HOST'] ?? '') ? $referer : '/';
    managedBlockedPage(403, 'Read-only', $message, $state['contact'], '', $back);
}

/* The notice in place of a page (includes/managed_blocked.php) - and the end of the request */
function managedBlockedPage(int $status, string $title, string $message, string $contact, string $signout, string $back): void
{
    global $mysqli;

    http_response_code($status);
    $managed_blocked_title = $title;
    $managed_blocked_message = $message;
    $managed_blocked_contact = $contact;
    $managed_blocked_signout = $signout;
    $managed_blocked_back = $back;
    require __DIR__ . '/../includes/managed_blocked.php';
    exit;
}

/*
 * The notice along the top of each page - a support session from the manager, saying whose and
 * until when, or read-only. '' when there's nothing to say.
 */
function managedBannerHtml(): string
{
    if (!managedIsManaged()) {
        return '';
    }

    $html = '';
    if (!empty($_SESSION['managed_support'])) {
        $support = (array) $_SESSION['managed_support'];
        $who = trim((string) ($support['name'] ?? ''));
        $ends = intval($support['started'] ?? time()) + MANAGED_SUPPORT_SESSION_HOURS * 3600;
        $html .= '<div class="alert alert-info d-flex gap-2 align-items-start" data-managed-banner="support"><i class="fas fa-fw fa-headset mt-1"></i><div><strong>Support session</strong> from '
            . escapeHtml(managedManagerName()) . ($who !== '' ? ' - ' . escapeHtml($who) : '') . '. It ends at ' . date('g:i A', $ends) . '; everything done in it is in the audit log.</div></div>';
    }
    if (managedMode() === 'read_only') {
        $message = managedState()['message'];
        $html .= '<div class="alert alert-warning d-flex gap-2 align-items-start" data-managed-banner="read_only"><i class="fas fa-fw fa-lock mt-1"></i><div><strong>Read-only.</strong> '
            . escapeHtml($message !== '' ? $message : 'Nothing can be changed for now - ' . managedManagerName() . ' has made this read-only.') . '</div></div>';
    }

    return $html;
}

/* --------------------------------------------------------------- Manager (this ITFlow) */

/*
 * This ITFlow's signing key pair, made the first time it's needed (settings.config_manager_keys).
 * Instances are given the public half when they connect.
 */
function managerKeys(): array
{
    global $mysqli;

    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_manager_keys FROM settings WHERE company_id = 1"));
    $keys = json_decode((string) ($row[0] ?? ''), true);
    if (is_array($keys) && !empty($keys['private']) && !empty($keys['public'])) {
        return $keys;
    }

    $pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if (!$pair || !openssl_pkey_export($pair, $private)) {
        throw new RuntimeException("This server's PHP couldn't make a signing key (OpenSSL)");
    }
    $keys = ['private' => $private, 'public' => openssl_pkey_get_details($pair)['key']];
    mysqli_query($mysqli, "UPDATE settings SET config_manager_keys = '" . mysqli_real_escape_string($mysqli, json_encode($keys)) . "' WHERE company_id = 1");

    return $keys;
}

/* A payload signed with this ITFlow's key - body.signature, both base64url */
function managerSign(array $payload): string
{
    $body = managedBase64UrlEncode((string) json_encode($payload));
    openssl_sign($body, $signature, openssl_pkey_get_private(managerKeys()['private']), OPENSSL_ALGO_SHA256);
    return $body . '.' . managedBase64UrlEncode($signature);
}

/* This ITFlow's name and address, as instances see them */
function managerIdentity(): array
{
    global $mysqli;

    $company = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT company_name, company_email, company_phone, company_phone_country_code FROM companies WHERE company_id = 1")) ?: [];
    $contact = array_filter([(string) ($company['company_email'] ?? ''),
        !empty($company['company_phone']) ? formatPhoneNumber($company['company_phone'], $company['company_phone_country_code'] ?? '') : '']);

    return ['name' => (string) ($company['company_name'] ?? 'ITFlow'), 'contact' => implode(' · ', $contact)];
}

/*
 * Whether the signed-in agent may - 1 see the instances, 2 change them, connect them, update
 * them and sign in to them as support, 3 remove and delete them. Their Support access.
 */
function managedCan(int $level): bool
{
    return lookupUserPermission('module_support') >= $level;
}

/* One instance this ITFlow manages, with its client's name - null when there is none */
function managedInstanceRow(int $instance_id): ?array
{
    global $mysqli;

    return mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT managed_instances.*, client_name FROM managed_instances
        LEFT JOIN clients ON client_id = managed_instance_client_id
        WHERE managed_instance_id = $instance_id LIMIT 1")) ?: null;
}

/* The report an instance last sent, read */
function managedInstanceReport(array $row): array
{
    $report = json_decode((string) ($row['managed_instance_report'] ?? ''), true);
    return is_array($report) ? $report : [];
}

/*
 * The categories an instance's errors today were logged under, the most first - [category =>
 * how many], '' for none. Empty from an instance too old to send them; it sends the count alone.
 */
function managedInstanceErrorCategories(array $report): array
{
    $categories = [];
    foreach ((array) ($report['errors_by_category'] ?? []) as $category => $logged) {
        if (intval($logged) > 0) {
            $categories[mb_substr((string) $category, 0, 100)] = intval($logged);
        }
    }
    arsort($categories);
    return $categories;
}

/*
 * How an instance is doing, from its last report - state (pending: never connected;
 * waiting: connected, but its cron has never run - a new install whose cron job isn't in
 * yet; offline; online), what needs a look (issues, worst first, each [tone, text, key] - the
 * key stays the same while the text changes, so a ticket follows one problem), and what the
 * list shows of it.
 */
function managedInstanceHealth(array $row): array
{
    $report = managedInstanceReport($row);
    $last = $row['managed_instance_last_checkin_at'] ?? null;

    $cron = (array) ($report['cron'] ?? []);
    if (empty($row['managed_instance_secret_hash'])) {
        $state = 'pending';
    } elseif ($report && empty($cron['last_dispatch_at'])) {
        // It checked in as it connected, and its cron has never run since - a new install whose cron job isn't in yet
        $state = 'waiting';
    } elseif (!$last || strtotime($last) < strtotime('-' . MANAGED_OFFLINE_MINUTES . ' minutes')) {
        $state = 'offline';
    } else {
        $state = 'online';
    }

    $issues = [];
    if ($state === 'waiting') {
        $issues[] = ['warning', 'Waiting for its cron job - add it in its hosting control panel', 'waiting'];
    } elseif ($state === 'offline') {
        $issues[] = ['danger', $last ? 'Not checked in for ' . str_replace(' ago', '', timeAgo($last)) : 'Connected, but never checked in', 'offline'];
    }
    if ($report && $state !== 'waiting') {
        if (empty($cron['enabled'])) {
            $issues[] = ['danger', 'Cron is switched off', 'cron'];
        } elseif (empty($cron['last_dispatch_at']) || strtotime($cron['last_dispatch_at']) < strtotime((string) ($report['reported_at'] ?? 'now')) - 600) {
            $issues[] = ['danger', 'Cron isn\'t running', 'cron'];
        }
        $app = (array) ($report['app'] ?? []);
        if (!empty($app['db_latest']) && !empty($app['db_version']) && version_compare($app['db_latest'], $app['db_version'], '>')) {
            $issues[] = ['danger', 'Database update not applied', 'db_update'];
        }
        $update = (array) ($report['update'] ?? []);
        if (!empty($update['last']['error'])) {
            $issues[] = ['danger', 'The last update failed', 'update_failed'];
        }
        if (!empty($update['available'])) {
            $issues[] = [!empty($update['security']) ? 'danger' : 'info', (!empty($update['security']) ? 'Security update' : 'Update') . ' available' . (!empty($update['release']) ? ' - ' . $update['release'] : ''),
                !empty($update['security']) ? 'security_update' : 'update'];
        }
        $backup = (array) ($report['backup'] ?? []);
        if (($backup['last_status'] ?? '') === 'Failed') {
            $issues[] = ['warning', 'The last backup failed', 'backup'];
        } elseif (empty($backup['last_ok_at'])) {
            $issues[] = ['warning', 'No backups made', 'backup'];
        } elseif (strtotime($backup['last_ok_at']) < strtotime('-3 days')) {
            $issues[] = ['warning', 'No backup for ' . str_replace(' ago', '', timeAgo($backup['last_ok_at'])), 'backup'];
        }
        $error_count = intval($report['errors_24h'] ?? 0);
        if ($error_count > 0) {
            // Under which categories, the most first - three named, then how many more
            $error_categories = managedInstanceErrorCategories($report);
            $named = [];
            foreach (array_slice($error_categories, 0, 3, true) as $category => $logged) {
                $named[] = ($category !== '' ? $category : 'No category') . " ($logged)";
            }
            $more = count($error_categories) - count($named);
            $issues[] = ['warning', "$error_count error" . ($error_count === 1 ? '' : 's') . ' logged today'
                . ($named ? ' - ' . implode(', ', $named) . ($more > 0 ? " and $more more" : '') : ''), 'errors'];
        }
        $agents = (array) ($report['agents'] ?? []);
        if (intval($agents['limit'] ?? 0) > 0 && intval($agents['active'] ?? 0) + intval($agents['invites'] ?? 0) >= intval($agents['limit'])) {
            $issues[] = ['info', 'Every seat is taken', 'seats'];
        }
    }

    $order = ['danger' => 0, 'warning' => 1, 'info' => 2];
    usort($issues, function ($a, $b) use ($order) {
        return $order[$a[0]] <=> $order[$b[0]];
    });

    return ['state' => $state, 'issues' => $issues, 'report' => $report];
}

/*
 * ---------- Problems that open tickets ----------
 * When Problem Tickets on Managed Instances says to (managerTicketSettings()), a problem an instance has -
 * one of managedInstanceHealth()'s issues - opens a ticket on its client, or on your own company
 * when it has none, once it has lasted MANAGED_ISSUE_GRACE_MINUTES. The same problem again goes
 * on that ticket while it isn't closed, reopened if it was resolved. When it clears, the ticket
 * gets a note and is resolved, unless someone has written on it. Each problem is a
 * managed_instance_issues row from when it is first seen - ticket 0 until it opens one.
 */

/** Which problems open tickets - level => what it is called. */
function managerTicketLevels(): array
{
    return ['' => 'Off', 'danger' => 'Problems', 'warning' => 'Problems and warnings'];
}

/** Whether the problems table is there - it arrives with the 4.1.8 database update. */
function managerTicketsReady(): bool
{
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) mysqli_query($mysqli, "SELECT 1 FROM managed_instance_issues LIMIT 1");
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** What Problem Tickets on Managed Instances sets for tickets - ['level', 'category_id', 'ticketing']. */
function managerTicketSettings(): array
{
    global $mysqli;
    $settings = ['level' => '', 'category_id' => 0, 'ticketing' => false];
    if (!managerTicketsReady()) {
        return $settings;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_manager_ticket_level, config_manager_ticket_category_id, config_module_enable_ticketing FROM settings WHERE company_id = 1"));
    $level = (string) ($row['config_manager_ticket_level'] ?? '');
    $settings['level'] = isset(managerTicketLevels()[$level]) ? $level : '';
    $settings['category_id'] = intval($row['config_manager_ticket_category_id'] ?? 0);
    $settings['ticketing'] = !empty($row['config_module_enable_ticketing']);
    return $settings;
}

/**
 * Whether a problem opens a ticket at $level. Waiting for its cron job is setting it up, not a
 * problem; a security update is one only when it isn't updated automatically - when it is, a
 * failed update is the problem.
 */
function managedIssueOpensTicket(array $row, string $key, string $tone, string $level): bool
{
    $rank = ['info' => 1, 'warning' => 2, 'danger' => 3];
    if (!isset($rank[$tone], $rank[$level]) || $rank[$tone] < $rank[$level]) {
        return false;
    }
    return $key !== 'waiting' && !($key === 'security_update' && $row['managed_instance_update_policy'] === 'auto');
}

/** A problem's ticket subject - words that don't change while it lasts. */
function managedIssueTitle(string $key, string $text): string
{
    if ($key === 'offline') {
        return 'Stopped checking in';
    }
    if ($key === 'errors') {
        return 'Errors being logged';
    }
    if ($key === 'backup' && strpos($text, 'No backup for') === 0) {
        return 'No recent backup';
    }
    return $text;
}

/** What a problem's ticket says - HTML. */
function managedIssueDetailsHtml(array $row, string $key, string $text): string
{
    global $mysqli;

    $report = managedInstanceReport($row);
    $app = (array) ($report['app'] ?? []);
    $last = $row['managed_instance_last_checkin_at'] ?? null;
    $what_now = [
        'offline' => 'Look at whether its server is up and its cron job is running - its Admin > Managed By page says why a check-in failed.',
        'cron' => 'Its cron job runs cron/cron.php - look at it in its hosting control panel, and at Maintenance > Cron on it.',
        'db_update' => 'Sign in to it as support and apply the database update from Maintenance > Update.',
        'update_failed' => 'Its page in Managed Instances has what the update stopped with.',
        'security_update' => 'Update it from its page in Managed Instances.',
        'backup' => 'Sign in to it as support and look at Maintenance > Backup.',
        'errors' => managedErrorsReady() ? 'Its errors are in full on its page in Managed Instances - each can go on a ticket.' : 'Its page in Managed Instances links each category to its error log.',
    ];
    $facts = [
        'Instance' => (string) $row['managed_instance_name'],
        'Address' => (string) $row['managed_instance_url'],
        'Version' => trim((string) ($app['version'] ?? '') . (!empty($app['branch']) ? ' (' . $app['branch'] . ')' : '')),
        'Last checked in' => $last ? date('M j, Y g:i A', strtotime($last)) : 'Never',
    ];
    $html = '<p><strong>' . escapeHtml($text) . '</strong></p><p>';
    foreach (array_filter($facts, 'strlen') as $label => $value) {
        $html .= escapeHtml($label) . ': ' . escapeHtml($value) . '<br>';
    }
    $html .= '</p>';
    // The errors themselves, the newest of the last day - when it sends them
    if ($key === 'errors' && managedErrorsReady()) {
        $result = mysqli_query($mysqli, "SELECT managed_error_category, managed_error_details, managed_error_logged_at FROM managed_instance_errors
            WHERE managed_error_instance_id = " . intval($row['managed_instance_id']) . " AND managed_error_logged_at > NOW() - INTERVAL 1 DAY
            ORDER BY managed_error_logged_at DESC, managed_error_remote_id DESC LIMIT 10");
        while ($error = mysqli_fetch_assoc($result)) {
            $html .= '<p><small>' . escapeHtml(date('M j, g:i A', strtotime($error['managed_error_logged_at'])) . ($error['managed_error_category'] !== '' ? ' - ' . $error['managed_error_category'] : '')) . '</small><br>'
                . nl2br(escapeHtml($error['managed_error_details'])) . '</p>';
        }
    }
    if (isset($what_now[$key])) {
        $html .= '<p>' . escapeHtml($what_now[$key]) . '</p>';
    }
    $html .= '<p><a href="' . escapeHtml(managedRequestBaseUrl() . '/agent/managed_instance.php?id=' . intval($row['managed_instance_id'])) . '">Open it in Managed Instances</a></p>';
    return $html;
}

/** A ticket for a problem of an instance, on $client_id - its id. */
function managedIssueTicketOpen(array $row, string $key, string $tone, string $text, int $client_id, int $category_id): int
{
    global $mysqli, $session_name;

    $settings = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_ticket_prefix, config_ticket_default_billable FROM settings WHERE company_id = 1"));
    mysqli_query($mysqli, "UPDATE settings SET config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number), config_ticket_next_number = config_ticket_next_number + 1 WHERE company_id = 1");
    $ticket_number = intval(mysqli_insert_id($mysqli));

    $name = (string) $row['managed_instance_name'];
    $subject = mb_strimwidth("$name: " . managedIssueTitle($key, $text), 0, 200, '...');
    $prefix = escapeSql((string) $settings['config_ticket_prefix']);
    // Never billable on your own company's record - our own work (functions/ticket_internal.php)
    $billable = intval($settings['config_ticket_default_billable']) && !clientIsOwn($client_id) ? 1 : 0;
    $category = ticketCategoryId($category_id);
    $priority = $tone === 'danger' ? 'High' : 'Medium';
    $details = mysqli_real_escape_string($mysqli, managedIssueDetailsHtml($row, $key, $text));

    mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$prefix', ticket_number = $ticket_number, ticket_source = 'Managed', ticket_category = $category,
        ticket_subject = '" . escapeSql($subject) . "', ticket_details = '$details', ticket_priority = '$priority', ticket_status = " . TICKET_STATUS_NEW . ",
        ticket_billable = $billable, ticket_created_by = 0, ticket_contact_id = 0, ticket_url_key = '" . randomString(32) . "', ticket_client_id = $client_id");
    $ticket_id = intval(mysqli_insert_id($mysqli));
    applyTicketSla($ticket_id);

    $reference = $settings['config_ticket_prefix'] . $ticket_number;
    logAudit('Ticket', 'Create', "$session_name opened ticket " . escapeSql("$reference for a problem on $name - $text"), $client_id, $ticket_id);
    logTicketHistory($ticket_id, "Opened by $session_name for a problem on " . escapeSql($name));
    ticketMailNewTicketAddress($ticket_id, 'managed');
    triggerCustomAction('ticket_create', $ticket_id);
    return $ticket_id;
}

/**
 * A problem that has lasted - on the ticket the same problem had, if that isn't closed (reopened
 * if it was resolved), or a new one. 'again' or 'opened', or '' when there is no client to put
 * it on yet.
 */
function managedIssueTicket(array $row, array $issue, int $category_id): string
{
    global $mysqli, $config_internal_client_id;

    $instance_id = intval($row['managed_instance_id']);
    $issue_id = intval($issue['managed_issue_id']);
    $key = (string) $issue['managed_issue_key'];
    $name = (string) $row['managed_instance_name'];

    $existing = mysqli_fetch_row(mysqli_query($mysqli, "SELECT managed_issue_ticket_id FROM managed_instance_issues
        JOIN tickets ON ticket_id = managed_issue_ticket_id
        WHERE managed_issue_instance_id = $instance_id AND managed_issue_key = '" . escapeSql($key) . "' AND managed_issue_id <> $issue_id
        AND ticket_status <> " . TICKET_STATUS_CLOSED . " AND ticket_archived_at IS NULL
        ORDER BY managed_issue_id DESC LIMIT 1"));
    if ($existing) {
        $ticket_id = intval($existing[0]);
        mysqli_query($mysqli, "UPDATE managed_instance_issues SET managed_issue_ticket_id = $ticket_id WHERE managed_issue_id = $issue_id");
        rmmTicketNote($ticket_id, "$name: back again - " . $issue['managed_issue_text']);
        $ticket = ticketRow($ticket_id);
        if ($ticket && intval($ticket['ticket_status']) === TICKET_STATUS_RESOLVED) {
            ticketReopen($ticket, TICKET_STATUS_OPEN, ' - the problem came back');
        } else {
            logTicketHistory($ticket_id, escapeSql("$name: the problem came back"));
        }
        return 'again';
    }

    // Its client's, or your own company's when it has none - with neither, it waits for one
    $client_id = intval($row['managed_instance_client_id']);
    if (!$client_id || !mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM clients WHERE client_id = $client_id AND client_archived_at IS NULL"))) {
        $client_id = intval($config_internal_client_id ?? 0);
    }
    if (!$client_id) {
        return '';
    }

    $ticket_id = managedIssueTicketOpen($row, $key, (string) $issue['managed_issue_tone'], (string) $issue['managed_issue_text'], $client_id, $category_id);
    mysqli_query($mysqli, "UPDATE managed_instance_issues SET managed_issue_ticket_id = $ticket_id WHERE managed_issue_id = $issue_id");
    return 'opened';
}

/** A problem that has cleared - a note on its ticket, which is resolved when nothing else keeps it open. True when it was resolved. */
function managedIssueCleared(array $row, array $issue): bool
{
    $ticket_id = intval($issue['managed_issue_ticket_id']);
    $ticket = $ticket_id ? ticketRow($ticket_id) : null;
    if (!$ticket || intval($ticket['ticket_status']) === TICKET_STATUS_CLOSED || $ticket['ticket_archived_at'] !== null) {
        return false;
    }
    $name = (string) $row['managed_instance_name'];
    rmmTicketNote($ticket_id, "$name: this has cleared - " . $issue['managed_issue_text']);

    $status = intval($ticket['ticket_status']);
    $left = !in_array($status, [TICKET_STATUS_NEW, TICKET_STATUS_OPEN], true) ? 'left ' . getTicketStatusName($status)
        : (rmmTicketWorked($ticket_id) ? 'left open, as someone has written on it' : '');
    if ($left !== '') {
        logTicketHistory($ticket_id, escapeSql("$name: the problem cleared - $left"));
        return false;
    }
    ticketResolve($ticket, ' - the problem cleared');
    return true;
}

/**
 * Look at every connected instance's problems - those first seen open a row, those that have
 * lasted open tickets, those gone clear theirs. Off with the level off, or ticketing off. Returns
 * ['opened', 'again', 'cleared', 'resolved'].
 */
function managerIssueTickets(): array
{
    global $mysqli, $session_name;

    $counts = ['opened' => 0, 'again' => 0, 'cleared' => 0, 'resolved' => 0];
    $settings = managerTicketSettings();
    if ($settings['level'] === '' || !$settings['ticketing']) {
        return $counts;
    }

    $signed_in_name = $session_name ?? null;
    $session_name = 'Managed Instances';

    // Gone from here - removed, or no longer connected: its problems are no longer watched
    mysqli_query($mysqli, "UPDATE managed_instance_issues JOIN managed_instances ON managed_instance_id = managed_issue_instance_id
        SET managed_issue_cleared_at = NOW()
        WHERE managed_issue_cleared_at IS NULL AND (managed_instance_archived_at IS NOT NULL OR managed_instance_secret_hash IS NULL)");
    mysqli_query($mysqli, "UPDATE managed_instance_issues LEFT JOIN managed_instances ON managed_instance_id = managed_issue_instance_id
        SET managed_issue_cleared_at = NOW() WHERE managed_issue_cleared_at IS NULL AND managed_instance_id IS NULL");

    $instances = mysqli_query($mysqli, "SELECT managed_instance_id, managed_instance_name, managed_instance_client_id, managed_instance_url, managed_instance_mode,
        managed_instance_update_policy, managed_instance_secret_hash, managed_instance_report, managed_instance_last_checkin_at
        FROM managed_instances WHERE managed_instance_archived_at IS NULL AND managed_instance_secret_hash IS NOT NULL ORDER BY managed_instance_id");
    while ($row = mysqli_fetch_assoc($instances)) {
        $instance_id = intval($row['managed_instance_id']);

        // What it has now, by key - every one, so a problem the level doesn't watch isn't taken as cleared
        $now = [];
        foreach (managedInstanceHealth($row)['issues'] as [$tone, $text, $key]) {
            $now[$key] = $now[$key] ?? [$tone, $text];
        }

        $open = [];
        $result = mysqli_query($mysqli, "SELECT managed_issue_id, managed_issue_key, managed_issue_tone, managed_issue_text, managed_issue_ticket_id, managed_issue_created_at
            FROM managed_instance_issues WHERE managed_issue_instance_id = $instance_id AND managed_issue_cleared_at IS NULL");
        while ($issue = mysqli_fetch_assoc($result)) {
            $open[$issue['managed_issue_key']] = $issue;
        }

        // Cleared - a problem that never lasted long enough for a ticket leaves no trace
        foreach ($open as $key => $issue) {
            if (isset($now[$key])) {
                continue;
            }
            if (intval($issue['managed_issue_ticket_id']) === 0) {
                mysqli_query($mysqli, "DELETE FROM managed_instance_issues WHERE managed_issue_id = " . intval($issue['managed_issue_id']));
                continue;
            }
            mysqli_query($mysqli, "UPDATE managed_instance_issues SET managed_issue_cleared_at = NOW() WHERE managed_issue_id = " . intval($issue['managed_issue_id']));
            $counts['cleared']++;
            if (managedIssueCleared($row, $issue)) {
                $counts['resolved']++;
            }
        }

        // A suspended instance is left alone - nobody is using it
        if ($row['managed_instance_mode'] === 'suspended') {
            continue;
        }

        foreach ($now as $key => [$tone, $text]) {
            if (!managedIssueOpensTicket($row, (string) $key, $tone, $settings['level'])) {
                continue;
            }
            // First seen - a ticket once it has lasted
            if (!isset($open[$key])) {
                mysqli_query($mysqli, "INSERT INTO managed_instance_issues SET managed_issue_instance_id = $instance_id, managed_issue_key = '" . escapeSql($key) . "',
                    managed_issue_tone = '" . escapeSql($tone) . "', managed_issue_text = '" . escapeSql(mb_substr($text, 0, 255)) . "'");
                continue;
            }
            $issue = $open[$key];
            if (intval($issue['managed_issue_ticket_id']) === 0 && strtotime($issue['managed_issue_created_at']) <= strtotime('-' . MANAGED_ISSUE_GRACE_MINUTES . ' minutes')) {
                // As it is now - the words may have moved on since it was first seen
                $issue['managed_issue_tone'] = $tone;
                $issue['managed_issue_text'] = mb_substr($text, 0, 255);
                mysqli_query($mysqli, "UPDATE managed_instance_issues SET managed_issue_tone = '" . escapeSql($tone) . "', managed_issue_text = '" . escapeSql($issue['managed_issue_text']) . "'
                    WHERE managed_issue_id = " . intval($issue['managed_issue_id']));
                $done = managedIssueTicket($row, $issue, $settings['category_id']);
                if ($done !== '') {
                    $counts[$done]++;
                }
            }
        }
    }

    $session_name = $signed_in_name ?? $session_name;
    return $counts;
}

/** The tickets an instance's problems are on now - key => ['ticket_id', 'reference', 'client_id'], for its page. */
function managedInstanceIssueTickets(int $instance_id): array
{
    global $mysqli;
    if (!managerTicketsReady()) {
        return [];
    }
    $tickets = [];
    $result = mysqli_query($mysqli, "SELECT managed_issue_key, ticket_id, ticket_prefix, ticket_number, ticket_client_id FROM managed_instance_issues
        JOIN tickets ON ticket_id = managed_issue_ticket_id
        WHERE managed_issue_instance_id = $instance_id AND managed_issue_cleared_at IS NULL AND ticket_archived_at IS NULL AND ticket_status <> " . TICKET_STATUS_CLOSED);
    while ($ticket = mysqli_fetch_assoc($result)) {
        $tickets[$ticket['managed_issue_key']] = ['ticket_id' => intval($ticket['ticket_id']), 'reference' => $ticket['ticket_prefix'] . $ticket['ticket_number'], 'client_id' => intval($ticket['ticket_client_id'])];
    }
    return $tickets;
}

/*
 * ---------- History ----------
 * One managed_instance_stats row per instance per day, by this ITFlow's own date, kept up at
 * each check-in from its report (managedStatsRecord()): agents, invites and the seat limit,
 * clients, storage, the errors of the last 24 hours under their categories - at the day's last
 * check-in, that day's own - whether a backup was made, and the version. With them, how many
 * times it checked in, and each gap between check-ins of more than MANAGED_OFFLINE_MINUTES,
 * on the day it ended - its uptime is worked out from those. Kept for good: a row a day is
 * small. managedInstanceHistory() reads a period of it for the instance's page.
 */

/** Whether the history table is there - it arrives with the 4.1.9 database update. */
function managedStatsReady(): bool
{
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) mysqli_query($mysqli, "SELECT 1 FROM managed_instance_stats LIMIT 1");
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Today's history row for an instance, from the report it just sent - $row as it was before this check-in. */
function managedStatsRecord(array $row, array $report): void
{
    global $mysqli;

    if (!managedStatsReady()) {
        return;
    }
    $instance_id = intval($row['managed_instance_id']);
    $today = date('Y-m-d');
    $agents = (array) ($report['agents'] ?? []);
    $disk = (array) ($report['disk'] ?? []);
    $backup = (array) ($report['backup'] ?? []);
    $app = (array) ($report['app'] ?? []);

    $categories = [];
    foreach ((array) ($report['errors_by_category'] ?? []) as $category => $logged) {
        $categories[mb_substr((string) $category, 0, 100)] = intval($logged);
    }
    $day_of = function ($iso) {
        $time = $iso ? strtotime((string) $iso) : false;
        return $time ? date('Y-m-d', $time) : '';
    };
    // A backup made today - or one that failed today, unless one was made too
    $made = $day_of($backup['last_ok_at'] ?? null);
    $backed = $made === $today ? 'ok' : (($backup['last_status'] ?? '') === 'Failed' && $day_of($backup['last_at'] ?? null) === $today ? 'failed' : '');

    $set = "managed_stat_agents = " . intval($agents['active'] ?? 0) . ", managed_stat_invites = " . intval($agents['invites'] ?? 0) . ",
        managed_stat_seat_limit = " . intval($agents['limit'] ?? 0) . ", managed_stat_clients = " . intval($report['clients'] ?? 0) . ",
        managed_stat_uploads_mb = " . round(floatval($disk['uploads_mb'] ?? 0), 1) . ", managed_stat_db_mb = " . round(floatval($disk['db_mb'] ?? 0), 1) . ",
        managed_stat_errors = " . intval($report['errors_24h'] ?? 0) . ", managed_stat_error_categories = '" . mysqli_real_escape_string($mysqli, (string) json_encode((object) $categories)) . "',
        managed_stat_version = '" . mysqli_real_escape_string($mysqli, mb_substr((string) ($app['version'] ?? ''), 0, 20)) . "'";
    mysqli_query($mysqli, "INSERT INTO managed_instance_stats SET managed_stat_instance_id = $instance_id, managed_stat_date = '$today', $set,
        managed_stat_backup = '$backed', managed_stat_checkins = 1
        ON DUPLICATE KEY UPDATE $set, managed_stat_checkins = managed_stat_checkins + 1,
        managed_stat_backup = IF('$backed' = 'ok' OR managed_stat_backup = '', '$backed', managed_stat_backup)");

    // A backup made just before midnight, first reported after it, goes on its own day
    if ($made !== '' && $made !== $today && $made >= date('Y-m-d', strtotime('-2 days'))) {
        mysqli_query($mysqli, "UPDATE managed_instance_stats SET managed_stat_backup = 'ok'
            WHERE managed_stat_instance_id = $instance_id AND managed_stat_date = '$made' AND managed_stat_backup <> 'ok'");
    }

    // Back after a gap - kept on today's row, from its last check-in to now
    $last = $row['managed_instance_last_checkin_at'] ?? null;
    if ($last && strtotime($last) < time() - MANAGED_OFFLINE_MINUTES * 60) {
        $outages = json_decode((string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT managed_stat_outages FROM managed_instance_stats
            WHERE managed_stat_instance_id = $instance_id AND managed_stat_date = '$today'"))[0] ?? ''), true) ?: [];
        $outages[] = ['from' => date('Y-m-d H:i:s', strtotime($last)), 'to' => date('Y-m-d H:i:s')];
        mysqli_query($mysqli, "UPDATE managed_instance_stats SET managed_stat_outages = '" . mysqli_real_escape_string($mysqli, (string) json_encode(array_slice($outages, -50))) . "'
            WHERE managed_stat_instance_id = $instance_id AND managed_stat_date = '$today'");
    }

    // How much it was used - each day it counted (its today and yesterday, by its own date) on
    // that day's row, when there is one; an instance too old to count sends none
    if (!managedUsageReady() || !is_array($report['usage'] ?? null)) {
        return;
    }
    $usage = $report['usage'];
    foreach ((array) ($usage['days'] ?? []) as $date => $figures) {
        if (!is_array($figures) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) || $date > $today || $date < date('Y-m-d', strtotime('-3 days'))) {
            continue;
        }
        $set = [];
        foreach (MANAGED_USAGE_FIGURES as $figure) {
            $set[] = "managed_stat_$figure = " . (array_key_exists($figure, $figures) ? max(0, intval($figures[$figure])) : 'NULL');
        }
        $keys = [];
        foreach ((array) ($figures['api_keys'] ?? []) as $name => $calls) {
            $keys[mb_substr((string) $name, 0, 100)] = max(0, intval($calls));
        }
        $set[] = "managed_stat_api_keys = " . (array_key_exists('api_keys', $figures) ? "'" . mysqli_real_escape_string($mysqli, (string) json_encode((object) array_slice($keys, 0, 10, true))) . "'" : 'NULL');
        mysqli_query($mysqli, "UPDATE managed_instance_stats SET " . implode(', ', $set) . "
            WHERE managed_stat_instance_id = $instance_id AND managed_stat_date = '" . escapeSql($date) . "'");
    }
    mysqli_query($mysqli, "UPDATE managed_instance_stats SET managed_stat_agents_30d = " . max(0, intval($usage['agents_30d'] ?? 0)) . "
        WHERE managed_stat_instance_id = $instance_id AND managed_stat_date = '$today'");
}

/** Whether the history has its usage columns - they arrive with the 4.2.0 database update. */
function managedUsageReady(): bool
{
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) mysqli_query($mysqli, "SELECT managed_stat_agents_30d FROM managed_instance_stats LIMIT 1");
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/* Whether this ITFlow keeps its instances' errors in full - not before database 4.7.0 */
function managedErrorsReady(): bool
{
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) mysqli_query($mysqli, "SELECT 1 FROM managed_instance_errors LIMIT 1");
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/*
 * The errors an instance sent with a check-in, kept - each once, at this ITFlow's time. How
 * many were new.
 */
function managerErrorsStore(int $instance_id, array $errors): int
{
    global $mysqli;

    if (!$errors || !managedErrorsReady()) {
        return 0;
    }
    $values = [];
    foreach (array_slice($errors, 0, MANAGED_ERRORS_PER_CHECKIN * 2) as $error) {
        $remote_id = is_array($error) ? intval($error['id'] ?? 0) : 0;
        if ($remote_id <= 0) {
            continue;
        }
        $time = strtotime((string) ($error['at'] ?? '')) ?: time();
        $values[] = "($instance_id, $remote_id, '" . mysqli_real_escape_string($mysqli, mb_substr((string) ($error['category'] ?? ''), 0, 200)) . "', '"
            . mysqli_real_escape_string($mysqli, mb_substr((string) ($error['details'] ?? ''), 0, 1000)) . "', '" . date('Y-m-d H:i:s', $time) . "')";
    }
    if (!$values) {
        return 0;
    }
    mysqli_query($mysqli, "INSERT IGNORE INTO managed_instance_errors (managed_error_instance_id, managed_error_remote_id, managed_error_category, managed_error_details, managed_error_logged_at)
        VALUES " . implode(', ', $values));
    return max(0, mysqli_affected_rows($mysqli));
}

/* An instance's errors kept here that Clear Errors cleared there - the same ones, by $options (managedClearLogsOptions()) */
function managerErrorsClear(int $instance_id, array $options): int
{
    global $mysqli;

    if (!managedErrorsReady()) {
        return 0;
    }
    $options = managedClearLogsOptions($options);
    $sql = "managed_error_instance_id = $instance_id";
    if ($options['days']) {
        $sql .= " AND managed_error_logged_at < NOW() - INTERVAL " . $options['days'] . " DAY";
    }
    if ($options['category'] !== '') {
        $sql .= " AND managed_error_category = '" . mysqli_real_escape_string($mysqli, $options['category']) . "'";
    }
    mysqli_query($mysqli, "DELETE FROM managed_instance_errors WHERE $sql");
    return max(0, mysqli_affected_rows($mysqli));
}

/*
 * The errors kept past keeping - older than MANAGED_ERRORS_KEEP_DAYS, or beyond an instance's
 * newest MANAGED_ERRORS_KEEP (cron/managed_instances.php). How many went.
 */
function managerErrorsTrim(): int
{
    global $mysqli;

    if (!managedErrorsReady()) {
        return 0;
    }
    $trimmed = 0;
    $result = mysqli_query($mysqli, "SELECT managed_error_instance_id, COUNT(*) AS kept FROM managed_instance_errors GROUP BY managed_error_instance_id");
    while ($instance = mysqli_fetch_assoc($result)) {
        $instance_id = intval($instance['managed_error_instance_id']);
        mysqli_query($mysqli, "DELETE FROM managed_instance_errors WHERE managed_error_instance_id = $instance_id AND managed_error_logged_at < NOW() - INTERVAL " . MANAGED_ERRORS_KEEP_DAYS . " DAY");
        $old = max(0, mysqli_affected_rows($mysqli));
        $trimmed += $old;
        if (intval($instance['kept']) - $old > MANAGED_ERRORS_KEEP) {
            $cut = mysqli_fetch_row(mysqli_query($mysqli, "SELECT managed_error_id FROM managed_instance_errors WHERE managed_error_instance_id = $instance_id
                ORDER BY managed_error_logged_at DESC, managed_error_id DESC LIMIT 1 OFFSET " . (MANAGED_ERRORS_KEEP - 1)));
            if ($cut) {
                $cut_at = mysqli_fetch_row(mysqli_query($mysqli, "SELECT managed_error_logged_at FROM managed_instance_errors WHERE managed_error_id = " . intval($cut[0])))[0];
                mysqli_query($mysqli, "DELETE FROM managed_instance_errors WHERE managed_error_instance_id = $instance_id
                    AND (managed_error_logged_at < '$cut_at' OR (managed_error_logged_at = '$cut_at' AND managed_error_id < " . intval($cut[0]) . "))");
                $trimmed += max(0, mysqli_affected_rows($mysqli));
            }
        }
    }
    return $trimmed;
}

/* An error kept from an instance, with its instance - or null */
function managedErrorRow($error_id): ?array
{
    global $mysqli;

    $error_id = intval($error_id);
    if (!$error_id || !managedErrorsReady()) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT managed_instance_errors.*, managed_instance_id, managed_instance_name, managed_instance_client_id, managed_instance_archived_at,
        ticket_id, ticket_prefix, ticket_number, ticket_client_id
        FROM managed_instance_errors
        JOIN managed_instances ON managed_instance_id = managed_error_instance_id
        LEFT JOIN tickets ON ticket_id = managed_error_ticket_id
        WHERE managed_error_id = $error_id LIMIT 1"));
    return $row ?: null;
}

/*
 * The client an instance's errors go on tickets of - its own, or your own company's when it has
 * none (as its problem tickets do). 0 with neither.
 */
function managedInstanceTicketClient(array $row): int
{
    global $mysqli, $config_internal_client_id;

    $client_id = intval($row['managed_instance_client_id']);
    if (!$client_id || !mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM clients WHERE client_id = $client_id AND client_archived_at IS NULL"))) {
        $client_id = intval($config_internal_client_id ?? 0);
    }
    return $client_id;
}

/* An error in words, for a ticket - the instance, when, its category and what it says */
function managedErrorText(array $error): string
{
    return $error['managed_instance_name'] . ' logged an error ' . date('M j, Y g:i A', strtotime($error['managed_error_logged_at']))
        . ($error['managed_error_category'] !== '' ? ' in ' . $error['managed_error_category'] : '') . ":\n" . $error['managed_error_details'];
}

/* New Ticket for an error - New Ticket filled in with it, on the instance's client, that puts the error on the ticket it makes */
function managedErrorNewTicketUrl(array $error): string
{
    $first_line = trim(strtok(trim((string) $error['managed_error_details']), "\n") ?: '');
    return 'modals/ticket/ticket_add.php?' . http_build_query(array_filter([
        'client_id' => managedInstanceTicketClient($error) ?: null,
        'subject' => mb_strimwidth($error['managed_instance_name'] . ': ' . ($first_line !== '' ? $first_line : 'an error' . ($error['managed_error_category'] !== '' ? ' in ' . $error['managed_error_category'] : '')), 0, 200, '...'),
        'details' => managedErrorText($error),
        'managed_error_id' => intval($error['managed_error_id']),
    ]));
}

/*
 * An error put on a ticket - an internal note saying what it was, with $note, and the error
 * marked as on it
 */
function managedErrorToTicket(array $error, array $ticket, string $note = ''): void
{
    global $mysqli, $session_user_id, $session_name;

    $ticket_id = intval($ticket['ticket_id']);
    $html = '<p>' . nl2br(escapeHtml(managedErrorText($error))) . '</p>';
    if (trim($note) !== '') {
        $html .= '<p>' . nl2br(escapeHtml(trim($note))) . '</p>';
    }
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '" . mysqli_real_escape_string($mysqli, $html) . "', ticket_reply_type = 'Internal',
        ticket_reply_time_worked = '00:00:00', ticket_reply_by = " . intval($session_user_id) . ", ticket_reply_ticket_id = $ticket_id");
    mysqli_query($mysqli, "UPDATE tickets SET ticket_updated_at = NOW() WHERE ticket_id = $ticket_id");
    mysqli_query($mysqli, "UPDATE managed_instance_errors SET managed_error_ticket_id = $ticket_id WHERE managed_error_id = " . intval($error['managed_error_id']));
    logTicketHistory($ticket_id, escapeSql("$session_name added an error from " . $error['managed_instance_name']));
}

/**
 * An instance's history for its page - the last $days days, from the first it has. Each day
 * has its label and agents, invites, seat limit, clients, uploads and database size, errors,
 * backup, uptime (a percentage) and minutes down - from the gaps that overlap it - null
 * where there's nothing for that day. With them: since (its first day, or null with no history yet), the
 * gaps in the period, newest first (from, to, ongoing), uptime over the period, the backups
 * made and failed, the errors and their categories over the period, most first, and the
 * storage unit (MB, or GB from 2 GB). Usage, when it reports it: each day's figures
 * (MANAGED_USAGE_FIGURES - null for a day it didn't), their totals over the period (usage - null
 * when there were none), the API keys' calls over it, most first, and agents_30d, the latest.
 */
function managedInstanceHistory(array $row, int $days): array
{
    global $mysqli;

    $instance_id = intval($row['managed_instance_id']);
    $history = ['since' => null, 'days' => [], 'gaps' => [], 'uptime' => null, 'backups' => ['ok' => 0, 'failed' => 0, 'days' => 0],
        'errors' => 0, 'categories' => [], 'unit' => 'MB', 'usage' => null, 'api_keys' => [], 'agents_30d' => null];
    if (!managedStatsReady()) {
        return $history;
    }
    $since = mysqli_fetch_row(mysqli_query($mysqli, "SELECT MIN(managed_stat_date) FROM managed_instance_stats WHERE managed_stat_instance_id = $instance_id"))[0] ?? null;
    if (!$since) {
        return $history;
    }
    $history['since'] = $since;
    $today = date('Y-m-d');
    $from = max($since, date('Y-m-d', strtotime('-' . ($days - 1) . ' days')));

    $rows = [];
    $usage_ready = managedUsageReady();
    $usage_columns = $usage_ready ? ', managed_stat_' . implode(', managed_stat_', MANAGED_USAGE_FIGURES) . ', managed_stat_api_keys, managed_stat_agents_30d' : '';
    $result = mysqli_query($mysqli, "SELECT managed_stat_date, managed_stat_agents, managed_stat_invites, managed_stat_seat_limit, managed_stat_clients,
        managed_stat_uploads_mb, managed_stat_db_mb, managed_stat_errors, managed_stat_error_categories, managed_stat_backup, managed_stat_outages$usage_columns
        FROM managed_instance_stats WHERE managed_stat_instance_id = $instance_id AND managed_stat_date >= '$from' ORDER BY managed_stat_date");
    while ($stat = mysqli_fetch_assoc($result)) {
        $rows[$stat['managed_stat_date']] = $stat;
    }

    // The gaps - each kept on the day it ended, so a gap that began before the period is here
    // too - and the one going on now, if it has stopped checking in
    $now = time();
    $period_start = strtotime($from);
    $gaps = [];
    foreach ($rows as $stat) {
        foreach (json_decode((string) $stat['managed_stat_outages'], true) ?: [] as $gap) {
            $gaps[] = ['from' => strtotime((string) ($gap['from'] ?? '')), 'to' => strtotime((string) ($gap['to'] ?? '')), 'ongoing' => false];
        }
    }
    $last = $row['managed_instance_last_checkin_at'] ?? null;
    $watched = !empty($row['managed_instance_secret_hash']) && empty($row['managed_instance_archived_at']);
    if ($watched && $last && strtotime($last) < $now - MANAGED_OFFLINE_MINUTES * 60) {
        $gaps[] = ['from' => strtotime($last), 'to' => $now, 'ongoing' => true];
    }
    $gaps = array_values(array_filter($gaps, function ($gap) use ($period_start) {
        return $gap['from'] && $gap['to'] > $gap['from'] && $gap['to'] > $period_start;
    }));
    usort($gaps, function ($a, $b) {
        return $b['from'] <=> $a['from'];
    });
    $history['gaps'] = $gaps;

    $mb = 0.0;
    $down_total = 0;
    $minutes_total = 0;
    $day = new DateTime($from);
    while ($day->format('Y-m-d') <= $today) {
        $date = $day->format('Y-m-d');
        $start = $day->getTimestamp();
        $end = min((clone $day)->modify('+1 day')->getTimestamp(), $now);
        $down = 0;
        foreach ($gaps as $gap) {
            $down += max(0, min($end, $gap['to']) - max($start, max($gap['from'], $period_start)));
        }
        $stat = $rows[$date] ?? null;
        $length = max(1, $end - $start);
        if ($stat || $down > 0) {
            $down_total += min($down, $length);
            $minutes_total += $length;
        }
        $entry = [
            'label' => $day->format('M j'),
            'date' => $date,
            'uptime' => $stat || $down > 0 ? round(max(0, 100 * (1 - $down / $length)), 1) : null,
            'down' => $stat || $down > 0 ? (int) round(min($down, $length) / 60) : null,
            'agents' => null, 'invites' => null, 'limit' => null, 'clients' => null, 'uploads' => null, 'db' => null, 'errors' => null, 'backup' => null,
        ];
        foreach (MANAGED_USAGE_FIGURES as $figure) {
            $entry[$figure] = null;
        }
        if ($stat) {
            $entry = array_merge($entry, [
                'agents' => intval($stat['managed_stat_agents']),
                'invites' => intval($stat['managed_stat_invites']),
                'limit' => intval($stat['managed_stat_seat_limit']),
                'clients' => intval($stat['managed_stat_clients']),
                'uploads' => floatval($stat['managed_stat_uploads_mb']),
                'db' => floatval($stat['managed_stat_db_mb']),
                'errors' => intval($stat['managed_stat_errors']),
                'backup' => (string) $stat['managed_stat_backup'],
            ]);
            $mb = max($mb, $entry['uploads'] + $entry['db']);
            $history['errors'] += $entry['errors'];
            foreach (json_decode((string) $stat['managed_stat_error_categories'], true) ?: [] as $category => $logged) {
                $history['categories'][$category] = ($history['categories'][$category] ?? 0) + intval($logged);
            }
            // How much it was used, when it said - totals over the period, and the API keys' calls
            foreach (MANAGED_USAGE_FIGURES as $figure) {
                if (isset($stat["managed_stat_$figure"])) {
                    $entry[$figure] = intval($stat["managed_stat_$figure"]);
                    $history['usage'][$figure] = ($history['usage'][$figure] ?? 0) + $entry[$figure];
                }
            }
            foreach (json_decode((string) ($stat['managed_stat_api_keys'] ?? ''), true) ?: [] as $name => $calls) {
                $history['api_keys'][$name] = ($history['api_keys'][$name] ?? 0) + intval($calls);
            }
            if (isset($stat['managed_stat_agents_30d'])) {
                $history['agents_30d'] = intval($stat['managed_stat_agents_30d']);
            }
            $history['backups']['days']++;
            if ($entry['backup'] === 'ok') {
                $history['backups']['ok']++;
            } elseif ($entry['backup'] === 'failed') {
                $history['backups']['failed']++;
            }
        }
        $history['days'][] = $entry;
        $day->modify('+1 day');
    }
    arsort($history['categories']);
    arsort($history['api_keys']);
    $history['uptime'] = $minutes_total ? round(100 * (1 - $down_total / $minutes_total), 2) : null;
    $history['unit'] = $mb >= 2048 ? 'GB' : 'MB';
    return $history;
}

/*
 * A new connection code for an instance - the old one stops working. The code carries this
 * ITFlow's address and a token that works once, for a week; the manager keeps only its hash.
 */
function managedInstanceNewCode(int $instance_id): string
{
    global $mysqli;

    $token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', strtotime('+' . MANAGED_ENROLL_DAYS . ' days'));
    mysqli_query($mysqli, "UPDATE managed_instances SET managed_instance_enroll_hash = '" . hash('sha256', $token) . "', managed_instance_enroll_expires_at = '$expires'
        WHERE managed_instance_id = $instance_id");

    return 'ITFLOW-MANAGE:' . managedBase64UrlEncode((string) json_encode(['u' => managedRequestBaseUrl(), 't' => $token]));
}

/* Ask an instance to do something, at its next check-in - with $options, what it is asked with (Clear Errors') */
function managedQueueCommand(int $instance_id, string $command, string $by, string $source = 'manual', array $options = []): int
{
    global $mysqli;

    $command = mysqli_real_escape_string($mysqli, $command);
    $by = mysqli_real_escape_string($mysqli, mb_substr($by, 0, 200));
    $source = mysqli_real_escape_string($mysqli, $source);
    // Options have a column once database 4.7.0 is in, with the errors' table
    $options_sql = $options ? "'" . mysqli_real_escape_string($mysqli, (string) json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "'" : 'NULL';
    $options_ready = managedErrorsReady();

    // The same thing asked twice, the same way, before the first was picked up is one request
    $queued = mysqli_fetch_row(mysqli_query($mysqli, "SELECT managed_command_id FROM managed_instance_commands
        WHERE managed_command_instance_id = $instance_id AND managed_command = '$command'" . ($options_ready ? " AND managed_command_options <=> $options_sql" : '') . " AND managed_command_status = 'queued' LIMIT 1"));
    if ($queued) {
        return intval($queued[0]);
    }

    mysqli_query($mysqli, "INSERT INTO managed_instance_commands SET managed_command_instance_id = $instance_id, managed_command = '$command',
        " . ($options_ready ? "managed_command_options = $options_sql, " : '') . "managed_command_source = '$source', managed_command_requested_by = '$by'");

    return intval(mysqli_insert_id($mysqli));
}

/*
 * Add Instance and Edit Instance's fields, read and checked - [fields, error]. The white-label
 * key is checked here, where it's typed, rather than found wrong on the instance later.
 */
function managedInstanceFromInput(array $input): array
{
    global $mysqli;

    $fields = [
        'name' => mb_substr(trim((string) ($input['name'] ?? '')), 0, 200),
        'client_id' => max(0, intval($input['client_id'] ?? 0)),
        'notes' => trim((string) ($input['notes'] ?? '')),
        'seat_limit' => min(100000, max(0, intval($input['seat_limit'] ?? 0))),
        'update_policy' => ($input['update_policy'] ?? '') === 'auto' ? 'auto' : 'manual',
        'update_delay_days' => min(90, max(0, intval($input['update_delay_days'] ?? 7))),
        'white_label_key' => preg_replace('/\s+/', '', (string) ($input['white_label_key'] ?? '')),
        'mode' => isset(MANAGED_MODES[$input['mode'] ?? '']) ? $input['mode'] : 'active',
        'mode_message' => mb_substr(trim((string) ($input['mode_message'] ?? '')), 0, 500),
        // Its backups, set from here - or left to its admins ('')
        'backup_schedule' => in_array($input['backup_schedule'] ?? '', ['nightly', 'off'], true) ? (string) $input['backup_schedule'] : '',
        'backup_time' => preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', (string) ($input['backup_time'] ?? '')) ? (string) $input['backup_time'] : '02:00',
        'backup_type' => ($input['backup_type'] ?? '') === 'database' ? 'database' : 'full',
        'backup_keep' => min(100000, max(1, intval($input['backup_keep'] ?? 5))),
        // Its address, before it connects - its setup command uses it; once connected, it says its own
        'url' => array_key_exists('url', $input) ? rtrim(preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim((string) $input['url'])), '/') : null,
    ];

    if ($fields['name'] === '') {
        return [$fields, 'Give it a name.'];
    }
    if ($fields['url'] !== null && $fields['url'] !== '') {
        if (preg_match('/[\s"\'<>]/', $fields['url']) || mb_strlen($fields['url']) > 240) {
            return [$fields, 'Its address is a name like itflow.example.com, without https://.'];
        }
        $fields['url'] = 'https://' . $fields['url'];
    }
    if ($fields['client_id'] && !mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM clients WHERE client_id = " . $fields['client_id']))) {
        return [$fields, 'That client is gone - pick another.'];
    }
    if ($fields['white_label_key'] !== '' && !validateWhitelabelKey($fields['white_label_key'])) {
        return [$fields, "That isn't a white-label key, or it has run out."];
    }

    return [$fields, ''];
}

/* The SET of a managed_instances write, from managedInstanceFromInput()'s fields */
function managedInstanceSetSql(array $fields): string
{
    global $mysqli;

    $text = function ($value) use ($mysqli) {
        return $value === '' ? 'NULL' : "'" . mysqli_real_escape_string($mysqli, $value) . "'";
    };

    return "managed_instance_name = '" . mysqli_real_escape_string($mysqli, $fields['name']) . "',
        managed_instance_client_id = " . intval($fields['client_id']) . ",
        managed_instance_notes = " . $text($fields['notes']) . ",
        managed_instance_seat_limit = " . intval($fields['seat_limit']) . ",
        managed_instance_update_policy = '" . $fields['update_policy'] . "',
        managed_instance_update_delay_days = " . intval($fields['update_delay_days']) . ",
        managed_instance_white_label_key = " . $text($fields['white_label_key']) . ",
        managed_instance_mode = '" . $fields['mode'] . "',
        managed_instance_mode_message = " . $text($fields['mode_message'])
        . (managerBackupsReady() ? ", managed_instance_backup_schedule = '" . $fields['backup_schedule'] . "', managed_instance_backup_time = '" . $fields['backup_time'] . "',
        managed_instance_backup_type = '" . $fields['backup_type'] . "', managed_instance_backup_keep = " . intval($fields['backup_keep']) : '')
        . (($fields['url'] ?? null) !== null ? ", managed_instance_url = " . $text($fields['url']) : '');
}

/*
 * The command that sets up a new install for an instance and connects it, in one go
 * (scripts/setup_cli.php) - with its connection code and what this ITFlow knows: its address,
 * and its client's name, primary location, phone, website and tax id, with its primary contact
 * as the first admin and a password made for them - and their phone, when no location has one.
 * The language, currency and timezone are guessed from where the client is - its country, and its
 * state for the timezone - not taken from the currency the client is billed in here. Kept
 * connected (--manager-required), for an install you host. Run in the new install's folder, as
 * the user that owns its files; it asks for the database and anything else it has to (--ask-missing).
 */
function managedSetupCommand(array $row, string $code): string
{
    global $mysqli;

    $client_id = intval($row['managed_instance_client_id']);
    $client = $client_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT client_name, client_website, client_tax_id_number FROM clients WHERE client_id = $client_id")) : null;
    $location = $client_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT location_country, location_address, location_city, location_state, location_zip, location_phone_country_code, location_phone
        FROM locations WHERE location_client_id = $client_id AND location_archived_at IS NULL ORDER BY location_primary DESC, location_id ASC LIMIT 1")) : null;
    $contact = $client_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_name, contact_email, contact_phone, contact_phone_country_code, contact_mobile, contact_mobile_country_code FROM contacts
        WHERE contact_client_id = $client_id AND contact_archived_at IS NULL AND contact_email <> '' ORDER BY contact_primary DESC, contact_id ASC LIMIT 1")) : null;

    // The company's phone - the primary location's, else another location's, else the primary contact's
    $phone = ['', ''];
    if (trim((string) ($location['location_phone'] ?? '')) !== '') {
        $phone = [$location['location_phone'], $location['location_phone_country_code']];
    } elseif ($client_id && ($other = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT location_phone, location_phone_country_code FROM locations
        WHERE location_client_id = $client_id AND location_archived_at IS NULL AND location_phone <> '' ORDER BY location_primary DESC, location_id ASC LIMIT 1")))) {
        $phone = [$other['location_phone'], $other['location_phone_country_code']];
    } elseif (trim((string) ($contact['contact_phone'] ?? '')) !== '') {
        $phone = [$contact['contact_phone'], $contact['contact_phone_country_code']];
    } elseif (trim((string) ($contact['contact_mobile'] ?? '')) !== '') {
        $phone = [$contact['contact_mobile'], $contact['contact_mobile_country_code']];
    }

    // Its language, currency and timezone - where it is says them better than what it's billed in here
    $localization = settingsLocalizationArrays();
    $iso2 = $localization['country_iso2'][$location['location_country'] ?? ''] ?? '';

    $options = [
        'base-url' => preg_replace('#^https?://#', '', (string) ($row['managed_instance_url'] ?? '')),
        'company-name' => $client['client_name'] ?? $row['managed_instance_name'],
        'country' => $location['location_country'] ?? '',
        'address' => $location['location_address'] ?? '',
        'city' => $location['location_city'] ?? '',
        'state' => $location['location_state'] ?? '',
        'zip' => $location['location_zip'] ?? '',
        'phone-country-code' => $phone[0] !== '' ? $phone[1] : '',
        'phone' => $phone[0],
        'website' => $client['client_website'] ?? '',
        'tax-id' => $client['client_tax_id_number'] ?? '',
        'locale' => $iso2 !== '' ? settingsSuggestLocale($iso2, '', $localization['locales']) : '',
        'currency' => settingsSuggestCurrency($iso2, $localization['currencies']),
        'timezone' => settingsSuggestTimezone($iso2, $location['location_state'] ?? '', true),
        'user-name' => $contact['contact_name'] ?? '',
        'user-email' => $contact['contact_email'] ?? '',
    ];

    // Quoted only where a shell would read something into it
    $word = function (string $value) {
        return preg_match('#^[A-Za-z0-9_./=:@%+-]+$#', $value) ? $value : escapeshellarg($value);
    };
    $lines = ['php scripts/setup_cli.php --ask-missing'];
    foreach ($options as $key => $value) {
        if (trim((string) $value) !== '') {
            $lines[] = "--$key=" . $word(trim((string) $value));
        }
    }
    if ($contact) {
        $lines[] = '--generate-password';
    }
    $lines[] = '--manager-code=' . $word($code);
    $lines[] = '--manager-required';

    return implode(" \\\n  ", $lines);
}

/*
 * Whether an instance can be asked $command - as its last report says. One too old to say can
 * be asked what every version could.
 */
function managedInstanceCan(array $row, string $command): bool
{
    $report = json_decode((string) ($row['managed_instance_report'] ?? ''), true);
    $commands = is_array($report['commands'] ?? null) ? $report['commands'] : ['update_now', 'check_updates'];
    return in_array($command, $commands, true);
}

/* Words for a command */
function managedCommandLabel(string $command): string
{
    return ['update_now' => 'Update ITFlow', 'check_updates' => 'Check for updates', 'clear_logs' => 'Clear errors', 'delete_backups' => 'Delete backups'][$command] ?? $command;
}

/*
 * Delete Backups' options, made safe - the ids of the ones picked (at most 100), or a type ('' any)
 * and how old (MANAGED_CLEAR_DAYS, 0 any age)
 */
function managedDeleteBackupsOptions(array $options): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($options['ids'] ?? [])), function ($id) {
        return $id > 0;
    })));
    $type = (string) ($options['type'] ?? '');
    $days = intval($options['days'] ?? 0);
    return [
        'ids' => array_slice($ids, 0, 100),
        'type' => in_array($type, ['full', 'database', 'master_key'], true) ? $type : '',
        'days' => isset(MANAGED_CLEAR_DAYS[$days]) ? $days : 0,
    ];
}

/* Delete Backups' options in words - "database-only backups older than a week, but the newest" */
function managedDeleteBackupsText(array $options): string
{
    $options = managedDeleteBackupsOptions($options);
    if ($options['ids']) {
        return count($options['ids']) === 1 ? 'the one picked' : count($options['ids']) . ' picked';
    }
    $text = ['' => 'every backup', 'full' => 'full backups', 'database' => 'database-only backups', 'master_key' => 'master key backups'][$options['type']];
    if ($options['days']) {
        $text .= ' ' . lcfirst(MANAGED_CLEAR_DAYS[$options['days']]);
    }
    return $text . ($options['type'] === '' ? ', but the newest of each type' : ', but the newest');
}

/*
 * Clear Errors' options, made safe - what (MANAGED_CLEAR_WHAT), older than how many days
 * (MANAGED_CLEAR_DAYS, 0 any age) and one category or any ('')
 */
function managedClearLogsOptions(array $options): array
{
    $what = (string) ($options['what'] ?? '');
    $days = intval($options['days'] ?? 0);
    return [
        'what' => isset(MANAGED_CLEAR_WHAT[$what]) ? $what : 'errors',
        'days' => isset(MANAGED_CLEAR_DAYS[$days]) ? $days : 0,
        'category' => mb_substr(trim((string) ($options['category'] ?? '')), 0, 200),
    ];
}

/* Clear Errors' options in words - "errors older than a week in Mail" */
function managedClearLogsText(array $options): string
{
    $options = managedClearLogsOptions($options);
    $text = ['errors' => 'errors', 'problems' => 'errors and warnings', 'all' => 'every entry'][$options['what']];
    if ($options['days']) {
        $text .= ' ' . lcfirst(MANAGED_CLEAR_DAYS[$options['days']]);
    }
    if ($options['category'] !== '') {
        $text .= ' in ' . $options['category'];
    }
    return $text;
}

/*
 * This ITFlow's own white-label key, while it's white-labelled - passed down to every instance it
 * manages that has no key set from here, so they're white-labelled too. null when it isn't.
 */
function managerOwnWhiteLabelKey(): ?string
{
    global $mysqli;
    static $key = false;
    if ($key === false) {
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_whitelabel_enabled, config_whitelabel_key FROM settings WHERE company_id = 1"));
        $own = trim((string) ($row[1] ?? ''));
        $key = intval($row[0] ?? 0) === 1 && $own !== '' && validateWhitelabelKey($own) ? $own : null;
    }
    return $key;
}

/* An instance's backups as set here (managedBackupPolicy()) - null when they're its own admins' */
function managerBackupPolicyFor(array $row): ?array
{
    return managedBackupPolicy([
        'schedule' => $row['managed_instance_backup_schedule'] ?? '',
        'time' => $row['managed_instance_backup_time'] ?? '',
        'type' => $row['managed_instance_backup_type'] ?? '',
        'keep' => $row['managed_instance_backup_keep'] ?? 5,
    ]);
}

/* Whether instances' backups can be set here - not before database 4.7.1 */
function managerBackupsReady(): bool
{
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) mysqli_query($mysqli, "SELECT managed_instance_backup_schedule FROM managed_instances LIMIT 1");
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/* What an instance is told at each check-in - all it needs to set itself */
function managerStateFor(array $row): array
{
    $identity = managerIdentity();

    return [
        'mode' => isset(MANAGED_MODES[$row['managed_instance_mode']]) ? $row['managed_instance_mode'] : 'active',
        'message' => (string) ($row['managed_instance_mode_message'] ?? ''),
        'seat_limit' => intval($row['managed_instance_seat_limit']),
        'white_label_key' => trim((string) ($row['managed_instance_white_label_key'] ?? '')) !== '' ? trim((string) $row['managed_instance_white_label_key']) : null,
        // With none set for it, this ITFlow's own - to one that says it doesn't keep it (its report's white_label)
        'manager_white_label' => trim((string) ($row['managed_instance_white_label_key'] ?? '')) === '' && is_array(managedInstanceReport($row)['white_label'] ?? null) ? managerOwnWhiteLabelKey() : null,
        'update_policy' => $row['managed_instance_update_policy'] === 'auto' ? 'auto' : 'manual',
        'update_delay_days' => intval($row['managed_instance_update_delay_days']),
        'backup' => managerBackupPolicyFor($row),
        'manager_name' => $identity['name'],
        'contact' => $identity['contact'],
    ];
}

/*
 * An instance connecting with a code (api/managed/enroll.php) - [http status, answer].
 * The code works once; the instance gets its id, a secret to check in with (kept here only
 * as its hash), this ITFlow's name and the public key support sign-ins are signed with.
 */
function managerEnroll(array $body, string $ip): array
{
    global $mysqli;

    $token = (string) ($body['token'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return [400, ['error' => "That isn't a connection code."]];
    }
    $hash = hash('sha256', $token);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM managed_instances
        WHERE managed_instance_enroll_hash = '$hash' AND managed_instance_archived_at IS NULL LIMIT 1"));
    if (!$row || empty($row['managed_instance_enroll_expires_at']) || strtotime($row['managed_instance_enroll_expires_at']) < time()) {
        return [404, ['error' => "That code isn't valid any more - it works once, for " . MANAGED_ENROLL_DAYS . " days. Make a new one on the manager."]];
    }

    $instance_id = intval($row['managed_instance_id']);
    $secret = bin2hex(random_bytes(32));
    $url = mysqli_real_escape_string($mysqli, mb_substr(preg_match('#^https?://#', (string) ($body['url'] ?? '')) ? (string) $body['url'] : '', 0, 255));
    $version = mysqli_real_escape_string($mysqli, mb_substr((string) ($body['version'] ?? ''), 0, 20));
    $ip = mysqli_real_escape_string($mysqli, $ip);

    mysqli_query($mysqli, "UPDATE managed_instances SET managed_instance_secret_hash = '" . hash('sha256', $secret) . "', managed_instance_enrolled_at = NOW(),
        managed_instance_enroll_hash = NULL, managed_instance_enroll_expires_at = NULL, managed_instance_url = '$url', managed_instance_version = '$version',
        managed_instance_last_ip = '$ip', managed_instance_offline_notified_at = NULL
        WHERE managed_instance_id = $instance_id");

    $name = (string) $row['managed_instance_name'];
    logAudit("Managed Instance", "Connect", escapeSql("$name connected from " . ($url !== '' ? $url : $ip)), intval($row['managed_instance_client_id']), $instance_id);
    appNotify("Managed Instance", escapeSql("$name connected" . ($url !== '' ? " - $url" : '')), "/agent/managed_instance.php?id=$instance_id", intval($row['managed_instance_client_id']), $instance_id);

    $identity = managerIdentity();

    return [200, [
        'uuid' => $row['managed_instance_uuid'],
        'secret' => $secret,
        'manager' => ['name' => $identity['name'], 'public_key' => managerKeys()['public']],
        'state' => managerStateFor($row),
        // Reports may come encoded (managedCheckin())
        'report_encoding' => MANAGED_REPORT_ENCODING,
    ]];
}

/*
 * An instance checking in (api/managed/checkin.php) - [http status, answer]. Stores its
 * report, closes the commands it has answered, decides whether an automatic update is due,
 * and hands back what it should be set to and anything it has been asked.
 */
function managerCheckin(string $authorization, array $body, string $ip): array
{
    global $mysqli;

    if (trim($authorization) === '' && is_string($body['auth'] ?? null)) {
        $authorization = 'Bearer ' . $body['auth'];
    }
    unset($body['auth']);
    if (!preg_match('/^Bearer ([a-f0-9-]{36}):([a-f0-9]{64})$/', trim($authorization), $match)) {
        return [401, ['error' => 'Not signed']];
    }
    $uuid = mysqli_real_escape_string($mysqli, $match[1]);
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM managed_instances WHERE managed_instance_uuid = '$uuid' LIMIT 1"));
    if (!$row || empty($row['managed_instance_secret_hash']) || !hash_equals((string) $row['managed_instance_secret_hash'], hash('sha256', $match[2]))) {
        return [401, ['error' => "This manager doesn't know this instance - connect it again with a new code"]];
    }

    $instance_id = intval($row['managed_instance_id']);
    $client_id = intval($row['managed_instance_client_id']);
    $name = (string) $row['managed_instance_name'];

    if (!empty($row['managed_instance_archived_at'])) {
        return [410, ['released' => true, 'error' => 'Removed from the manager']];
    }

    // The instance leaving of its own accord
    if (!empty($body['disconnect'])) {
        mysqli_query($mysqli, "UPDATE managed_instances SET managed_instance_secret_hash = NULL WHERE managed_instance_id = $instance_id");
        logAudit("Managed Instance", "Disconnect", escapeSql("$name disconnected itself from management"), $client_id, $instance_id);
        appNotify("Managed Instance", escapeSql("$name disconnected itself from management"), "/agent/managed_instance.php?id=$instance_id", $client_id, $instance_id);
        return [200, ['disconnected' => true]];
    }

    // A report sent encoded (MANAGED_REPORT_ENCODING) - one base64url string of the same JSON
    if (array_key_exists('report', $body)) {
        $encoded = is_string($body['report']) ? $body['report'] : '';
        if (strlen($encoded) > 360000) {
            return [413, ['error' => 'Report too large']];
        }
        $decoded = json_decode(managedBase64UrlDecode($encoded), true);
        if (!is_array($decoded)) {
            return [400, ['error' => "The report couldn't be read"]];
        }
        $body = $decoded;
    }

    // The report, kept as sent - checked for shape where it's read. The answers to commands and
    // the errors in full are kept apart
    $acks = (array) ($body['acks'] ?? []);
    $errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];
    unset($body['acks'], $body['errors']);
    $report_json = (string) json_encode($body);
    if (strlen($report_json) > 262144) {
        return [413, ['error' => 'Report too large']];
    }
    $app = (array) ($body['app'] ?? []);
    $update = (array) ($body['update'] ?? []);
    $set = [
        "managed_instance_report = '" . mysqli_real_escape_string($mysqli, $report_json) . "'",
        "managed_instance_last_checkin_at = NOW()",
        "managed_instance_last_ip = '" . mysqli_real_escape_string($mysqli, $ip) . "'",
        "managed_instance_version = '" . mysqli_real_escape_string($mysqli, mb_substr((string) ($app['version'] ?? ''), 0, 20)) . "'",
        "managed_instance_db_version = '" . mysqli_real_escape_string($mysqli, mb_substr((string) ($app['db_version'] ?? ''), 0, 20)) . "'",
        "managed_instance_offline_notified_at = NULL",
    ];
    if (preg_match('#^https?://#', (string) ($body['url'] ?? ''))) {
        $set[] = "managed_instance_url = '" . mysqli_real_escape_string($mysqli, mb_substr((string) $body['url'], 0, 255)) . "'";
    }

    // Back from being offline
    if (!empty($row['managed_instance_offline_notified_at'])) {
        appNotify("Managed Instance", escapeSql("$name is checking in again"), "/agent/managed_instance.php?id=$instance_id", $client_id, $instance_id);
    }

    // What it has been asked - first seen and when, for an automatic update's wait
    $update_key = !empty($update['available']) ? (string) (($update['release'] ?? '') !== '' ? $update['release'] : ($update['latest_commit'] ?? '')) : '';
    if ($update_key !== (string) ($row['managed_instance_update_version'] ?? '')) {
        $set[] = $update_key === '' ? "managed_instance_update_version = NULL, managed_instance_update_seen_at = NULL"
            : "managed_instance_update_version = '" . mysqli_real_escape_string($mysqli, mb_substr($update_key, 0, 40)) . "', managed_instance_update_seen_at = NOW()";
        $row['managed_instance_update_seen_at'] = date('Y-m-d H:i:s');
    }
    mysqli_query($mysqli, "UPDATE managed_instances SET " . implode(', ', $set) . " WHERE managed_instance_id = $instance_id");

    // Today's line of its history - with the gap it is back from, if any
    managedStatsRecord($row, $body);

    // The commands it answered
    foreach ($acks as $ack) {
        $command_id = intval($ack['id'] ?? 0);
        if (!$command_id) {
            continue;
        }
        $command = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT managed_command" . (managedErrorsReady() ? ", managed_command_options" : '') . " FROM managed_instance_commands
            WHERE managed_command_id = $command_id AND managed_command_instance_id = $instance_id AND managed_command_status = 'sent'"));
        if (!$command) {
            continue;
        }
        $result = mysqli_real_escape_string($mysqli, mb_substr((string) ($ack['message'] ?? ''), 0, 1000));
        // An update queued is still to run - it is done once the report says it has
        $status = empty($ack['ok']) ? 'failed' : ($command['managed_command'] === 'update_now' ? 'running' : 'done');
        mysqli_query($mysqli, "UPDATE managed_instance_commands SET managed_command_status = '$status', managed_command_result = '$result'"
            . ($status !== 'running' ? ", managed_command_done_at = NOW()" : '') . " WHERE managed_command_id = $command_id");
        // Its errors cleared there go here too - before this check-in's are kept, which came after
        if ($status === 'done' && $command['managed_command'] === 'clear_logs') {
            managerErrorsClear($instance_id, (array) json_decode((string) ($command['managed_command_options'] ?? ''), true));
        }
    }

    // The errors it logged since last time, in full
    managerErrorsStore($instance_id, $errors);

    // An update that was running and has since finished - as the instance's report says
    $last = (array) ($update['last'] ?? []);
    if (!empty($last['finished_at']) && in_array($last['status'] ?? '', ['Completed', 'Failed'], true)) {
        $running = mysqli_query($mysqli, "SELECT managed_command_id, managed_command_sent_at FROM managed_instance_commands
            WHERE managed_command_instance_id = $instance_id AND managed_command = 'update_now' AND managed_command_status = 'running'");
        while ($command = mysqli_fetch_assoc($running)) {
            // Its clock and ours may differ - a finish within a few minutes of the send counts
            if (strtotime($last['finished_at']) >= strtotime($command['managed_command_sent_at']) - 300) {
                $failed = $last['status'] === 'Failed';
                $result = mysqli_real_escape_string($mysqli, mb_substr($failed ? 'Failed - ' . (string) ($last['error'] ?? '') : 'Updated to ' . (string) ($app['version'] ?? '') . ' (' . (string) ($app['commit'] ?? '') . ')', 0, 1000));
                mysqli_query($mysqli, "UPDATE managed_instance_commands SET managed_command_status = '" . ($failed ? 'failed' : 'done') . "', managed_command_result = '$result', managed_command_done_at = NOW()
                    WHERE managed_command_id = " . intval($command['managed_command_id']));
                if ($failed) {
                    appNotify("Managed Instance", escapeSql("The update on $name failed"), "/agent/managed_instance.php?id=$instance_id", $client_id, $instance_id);
                }
            }
        }
    }

    // An automatic update - a security release straight away, anything else once it's waited.
    // Not while one is on its way, nor for six hours after one failed, so a broken update isn't
    // tried every minute
    if ($row['managed_instance_update_policy'] === 'auto' && $update_key !== '') {
        $waited = !empty($row['managed_instance_update_seen_at']) && strtotime($row['managed_instance_update_seen_at']) <= strtotime('-' . intval($row['managed_instance_update_delay_days']) . ' days');
        $busy = mysqli_fetch_row(mysqli_query($mysqli, "SELECT 1 FROM managed_instance_commands WHERE managed_command_instance_id = $instance_id AND managed_command = 'update_now'
            AND (managed_command_status IN ('queued', 'sent', 'running') OR (managed_command_status = 'failed' AND managed_command_created_at > NOW() - INTERVAL 6 HOUR)) LIMIT 1"));
        if (!$busy && (!empty($update['security']) || $waited)) {
            managedQueueCommand($instance_id, 'update_now', 'Automatic updates', 'auto');
            logAudit("Managed Instance", "Update", escapeSql("Automatic update queued for $name" . (!empty($update['security']) ? ' - a security release' : '')), $client_id, $instance_id);
        }
    }

    // Anything asked of it, handed over now
    $commands = [];
    $queued = mysqli_query($mysqli, "SELECT managed_command_id, managed_command" . (managedErrorsReady() ? ", managed_command_options" : '') . " FROM managed_instance_commands
        WHERE managed_command_instance_id = $instance_id AND managed_command_status = 'queued' ORDER BY managed_command_id ASC");
    while ($command = mysqli_fetch_assoc($queued)) {
        $options = json_decode((string) ($command['managed_command_options'] ?? ''), true);
        $commands[] = ['id' => intval($command['managed_command_id']), 'command' => $command['managed_command']] + (is_array($options) ? ['options' => $options] : []);
        mysqli_query($mysqli, "UPDATE managed_instance_commands SET managed_command_status = 'sent', managed_command_sent_at = NOW() WHERE managed_command_id = " . intval($command['managed_command_id']));
    }

    // What it's told goes by the report it has just sent
    $row['managed_instance_report'] = $report_json;
    return [200, ['state' => managerStateFor($row), 'commands' => $commands, 'report_encoding' => MANAGED_REPORT_ENCODING, 'send_errors' => managedErrorsReady()]];
}

/*
 * A link that signs the person asking into an instance as its support user - signed with this
 * ITFlow's key, for that instance only, good for two minutes and once. $page lands it on one of
 * the instance's pages (admin/app_logs.php?view=error) instead of its start page - an instance
 * too old to know it lands on its start page.
 */
function managedSupportLink(array $row, string $name, string $email, string $page = ''): string
{
    $payload = [
        'i' => $row['managed_instance_uuid'],
        'n' => $name,
        'e' => $email,
        'x' => time() + MANAGED_SUPPORT_LINK_SECONDS,
        'j' => bin2hex(random_bytes(16)),
    ];
    if ($page !== '') {
        $payload['p'] = $page;
    }
    $token = managerSign($payload);

    return rtrim((string) $row['managed_instance_url'], '/') . '/login_support.php?token=' . rawurlencode($token);
}

/*
 * For the side navs - the instances managed, of the clients the agent can reach or one client's,
 * and how many of them have stopped checking in: [instances, offline]. [0, 0] before the tables exist
 */
function managedNavCounts(int $client_id = 0): array
{
    global $mysqli;

    if (!managerEnabled()) {
        return [0, 0];
    }

    try {
        $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*), COALESCE(SUM(managed_instance_secret_hash IS NOT NULL
                AND (managed_instance_last_checkin_at IS NULL OR managed_instance_last_checkin_at < NOW() - INTERVAL " . MANAGED_OFFLINE_MINUTES . " MINUTE)), 0)
            FROM managed_instances WHERE managed_instance_archived_at IS NULL" . ($client_id ? " AND managed_instance_client_id = $client_id" : '') . clientScopeSql('managed_instance_client_id')));
        return [intval($row[0] ?? 0), intval($row[1] ?? 0)];
    } catch (Throwable $e) {
        return [0, 0];
    }
}

/* What the list and the page show of a mode */
function managedModePill(string $mode): string
{
    $tone = ['active' => 'success', 'read_only' => 'warning', 'suspended' => 'danger'][$mode] ?? 'secondary';
    $icon = ['active' => 'fa-check-circle', 'read_only' => 'fa-lock', 'suspended' => 'fa-ban'][$mode] ?? 'fa-question';
    return '<span class="badge rounded-pill bg-' . $tone . '-subtle text-' . $tone . '-emphasis border border-' . $tone . '-subtle fw-normal"><i class="fas fa-fw ' . $icon . ' me-1"></i>' . escapeHtml(MANAGED_MODES[$mode] ?? $mode) . '</span>';
}
