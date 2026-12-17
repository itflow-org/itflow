<?php

/*
 * ITFlow - Database update to version 4.8.4 (from 4.8.3)
 * Included by admin/database_updates.php - do not access directly
 *
 *   quotes.quote_signed_* - the client's signature on a quote accepted online, from its link or the client portal
 *     (functions/quote_signature.php): the name, job title, the signature drawn (a PNG data URI) or NULL when typed,
 *     when, from where (link | portal), the contact signed in, the address and browser, and the SHA-256 fingerprint
 *     of the quote as it was signed. NULL, and 0 and '', for a quote accepted any other way.
 *
 * Re-runnable: each column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_484_after = 'quote_url_key';
foreach ([
    'quote_signed_name' => "varchar(200) DEFAULT NULL",
    'quote_signed_title' => "varchar(200) DEFAULT NULL",
    'quote_signed_image' => "mediumtext DEFAULT NULL",
    'quote_signed_at' => "datetime DEFAULT NULL",
    'quote_signed_via' => "varchar(20) DEFAULT NULL",
    'quote_signed_contact_id' => "int(11) NOT NULL DEFAULT 0",
    'quote_signed_ip' => "varchar(45) DEFAULT NULL",
    'quote_signed_user_agent' => "varchar(255) DEFAULT NULL",
    'quote_signed_hash' => "char(64) NOT NULL DEFAULT ''",
] as $itflow_484_column => $itflow_484_type) {
    $itflow_484_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotes' AND COLUMN_NAME = '$itflow_484_column' LIMIT 1");
    if ($itflow_484_has && mysqli_num_rows($itflow_484_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `quotes` ADD `$itflow_484_column` $itflow_484_type AFTER `$itflow_484_after`");
    }
    $itflow_484_after = $itflow_484_column;
}

unset($itflow_484_after, $itflow_484_column, $itflow_484_type, $itflow_484_has);
