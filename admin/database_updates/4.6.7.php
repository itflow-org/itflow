<?php

/*
 * ITFlow - Database update to version 4.6.7 (from 4.6.6)
 * Included by admin/database_updates.php - do not access directly
 *
 * Calendar sync with CalDAV (functions/calendar_sync_caldav.php) - Nextcloud, Stalwart, Fastmail,
 * iCloud and the rest: settings.config_calendar_sync_caldav turns it on, and
 * config_calendar_sync_caldav_url is the server agents connect to - empty for each their own. A
 * connection keeps where the account's calendars are, its calendar home, in
 * calendar_connections.calendar_connection_home.
 *
 * Re-runnable: each column is only added when it is missing.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

foreach ([
    ['settings', 'config_calendar_sync_caldav', "tinyint(1) NOT NULL DEFAULT 0 AFTER `config_calendar_sync_microsoft_client_secret`"],
    ['settings', 'config_calendar_sync_caldav_url', "varchar(500) NOT NULL DEFAULT '' AFTER `config_calendar_sync_caldav`"],
    ['calendar_connections', 'calendar_connection_home', "varchar(1000) NOT NULL DEFAULT '' AFTER `calendar_connection_calendar`"],
] as [$itflow_467_table, $itflow_467_column, $itflow_467_definition]) {
    $itflow_467_has = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$itflow_467_table' AND COLUMN_NAME = '$itflow_467_column' LIMIT 1");
    if ($itflow_467_has && mysqli_num_rows($itflow_467_has) === 0) {
        mysqli_query($mysqli, "ALTER TABLE `$itflow_467_table` ADD `$itflow_467_column` $itflow_467_definition");
    }
}

unset($itflow_467_table, $itflow_467_column, $itflow_467_definition, $itflow_467_has);
