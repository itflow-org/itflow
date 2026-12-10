<?php

/*
 * ITFlow - Database update to version 4.6.8 (from 4.6.7)
 * Included by admin/database_updates.php - do not access directly
 *
 * The public help center can be listed by search engines: settings.config_kb_public_search,
 * off. On, guest/kb.php stops asking search engines to leave its pages out (robots.txt lets
 * them reach /guest/kb and nothing else either way).
 *
 * Re-runnable: the column is only added when it is missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_468_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings' AND COLUMN_NAME = 'config_kb_public_search' LIMIT 1");
if ($itflow_468_has && mysqli_num_rows($itflow_468_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `settings` ADD `config_kb_public_search` tinyint(1) NOT NULL DEFAULT 0 AFTER `config_kb_public_enable`");
}

unset($itflow_468_has);
