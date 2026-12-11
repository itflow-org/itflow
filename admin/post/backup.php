<?php

/*
 * ITFlow - GET/POST request handler for backups
 *
 * Archives are not built here. Everything on this page records intent and lets
 * cron/backup.php do the work - see backupQueue() for why.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_GET['queue_backup'])) {

    validateCSRFToken();

    $type = strtolower(trim($_GET['queue_backup']));

    $error = null;
    $backup_id = backupQueue($mysqli, $type, $session_name ?? 'Unknown User', $error);

    if ($backup_id > 0) {
        logAudit("Backup", "Queue", ($session_name ?? 'Unknown User') . " queued a " . backupTypeLabel($type));

        // Saying "it will start within a minute" when the master cron switch is off is a lie
        // the user only discovers by waiting, so check before promising.
        $cron_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_enable_cron FROM settings WHERE company_id = 1"));

        if (intval($cron_row['config_enable_cron']) === 0) {
            flashAlert(backupTypeLabel($type) . " queued, but cron is switched off in Maintenance > Cron, so it will not start until that is enabled.", 'error');
        } else {
            flashAlert(backupTypeLabel($type) . " queued - it will start within a minute and you will be notified when it is ready.");
        }
    } else {
        flashAlert($error ?? "Could not queue the backup.", 'error');
    }

    redirect("backup.php");
}

/*
 * Re-key the vault (functions/security.php, vaultRekey()): a new 256-bit master key, and every
 * credential encrypted again under it with AES-256-GCM. Only after a backup from the last hour, and
 * with the admin's own password - their copy of the key is what opens the old one.
 */
if (isset($_POST['vault_rekey'])) {

    validateCSRFToken();

    if (vaultRekeyed()) {
        flashAlert("The vault has been re-keyed already.", 'error');
        redirect("backup.php#vault");
    }

    if (!vaultRekeyBackup()) {
        flashAlert("Take a backup first - the vault is re-keyed only after a Full or Database Only backup from the last hour.", 'error');
        redirect("backup.php#vault");
    }

    if (backupRestoreInProgress() || backupRestoreRequest()) {
        flashAlert("A restore is waiting or under way - re-key the vault once it's done.", 'error');
        redirect("backup.php#vault");
    }

    $password = (string) ($_POST['password'] ?? '');
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_password, user_specific_encryption_ciphertext FROM users WHERE user_id = $session_user_id"));

    if (!$row || !password_verify($password, $row['user_password'])) {
        logAudit("Master Key", "Re-key", ($session_name ?? 'Unknown User') . " typed a wrong password to re-key the credential vault");
        flashAlert("Incorrect password - the vault was not re-keyed.", 'error');
        redirect("backup.php#vault");
    }

    $old = decryptUserSpecificKey($row['user_specific_encryption_ciphertext'], $password);
    if ($old === false) {
        flashAlert("Your password is correct but your copy of the vault key did not open - the vault was not re-keyed.", 'error');
        redirect("backup.php#vault");
    }

    // Every credential is read and written again - let it finish, whatever the browser does
    @set_time_limit(0);
    ignore_user_abort(true);

    $error = '';
    $report = [];
    $new = vaultRekey($old, $session_user_id, $password, $report, $error);
    if ($new === false) {
        logAudit("Master Key", "Re-key", escapeSql(($session_name ?? 'Unknown User') . " could not re-key the credential vault: $error"));
        flashAlert("The vault was not re-keyed. " . escapeHtml($error), 'error');
        redirect("backup.php#vault");
    }

    // Their session moves to the new key now; everyone else's at its next page
    generateUserSessionKey($new);

    $values = $report['credentials'] + $report['history'] + $report['requests'];
    $what = "$values value" . ($values === 1 ? '' : 's') . " - {$report['credentials']} in credentials, {$report['history']} past password" . ($report['history'] === 1 ? '' : 's') . ", {$report['requests']} in request links";
    logAudit("Master Key", "Re-key", escapeSql(($session_name ?? 'Unknown User') . " re-keyed the credential vault: a new 256-bit key, with $what encrypted again with AES-256-GCM"
        . ($report['unreadable'] ? " ({$report['unreadable']} that didn't open with the old key left as they were)" : '')));
    appNotify("Master Key", ($session_name ?? 'Unknown User') . " re-keyed the credential vault", "/admin/backup.php");

    // No one else has a copy of the old key - the re-key is done with straight away
    vaultRekeyFinishIfDone($new);

    flashAlert("The vault is re-keyed - <strong>$values</strong> value" . ($values === 1 ? '' : 's') . " encrypted again with its new 256-bit key."
        . ($report['unreadable'] ? " <strong>{$report['unreadable']}</strong> didn't open with the old key either and " . ($report['unreadable'] === 1 ? 'was' : 'were') . " left as " . ($report['unreadable'] === 1 ? 'it was' : 'they were') . "." : '')
        . " Export the master key again - one exported before stops working once the old key is gone.");

    redirect("backup.php#vault");
}

