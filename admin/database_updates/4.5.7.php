<?php

/*
 * ITFlow - Database update to version 4.5.7 (from 4.5.6)
 * Included by admin/database_updates.php - do not access directly
 *
 * Re-keying the credential vault (functions/security.php): a new 256-bit master key, with every
 * credential encrypted again under it with AES-256-GCM - started by an admin in Admin > Backup.
 *
 * settings.config_vault_key_version says which key the vault has: 1 the 16 character one setup
 * made before 26.12.9 - every install updating, set here - and 2 a 256-bit one, which a new install
 * starts with (the column's default). config_vault_new_key and config_vault_old_key keep the new
 * key sealed under the old and the old under the new while copies of the old key are moving on.
 * config_vault_key_check says which 256-bit key is the vault's, so a session holding another is
 * locked - set by the re-key.
 *
 * A credential's username and password, and a past password, take up to 507 characters under the
 * new key - so their columns go from varchar(500) to varchar(600).
 *
 * Re-runnable: each column is added only when it is missing, and the version is set to 1 only as
 * it is added; widening a column again changes nothing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach ([
    ['config_vault_key_version', "ADD `config_vault_key_version` tinyint(1) NOT NULL DEFAULT 2"],
    ['config_vault_new_key', "ADD `config_vault_new_key` varchar(255) NOT NULL DEFAULT ''"],
    ['config_vault_old_key', "ADD `config_vault_old_key` varchar(255) NOT NULL DEFAULT ''"],
    ['config_vault_key_check', "ADD `config_vault_key_check` varchar(64) NOT NULL DEFAULT ''"],
] as [$itflow_457_column, $itflow_457_add]) {
    $itflow_457_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings'
        AND COLUMN_NAME = '$itflow_457_column' LIMIT 1");
    if ($itflow_457_has && mysqli_num_rows($itflow_457_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `settings` $itflow_457_add");
        // This install's key is the one setup made - a new install's would be 256-bit, but it never runs an update
        if ($itflow_457_column === 'config_vault_key_version') {
            mysqli_query($mysqli, "UPDATE `settings` SET `config_vault_key_version` = 1");
        }
    }
}

mysqli_query($mysqli, "ALTER TABLE `credentials` MODIFY `credential_username` varchar(600) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
    MODIFY `credential_password` varchar(600) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL");
mysqli_query($mysqli, "ALTER TABLE `password_history` MODIFY `password_history_password` varchar(600) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL");
