<?php

/*
 * ITFlow - Database update to version 4.5.1 (from 4.5.0)
 * Included by admin/database_updates.php - do not access directly
 *
 * Fewer settings (CHANGELOG, 26.12.7, Upgrading). What each was set to goes where it now is, before its column goes:
 *
 *   config_notify_assigned_email, config_notify_helper_replies
 *       -> each agent's own, user_settings.user_config_notify_assigned_email and user_config_notify_helper_replies
 *          (Account > Preferences, Emails to you)
 *   config_ticket_ordering
 *       -> each agent's own, user_settings.user_config_board_by_hand (the Sort menu on the tickets board)
 *   config_destructive_deletes_enable
 *       -> gone: Delete on an archived record follows the role's Full level on its module, as for assets and tickets.
 *          No page ever set it, and post.php and the API deleted those records for Full anyway
 *
 * Newer files keep to each old setting until this has run (userTicketPreferences(), functions/user.php).
 *
 * Re-runnable: each step runs only while the column it reads is there, and adds only what isn't there yet.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_451_has = function ($table, $column) use ($mysqli) {
    $result = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . mysqli_real_escape_string($mysqli, $table) . "'
        AND COLUMN_NAME = '" . mysqli_real_escape_string($mysqli, $column) . "' LIMIT 1");
    return $result && mysqli_num_rows($result) > 0;
};
$itflow_451_setting = function ($column) use ($mysqli) {
    return mysqli_fetch_row(mysqli_query($mysqli, "SELECT `$column` FROM settings WHERE company_id = 1"))[0] ?? null;
};

// Each agent's own: the two emails about their tickets, and how they sort the board
$itflow_451_after = $itflow_451_has('user_settings', 'user_config_timer_autostart') ? 'user_config_timer_autostart' : 'user_config_phone_line';
if (!$itflow_451_has('user_settings', 'user_config_notify_assigned_email')) {
    mysqli_query($mysqli, "ALTER TABLE `user_settings` ADD `user_config_notify_assigned_email` tinyint(1) NOT NULL DEFAULT 1 AFTER `$itflow_451_after`");
}
if (!$itflow_451_has('user_settings', 'user_config_notify_helper_replies')) {
    mysqli_query($mysqli, "ALTER TABLE `user_settings` ADD `user_config_notify_helper_replies` tinyint(1) NOT NULL DEFAULT 1 AFTER `user_config_notify_assigned_email`");
}
if (!$itflow_451_has('user_settings', 'user_config_board_by_hand')) {
    mysqli_query($mysqli, "ALTER TABLE `user_settings` ADD `user_config_board_by_hand` tinyint(1) NOT NULL DEFAULT 0 AFTER `user_config_notify_helper_replies`");
}

// The company's, given to every agent - only what differs from the defaults above needs writing
$itflow_451_copy = [];
foreach (['config_notify_assigned_email' => 'user_config_notify_assigned_email', 'config_notify_helper_replies' => 'user_config_notify_helper_replies'] as $itflow_451_column => $itflow_451_user_column) {
    if ($itflow_451_has('settings', $itflow_451_column) && intval($itflow_451_setting($itflow_451_column)) !== 1) {
        $itflow_451_copy[] = "`$itflow_451_user_column` = 0";
    }
}
if ($itflow_451_has('settings', 'config_ticket_ordering') && intval($itflow_451_setting('config_ticket_ordering')) === 1) {
    $itflow_451_copy[] = "`user_config_board_by_hand` = 1";
}
if ($itflow_451_copy) {
    mysqli_query($mysqli, "INSERT INTO user_settings (user_id) SELECT users.user_id FROM users LEFT JOIN user_settings ON user_settings.user_id = users.user_id
        WHERE users.user_type = 1 AND user_settings.user_id IS NULL");
    mysqli_query($mysqli, "UPDATE user_settings JOIN users ON users.user_id = user_settings.user_id SET " . implode(', ', $itflow_451_copy) . " WHERE users.user_type = 1");
}

// The settings that go
foreach (['config_notify_assigned_email', 'config_notify_helper_replies', 'config_ticket_ordering', 'config_destructive_deletes_enable'] as $itflow_451_column) {
    if ($itflow_451_has('settings', $itflow_451_column)) {
        mysqli_query($mysqli, "ALTER TABLE `settings` DROP COLUMN `$itflow_451_column`");
    }
}
