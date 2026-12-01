<?php

/*
 * Admin > Settings > Tickets (admin/settings_ticket.php):
 * edit_ticket_settings saves the numbering, email to ticket, the emails about a ticket (with undo send and Reply-To), text to ticket, who hears of a
 * new ticket and whether AI triages it, whether the first agent to reply to an
 * unassigned ticket is assigned it, what a quick ticket starts with, the timer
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
        'config_ticket_default_view', 'config_ticket_ordering', 'config_ticket_moving_columns'], aiTriageReady() ? ['config_ticket_ai_triage'] : [],
        version_compare((string) CURRENT_DATABASE_VERSION, '4.0.9', '>=') ? ['config_ticket_reply_assigns'] : [],
        ticketMailThreadReady() ? ['config_ticket_email_copy', 'config_ticket_email_relay'] : [],
        ticketReplySendReady() ? ['config_ticket_reply_undo_seconds', 'config_ticket_reply_to_read'] : [],
        settingsColumnExists($mysqli, 'config_ticket_sms_parse') ? ['config_ticket_sms_parse', 'config_ticket_sms_unknown_senders', 'config_ticket_sms_acknowledge'] : [],
        ticketStatusReplyReady() ? ['config_ticket_assigned_message'] : [], ticketNoResponseReady() ? ['config_ticket_no_response_message'] : [],
        quickTicketReady() ? ['config_quick_ticket_on', 'config_quick_ticket_assign', 'config_quick_ticket_status', 'config_quick_ticket_priority', 'config_quick_ticket_category',
            'config_quick_ticket_billable', 'config_quick_ticket_timer', 'config_quick_ticket_primary', 'config_quick_ticket_open_tickets', 'config_quick_ticket_email_client'] : []));

    // What was sent, and what is saved for anything that wasn't - a switch not sent is off
    $in = $_POST + array_map(function ($value) { return (string) $value; }, $before);

    [$prefix, $number, $errors] = settingsNumberingCheck('ticket', $in, $before);

    $after = [
        'config_ticket_prefix' => $prefix,
        'config_ticket_next_number' => $number,
        'config_ticket_new_ticket_notification_email' => trim((string) $in['config_ticket_new_ticket_notification_email']),
        'config_ticket_autoclose_hours' => intval($in['config_ticket_autoclose_hours']),
        'config_ticket_default_view' => intval($in['config_ticket_default_view']),
    ];
    foreach (['config_ticket_email_parse', 'config_ticket_email_parse_unknown_senders', 'config_ticket_timer_autostart', 'config_ticket_ordering', 'config_ticket_moving_columns'] as $switch) {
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
    // Undo send and Reply-To - once the database has them (functions/ticket_reply_send.php)
    if (array_key_exists('config_ticket_reply_to_read', $before)) {
        $after['config_ticket_reply_to_read'] = empty($_POST['config_ticket_reply_to_read']) ? 0 : 1;
        $after['config_ticket_reply_undo_seconds'] = intval($in['config_ticket_reply_undo_seconds']);
        if (!isset(TICKET_REPLY_UNDO_CHOICES[$after['config_ticket_reply_undo_seconds']])) {
            $errors['config_ticket_reply_undo_seconds'] = 'Pick how long from the list.';
        }
    }
    // Text to ticket - once the database has it
    if (array_key_exists('config_ticket_sms_parse', $before)) {
        foreach (['config_ticket_sms_parse', 'config_ticket_sms_unknown_senders', 'config_ticket_sms_acknowledge'] as $switch) {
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

    // Quick tickets - once the database has them. Billable is only on the page with accounting on
    if (array_key_exists('config_quick_ticket_on', $before)) {
        foreach (['config_quick_ticket_on', 'config_quick_ticket_primary', 'config_quick_ticket_open_tickets', 'config_quick_ticket_email_client'] as $switch) {
            $after[$switch] = empty($_POST[$switch]) ? 0 : 1;
        }
        $quick_assign = (string) $in['config_quick_ticket_assign'];
        $after['config_quick_ticket_assign'] = in_array($quick_assign, ['me', 'nobody'], true) ? $quick_assign : (string) ticketAgentId(intval($quick_assign));
        if ($after['config_quick_ticket_assign'] === '0') {
            $errors['config_quick_ticket_assign'] = 'Pick who it goes to from the list.';
        }
        $after['config_quick_ticket_status'] = intval($in['config_quick_ticket_status']);
        if ($after['config_quick_ticket_status'] && !isset(ticketPickableStatuses()[$after['config_quick_ticket_status']])) {
            $errors['config_quick_ticket_status'] = 'Pick the status from the list.';
        }
        $after['config_quick_ticket_priority'] = (string) $in['config_quick_ticket_priority'];
        if (!in_array($after['config_quick_ticket_priority'], ['Low', 'Medium', 'High', 'Urgent'], true)) {
            $errors['config_quick_ticket_priority'] = 'Pick the priority from the list.';
        }
        $after['config_quick_ticket_category'] = ticketCategoryId($in['config_quick_ticket_category']);
        if ($config_module_enable_accounting) {
            $after['config_quick_ticket_billable'] = intval($in['config_quick_ticket_billable']);
            if (!isset(QUICK_TICKET_BILLABLE[$after['config_quick_ticket_billable']])) {
                $errors['config_quick_ticket_billable'] = 'Pick whether it bills from the list.';
            }
        }
        $after['config_quick_ticket_timer'] = (string) $in['config_quick_ticket_timer'];
        if (!isset(QUICK_TICKET_TIMER[$after['config_quick_ticket_timer']])) {
            $errors['config_quick_ticket_timer'] = 'Pick when its timer starts from the list.';
        }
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
    if (!in_array($after['config_ticket_default_view'], [0, 1, 2], true)) {
        $errors['config_ticket_default_view'] = 'Pick how it opens from the list.';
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
