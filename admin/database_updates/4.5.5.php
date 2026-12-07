<?php

/*
 * ITFlow - Database update to version 4.5.5 (from 4.5.4)
 * Included by admin/database_updates.php - do not access directly
 *
 * A ticket's attachment saved to the client's Files (functions/ticket_attachment_files.php):
 * files.file_ticket_id is the ticket it came from and files.file_ticket_attachment_id the
 * attachment, so the ticket shows it's in Files and the file says where it came from. 0 for
 * a file that didn't come from a ticket.
 *
 * The ticket page finds its attachments' copies by the attachment, which goes with it when a
 * ticket is merged or split - hence the key on file_ticket_attachment_id.
 *
 * Re-runnable: each column and the key are added only when they are missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach ([
    ['file_ticket_id', "ADD `file_ticket_id` int(11) NOT NULL DEFAULT 0 AFTER `file_client_id`"],
    ['file_ticket_attachment_id', "ADD `file_ticket_attachment_id` int(11) NOT NULL DEFAULT 0 AFTER `file_ticket_id`"],
] as [$itflow_455_column, $itflow_455_add]) {
    $itflow_455_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'files'
        AND COLUMN_NAME = '$itflow_455_column' LIMIT 1");
    if ($itflow_455_has && mysqli_num_rows($itflow_455_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `files` $itflow_455_add");
    }
}

$itflow_455_key = mysqli_query($mysqli, "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'files'
    AND INDEX_NAME = 'file_ticket_attachment_id' LIMIT 1");
if ($itflow_455_key && mysqli_num_rows($itflow_455_key) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `files` ADD KEY `file_ticket_attachment_id` (`file_ticket_attachment_id`)");
}
