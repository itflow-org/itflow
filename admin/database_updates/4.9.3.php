<?php

/*
 * ITFlow - Database update to version 4.9.3 (from 4.9.2)
 * Included by admin/database_updates.php - do not access directly
 *
 *   ticket_replies.ticket_reply_created_at (4.9.2) widened to carry what the time reports add up - the ticket, who
 *   logged it, the time and whether the reply is archived - so time logged in a date range is read from the index
 *   alone, not from every reply with its text: Client Profitability (agent/reports/client_profitability.php,
 *   laborProfitAdd()) went from about a second to a tenth at tens of thousands of replies.
 *
 * Re-runnable: the index is only made again where it isn't already this one.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_493_columns = mysqli_fetch_row(mysqli_query($mysqli, "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_replies' AND INDEX_NAME = 'ticket_reply_created_at'"))[0] ?? null;
if ($itflow_493_columns !== 'ticket_reply_created_at,ticket_reply_ticket_id,ticket_reply_by,ticket_reply_time_worked,ticket_reply_archived_at') {
    mysqli_query($mysqli, "ALTER TABLE `ticket_replies` " . ($itflow_493_columns ? "DROP KEY `ticket_reply_created_at`, " : '')
        . "ADD KEY `ticket_reply_created_at` (`ticket_reply_created_at`, `ticket_reply_ticket_id`, `ticket_reply_by`, `ticket_reply_time_worked`, `ticket_reply_archived_at`)");
}

unset($itflow_493_columns);
