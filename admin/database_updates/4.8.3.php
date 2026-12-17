<?php

/*
 * ITFlow - Database update to version 4.8.3 (from 4.8.2)
 * Included by admin/database_updates.php - do not access directly
 *
 *   tickets.ticket_vendor_waiting_at - since when the ticket has waited on its vendor: the first email to someone at the
 *     vendor since they last wrote. NULL once they write back, or nobody is waiting on them (functions/ticket_vendor.php).
 *   tickets.ticket_vendor_chased_at - when the agent it is assigned to was told the vendor hadn't answered in time, so they
 *     are told once a wait. Another email to the vendor starts a new wait.
 *   An index on ticket_vendor_waiting_at - the every-minute check looks only at the tickets that wait, a handful of them.
 *
 * Re-runnable: each column and the index are made only where they aren't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach (['ticket_vendor_waiting_at' => 'ticket_vendor_ticket_number', 'ticket_vendor_chased_at' => 'ticket_vendor_waiting_at'] as $itflow_483_column => $itflow_483_after) {
    $itflow_483_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tickets' AND COLUMN_NAME = '$itflow_483_column' LIMIT 1");
    if ($itflow_483_has && mysqli_num_rows($itflow_483_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `tickets` ADD `$itflow_483_column` datetime DEFAULT NULL AFTER `$itflow_483_after`");
    }
}

$itflow_483_key = mysqli_query($mysqli, "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tickets'
    AND INDEX_NAME = 'ticket_vendor_waiting_at' LIMIT 1");
if ($itflow_483_key && mysqli_num_rows($itflow_483_key) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `tickets` ADD KEY `ticket_vendor_waiting_at` (`ticket_vendor_waiting_at`)");
}

unset($itflow_483_column, $itflow_483_after, $itflow_483_has, $itflow_483_key);