/*
 * Retire the old copies of the vault's key (vaultCopies()) - sealed the weaker way from before
 * 26.12.2, or since the re-key holding the old key - for agents who haven't signed in, API keys
 * not used, passkeys not used and invites not accepted since. Only by an admin whose own copy is
 * current, so a copy that opens the vault is always left. Once the vault is re-keyed, the old key
 * goes with them (vaultRekeyFinish()) - which needs this admin's credentials open.
 */
if (isset($_GET['retire_old_vault_copies'])) {

    validateCSRFToken();

    if (vaultWrapIsOld(getFieldById('users', $session_user_id, 'user_specific_encryption_ciphertext'))) {
        flashAlert("Sign out and back in first, so your own copy of the key is current.", 'error');
        redirect("backup.php#vault");
    }

    $master = vaultSessionMaster();
    if (vaultOldKeyKept() && !vaultKeyIsNew($master)) {
        flashAlert("Your credentials are locked in this session - unlock them, then retire the old copies.", 'error');
        redirect("backup.php#vault");
    }

    $vault = vaultCopies();
    $wrap = escapeSql(vaultRekeyed() ? VAULT_WRAP_FORMAT : VAULT_WRAP_FORMAT_V2);
    foreach ($vault['users'] as $vault_user) {
        mysqli_query($mysqli, "UPDATE users SET user_specific_encryption_ciphertext = '' WHERE user_id = " . intval($vault_user['user_id']) . " AND user_specific_encryption_ciphertext NOT LIKE '$wrap%'");
    }
    foreach ($vault['keys'] as $vault_key) {
        mysqli_query($mysqli, "UPDATE api_keys SET api_key_decrypt_hash = '' WHERE api_key_id = " . intval($vault_key['api_key_id']) . " AND api_key_decrypt_hash NOT LIKE '$wrap%'");
    }
    foreach ($vault['passkeys'] as $vault_passkey) {
        mysqli_query($mysqli, "UPDATE user_passkeys SET passkey_vault = '' WHERE passkey_id = " . intval($vault_passkey['passkey_id']) . " AND passkey_vault NOT LIKE '" . escapeSql(PASSKEY_VAULT_FORMAT) . "%'");
    }
    foreach ($vault['invites'] as $vault_invite) {
        mysqli_query($mysqli, "UPDATE user_invites SET invite_vault = '' WHERE invite_id = " . intval($vault_invite['invite_id']) . " AND invite_vault NOT LIKE '$wrap%'");
    }
    $names = array_merge(
        array_column($vault['users'], 'user_name'),
        array_map(function ($key) { return $key['api_key_name'] . ' (API key)'; }, $vault['keys']),
        array_map(function ($passkey) { return $passkey['user_name'] . "'s passkey " . $passkey['passkey_name']; }, $vault['passkeys']),
        array_map(function ($invite) { return 'the invite for ' . $invite['invite_email']; }, $vault['invites'])
    );
    $count = count($names);
    if ($count) {
        logAudit("Master Key", "Retire", escapeSql(($session_name ?? 'Unknown User') . " retired $count old cop" . ($count === 1 ? 'y' : 'ies') . " of the vault key: " . implode(', ', $names)));
    }

    // With none left, the key from before the re-key goes too
    $finished = vaultOldKeyKept() ? vaultRekeyFinish($master) : false;

    if ($count) {
        flashAlert("Retired <strong>$count</strong> old cop" . ($count === 1 ? 'y' : 'ies') . " of the vault key." . ($finished ? " The key from before the re-key is gone." : ''));
    } else {
        flashAlert($finished ? "The key from before the re-key is gone." : "There were no old copies to retire.");
    }

    redirect("backup.php#vault");
}

