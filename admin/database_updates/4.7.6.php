<?php

/*
 * ITFlow - Database update to version 4.7.6 (from 4.7.5)
 * Included by admin/database_updates.php - do not access directly
 *
 * An agent can read a ticket's conversation oldest first, kept for them on every
 * ticket: user_settings gains user_config_ticket_oldest_first. And a ticket shows
 * a line above what came in since you last had it open, from ticket_views - which
 * gains an index on the ticket, the agent and when, as the page now asks it each
 * time it opens (and who else is on a ticket was asked of it every 30 seconds).
 *
 * Re-runnable: the column and the index are added only when they're missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_476_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_settings' AND COLUMN_NAME = 'user_config_ticket_oldest_first' LIMIT 1");
if ($itflow_476_has && mysqli_num_rows($itflow_476_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `user_settings` ADD `user_config_ticket_oldest_first` tinyint(1) NOT NULL DEFAULT 0 AFTER `user_config_board_by_hand`");
}

$itflow_476_key = mysqli_query($mysqli, "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_views'
    AND INDEX_NAME = 'view_ticket_user' LIMIT 1");
if ($itflow_476_key && mysqli_num_rows($itflow_476_key) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `ticket_views` ADD KEY `view_ticket_user` (`view_ticket_id`, `view_user_id`, `view_timestamp`)");
}

unset($itflow_476_has, $itflow_476_key);
