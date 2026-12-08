<?php

/*
 * ITFlow - Command line master key restore
 *
 * Gives an agent a new copy of the credential vault's master key, from the key
 * Admin > Backup > Export the Master Key showed. For when no agent's copy opens
 * any more: their sign-in opens the vault again, and from there they set the
 * other agents' passwords in Admin > Users, which gives those agents theirs.
 *
 * Usage:
 *   php scripts/master_key_restore_cli.php
 *
 * Asks for the agent's email and password, then the master key - 44 characters,
 * or the 16 of one exported before the vault was re-keyed, which still works
 * while the old key is kept (functions/security.php). The key is tried on the
 * saved credentials before anything is written - with none saved it can't be
 * checked, and you are asked to confirm it instead.
 */

chdir(dirname(__FILE__));

if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

if (!file_exists("../config.php")) {
    fwrite(STDERR, "config.php not found - run this from an installed ITFlow.\n");
    exit(1);
}

require_once "../config.php";
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";

// A line typed in answer - kept exactly as typed for the password, trimmed otherwise
function masterKeyPrompt($label, $exact = false) {
    echo "$label: ";
    $line = fgets(STDIN);
    if ($line === false) {
        fwrite(STDERR, "\nNothing changed.\n");
        exit(1);
    }
    $line = rtrim($line, "\r\n");
    return $exact ? $line : trim($line);
}

echo "\nWhat you type here shows on screen - clear it when you're done.\n\n";

$email = masterKeyPrompt("Agent's email");
$agent = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_id, user_name, user_password, user_specific_encryption_ciphertext FROM users WHERE user_email = '" . escapeSql($email) . "' AND user_type = 1 AND user_archived_at IS NULL LIMIT 1"));
if (!$agent) {
    fwrite(STDERR, "No agent with that email. Nothing changed.\n");
    exit(1);
}

$password = masterKeyPrompt("Their ITFlow password", true);
if (!password_verify($password, $agent['user_password'])) {
    fwrite(STDERR, "That is not their password. Nothing changed.\n");
    exit(1);
}

$typed = masterKeyPrompt("Master key");
$typed_key = vaultKeyFromText($typed);
if ($typed_key === false) {
    fwrite(STDERR, "A master key is 44 characters - 16 for one exported before the vault was re-keyed. That is " . strlen($typed) . ". Nothing changed.\n");
    exit(1);
}

// One exported before the vault was re-keyed gives the new key, while copies of the old one are kept
$key = vaultKeyCurrent($typed_key);
if ($key === false) {
    fwrite(STDERR, vaultOldKeyKept() ? "That is not this install's master key. Nothing changed.\n"
        : "That key is from before the vault was re-keyed, and the old key is gone since - it opens nothing now. Use the key exported after the re-key. Nothing changed.\n");
    exit(1);
}
if ($key !== $typed_key) {
    echo "That key is from before the vault was re-keyed - it gives the vault's key now, which is what {$agent['user_name']} would get.\n";
}

// A copy that still opens already says what the key is
$current = decryptUserSpecificKey((string) $agent['user_specific_encryption_ciphertext'], $password);
if (is_string($current) && $current !== '') {
    if (hash_equals($current, $key)) {
        echo "{$agent['user_name']}'s copy already opens with that password - nothing to do.\n";
        exit(0);
    }
    fwrite(STDERR, "That is not this install's master key - {$agent['user_name']}'s copy opens to a different one. Nothing changed.\n");
    exit(1);
}

// The wrong key opens almost none of them, so most have to
$tried = 0;
$opened = 0;
$sql = mysqli_query($mysqli, "SELECT credential_password FROM credentials WHERE credential_password <> '' ORDER BY credential_id DESC LIMIT 20");
while ($row = mysqli_fetch_assoc($sql)) {
    $tried++;
    $plain = vaultEntryOpen($row['credential_password'], $key);
    if (is_string($plain) && mb_check_encoding($plain, 'UTF-8')) {
        $opened++;
    }
}

if ($tried > 0 && $opened * 2 <= $tried) {
    fwrite(STDERR, "That key opens $opened of the $tried most recent saved credentials - it is not this install's master key. Nothing changed.\n");
    exit(1);
}

if ($tried > 0) {
    echo "The key opens $opened of the $tried most recent saved credentials.\n";
} else {
    echo "There are no saved credentials to try the key on, so it can't be checked. Only go on with the key exported from this install.\n";
}

if (strtolower(masterKeyPrompt("Give {$agent['user_name']} a copy of this key? Type yes")) !== 'yes') {
    echo "Nothing changed.\n";
    exit(0);
}

// Written only once the new copy is seen to open
$copy = setupFirstUserSpecificKey($password, $key);
if (!is_string($copy) || decryptUserSpecificKey($copy, $password) !== $key) {
    fwrite(STDERR, "The new copy did not open again. Nothing changed.\n");
    exit(1);
}

$user_id = intval($agent['user_id']);
mysqli_query($mysqli, "UPDATE users SET user_specific_encryption_ciphertext = '" . escapeSql($copy) . "' WHERE user_id = $user_id");

$name = escapeSql($agent['user_name']);
logAudit("Master Key", "Restore", "$name was given a copy of the master encryption key via the command line", 0, $user_id);
appNotify("Master Key", "$name was given a copy of the master encryption key via the command line", "/admin/backup.php");

echo "\nDone. {$agent['user_name']} signs out and back in to open the vault.\n";
echo "Other agents get their copies when {$agent['user_name']} sets their passwords in Admin > Users.\n";
