<?php

/*
 * ITFlow - Database update to version 4.7.4 (from 4.7.3)
 * Included by admin/database_updates.php - do not access directly
 *
 * A reply can be pinned to the top of its ticket - a handover note, how the
 * client wants to be reached - and stays there for everyone until it is
 * unpinned: ticket_replies gains ticket_reply_pinned_at, when it was pinned.
 *
 * Re-runnable: the column is added only when it's missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_474_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_replies' AND COLUMN_NAME = 'ticket_reply_pinned_at' LIMIT 1");
if ($itflow_474_has && mysqli_num_rows($itflow_474_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `ticket_replies` ADD `ticket_reply_pinned_at` datetime DEFAULT NULL AFTER `ticket_reply_archived_at`");
}

unset($itflow_474_has);
