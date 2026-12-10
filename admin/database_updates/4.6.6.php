<?php

/*
 * ITFlow - Database update to version 4.6.6 (from 4.6.5)
 * Included by admin/database_updates.php - do not access directly
 *
 * Calendar sync (functions/calendar_sync.php): each agent's own calendar - Microsoft 365 for a
 * start - kept in step with their bookings and calendar entries, and their appointments read in
 * as busy times. calendar_connections is an agent's calendar, calendar_sync_items what ITFlow
 * keeps in it, calendar_busy their appointments; the Microsoft 365 app is in settings
 * (config_calendar_sync_microsoft_*).
 *
 * Mountaineer IT's build kept Outlook calendars in tables of its own: what is in them is copied
 * here when they are there - each agent's connection (their sign-in can't come across: they
 * click Reconnect once), the events it keeps in their calendar, so they are taken over rather
 * than made again, and their busy times. Its tables are left as they are.
 *
 * Re-runnable: tables and columns are only added when missing, and the copies only fill what is empty.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_466_has = function ($table, $column = null) use ($mysqli) {
    $sql = "SELECT 1 FROM information_schema." . ($column === null ? "TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'"
        : "COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$column'") . " LIMIT 1";
    $result = mysqli_query($mysqli, $sql);
    return $result && mysqli_num_rows($result) > 0;
};

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `calendar_connections` (
    `calendar_connection_user_id` int(11) NOT NULL,
    `calendar_connection_kind` varchar(20) NOT NULL,
    `calendar_connection_account` varchar(255) NOT NULL DEFAULT '',
    `calendar_connection_name` varchar(200) NOT NULL DEFAULT '',
    `calendar_connection_calendar` varchar(1000) NOT NULL DEFAULT '',
    `calendar_connection_secret` text DEFAULT NULL,
    `calendar_connection_token` text DEFAULT NULL,
    `calendar_connection_token_expires_at` datetime DEFAULT NULL,
    `calendar_connection_signature` varchar(40) NOT NULL DEFAULT '',
    `calendar_connection_synced_at` datetime DEFAULT NULL,
    `calendar_connection_checked_at` datetime DEFAULT NULL,
    `calendar_connection_busy_at` datetime DEFAULT NULL,
    `calendar_connection_error` varchar(1000) DEFAULT NULL,
    `calendar_connection_failed_at` datetime DEFAULT NULL,
    `calendar_connection_created_at` datetime NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`calendar_connection_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `calendar_sync_items` (
    `sync_item_user_id` int(11) NOT NULL,
    `sync_item_key` varchar(40) NOT NULL,
    `sync_item_remote_id` varchar(1000) NOT NULL,
    `sync_item_etag` varchar(255) NOT NULL DEFAULT '',
    `sync_item_hash` varchar(40) NOT NULL DEFAULT '',
    `sync_item_ends_at` datetime DEFAULT NULL,
    PRIMARY KEY (`sync_item_user_id`, `sync_item_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

mysqli_query($mysqli, "CREATE TABLE IF NOT EXISTS `calendar_busy` (
    `busy_id` int(11) NOT NULL AUTO_INCREMENT,
    `busy_user_id` int(11) NOT NULL,
    `busy_start` datetime NOT NULL,
    `busy_end` datetime NOT NULL,
    `busy_all_day` tinyint(1) NOT NULL DEFAULT 0,
    `busy_subject` varchar(255) NOT NULL DEFAULT '',
    `busy_private` tinyint(1) NOT NULL DEFAULT 0,
    `busy_show_as` varchar(20) NOT NULL DEFAULT 'busy',
    PRIMARY KEY (`busy_id`),
    KEY `busy_user_id` (`busy_user_id`, `busy_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

foreach ([
    'config_calendar_sync_microsoft_tenant' => "varchar(100) NOT NULL DEFAULT '' AFTER `config_warranty_hp_client_secret`",
    'config_calendar_sync_microsoft_client_id' => "varchar(200) NOT NULL DEFAULT '' AFTER `config_calendar_sync_microsoft_tenant`",
    'config_calendar_sync_microsoft_client_secret' => "text DEFAULT NULL AFTER `config_calendar_sync_microsoft_client_id`",
] as $itflow_466_column => $itflow_466_definition) {
    if (!$itflow_466_has('settings', $itflow_466_column)) {
        mysqli_query($mysqli, "ALTER TABLE settings ADD `$itflow_466_column` $itflow_466_definition");
    }
}

// Mountaineer IT's Outlook calendars - each agent signs in again once, under Account > Calendar
if ($itflow_466_has('mit_outlook_links')) {
    mysqli_query($mysqli, "INSERT IGNORE INTO calendar_connections (calendar_connection_user_id, calendar_connection_kind, calendar_connection_account, calendar_connection_name,
            calendar_connection_secret, calendar_connection_error, calendar_connection_failed_at, calendar_connection_created_at)
        SELECT user_id, 'microsoft', COALESCE(account_email, ''), COALESCE(account_name, ''), '',
            'Sign in again to carry on - click Reconnect. ITFlow syncs Outlook calendars itself now, through the app in Admin > Integrations > Calendar Sync.',
            NOW(), COALESCE(connected_at, NOW())
        FROM mit_outlook_links JOIN users USING (user_id)");
    if ($itflow_466_has('mit_outlook_events')) {
        // Its bookings' events: an empty hash has the first sync write each in ITFlow's own words, and one no longer booked is taken out
        mysqli_query($mysqli, "INSERT IGNORE INTO calendar_sync_items (sync_item_user_id, sync_item_key, sync_item_remote_id, sync_item_hash, sync_item_ends_at)
            SELECT m.user_id, CONCAT('ticket-', m.ticket_id), m.event_id, '', COALESCE(t.ticket_schedule_end, t.ticket_schedule)
            FROM mit_outlook_events m JOIN calendar_connections ON calendar_connection_user_id = m.user_id
            LEFT JOIN tickets t ON t.ticket_id = m.ticket_id
            WHERE COALESCE(m.event_id, '') <> ''");
    }
    if ($itflow_466_has('mit_outlook_entries')) {
        // Its calendar entries' events, keyed <entry>-<YmdHi>: a one-off entry's is event-<entry> here
        mysqli_query($mysqli, "INSERT IGNORE INTO calendar_sync_items (sync_item_user_id, sync_item_key, sync_item_remote_id, sync_item_hash, sync_item_ends_at)
            SELECT m.user_id, IF(COALESCE(e.event_repeat, '') = '', CONCAT('event-', m.event_id), CONCAT('event-', m.entry_key)), m.outlook_id, '', m.occurs_at
            FROM mit_outlook_entries m JOIN calendar_connections ON calendar_connection_user_id = m.user_id
            LEFT JOIN calendar_events e ON e.event_id = m.event_id
            WHERE COALESCE(m.outlook_id, '') <> '' AND m.entry_key REGEXP '^[0-9]+-[0-9]{12}$'");
    }
    if ($itflow_466_has('mit_outlook_busy')) {
        $itflow_466_empty = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM calendar_busy"));
        if (intval($itflow_466_empty[0] ?? 1) === 0) {
            mysqli_query($mysqli, "INSERT INTO calendar_busy (busy_user_id, busy_start, busy_end, busy_all_day, busy_subject, busy_private, busy_show_as)
                SELECT b.user_id, b.starts_at, b.ends_at, b.is_all_day, COALESCE(b.subject, ''), b.is_private, COALESCE(b.show_as, 'busy')
                FROM mit_outlook_busy b JOIN calendar_connections ON calendar_connection_user_id = b.user_id");
        }
    }
}

unset($itflow_466_has, $itflow_466_column, $itflow_466_definition, $itflow_466_empty);
