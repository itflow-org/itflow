<?php

/*
 * ITFlow - Database update to version 4.8.2 (from 4.8.1)
 * Included by admin/database_updates.php - do not access directly
 *
 *   ticket_replies.ticket_reply_stranger - 1 for an email from someone who isn't on the ticket - not its contact,
 *     another of the client's contacts, a CC or an agent - kept as an internal note, its files left out. An agent can
 *     say who it was from on the note: one of the client's CCs, or a CC at the vendor (functions/ticket_stranger.php).
 *   ticket_replies.ticket_reply_held - that email, kept for 30 days beside Unprocessed Email's copies
 *     (uploads/mail_unprocessed/), so its files can be added then. NULL once it is gone.
 *
 * Re-runnable: each column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach (['ticket_reply_stranger' => ['tinyint(1) NOT NULL DEFAULT 0', 'ticket_reply_vendor'], 'ticket_reply_held' => ['varchar(255) DEFAULT NULL', 'ticket_reply_stranger']] as $itflow_482_column => [$itflow_482_type, $itflow_482_after]) {
    $itflow_482_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_replies' AND COLUMN_NAME = '$itflow_482_column' LIMIT 1");
    if ($itflow_482_has && mysqli_num_rows($itflow_482_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `ticket_replies` ADD `$itflow_482_column` $itflow_482_type AFTER `$itflow_482_after`");
    }
}

unset($itflow_482_column, $itflow_482_type, $itflow_482_after, $itflow_482_has);
