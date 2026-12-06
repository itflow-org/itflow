<?php

/*
 * ITFlow - Database update to version 4.4.8 (from 4.4.7)
 * Included by admin/database_updates.php - do not access directly
 *
 * Fewer settings: 37 go, each for the value nearly everyone had (CHANGELOG, 26.12.7, Upgrading). Five
 * switches fold into the setting they switched - that setting being filled in is what turns it on - and
 * quotes' From address into billing's:
 *
 *   config_po_approval             -> config_po_approval_over, which takes NULL: none, no approval; 0, every PO
 *   config_invoice_late_fee_enable -> config_invoice_late_fee_percent: 0, no late fee
 *   config_send_invoice_reminders  -> config_invoice_reminder_days: none, no reminders
 *   config_login_key_required      -> config_login_key_secret: none, no login key
 *   config_log_forward_enabled     -> config_log_forward_host: none, nothing sent
 *   config_quote_from_email, _name -> config_invoice_from_email, _name - one address for billing emails
 *
 * What a switch that was off left behind is cleared first, so nothing turns on that wasn't. Newer files keep
 * to a switch until this has run (settingsFolded(), functions/app.php).
 *
 * Re-runnable: each step runs only while the column it reads is there.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

$itflow_448_has = function ($column) use ($mysqli) {
    $result = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings'
        AND COLUMN_NAME = '" . mysqli_real_escape_string($mysqli, $column) . "' LIMIT 1");
    return $result && mysqli_num_rows($result) > 0;
};

// Purchase order approval - none is no approval, so the amount takes NULL
if ($itflow_448_has('config_po_approval_over')) {
    mysqli_query($mysqli, "ALTER TABLE `settings` MODIFY `config_po_approval_over` decimal(15,2) DEFAULT NULL");
}
if ($itflow_448_has('config_po_approval')) {
    mysqli_query($mysqli, "UPDATE settings SET config_po_approval_over = NULL WHERE config_po_approval = 0");
}

// Late fees - 0 is none
if ($itflow_448_has('config_invoice_late_fee_enable')) {
    mysqli_query($mysqli, "UPDATE settings SET config_invoice_late_fee_percent = 0 WHERE config_invoice_late_fee_enable = 0");
}

// Payment reminders - no days, no reminders
if ($itflow_448_has('config_send_invoice_reminders')) {
    mysqli_query($mysqli, "UPDATE settings SET config_invoice_reminder_days = '' WHERE config_send_invoice_reminders = 0");
}

// The login key - required whenever there is one
if ($itflow_448_has('config_login_key_required')) {
    mysqli_query($mysqli, "UPDATE settings SET config_login_key_secret = NULL WHERE config_login_key_required = 0");
}

// Sending logs on - whenever there is a server
if ($itflow_448_has('config_log_forward_enabled')) {
    mysqli_query($mysqli, "UPDATE settings SET config_log_forward_host = NULL WHERE config_log_forward_enabled = 0");
}

// Quotes' From address - becomes billing's, where billing had none
if ($itflow_448_has('config_quote_from_email')) {
    mysqli_query($mysqli, "UPDATE settings SET config_invoice_from_email = config_quote_from_email, config_invoice_from_name = config_quote_from_name
        WHERE TRIM(IFNULL(config_invoice_from_email, '')) = '' AND TRIM(IFNULL(config_quote_from_email, '')) <> ''");
}

// The settings that go
$itflow_448_drop = [];
foreach ([
    'config_default_calendar',
    'config_default_transfer_from_account',
    'config_default_transfer_to_account',
    'config_ticket_reply_undo_seconds',
    'config_ticket_reply_to_read',
    'config_ticket_sms_acknowledge',
    'config_quick_ticket_assign',
    'config_quick_ticket_status',
    'config_quick_ticket_priority',
    'config_quick_ticket_category',
    'config_quick_ticket_billable',
    'config_quick_ticket_timer',
    'config_quick_ticket_primary',
    'config_quick_ticket_open_tickets',
    'config_quick_ticket_email_client',
    'config_ticket_default_view',
    'config_ticket_moving_columns',
    'config_po_approval',
    'config_project_ticket_color',
    'config_quote_show_images',
    'config_quote_price_presets',
    'config_invoice_late_fee_enable',
    'config_invoice_paid_lead_to_client',
    'config_invoice_card_expiry_reminders',
    'config_send_invoice_reminders',
    'config_invoice_reminder_repeat',
    'config_statement_day',
    'config_billing_email_attach_pdf',
    'config_quote_from_email',
    'config_quote_from_name',
    'config_enable_alert_domain_expire',
    'config_notify_assigned_app',
    'config_weekly_summary_day',
    'config_sms_visit_reminder_hours',
    'config_login_key_required',
    'config_login_passkeys',
    'config_login_alert_failures',
    'config_warranty_lenovo',
    'config_app_log_retention',
    'config_log_forward_enabled',
    'config_sla_warning_percent',
    'config_cron_alert_email',
    'config_log_forward_app_level',
    'config_log_forward_audit'
] as $itflow_448_column) {
    if ($itflow_448_has($itflow_448_column)) {
        $itflow_448_drop[] = "DROP COLUMN `$itflow_448_column`";
    }
}
if ($itflow_448_drop) {
    mysqli_query($mysqli, "ALTER TABLE `settings` " . implode(', ', $itflow_448_drop));
}
