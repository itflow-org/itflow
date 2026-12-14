<?php

/*
 * ITFlow - Database update to version 4.7.7 (from 4.7.6)
 * Included by admin/database_updates.php - do not access directly
 *
 *   ticket_reply_drafts.draft_status - the status an agent's unsent reply was to set as it went (a canned response
 *     picked it, and Send says it). The ticket page puts it back with the draft while it is still on offer
 *     (functions/ticket_reply_draft.php). NULL when none was picked - Send leaves the status as it is.
 *
 * Re-runnable: the column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_477_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_reply_drafts' AND COLUMN_NAME = 'draft_status' LIMIT 1");
if ($itflow_477_has && mysqli_num_rows($itflow_477_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `ticket_reply_drafts` ADD `draft_status` int(11) DEFAULT NULL AFTER `draft_type`");
}

unset($itflow_477_has);
