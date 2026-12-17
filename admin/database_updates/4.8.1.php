<?php

/*
 * ITFlow - Database update to version 4.8.1 (from 4.8.0)
 * Included by admin/database_updates.php - do not access directly
 *
 *   ticket_ccs.ticket_cc_vendor - 1 for someone at a vendor copied in on a ticket (a vendor CC), 0 for the client's
 *     people as before. A vendor CC gets none of the client's emails about the ticket - only an agent's reply with them
 *     in its To line, in an email of its own without the link to the ticket or its conversation - and what they write
 *     back is kept as an internal note, never passed on to the client (functions/ticket_vendor.php).
 *   ticket_replies.ticket_reply_vendor - 1 for a reply to or from the vendor: an agent's email reply that went to vendor
 *     CCs alone, or a vendor CC's email - each an internal note, said on the ticket as the vendor's.
 *
 * Re-runnable: each column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach ([['ticket_ccs', 'ticket_cc_vendor', 'ticket_cc_email'], ['ticket_replies', 'ticket_reply_vendor', 'ticket_reply_from_email']] as [$itflow_481_table, $itflow_481_column, $itflow_481_after]) {
    $itflow_481_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$itflow_481_table' AND COLUMN_NAME = '$itflow_481_column' LIMIT 1");
    if ($itflow_481_has && mysqli_num_rows($itflow_481_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `$itflow_481_table` ADD `$itflow_481_column` tinyint(1) NOT NULL DEFAULT 0 AFTER `$itflow_481_after`");
    }
}

unset($itflow_481_table, $itflow_481_column, $itflow_481_after, $itflow_481_has);
