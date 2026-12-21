<?php

/*
 * ITFlow - Database update to version 4.9.2 (from 4.9.1)
 * Included by admin/database_updates.php - do not access directly
 *
 *   Indexes for the lookups that still read every ticket or every reply, which grow slow at tens of thousands of tickets:
 *     tickets.ticket_asset_id, ticket_contact_id - an asset's and a contact's tickets (ticketAssetSql(),
 *       ticketContactSql()), on their pages and quick looks, and a service's (serviceCounts(), serviceTicketsSql())
 *     tickets.ticket_location_id - a location's tickets, on its page and quick look
 *     tickets.ticket_quote_id - the ticket a quote was made from, looked up on every quote
 *     tickets.ticket_category - the categories in use, for the Tickets page's Category filter, and the reports by category
 *     tickets.ticket_prefix (ticket_prefix, ticket_number) - the highest number used with a prefix (settingsNumberInUse())
 *     ticket_replies.ticket_reply_created_at - replies in a date range: the dashboard's week, timesheets and the time reports
 *
 * Re-runnable: each index is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_492_keys = [
    ['tickets', 'ticket_asset_id', '`ticket_asset_id`'],
    ['tickets', 'ticket_contact_id', '`ticket_contact_id`'],
    ['tickets', 'ticket_location_id', '`ticket_location_id`'],
    ['tickets', 'ticket_quote_id', '`ticket_quote_id`'],
    ['tickets', 'ticket_category', '`ticket_category`'],
    ['tickets', 'ticket_prefix', '`ticket_prefix`, `ticket_number`'],
    ['ticket_replies', 'ticket_reply_created_at', '`ticket_reply_created_at`'],
];
foreach ($itflow_492_keys as [$itflow_492_table, $itflow_492_key, $itflow_492_columns]) {
    $itflow_492_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$itflow_492_table'
        AND INDEX_NAME = '$itflow_492_key' LIMIT 1");
    if ($itflow_492_has && mysqli_num_rows($itflow_492_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `$itflow_492_table` ADD KEY `$itflow_492_key` ($itflow_492_columns)");
    }
}

unset($itflow_492_keys, $itflow_492_table, $itflow_492_key, $itflow_492_columns, $itflow_492_has);
