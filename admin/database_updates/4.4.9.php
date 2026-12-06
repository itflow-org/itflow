<?php

/*
 * ITFlow - Database update to version 4.4.9 (from 4.4.8)
 * Included by admin/database_updates.php - do not access directly
 *
 * The login key is gone: agents sign in at /login.php, as client contacts do, and an address with
 * ?key= in it still opens the sign-in page. settings.config_login_key_secret is dropped.
 *
 * Re-runnable: dropped only while it is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_449_column = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings'
    AND COLUMN_NAME = 'config_login_key_secret' LIMIT 1");
if ($itflow_449_column && mysqli_num_rows($itflow_449_column) > 0) {
    mysqli_query($mysqli, "ALTER TABLE `settings` DROP COLUMN `config_login_key_secret`");
}
