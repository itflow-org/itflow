<?php

/*
 * ITFlow - Database update to version 4.6.0 (from 4.5.9)
 * Included by admin/database_updates.php - do not access directly
 *
 * A credential can be for any number of assets and contacts - one password on several switches, a
 * shared login several people use. They are links now, in asset_credentials and contact_credentials
 * (functions/links.php), in place of credentials.credential_asset_id and credential_contact_id, so
 * linking one from a second device no longer takes it off the first.
 *
 * Each credential's asset and contact go into the link tables - only the client's own, as everywhere
 * else - and the two columns go. Links already in those tables stay, unless they cross to another
 * client's records.
 *
 * Re-runnable: the copies only add what is missing, and the columns only go when they are there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_460_has = function ($column) use ($mysqli) {
    $result = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credentials' AND COLUMN_NAME = '$column' LIMIT 1");
    return $result && mysqli_num_rows($result) > 0;
};

if ($itflow_460_has('credential_asset_id')) {
    mysqli_query($mysqli, "INSERT IGNORE INTO asset_credentials (credential_id, asset_id)
        SELECT credential_id, credential_asset_id FROM credentials
        JOIN assets ON asset_id = credential_asset_id AND asset_client_id = credential_client_id
        WHERE credential_asset_id > 0");
    mysqli_query($mysqli, "ALTER TABLE credentials DROP COLUMN credential_asset_id");
}
if ($itflow_460_has('credential_contact_id')) {
    mysqli_query($mysqli, "INSERT IGNORE INTO contact_credentials (contact_id, credential_id)
        SELECT credential_contact_id, credential_id FROM credentials
        JOIN contacts ON contact_id = credential_contact_id AND contact_client_id = credential_client_id
        WHERE credential_contact_id > 0");
    mysqli_query($mysqli, "ALTER TABLE credentials DROP COLUMN credential_contact_id");
}

// A link to another client's asset or contact - nothing ever offered one, and nothing shows it
mysqli_query($mysqli, "DELETE l FROM asset_credentials l JOIN credentials c ON c.credential_id = l.credential_id
    JOIN assets a ON a.asset_id = l.asset_id WHERE a.asset_client_id != c.credential_client_id");
mysqli_query($mysqli, "DELETE l FROM contact_credentials l JOIN credentials c ON c.credential_id = l.credential_id
    JOIN contacts t ON t.contact_id = l.contact_id WHERE t.contact_client_id != c.credential_client_id");

unset($itflow_460_has);
