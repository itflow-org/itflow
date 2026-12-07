<?php

/*
 * ITFlow - Database update to version 4.5.6 (from 4.5.5)
 * Included by admin/database_updates.php - do not access directly
 *
 * Internal tickets (functions/ticket_internal.php): tickets.ticket_internal marks a ticket with
 * no client as our own work - one an agent made Internal, an internal recurring ticket's, an
 * internal project's. A ticket with no client that isn't internal came from someone who isn't a
 * client yet - an email or a text from an unknown sender, a call - and waits for a client to be picked (Move to Another Client).
 *
 * Those there already are sorted by where they came from: from email, a text, a call or the
 * client portal they stay "No client"; any other way - an agent, a recurring ticket, a project,
 * the API - they are internal, and not billable.
 *
 * Re-runnable: the column is added only when it is missing, and the sort only marks tickets
 * with no client.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_456_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tickets'
    AND COLUMN_NAME = 'ticket_internal' LIMIT 1");
if ($itflow_456_has && mysqli_num_rows($itflow_456_has) === 0) {
    mysqli_query($mysqli, "ALTER TABLE `tickets` ADD `ticket_internal` tinyint(1) NOT NULL DEFAULT 0 AFTER `ticket_client_id`");
    // Those there already: internal unless they came from outside - and not billable, as internal tickets never are, unless already invoiced
    mysqli_query($mysqli, "UPDATE tickets SET ticket_internal = 1, ticket_billable = IF(ticket_invoice_id > 0, ticket_billable, 0)
        WHERE ticket_client_id = 0 AND COALESCE(ticket_source, '') NOT IN ('Email', 'Text', 'Phone', 'Portal')");
}
