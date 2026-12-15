<?php

/*
 * ITFlow - Database update to version 4.7.9 (from 4.7.8)
 * Included by admin/database_updates.php - do not access directly
 *
 *   companies.company_logo_dark, company_logo_square, company_logo_square_dark - the company's logos beside the
 *     wide one it had (company_logo): the wide one's version for a dark background, and a square one with its own
 *     (Admin > Settings > Company details). Each a file in uploads/settings, NULL for none (companyLogos(),
 *     functions/picture.php).
 *
 * Re-runnable: each column is made only where it isn't there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach (['company_logo_dark' => 'company_logo', 'company_logo_square' => 'company_logo_dark', 'company_logo_square_dark' => 'company_logo_square'] as $itflow_479_column => $itflow_479_after) {
    $itflow_479_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = '$itflow_479_column' LIMIT 1");
    if ($itflow_479_has && mysqli_num_rows($itflow_479_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `companies` ADD `$itflow_479_column` varchar(250) DEFAULT NULL AFTER `$itflow_479_after`");
    }
}

unset($itflow_479_column, $itflow_479_after, $itflow_479_has);
