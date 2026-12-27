<?php

/*
 * ITFlow - Database update to version 4.9.7 (from 4.9.6)
 * Included by admin/database_updates.php - do not access directly
 *
 * browser_addons.addon_version - which version of the browser add-on each connected browser has, as
 * it last said (functions/browser_addon.php), for Admin > Users > Browser Add-on.
 *
 * Re-runnable: the column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_497_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'browser_addons' AND COLUMN_NAME = 'addon_version' LIMIT 1");
if ($itflow_497_has && mysqli_num_rows($itflow_497_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `browser_addons` ADD `addon_version` varchar(30) NOT NULL DEFAULT '' AFTER `addon_name`");
}

unset($itflow_497_has);