if (isset($_GET['delete_backup'])) {

    validateCSRFToken();

    $backup_id = intval($_GET['delete_backup']);

    $sql = mysqli_query($mysqli, "SELECT backup_file_name, backup_type, backup_status FROM backups WHERE backup_id = $backup_id");

    if (mysqli_num_rows($sql) === 1) {
        $row = mysqli_fetch_assoc($sql);
        backupDeleteById($mysqli, $backup_id);

        // One still waiting has no file yet - taking it off the queue is all there is to it
        if ($row['backup_status'] === 'Pending') {
            logAudit("Backup", "Delete", ($session_name ?? 'Unknown User') . " took a queued " . backupTypeLabel($row['backup_type']) . " off the queue");
            flashAlert(backupTypeLabel($row['backup_type']) . " taken off the queue.", 'error');
        } else {
            logAudit("Backup", "Delete", ($session_name ?? 'Unknown User') . " deleted backup " . escapeSql($row['backup_file_name']));
            flashAlert($row['backup_status'] === 'Complete' ? "Backup deleted." : "Backup removed from the list.", 'error');
        }
    } else {
        flashAlert("Backup not found.", 'error');
    }

    redirect("backup.php");
}

if (isset($_POST['edit_backup_settings'])) {

    validateCSRFToken();

    // Set by the manager of this ITFlow (functions/managed.php) - not here
    if (managedLocks()['backups']) {
        flashAlert(escapeHtml(managedManagerName()) . " sets this ITFlow's backups.", 'error');
        redirect("backup.php");
    }

    $retention_count = intval($_POST['config_backup_retention_count']);
    $cron_type = escapeSql($_POST['config_backup_cron_type']);

    if ($retention_count < 1) { $retention_count = 1; }

    // The scheduled job runs without a session, so it can only produce the unattended types
    if (!in_array($cron_type, backupUnattendedTypes(), true)) {
        $cron_type = BACKUP_TYPE_FULL;
    }

    mysqli_query($mysqli, "UPDATE settings SET config_backup_retention_count = $retention_count, config_backup_cron_type = '$cron_type' WHERE company_id = 1");

    logAudit("Backup", "Edit", ($session_name ?? 'Unknown User') . " updated the backup settings");
    flashAlert("Backup settings saved");

    redirect("backup.php");
}

if (isset($_POST['backup_master_key'])) {

    validateCSRFToken();

    $password = $_POST['password'];

    $sql = mysqli_query($mysqli, "SELECT user_password, user_specific_encryption_ciphertext FROM users WHERE user_id = $session_user_id");
    $row = mysqli_fetch_assoc($sql);

    if (!$row || !password_verify($password, $row['user_password'])) {
        logAudit("Master Key", "Download", ($session_name ?? 'Unknown User') . " attempted to retrieve the master encryption key but failed");
        flashAlert("Incorrect password.", 'error');
        redirect("backup.php");
    }

    $site_encryption_master_key = decryptUserSpecificKey($row['user_specific_encryption_ciphertext'], $password);

    if ($site_encryption_master_key === false) {
        logAudit("Master Key", "Download", ($session_name ?? 'Unknown User') . " could not unwrap the master encryption key");
        flashAlert("Your password is correct but the master key could not be unwrapped from your account.", 'error');
        redirect("backup.php");
    }

    logAudit("Master Key", "Download", ($session_name ?? 'Unknown User') . " retrieved the master encryption key");
    appNotify("Master Key", ($session_name ?? 'Unknown User') . " retrieved the master encryption key", "/admin/backup.php");

    // Written as an encrypted archive too, so it can be filed with the other backups.
    // This is the one type cron can never produce - the key only exists inside a session.
    $error = null;
    backupCreate($mysqli, BACKUP_TYPE_MASTER_KEY, $session_name ?? 'Unknown User', 'Manual', $error, ['master_key' => vaultKeyText($site_encryption_master_key)]);

    $_SESSION['backup_master_key_reveal'] = vaultKeyText($site_encryption_master_key);

    if ($error) {
        flashAlert("Master key shown below, but the encrypted copy could not be written: $error", 'error');
    }

    redirect("backup.php");
}

/*
 * Development mode (functions/dev_mode.php) - written to config.php, not the database, so
 * restoring production's backup over a test copy can't turn it off.
 */
