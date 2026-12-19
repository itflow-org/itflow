<?php

/*
 * ITFlow - Database update to version 4.9.1 (from 4.9.0)
 * Included by admin/database_updates.php - do not access directly
 *
 *   Your own company's client record has no vendors of its own (functions/vendor.php): those still on it are moved
 *   to your own vendors, with no client, as picking the record in Company details now does (vendorsMoveToOurs()).
 *
 * Re-runnable: nothing is left on it to move.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_491_own = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT config_internal_client_id FROM settings WHERE company_id = 1"))[0] ?? 0);
if ($itflow_491_own > 0) {
    mysqli_query($mysqli, "UPDATE vendors SET vendor_client_id = 0 WHERE vendor_client_id = $itflow_491_own");
}

unset($itflow_491_own);
