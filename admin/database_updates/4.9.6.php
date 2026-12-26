<?php

/*
 * ITFlow - Database update to version 4.9.6 (from 4.9.5)
 * Included by admin/database_updates.php - do not access directly
 *
 * The browser add-on (functions/browser_addon.php):
 *   browser_addons - each browser an agent connected: its name, a digest of its token (or, until it is
 *     connected, of the code that does: addon_pending), the vault key sealed under its PIN, the
 *     password stamp it was connected with, wrong PINs in a row, and while it is unlocked a digest
 *     of the session's secret with the vault key sealed under that, and when it locks by itself
 *
 * Re-runnable: the table is made only when it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

    mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `browser_addons` (
        `addon_id` int(11) NOT NULL AUTO_INCREMENT,
        `addon_user_id` int(11) NOT NULL,
        `addon_name` varchar(200) NOT NULL,
        `addon_pending` tinyint(1) NOT NULL DEFAULT 1,
        `addon_token` char(64) NOT NULL,
        `addon_vault` varchar(255) NOT NULL DEFAULT '',
        `addon_stamp` char(64) NOT NULL DEFAULT '',
        `addon_tries` int(11) NOT NULL DEFAULT 0,
        `addon_session` char(64) NOT NULL DEFAULT '',
        `addon_session_vault` varchar(255) NOT NULL DEFAULT '',
        `addon_session_expires_at` datetime DEFAULT NULL,
        `addon_created_at` datetime NOT NULL DEFAULT current_timestamp(),
        `addon_used_at` datetime DEFAULT NULL,
        `addon_used_ip` varchar(45) NOT NULL DEFAULT '',
        PRIMARY KEY (`addon_id`),
        UNIQUE KEY `addon_token` (`addon_token`),
        KEY `addon_user_id` (`addon_user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
