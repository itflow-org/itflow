<?php

/*
 * ITFlow - Database update to version 4.5.2 (from 4.5.1)
 * Included by admin/database_updates.php - do not access directly
 *
 * The weekly summary is each admin's own (CHANGELOG, 26.12.6, Upgrading) - Account > Preferences, Email me the weekly
 * summary. What the company had goes to the admins it went to, before its columns go:
 *
 *   config_weekly_summary on, config_weekly_summary_to empty
 *       -> user_settings.user_config_weekly_summary on for every admin
 *   config_weekly_summary on, config_weekly_summary_to with addresses
 *       -> on for each admin with one of those addresses; the others - no admin's - named in the app log
 *
 * Newer files keep to the old settings until this has run (weeklySummaryPersonalReady(), functions/weekly_summary.php).
 * config_weekly_summary_sent_at stays: it keeps the summary to once a week.
 *
 * Re-runnable: each step runs only while the column it reads is there, and adds only what isn't there yet.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_452_has = function ($table, $column) use ($mysqli) {
    $result = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . mysqli_real_escape_string($mysqli, $table) . "'
        AND COLUMN_NAME = '" . mysqli_real_escape_string($mysqli, $column) . "' LIMIT 1");
    return $result && mysqli_num_rows($result) > 0;
};

if (!$itflow_452_has('user_settings', 'user_config_weekly_summary')) {
    $itflow_452_after = $itflow_452_has('user_settings', 'user_config_board_by_hand') ? 'user_config_board_by_hand' : 'user_config_phone_line';
    mysqli_query($mysqli, "ALTER TABLE `user_settings` ADD `user_config_weekly_summary` tinyint(1) NOT NULL DEFAULT 0 AFTER `$itflow_452_after`");
}

if ($itflow_452_has('settings', 'config_weekly_summary') && $itflow_452_has('settings', 'config_weekly_summary_to')) {
    $itflow_452_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_weekly_summary, config_weekly_summary_to FROM settings WHERE company_id = 1")) ?: [];
    if (intval($itflow_452_row['config_weekly_summary'] ?? 0) === 1) {
        // The addresses it went to - valid ones, each once
        $itflow_452_addresses = [];
        foreach (preg_split('/[\s,;]+/', (string) ($itflow_452_row['config_weekly_summary_to'] ?? '')) as $itflow_452_address) {
            $itflow_452_address = trim($itflow_452_address);
            if (filter_var($itflow_452_address, FILTER_VALIDATE_EMAIL)) {
                $itflow_452_addresses[strtolower($itflow_452_address)] = $itflow_452_address;
            }
        }
        // The admins - every one when no addresses were set, else those whose address was one of them
        $itflow_452_admins = [];
        $itflow_452_sql = mysqli_query($mysqli, "SELECT users.user_id, user_email FROM users JOIN user_roles ON role_id = user_role_id
            WHERE user_type = 1 AND user_archived_at IS NULL AND role_is_admin = 1");
        while ($itflow_452_admin = mysqli_fetch_assoc($itflow_452_sql)) {
            $itflow_452_email = strtolower(trim((string) $itflow_452_admin['user_email']));
            if (!$itflow_452_addresses || isset($itflow_452_addresses[$itflow_452_email])) {
                $itflow_452_admins[] = intval($itflow_452_admin['user_id']);
                unset($itflow_452_addresses[$itflow_452_email]);
            }
        }
        if ($itflow_452_admins) {
            $itflow_452_ids = implode(',', $itflow_452_admins);
            mysqli_query($mysqli, "INSERT INTO user_settings (user_id) SELECT users.user_id FROM users LEFT JOIN user_settings ON user_settings.user_id = users.user_id
                WHERE users.user_id IN ($itflow_452_ids) AND user_settings.user_id IS NULL");
            mysqli_query($mysqli, "UPDATE user_settings SET user_config_weekly_summary = 1 WHERE user_id IN ($itflow_452_ids)");
        }
        // Addresses that are no admin's can't follow - say which, to forward the summary to them another way
        if ($itflow_452_addresses && function_exists('logApp')) {
            try {
                logApp('Database Update', 'warning', "The weekly summary went to " . implode(', ', $itflow_452_addresses) . ", which " . (count($itflow_452_addresses) === 1 ? 'is' : 'are')
                    . " not an admin's address in ITFlow, so it no longer goes there. Each admin now turns it on for themselves in Account > Preferences - "
                    . "forward it from an admin's mailbox to keep it going to " . (count($itflow_452_addresses) === 1 ? 'that address' : 'those addresses') . ".");
            } catch (Throwable $e) {
                // Logging is not the update
            }
        }
    }
}

// The settings that go
foreach (['config_weekly_summary', 'config_weekly_summary_to'] as $itflow_452_column) {
    if ($itflow_452_has('settings', $itflow_452_column)) {
        mysqli_query($mysqli, "ALTER TABLE `settings` DROP COLUMN `$itflow_452_column`");
    }
}