if (isset($_POST['edit_dev_mode'])) {

    validateCSRFToken();

    $dev_on = isset($_POST['dev_mode']);
    $dev_mail_to = trim((string) ($_POST['dev_mail_to'] ?? ''));

    if ($dev_mail_to !== '' && !filter_var($dev_mail_to, FILTER_VALIDATE_EMAIL)) {
        flashAlert("The test inbox isn't an email address.", 'error');
        redirect("backup.php#dev-mode");
    }

    if ($dev_on && $dev_mail_to === '') {
        flashAlert("Give a test inbox - in development mode every email goes there.", 'error');
        redirect("backup.php#dev-mode");
    }

    $dev_was_on = devModeOn();
    $dev_error = devModeConfigSet($dev_on, $dev_mail_to);

    if ($dev_error !== '') {
        flashAlert(escapeHtml($dev_error), 'error');
        redirect("backup.php#dev-mode");
    }

    logAudit("Settings", "Edit", "$session_name " . ($dev_on ? ($dev_was_on ? "set development mode's test inbox to $dev_mail_to" : "turned development mode on, with email to $dev_mail_to") : ($dev_was_on ? 'turned development mode off' : 'saved development mode, off')));

    if ($dev_on) {
        flashAlert("Development mode is on - every email goes to " . escapeHtml($dev_mail_to) . ", and nothing reaches clients or other systems.", 'warning');
    } else {
        flashAlert($dev_was_on ? "Development mode is off - email, texts and the integrations work normally again." : "Development mode is off.");
    }

    redirect("backup.php#dev-mode");
}

/*
 * Restoring from this page (functions/backup_restore.php). The admin's password and typing
 * RESTORE confirm it, then it's queued for cron/backup.php - nothing is replaced in this request.
 */
if (isset($_POST['restore_backup'])) {

    validateCSRFToken();

    $backup_id = intval($_POST['backup_id'] ?? 0);

    $user_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_password FROM users WHERE user_id = " . intval($session_user_id)));

    if (!$user_row || !password_verify((string) ($_POST['password'] ?? ''), (string) $user_row['user_password'])) {
        logAudit("Backup", "Restore", "$session_name tried to restore a backup with the wrong password");
        flashAlert("That isn't your password - nothing was restored.", 'error');
        redirect("backup.php");
    }

    if (trim((string) ($_POST['confirm'] ?? '')) !== 'RESTORE') {
        flashAlert("Type RESTORE to confirm - nothing was restored.", 'error');
        redirect("backup.php");
    }

    [$restore_ok, $restore_message] = backupRestoreQueue($mysqli, $backup_id, (string) ($_POST['restore_key'] ?? ''), stripslashes((string) $session_name), intval($session_user_id));

    if (!$restore_ok) {
        flashAlert(escapeHtml($restore_message), 'error');
        redirect("backup.php");
    }

    logAudit("Backup", "Restore", "$session_name asked to restore the " . $restore_message);

    $cron_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_enable_cron FROM settings WHERE company_id = 1"));

    if (intval($cron_row['config_enable_cron']) === 0) {
        flashAlert("Restore queued, but cron is switched off in Maintenance > Cron - it's only done if cron runs within " . BACKUP_RESTORE_WAIT_MINUTES . " minutes.", 'warning');
    } else {
        flashAlert("Restore queued - cron starts it within a minute. ITFlow is backed up as it is first, then the backup is restored.");
    }

    redirect("backup.php");
}

if (isset($_GET['cancel_restore'])) {

    validateCSRFToken();

    if (backupRestoreCancel(stripslashes((string) $session_name))) {
        logAudit("Backup", "Restore", "$session_name cancelled a restore before it started");
        flashAlert("Restore cancelled - nothing was changed.");
    } else {
        flashAlert("There's no restore waiting to start - it may have started already.", 'error');
    }

    redirect("backup.php");
}

// Upload a backup to restore, in one request - the form without the script (js/backup_restore.js)
if (isset($_POST['backup_upload'])) {

    validateCSRFToken();

    $file = $_FILES['backup_file'] ?? [];

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        $too_big = in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        flashAlert($too_big ? "It's bigger than this server takes in one go (" . escapeHtml(backupFormatBytes(backupMaxUploadBytes())) . ") - upload it with JavaScript on, which sends it in pieces, or restore it from the command line." : "Pick a backup .zip to upload.", 'error');
        redirect("backup.php");
    }

    [$uploaded_id, $upload_message] = backupRestoreAdopt($mysqli, $file['tmp_name'], (string) ($_POST['restore_key'] ?? ''), stripslashes((string) $session_name), true);

    if (!$uploaded_id) {
        flashAlert(escapeHtml($upload_message), 'error');
        redirect("backup.php");
    }

    logAudit("Backup", "Upload", "$session_name uploaded a backup to restore");
    flashAlert(escapeHtml($upload_message));
    redirect("backup.php?restore=$uploaded_id");
}

/*
 * Upload a backup in pieces (js/backup_restore.js), so PHP's and a proxy's request limits don't
 * matter. Answers JSON. The upload going on is kept in the admin's session; the pieces are put
 * together beside the backups (backupRestorePartPath()).
 */
