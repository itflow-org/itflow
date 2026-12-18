<?php

/*
 * ITFlow - Database update to version 4.8.7 (from 4.8.6)
 * Included by admin/database_updates.php - do not access directly
 *
 *   settings.config_asset_label_logo, config_asset_label_name, config_asset_label_phone, config_asset_label_email -
 *     what goes on every asset label beside the asset (Admin > Settings > Company details > Branding,
 *     functions/asset_label.php): the company's logo, its name, its phone and its support email. On but the logo.
 *
 * Re-runnable: each column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach (['config_asset_label_logo' => 0, 'config_asset_label_name' => 1, 'config_asset_label_phone' => 1, 'config_asset_label_email' => 1] as $itflow_487_column => $itflow_487_default) {
    $itflow_487_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings' AND COLUMN_NAME = '$itflow_487_column' LIMIT 1");
    if ($itflow_487_has && mysqli_num_rows($itflow_487_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `settings` ADD `$itflow_487_column` tinyint(1) NOT NULL DEFAULT $itflow_487_default");
    }
}

unset($itflow_487_column, $itflow_487_default, $itflow_487_has);
