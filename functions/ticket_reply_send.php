<?php

/*
 * Sending an agent's reply:
 *
 * - Undo send: an emailed or texted reply waits TICKET_REPLY_UNDO_SECONDS on the ticket page, with Undo, before it is
 *   posted (agent/js/ticket_reply_extras.js) - Undo leaves it in the reply box, kept as a draft. Nothing reaches the
 *   server until then, so there is nothing to take back: not the email, the status, the time or who it's assigned.
 * - Reply-To: with email to ticket on, an email in a ticket's conversation from an address other than the mailbox
 *   ITFlow reads asks for replies at that mailbox (Reply-To), so a reply isn't lost on an address nobody reads.
 *
 * Both were settings until 4.4.8 - always on now, at 10 seconds.
 */

const TICKET_REPLY_UNDO_SECONDS = 10;

/** ['parse' => whether email to ticket is reading a mailbox, 'reads' => that mailbox, lower case, or ''] - as saved. */
function ticketReplySendSettings() {
    global $mysqli;
    static $settings = null;
    if ($settings === null) {
        $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT config_ticket_email_parse, config_imap_provider, config_imap_username FROM settings WHERE company_id = 1")) ?: [];
        $reads = strtolower(trim((string) ($row['config_imap_username'] ?? '')));
        $settings = [
            'parse' => intval($row['config_ticket_email_parse'] ?? 0) === 1 && trim((string) ($row['config_imap_provider'] ?? '')) !== '',
            'reads' => filter_var($reads, FILTER_VALIDATE_EMAIL) ? $reads : '',
        ];
    }
    return $settings;
}

/*
 * The address a ticket's email from $from_email asks replies to go to - the mailbox ITFlow reads, when email to ticket
 * is on and $from_email is another address - or '' for none, a reply going to From as always.
 */
function ticketMailReplyToRead($from_email) {
    $settings = ticketReplySendSettings();
    if (!$settings['parse'] || $settings['reads'] === '') {
        return '';
    }
    return $settings['reads'] !== strtolower(trim((string) $from_email)) ? $settings['reads'] : '';
}
