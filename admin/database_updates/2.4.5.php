<?php

/*
 * ITFlow - Database update to version 2.4.5 (from 2.4.4)
 * Included by admin/database_updates.php - do not access directly
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

    // Gateway fee expense now uses the actual fee from Stripe's balance transaction
    //
    // Each column is dropped only where it is still there. The update script from before 26.08,
    // given --update and --update_db together, applied this and then died before recording it
    // (admin/database_updates.php has the story), so installs sit at 2.4.4 with both columns
    // already gone - and stopped here on every run with "Can't DROP COLUMN". This lets them go on.
    $v245_drops = [];
    $v245_columns = mysqli_query($mysqli, "SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'payment_providers'
        AND COLUMN_NAME IN ('payment_provider_expense_percentage_fee', 'payment_provider_expense_flat_fee')
        ORDER BY ORDINAL_POSITION");
    while ($v245_column = mysqli_fetch_assoc($v245_columns)) {
        $v245_drops[] = "DROP `" . $v245_column['COLUMN_NAME'] . "`";
    }

    if ($v245_drops) {
        mysqli_query($mysqli, "ALTER TABLE `payment_providers` " . implode(", ", $v245_drops));
    }
