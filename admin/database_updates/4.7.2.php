<?php

/*
 * ITFlow - Database update to version 4.7.2 (from 4.7.1)
 * Included by admin/database_updates.php - do not access directly
 *
 * A credential's password can be kept in the client's own vault instead -
 * credentials gains credential_external_url, the link to the item there.
 * When it is set, ITFlow keeps no password or 2FA secret for it.
 *
 * Re-runnable: the column is added only when it's missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_472_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credentials' AND COLUMN_NAME = 'credential_external_url' LIMIT 1");
if ($itflow_472_has && mysqli_num_rows($itflow_472_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `credentials` ADD `credential_external_url` varchar(500) DEFAULT NULL AFTER `credential_otp_secret`");
}

unset($itflow_472_has);
