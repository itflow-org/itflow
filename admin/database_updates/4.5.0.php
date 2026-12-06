<?php

/*
 * ITFlow - Database update to version 4.5.0 (from 4.4.9)
 * Included by admin/database_updates.php - do not access directly
 *
 * Fewer settings, and fewer settings pages (CHANGELOG, 26.12.6, Upgrading). What each was set to goes where it now is,
 * before its column goes:
 *
 *   config_start_page, config_ticket_timer_autostart
 *       -> each agent's own, user_settings.user_config_start_page and user_config_timer_autostart (Account > Preferences)
 *   config_ticket_assigned_message, config_ticket_no_response_message
 *       -> email_templates 'ticket_assigned' and 'ticket_no_response', as their words (Mail > Previews)
 *   config_quote_notification_email, config_invoice_paid_notification_email
 *       -> config_billing_notification_email - paid's, or the quotes' where it had none
 *   config_recurring_auto_send_invoice off
 *       -> every recurring invoice set to Leave a draft, so none starts emailing
 *   config_invoice_show_tax_id off
 *       -> the tax ID taken off Company details, so none starts showing - kept in the app log, to put back
 *   config_quick_ticket_on, config_api_key_in_address, config_backup_retention_days
 *       -> gone: the Quick ticket button is always there, API keys go only in the X-API-Key header, and backups are
 *          kept by "Keep at most" alone
 *
 * Newer files keep to each old setting until this has run (settingsFolded(), functions/app.php).
 *
 * Re-runnable: each step runs only while the column it reads is there, and adds only what isn't there yet.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_450_has = function ($table, $column) use ($mysqli) {
    $result = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . mysqli_real_escape_string($mysqli, $table) . "'
        AND COLUMN_NAME = '" . mysqli_real_escape_string($mysqli, $column) . "' LIMIT 1");
    return $result && mysqli_num_rows($result) > 0;
};
$itflow_450_setting = function ($column) use ($mysqli) {
    return mysqli_fetch_row(mysqli_query($mysqli, "SELECT `$column` FROM settings WHERE company_id = 1"))[0] ?? null;
};

// Each agent's start page and ticket timer - the company's, given to every agent
if (!$itflow_450_has('user_settings', 'user_config_start_page')) {
    mysqli_query($mysqli, "ALTER TABLE `user_settings` ADD `user_config_start_page` varchar(200) DEFAULT NULL AFTER `user_config_phone_line`");
}
if (!$itflow_450_has('user_settings', 'user_config_timer_autostart')) {
    mysqli_query($mysqli, "ALTER TABLE `user_settings` ADD `user_config_timer_autostart` tinyint(1) NOT NULL DEFAULT 0 AFTER `user_config_start_page`");
}
if ($itflow_450_has('settings', 'config_start_page') || $itflow_450_has('settings', 'config_ticket_timer_autostart')) {
    mysqli_query($mysqli, "INSERT INTO user_settings (user_id) SELECT users.user_id FROM users LEFT JOIN user_settings ON user_settings.user_id = users.user_id
        WHERE users.user_type = 1 AND user_settings.user_id IS NULL");
}
if ($itflow_450_has('settings', 'config_start_page')) {
    $itflow_450_start = trim((string) $itflow_450_setting('config_start_page'));
    if ($itflow_450_start !== '') {
        mysqli_query($mysqli, "UPDATE user_settings JOIN users ON users.user_id = user_settings.user_id SET user_config_start_page = '" . mysqli_real_escape_string($mysqli, $itflow_450_start) . "'
            WHERE users.user_type = 1 AND user_config_start_page IS NULL");
    }
}
if ($itflow_450_has('settings', 'config_ticket_timer_autostart') && intval($itflow_450_setting('config_ticket_timer_autostart')) === 1) {
    mysqli_query($mysqli, "UPDATE user_settings JOIN users ON users.user_id = user_settings.user_id SET user_config_timer_autostart = 1 WHERE users.user_type = 1");
}

// The two ticket messages - their words become their email's, where no words of its own are kept yet
foreach (['config_ticket_assigned_message' => 'ticket_assigned', 'config_ticket_no_response_message' => 'ticket_no_response'] as $itflow_450_column => $itflow_450_key) {
    if (!$itflow_450_has('settings', $itflow_450_column)) {
        continue;
    }
    $itflow_450_message = (string) $itflow_450_setting($itflow_450_column);
    if (trim($itflow_450_message) !== '') {
        mysqli_query($mysqli, "INSERT INTO email_templates SET email_template_key = '$itflow_450_key',
            email_template_intro = '" . mysqli_real_escape_string($mysqli, str_replace("\r", '', $itflow_450_message)) . "', email_template_updated_at = NOW()
            ON DUPLICATE KEY UPDATE email_template_intro = COALESCE(email_template_intro, VALUES(email_template_intro))");
    }
}

// Billing notices - one address, an invoice paid online's, or the quotes' where it had none
if (!$itflow_450_has('settings', 'config_billing_notification_email')) {
    mysqli_query($mysqli, "ALTER TABLE `settings` ADD `config_billing_notification_email` varchar(200) DEFAULT NULL AFTER `config_invoice_footer`");
}
if ($itflow_450_has('settings', 'config_invoice_paid_notification_email') && $itflow_450_has('settings', 'config_quote_notification_email')) {
    mysqli_query($mysqli, "UPDATE settings SET config_billing_notification_email = COALESCE(NULLIF(TRIM(config_invoice_paid_notification_email), ''),
        NULLIF(TRIM(config_quote_notification_email), '')) WHERE company_id = 1 AND COALESCE(config_billing_notification_email, '') = ''");
}

// Emailing what recurring invoices make - each recurring invoice's own choice, so where it was off they leave drafts
if ($itflow_450_has('settings', 'config_recurring_auto_send_invoice') && intval($itflow_450_setting('config_recurring_auto_send_invoice')) !== 1) {
    mysqli_query($mysqli, "UPDATE recurring_invoices SET recurring_invoice_auto_send = 0");
}

// Your tax ID shows whenever there is one - so one that was hidden comes off, kept in the app log to put back
if ($itflow_450_has('settings', 'config_invoice_show_tax_id') && intval($itflow_450_setting('config_invoice_show_tax_id')) !== 1) {
    $itflow_450_tax_id = trim((string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT company_tax_id FROM companies WHERE company_id = 1"))[0] ?? ''));
    if ($itflow_450_tax_id !== '') {
        mysqli_query($mysqli, "UPDATE companies SET company_tax_id = NULL WHERE company_id = 1");
        if (function_exists('logApp')) {
            try {
                logApp('Database Update', 'info', "Your tax ID ($itflow_450_tax_id) was taken off Company details, as invoices were set not to show it - "
                    . "a tax ID now shows whenever there is one. Put it back in Admin > Settings > Company details to show it.");
            } catch (Throwable $e) {
                // Logging is not the update
            }
        }
    }
}

// The settings that go
foreach (['config_quick_ticket_on', 'config_recurring_auto_send_invoice', 'config_api_key_in_address', 'config_backup_retention_days', 'config_invoice_show_tax_id',
    'config_quote_notification_email', 'config_invoice_paid_notification_email', 'config_start_page', 'config_ticket_timer_autostart',
    'config_ticket_assigned_message', 'config_ticket_no_response_message'] as $itflow_450_column) {
    if ($itflow_450_has('settings', $itflow_450_column)) {
        mysqli_query($mysqli, "ALTER TABLE `settings` DROP COLUMN `$itflow_450_column`");
    }
}
