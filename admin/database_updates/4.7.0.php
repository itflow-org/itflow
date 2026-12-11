<?php

/*
 * ITFlow - Database update to version 4.7.0 (from 4.6.9)
 * Included by admin/database_updates.php - do not access directly
 *
 * Managed instances send their errors in full at each check-in, and can be asked to clear
 * their app log:
 *   - managed_instance_errors: each error an instance sent - its id there, category, what it
 *     says and when - and the ticket it went on here
 *   - managed_instance_commands.managed_command_options: what a request is asked with, as
 *     JSON - which entries Clear Errors clears
 *
 * Re-runnable: the table is made when it isn't there, the column added when it's missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `managed_instance_errors` (
    `managed_error_id` int(11) NOT NULL AUTO_INCREMENT,
    `managed_error_instance_id` int(11) NOT NULL,
    `managed_error_remote_id` int(11) NOT NULL,
    `managed_error_category` varchar(200) NOT NULL DEFAULT '',
    `managed_error_details` varchar(1000) NOT NULL DEFAULT '',
    `managed_error_logged_at` datetime NOT NULL,
    `managed_error_ticket_id` int(11) NOT NULL DEFAULT 0,
    `managed_error_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`managed_error_id`),
    UNIQUE KEY `managed_error_remote` (`managed_error_instance_id`, `managed_error_remote_id`),
    KEY `managed_error_logged` (`managed_error_instance_id`, `managed_error_logged_at`),
    KEY `managed_error_ticket_id` (`managed_error_ticket_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$itflow_470_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'managed_instance_commands' AND COLUMN_NAME = 'managed_command_options' LIMIT 1");
if ($itflow_470_has && mysqli_num_rows($itflow_470_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `managed_instance_commands` ADD `managed_command_options` varchar(1000) DEFAULT NULL AFTER `managed_command`");
}

unset($itflow_470_has);
