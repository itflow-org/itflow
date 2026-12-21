<?php

/*
 * ITFlow - Database update to version 4.9.5 (from 4.9.4)
 * Included by admin/database_updates.php - do not access directly
 *
 *   user_passkeys.passkey_second_step - 1 for a hardware security key an agent taps after their password, in place of the
 *     code from their authenticator app (functions/passkey.php). It doesn't sign them in by itself, as a passkey (0) does.
 *
 * Re-runnable: the column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_495_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_passkeys' AND COLUMN_NAME = 'passkey_second_step' LIMIT 1");
if ($itflow_495_has && mysqli_num_rows($itflow_495_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `user_passkeys` ADD `passkey_second_step` tinyint(1) NOT NULL DEFAULT 0 AFTER `passkey_vault`");
}

unset($itflow_495_has);
