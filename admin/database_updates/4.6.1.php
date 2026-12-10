<?php

/*
 * ITFlow - Database update to version 4.6.1 (from 4.6.0)
 * Included by admin/database_updates.php - do not access directly
 *
 * An asset can be assigned to any number of contacts - the front-desk PC everyone on reception uses,
 * a loaner pool, a shared printer. They are links now, in contact_assets (functions/links.php), in
 * place of assets.asset_contact_id, so assigning a device to a second person no longer takes it off
 * the first.
 *
 * Each asset's contact goes into contact_assets - only the client's own, as everywhere else - and
 * the column goes. Links already in that table stay, unless they cross to another client's contacts.
 *
 * Re-runnable: the copy only adds what is missing, and the column only goes when it is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_461_column = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assets' AND COLUMN_NAME = 'asset_contact_id' LIMIT 1");
if ($itflow_461_column && mysqli_num_rows($itflow_461_column) > 0) {
    mysqli_query($mysqli, "INSERT IGNORE INTO contact_assets (contact_id, asset_id)
        SELECT asset_contact_id, asset_id FROM assets
        JOIN contacts ON contact_id = asset_contact_id AND contact_client_id = asset_client_id
        WHERE asset_contact_id > 0");
    mysqli_query($mysqli, "ALTER TABLE assets DROP COLUMN asset_contact_id");
}

// A link to another client's contact - nothing ever offered one, and nothing shows it
mysqli_query($mysqli, "DELETE l FROM contact_assets l JOIN assets a ON a.asset_id = l.asset_id
    JOIN contacts c ON c.contact_id = l.contact_id WHERE c.contact_client_id != a.asset_client_id");

unset($itflow_461_column);
