<?php

/*
 * ITFlow - Database update to version 4.6.4 (from 4.6.3)
 * Included by admin/database_updates.php - do not access directly
 *
 * A vendor can have any number of people - the account manager, the support engineer who knows
 * the client's setup, billing - in vendor_contacts, each with a title, phone and extension,
 * mobile and email, one of them the vendor's main contact. They replace the one account manager
 * kept on the vendor itself (vendors.vendor_contact_name, _phone_country_code, _phone, _email).
 *
 * Each vendor's account manager becomes its main contact, titled Account manager, and those
 * columns go. contacts.contact_vendor_id goes too - nothing has used it.
 *
 * Re-runnable: the table is only made when it is missing, a vendor's account manager is only
 * copied while its columns are there, and each column only goes when it is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `vendor_contacts` (
    `vendor_contact_id` int(11) NOT NULL AUTO_INCREMENT,
    `vendor_contact_name` varchar(200) NOT NULL,
    `vendor_contact_title` varchar(200) DEFAULT NULL,
    `vendor_contact_phone_country_code` varchar(10) DEFAULT NULL,
    `vendor_contact_phone` varchar(200) DEFAULT NULL,
    `vendor_contact_extension` varchar(200) DEFAULT NULL,
    `vendor_contact_mobile_country_code` varchar(10) DEFAULT NULL,
    `vendor_contact_mobile` varchar(200) DEFAULT NULL,
    `vendor_contact_email` varchar(200) DEFAULT NULL,
    `vendor_contact_primary` tinyint(1) NOT NULL DEFAULT 0,
    `vendor_contact_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    `vendor_contact_updated_at` datetime DEFAULT NULL ON UPDATE current_timestamp(),
    `vendor_contact_vendor_id` int(11) NOT NULL,
    PRIMARY KEY (`vendor_contact_id`),
    KEY `vendor_contact_vendor_id` (`vendor_contact_vendor_id`,`vendor_contact_primary`),
    CONSTRAINT `vendor_contacts_ibfk_1` FOREIGN KEY (`vendor_contact_vendor_id`) REFERENCES `vendors` (`vendor_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$itflow_464_has = function ($table, $column) use ($mysqli) {
    $result = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$column' LIMIT 1");
    return $result && mysqli_num_rows($result) > 0;
};

// Each vendor's account manager - named, or with only a line or an email - as its main contact
if ($itflow_464_has('vendors', 'vendor_contact_name')) {
    mysqli_query($mysqli, "INSERT INTO vendor_contacts (vendor_contact_name, vendor_contact_title, vendor_contact_phone_country_code, vendor_contact_phone,
            vendor_contact_email, vendor_contact_primary, vendor_contact_vendor_id)
        SELECT COALESCE(NULLIF(TRIM(v.vendor_contact_name), ''), NULLIF(TRIM(v.vendor_contact_email), ''), 'Account manager'), 'Account manager',
            v.vendor_contact_phone_country_code, v.vendor_contact_phone, v.vendor_contact_email, 1, v.vendor_id
        FROM vendors v
        WHERE (TRIM(COALESCE(v.vendor_contact_name, '')) != '' OR TRIM(COALESCE(v.vendor_contact_phone, '')) != '' OR TRIM(COALESCE(v.vendor_contact_email, '')) != '')
        AND NOT EXISTS (SELECT 1 FROM vendor_contacts vc WHERE vc.vendor_contact_vendor_id = v.vendor_id)");
}
foreach (['vendor_contact_name', 'vendor_contact_phone_country_code', 'vendor_contact_phone', 'vendor_contact_email'] as $itflow_464_column) {
    if ($itflow_464_has('vendors', $itflow_464_column)) {
        mysqli_query($mysqli, "ALTER TABLE vendors DROP COLUMN `$itflow_464_column`");
    }
}
if ($itflow_464_has('contacts', 'contact_vendor_id')) {
    mysqli_query($mysqli, "ALTER TABLE contacts DROP COLUMN contact_vendor_id");
}

unset($itflow_464_has, $itflow_464_column);
