<?php

/*
 * ITFlow - Database update to version 4.8.8 (from 4.8.7)
 * Included by admin/database_updates.php - do not access directly
 *
 *   Tickets on your own company's client record (settings.config_internal_client_id) are our own work, as internal
 *   ones are - never billable (functions/ticket_internal.php). Those already on it that aren't invoiced, and its
 *   recurring tickets, stop being billable, as picking that record in Company details now makes them.
 *
 * Re-runnable: what isn't billable stays so.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_488_result = mysqli_query($mysqli, "SELECT config_internal_client_id FROM settings WHERE company_id = 1");
$itflow_488_own = $itflow_488_result && ($itflow_488_row = mysqli_fetch_row($itflow_488_result)) ? intval($itflow_488_row[0]) : 0;
if ($itflow_488_own > 0) {
    mysqli_query($mysqli, "UPDATE tickets SET ticket_billable = 0 WHERE ticket_client_id = $itflow_488_own AND ticket_billable = 1 AND ticket_invoice_id = 0");
    mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_billable = 0 WHERE recurring_ticket_client_id = $itflow_488_own AND recurring_ticket_billable = 1");
}

unset($itflow_488_result, $itflow_488_row, $itflow_488_own);
