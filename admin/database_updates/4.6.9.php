<?php

/*
 * ITFlow - Database update to version 4.6.9 (from 4.6.8)
 * Included by admin/database_updates.php - do not access directly
 *
 * Every invoice a recurring invoice makes is emailed while outgoing mail is set up, so the
 * two switches that could stop it go: recurring_invoices.recurring_invoice_auto_send (Each
 * invoice - Emailed, or Kept as a draft) and recurring_invoice_email_notify (Don't email the
 * invoices, in its menu).
 *
 * Re-runnable: each column is only dropped when it is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach (['recurring_invoice_auto_send', 'recurring_invoice_email_notify'] as $itflow_469_column) {
    $itflow_469_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recurring_invoices' AND COLUMN_NAME = '$itflow_469_column' LIMIT 1");
    if ($itflow_469_has && mysqli_num_rows($itflow_469_has) === 1) {
        mysqli_query($mysqli, "ALTER TABLE `recurring_invoices` DROP COLUMN `$itflow_469_column`");
    }
}

unset($itflow_469_column, $itflow_469_has);