if (isset($_POST['backup_upload_start']) || isset($_POST['backup_upload_chunk']) || isset($_POST['backup_upload_finish'])) {

    validateCSRFToken();

    header('Content-Type: application/json');

    try {

        if (isset($_POST['backup_upload_start'])) {

            $size = intval($_POST['size'] ?? 0);

            if (!preg_match('/\.zip$/i', (string) ($_POST['name'] ?? ''))) {
                throw new RuntimeException('Pick a backup .zip to upload.');
            }
            if ($size <= 0 || $size > BACKUP_RESTORE_MAX_BYTES) {
                throw new RuntimeException('A backup up to ' . backupFormatBytes(BACKUP_RESTORE_MAX_BYTES) . ' can be uploaded here - restore a bigger one from the command line.');
            }

            backupRestoreTidyParts();
            if (!empty($_SESSION['backup_upload']['id'])) {
                @unlink(backupRestorePartPath($_SESSION['backup_upload']['id']));
            }

            $problem = backupRestoreDiskProblem($size + 512 * 1024 * 1024, 'for the upload');
            if ($problem !== '') {
                throw new RuntimeException($problem);
            }

            $upload_id = bin2hex(random_bytes(16));
            if (@file_put_contents(backupRestorePartPath($upload_id), '') === false) {
                throw new RuntimeException("The backups folder can't be written to.");
            }
            @chmod(backupRestorePartPath($upload_id), 0600);

            $_SESSION['backup_upload'] = ['id' => $upload_id, 'size' => $size, 'received' => 0];

            echo json_encode(['id' => $upload_id, 'chunk' => backupRestoreChunkBytes()]);

        } elseif (isset($_POST['backup_upload_chunk'])) {

            $upload = $_SESSION['backup_upload'] ?? null;
            $piece = $_FILES['chunk'] ?? [];

            if (!$upload || !hash_equals((string) $upload['id'], (string) ($_POST['id'] ?? ''))) {
                throw new RuntimeException('This upload is no longer going on - start it again.');
            }
            if (($piece['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($piece['tmp_name'] ?? '')) {
                throw new RuntimeException('A piece of the file didn\'t arrive (error ' . intval($piece['error'] ?? 0) . ').');
            }
            if (intval($_POST['offset'] ?? -1) !== intval($upload['received'])) {
                throw new RuntimeException('A piece arrived out of order - start the upload again.');
            }

            $length = intval(filesize($piece['tmp_name']));
            if ($length <= 0 || $length > backupRestoreChunkBytes() || $upload['received'] + $length > $upload['size']) {
                throw new RuntimeException('A piece of the file wasn\'t the size expected - start the upload again.');
            }

            $in = fopen($piece['tmp_name'], 'rb');
            $out = fopen(backupRestorePartPath($upload['id']), 'ab');
            $copied = ($in && $out) ? stream_copy_to_stream($in, $out) : false;
            $in && fclose($in);
            $out && fclose($out);

            if ($copied !== $length) {
                throw new RuntimeException("A piece couldn't be written to the backups folder - is the disk full?");
            }

            $_SESSION['backup_upload']['received'] += $length;

            echo json_encode(['received' => $_SESSION['backup_upload']['received']]);

        } else {

            $upload = $_SESSION['backup_upload'] ?? null;
            unset($_SESSION['backup_upload']);

            if (!$upload || !hash_equals((string) $upload['id'], (string) ($_POST['id'] ?? ''))) {
                throw new RuntimeException('This upload is no longer going on - start it again.');
            }

            $part = backupRestorePartPath($upload['id']);

            if (intval($upload['received']) !== intval($upload['size']) || !is_file($part) || filesize($part) !== intval($upload['size'])) {
                @unlink($part);
                throw new RuntimeException("The upload didn't finish - start it again.");
            }

            [$uploaded_id, $upload_message] = backupRestoreAdopt($mysqli, $part, (string) ($_POST['restore_key'] ?? ''), stripslashes((string) $session_name), false);

            if (!$uploaded_id) {
                throw new RuntimeException($upload_message);
            }

            logAudit("Backup", "Upload", "$session_name uploaded a backup to restore");
            flashAlert(escapeHtml($upload_message));

            echo json_encode(['redirect' => "backup.php?restore=$uploaded_id"]);
        }

    } catch (Throwable $e) {
        http_response_code(422);
        echo json_encode(['error' => $e->getMessage()]);
    }

    exit;
}
