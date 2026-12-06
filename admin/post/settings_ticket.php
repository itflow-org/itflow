<?php

/*
 * Admin > Settings > Tickets (admin/settings_ticket.php):
 * edit_ticket_settings saves the numbering, email to ticket, the emails about a ticket, text to ticket, who hears of a
 * new ticket and whether AI triages it, whether the first agent to reply to an
 * unassigned ticket is assigned it, whether there is a quick ticket button, the timer
 * and billing, the messages to clients, closing and the tickets page. A next
 * number already in use, an email address that isn't one or a closing time
 * out of range comes back to the page saying so - nothing is saved. Billable
 * by default is only on the page with accounting on, so is kept as it is
 * without it. A setting not sent at all keeps what it is; a switch not sent
 * is off.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_POST['edit_ticket_settings'])) {

    validateCSRFToken();

    $before = settingsCurrent(array_merge(['config_ticket_prefix', 'config_ticket_next_number', 'config_ticket_email_parse', 'config_ticket_email_parse_unknown_senders',
        'config_ticket_new_ticket_notification_email', 'config_ticket_timer_autostart', 'config_ticket_default_billable', 'config_ticket_autoclose_hours',
        'config_ticket_ordering'], aiTriageReady() ? ['config_ticket_ai_triage'] : [],
        version_compare((string) CURRENT_DATABASE_VERSION, '4.0.9', '>=') ? ['config_ticket_reply_assigns'] : [],
        ticketMailThreadReady() ? ['config_ticket_email_copy', 'config_ticket_email_relay'] : [],
        settingsColumnExists($mysqli, 'config_ticket_sms_parse') ? ['config_ticket_sms_parse', 'config_ticket_sms_unknown_senders'] : [],
        ticketStatusReplyReady() ? ['config_ticket_assigned_message'] : [], ticketNoResponseReady() ? ['config_ticket_no_response_message'] : [],
        quickTicketReady() ? ['config_quick_ticket_on'] : []));

    // What was sent, and what is saved for anything that wasn't - a switch not sent is off
    $in = $_POST + array_map(function ($value) { return (string) $value; }, $before);

    [$prefix, $number, $errors] = settingsNumberingCheck('ticket', $in, $before);

    $after = [
        'config_ticket_prefix' => $prefix,
        'config_ticket_next_number' => $number,
        'config_ticket_new_ticket_notification_email' => trim((string) $in['config_ticket_new_ticket_notification_email']),
        'config_ticket_autoclose_hours' => intval($in['config_ticket_autoclose_hours']),
    ];
    foreach (['config_ticket_email_parse', 'config_ticket_email_parse_unknown_senders', 'config_ticket_timer_autostart', 'config_ticket_ordering'] as $switch) {
        $after[$switch] = empty($_POST[$switch]) ? 0 : 1;
    }
    // Assigning a ticket to the first agent to reply - once the database has it
    if (array_key_exists('config_ticket_reply_assigns', $before)) {
        $after['config_ticket_reply_assigns'] = empty($_POST['config_ticket_reply_assigns']) ? 0 : 1;
    }
    // Emails about a ticket - once the database has them
    if (array_key_exists('config_ticket_email_copy', $before)) {
        foreach (['config_ticket_email_copy', 'config_ticket_email_relay'] as $switch) {
            $after[$switch] = empty($_POST[$switch]) ? 0 : 1;
        }
    }
    // Text to ticket - once the database has it
    if (array_key_exists('config_ticket_sms_parse', $before)) {
        foreach (['config_ticket_sms_parse', 'config_ticket_sms_unknown_senders'] as $switch) {
            $after[$switch] = empty($_POST[$switch]) ? 0 : 1;
        }
    }
    if ($config_module_enable_accounting) {
        $after['config_ticket_default_billable'] = empty($_POST['config_ticket_default_billable']) ? 0 : 1;
    }
    // The messages to clients - the built-in wording sent back as it is, or nothing, is kept as none, so it follows that wording
    foreach (['config_ticket_assigned_message' => TICKET_ASSIGNED_MESSAGE, 'config_ticket_no_response_message' => TICKET_NO_RESPONSE_MESSAGE] as $message_setting => $built_in) {
        if (array_key_exists($message_setting, $before) && isset($_POST[$message_setting])) {
            $message = mb_substr(trim(str_replace("\r\n", "\n", (string) $_POST[$message_setting])), 0, 5000);
            $after[$message_setting] = $message === '' || $message === $built_in ? null : $message;
        }
    }

    // The quick ticket button - once the database has it
    if (array_key_exists('config_quick_ticket_on', $before)) {
        $after['config_quick_ticket_on'] = empty($_POST['config_quick_ticket_on']) ? 0 : 1;
    }

    if ($problem = settingsEmailProblem($after['config_ticket_new_ticket_notification_email'])) {
        $errors['config_ticket_new_ticket_notification_email'] = $problem;
    } elseif (emailReadMailbox($after['config_ticket_new_ticket_notification_email'])) {
        // Read back in, each notice would be an email to raise a ticket - which sends another notice
        $errors['config_ticket_new_ticket_notification_email'] = 'That is the mailbox ITFlow reads tickets from, so each notice would come back as an email and raise another ticket. Use a team or agent address.';
    }
    $hours = $after['config_ticket_autoclose_hours'];
    if ($hours !== intval($before['config_ticket_autoclose_hours']) && ($hours < 24 || $hours > 8760)) {
        $errors['config_ticket_autoclose_hours'] = 'From 24 hours (a day) to 8760 (a year).';
    }
    // AI triage - once the database has it
    if (aiTriageReady()) {
        $after['config_ticket_ai_triage'] = intval($in['config_ticket_ai_triage']);
        if (!isset(aiTriageModes()[$after['config_ticket_ai_triage']])) {
            $errors['config_ticket_ai_triage'] = 'Pick how new tickets are triaged from the list.';
        }
    }
    if ($errors) {
        settingsRefuse('ticket', $errors);
    }

    settingsSave('ticket', $before, $after);

    redirect();

}
