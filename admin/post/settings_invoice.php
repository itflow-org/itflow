<?php

/*
 * Admin > Settings > Billing (admin/settings_invoice.php):
 * edit_invoice_settings saves the numbering, the default net terms, hourly
 * rate and after-hours rate - what a client is billed on when no contract in
 * force sets it - the footer, late fees, whether
 * invoices offer autopay, who is emailed billing notices - an invoice paid
 * online, a quote answered - payment reminders and statements, how time is
 * billed, the markup billable expenses start with, trips and mileage, and
 * the accounts payments and expenses start with. Until 26.12.6 the rates,
 * terms and accounts were the Defaults page's, with the payment methods,
 * which are made the default in Admin > Settings > Billing > Payment Methods alone now.
 *
 * A next number already in use, an email address that isn't one, an account
 * that isn't there (an archived account only if it is the one saved), or an
 * amount, percent or distance that isn't one comes back to the page saying
 * so beside it - nothing is saved. Choices from a list settle to one of
 * them, and reminder days to the ones that can be (billingReminderDaysParse()),
 * as they always have. A setting not sent at all keeps what it is; a switch
 * not sent is off.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_invoice_settings'])) {

    validateCSRFToken();

    $before = settingsCurrent(['config_invoice_prefix', 'config_invoice_next_number', 'config_recurring_invoice_prefix', 'config_recurring_invoice_next_number',
        'config_invoice_footer', 'config_invoice_late_fee_percent', 'config_invoice_reminder_days', 'config_statement_monthly',
        'config_time_increment', 'config_time_rounding', 'config_time_minimum', 'config_time_item_name', 'config_expense_markup',
        'config_mileage_unit', 'config_mileage_rate', 'config_trip_charge', 'config_trip_bill_rate', 'config_trip_included', 'config_trip_item_name',
        'config_default_net_terms', 'config_default_hourly_rate', 'config_default_payment_account', 'config_default_expense_account']);

    // What was sent, and what is saved for anything that wasn't
    $in = $_POST + array_map(function ($value) { return (string) $value; }, $before);

    [$invoice_prefix, $invoice_number, $errors] = settingsNumberingCheck('invoice', $in, $before);
    [$recurring_prefix, $recurring_number, $recurring_errors] = settingsNumberingCheck('recurring_invoice', $in, $before);
    $errors += $recurring_errors;

    $after = [
        'config_invoice_prefix' => $invoice_prefix,
        'config_invoice_next_number' => $invoice_number,
        'config_recurring_invoice_prefix' => $recurring_prefix,
        'config_recurring_invoice_next_number' => $recurring_number,
        'config_invoice_footer' => rtrim(str_replace("\r\n", "\n", (string) $in['config_invoice_footer'])),
    ];
    foreach (['config_statement_monthly'] as $switch) {
        $after[$switch] = empty($_POST[$switch]) ? 0 : 1;
    }
    // From 4.3.7 - invoices offer autopay (autopayOffer())
    if (settingsColumnExists($mysqli, 'config_invoice_offer_autopay')) {
        $before += settingsCurrent(['config_invoice_offer_autopay']);
        $after['config_invoice_offer_autopay'] = empty($_POST['config_invoice_offer_autopay']) ? 0 : 1;
    }

    // Rates and terms - what a client is billed on when no contract in force sets it
    $after['config_default_net_terms'] = intval($in['config_default_net_terms']);
    if (!isset(settingsNetTerms()[$after['config_default_net_terms']]) && $after['config_default_net_terms'] !== intval($before['config_default_net_terms'])) {
        $errors['config_default_net_terms'] = 'Pick the terms from the list.';
    }
    $rate = billingNumberInput($in['config_default_hourly_rate']);
    if ($rate === null || $rate < 0 || $rate >= 1000000) {
        $errors['config_default_hourly_rate'] = 'An amount, such as 125.00 - 0 for none.';
    }
    $after['config_default_hourly_rate'] = $rate;
    // The after-hours rate (database 3.5.0) - empty is none, and after-hours time bills at the hourly rate
    if (billingAfterHoursReady() && array_key_exists('config_default_after_hours_rate', $_POST)) {
        $before += settingsCurrent(['config_default_after_hours_rate']);
        $after_hours_text = trim((string) $_POST['config_default_after_hours_rate']);
        $after_hours = $after_hours_text === '' ? null : billingNumberInput($after_hours_text);
        if ($after_hours_text !== '' && ($after_hours === null || $after_hours < 0 || $after_hours >= 1000000)) {
            $errors['config_default_after_hours_rate'] = 'An amount, such as 175.00 - or leave it empty for the hourly rate.';
        }
        $after['config_default_after_hours_rate'] = $after_hours !== null && round($after_hours, 2) > 0 ? round($after_hours, 2) : null;
    }

    // Accounts - an archived one only if it is the one saved
    foreach (['config_default_payment_account', 'config_default_expense_account'] as $account) {
        $after[$account] = intval($in[$account]);
        if ($after[$account] && $after[$account] !== intval($before[$account])
            && !mysqli_num_rows(mysqli_query($mysqli, "SELECT account_id FROM accounts WHERE account_id = {$after[$account]} AND account_archived_at IS NULL"))) {
            $errors[$account] = 'That account isn\'t there any more, or is archived.';
        }
    }

    // Late fees - a percent of what is owed, 0 for none
    $late_fee = billingNumberInput(str_replace('%', '', (string) $in['config_invoice_late_fee_percent']));
    if ($late_fee === null || $late_fee < 0 || $late_fee > 100) {
        $errors['config_invoice_late_fee_percent'] = 'A percent, from 0 to 100.';
    }
    $after['config_invoice_late_fee_percent'] = $late_fee;

    // Billing notices - one address (billingNoticeEmail()); until the 4.5.0 update makes them one, both it had are saved as it
    $notices = trim((string) ($_POST['config_billing_notification_email'] ?? billingNoticeEmail('paid')));
    if ($problem = settingsEmailProblem($notices)) {
        $errors['config_billing_notification_email'] = $problem;
    }
    $notice_columns = settingsMovedReady() ? ['config_billing_notification_email'] : ['config_invoice_paid_notification_email', 'config_quote_notification_email'];
    $before += settingsCurrent($notice_columns);
    foreach ($notice_columns as $notice_column) {
        $after[$notice_column] = $notices;
    }

    // Reminders and statements - see billingReminderRules(). Days before the due date
    // are stored negative, the due date itself as 0, days late positive - none, no reminders.
    if (isset($_POST['reminder_before']) || isset($_POST['reminder_after'])) {
        $reminder_days = array_merge(
            array_map(function ($day) { return -$day; }, array_filter(billingReminderDaysParse($_POST['reminder_before'] ?? ''), function ($day) { return $day > 0 && $day <= 60; })),
            !empty($_POST['reminder_on_due']) ? [0] : [],
            array_filter(billingReminderDaysParse($_POST['reminder_after'] ?? ''), function ($day) { return $day > 0; })
        );
        $after['config_invoice_reminder_days'] = implode(',', billingReminderDaysParse(implode(',', $reminder_days)));
    }

    // Billing time - see billingTimeRules(). Round time is one list, 'increment|rounding' (billingTimeRoundingChoices());
    // a bare increment, as the two lists sent before 26.12.6, takes its rounding from config_time_rounding
    [$increment, $rounding] = array_pad(explode('|', (string) $in['config_time_increment'], 2), 2, (string) $in['config_time_rounding']);
    $increment = intval($increment);
    $after['config_time_increment'] = isset(billingTimeIncrements()[$increment]) ? $increment : 15;
    $after['config_time_rounding'] = $rounding === 'up' ? 'up' : 'nearest';
    $after['config_time_minimum'] = max(0, min(1440, intval($in['config_time_minimum'])));
    $time_item = trim((string) $in['config_time_item_name']);
    $after['config_time_item_name'] = mb_substr($time_item !== '' ? $time_item : 'Support [Hourly]', 0, 200);

    // Billable expenses - the markup they start with, a percent
    $markup = billingNumberInput(str_replace('%', '', (string) $in['config_expense_markup']));
    if ($markup === null || $markup < 0 || $markup > 1000) {
        $errors['config_expense_markup'] = 'The markup is a percent, from 0 to 1000.';
    }
    $after['config_expense_markup'] = $markup;

    // Trips and mileage - see tripRules()
    $after['config_mileage_unit'] = $in['config_mileage_unit'] === 'km' ? 'km' : 'mi';
    foreach (['config_mileage_rate', 'config_trip_bill_rate'] as $rate) {
        $after[$rate] = tripRateInput($in[$rate]);
        if ($after[$rate] === null) {
            $errors[$rate] = 'The rates are amounts, such as 0.70.';
        }
    }
    $after['config_trip_charge'] = billingNumberInput($in['config_trip_charge']);
    if ($after['config_trip_charge'] === null || $after['config_trip_charge'] < 0 || $after['config_trip_charge'] >= 1000000) {
        $errors['config_trip_charge'] = 'An amount, such as 45.00.';
    }
    $included = billingNumberInput($in['config_trip_included']);
    if ($included === null || $included < 0 || $included >= 100000) {
        $errors['config_trip_included'] = 'A distance, such as 20.';
    }
    $after['config_trip_included'] = $included === null ? null : round($included, 1);
    $trip_item = trim((string) $in['config_trip_item_name']);
    $after['config_trip_item_name'] = mb_substr($trip_item !== '' ? $trip_item : 'Travel', 0, 200);

    if ($errors) {
        settingsRefuse('invoice', $errors);
    }

    settingsSave('invoice', $before, $after);
    // Until the 4.4.8 update, Late fees and Reminders had switches of their own - kept in step with what was saved
    settingsFoldedSync(['config_invoice_late_fee_enable' => floatval($after['config_invoice_late_fee_percent']) > 0,
        'config_send_invoice_reminders' => trim((string) ($after['config_invoice_reminder_days'] ?? $before['config_invoice_reminder_days'])) !== '']);

    redirect();

}
