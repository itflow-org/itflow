<?php

/*
 * ITFlow - Database update to version 4.5.3 (from 4.5.2)
 * Included by admin/database_updates.php - do not access directly
 *
 * Account > Preferences loses Calendars start on: weeks start on the day the company's language
 * starts them (calendarFirstDay(), functions/calendar.php). Rows on a list stays - it's set from the
 * bottom of any list. user_settings.user_config_calendar_first_day is dropped, with the two dashboard
 * columns nothing has read for a long time.
 *
 * Re-runnable: each is dropped only while it is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach (['user_config_calendar_first_day', 'user_config_dashboard_financial_enable', 'user_config_dashboard_technical_enable'] as $itflow_453_column) {
    $itflow_453_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_settings'
        AND COLUMN_NAME = '$itflow_453_column' LIMIT 1");
    if ($itflow_453_has && mysqli_num_rows($itflow_453_has) > 0) {
        mysqli_query($mysqli, "ALTER TABLE `user_settings` DROP COLUMN `$itflow_453_column`");
    }
}
