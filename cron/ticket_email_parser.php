<?php
/*
 * CRON - Email Parser (DirectoryTree ImapEngine)
 * Process emails and create/update tickets using DirectoryTree\ImapEngine (no PHP IMAP extension required)
 */

// Start the timer
$script_start_time = microtime(true);

// Set working directory to the directory this cron script lives at.
chdir(dirname(__FILE__));

// Ensure we're running from command line
if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

// Prevent overlapping runs of this script
$cron_lock_script = __FILE__;
require_once "includes/cron_lock.php";

// Autoload (Webklex & any composer deps)
require_once "../libs/vendor/autoload.php";

// Get ITFlow config & helper functions
require_once "../config.php";

// Set Timezone
require_once "../includes/inc_set_timezone.php";
require_once "../functions.php";

// Get settings for the "default" company
require_once "../includes/load_global_settings.php";

$config_ticket_prefix = escapeSql($config_ticket_prefix);
$config_ticket_from_name = escapeSql($config_ticket_from_name);
$config_ticket_email_parse_unknown_senders = intval($row['config_ticket_email_parse_unknown_senders']);

// Get company name & phone & timezone
$sql = mysqli_query($mysqli, "SELECT company_name, company_phone, company_phone_country_code FROM companies, settings WHERE companies.company_id = settings.company_id AND companies.company_id = 1");
$row = mysqli_fetch_assoc($sql);
$company_name = escapeSql($row['company_name']);
$company_phone = escapeSql(formatPhoneNumber($row['company_phone'], $row['company_phone_country_code']));

// Check cron is enabled. Switched off isn't an error - Maintenance > Cron shows why it stopped,
// where an App Logs entry every minute only buried the real errors
if ($config_enable_cron == 0) {
    cronJobStop("Cron: is not enabled -- Quitting..");
}

// Check setting enabled
if ($config_ticket_email_parse == 0) {
    cronJobStop("Email to ticket is off - Admin > Settings > Tickets");
}

// Development mode doesn't read the ticket mailbox - it would take production's email (functions/dev_mode.php)
if (devModeOn()) {
    cronJobStop("Development mode - the ticket mailbox isn't read");
}

// Not while a database update is waiting - newer files than database. An email this can't take is flagged and left in
// the mailbox for good, so it is left unread until the update has run (Maintenance > Update)
require_once "../includes/database_version.php";
if (version_compare(LATEST_DATABASE_VERSION, CURRENT_DATABASE_VERSION, '>')) {
    cronJobStop("Waiting for the database update to " . LATEST_DATABASE_VERSION . " - the ticket mailbox is read once it has run");
}

// Overlapping runs are prevented by cron/includes/cron_lock.php. This script used to keep a
// lock file of its own alongside that one, which needed a five minute age heuristic to
// recover from a killed run and could only end itself with exit() - fatal to a dispatched
// job. flock covers the same ground and the kernel drops it however the process ends.

// The files an email may add to a ticket - the kinds an agent may attach (TICKET_ATTACHMENT_EXTENSIONS, functions/files.php).
// This kept a list of its own, narrower than that one, and a client's .pptx, .msg or video was left out with only an audit line
$allowed_extensions = TICKET_ATTACHMENT_EXTENSIONS;

// Processing limits
$max_emails_per_run = 50;          // Cap per cron run to bound memory usage (cron catches up on the next run)
$max_attachment_bytes = 15728640;  // 15 MB - larger attachments are skipped, logged and named on the ticket (ticketMailFilesLeftOut())
$max_inline_embed_bytes = 2097152; // 2 MB - larger inline images are saved as regular attachments instead of shown in the ticket's text (kept as its files - functions/ticket_pictures.php)
$read_mail_minutes = 60;           // Mail someone opened before this got to it is taken when it came in this long ago at most

/** ------------------------------------------------------------------
 * Ticket / Reply helpers (unchanged)
 * ------------------------------------------------------------------ */
/*
 * A new ticket from an email. $email, about the email (as addReply()'s):
 *   copied      the people it was also to or copied to, made its CCs (ticketMailCopiedCcs())
 *   message_id  its Message-ID, kept with the ticket so a reply to it - or to all on it, before the
 *               ticket's number was ever sent - finds it (functions/ticket_mail_thread.php)
 *   automatic   'automated' for one sent by a system or a list, which isn't answered (functions/ticket_mail_auto.php)
 *   dropped     its files too big to take, named on the ticket with any of a kind it doesn't take
 *   forged      why the mail server that took it found it forged (ticketMailSenderCheck()), '' when it didn't:
 *               still a ticket, so nothing is lost, but with a note saying so - nobody it copied in is
 *               added, its sender isn't answered, a ticket with no contact doesn't copy them in, and the
 *               client's colleagues who hear about new tickets aren't emailed its subject
 *   via         the address it was sent from, when it is taken as from its Reply-To (ticketMailReplyTo()) -
 *               shown beside who it is from
 *   picked      the sender is a contact at more than one client (ticketMailSenderContact()) - said in a note
 *   forward     an agent forwarded it - ['agent' => ['user_id', 'user_name'], 'note' => what they wrote above it, HTML,
 *               'copied' => the addresses the forwarded email went to or copied in, 'copied_names' => the names its To and
 *               Cc lines hold alone] (functions/ticket_mail_forward.php): named beside who it is from, their note on the
 *               ticket by them, and the people on the forwarded email its CCs - with a contact, as one sent to the mailbox
 *   route       an email routing rule took it (mailRouteFor(), functions/mail_route.php) - its priority, category, agent
 *               and template set the ticket up, its history says which rule, and with 'quiet' (the sender isn't the
 *               ticket's contact) nobody at the client is emailed and the sender isn't copied in
 *   sender      ['name', 'email'] who it is from, raw, when that isn't the ticket's contact - a rule's contact
 * One from someone who isn't a contact ($contact_id 0) is answered without its own subject or a link to the
 * ticket: anyone can send an email from someone else's address, and the answer carried their words to them.
 * One with no sender address ($contact_email '') is answered by nobody. The new ticket's id.
 */
function addTicket($contact_id, $contact_name, $contact_email, $client_id, $date, $subject, $message, $attachments, $original_message_file, array $email = []) {
    global $mysqli, $config_app_name, $company_name, $company_phone, $config_ticket_prefix, $config_ticket_client_general_notifications, $config_base_url, $config_ticket_from_name, $config_ticket_from_email, $config_ticket_default_billable, $allowed_extensions;
    $bad_pattern = "/do[\W_]*not[\W_]*reply|no[\W_]*reply/i"; // Email addresses to ignore

    // Who it is from, as written - $contact_name and $contact_email come SQL-escaped, and each use escapes them once
    // more for itself. Escaped again, an O'Brien was shown and saved as O\'Brien
    $contact_name_raw = stripslashes((string) $contact_name);
    $contact_email_raw = stripslashes((string) $contact_email);
    $copied = (array) ($email['copied'] ?? []);
    $message_id = (string) ($email['message_id'] ?? '');
    $automatic = (string) ($email['automatic'] ?? '');
    $dropped = (array) ($email['dropped'] ?? []);
    $forged = (string) ($email['forged'] ?? '');
    $via = (string) ($email['via'] ?? '');
    $forward = (array) ($email['forward'] ?? []);
    $route = (array) ($email['route'] ?? []);
    $quiet = $route && !empty($route['quiet']);
    // Who it is from - the ticket's contact, unless a routing rule gave it another
    $sender = (array) ($email['sender'] ?? []);
    $from_name_raw = $sender ? (string) $sender['name'] : $contact_name_raw;
    $from_email_raw = $sender ? (string) $sender['email'] : $contact_email_raw;

    // Set up as a routing rule says - its own, else its template's - or as any email's ticket. Open once it has an agent
    $priority = 'Medium';
    $category_id = 0;
    $assigned_to = 0;
    $billable = intval($config_ticket_default_billable) === 1 ? 1 : 0;
    if ($route) {
        [$priority, $category_id, $assigned_to, $billable] = mailRouteTicketFields($route, $billable);
    }
    // Never billable on your own company's record - our own work (functions/ticket_internal.php)
    $billable = clientIsOwn($client_id) ? 0 : $billable;
    $status = $assigned_to ? TICKET_STATUS_OPEN : TICKET_STATUS_NEW;
    $priority_esc = escapeSql($priority);

    // Atomically increment and get the new ticket number
    mysqli_query($mysqli, "
        UPDATE settings
        SET
            config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number),
            config_ticket_next_number = config_ticket_next_number + 1
        WHERE company_id = 1
    ");

    $ticket_number = mysqli_insert_id($mysqli);

    // Clean up the message
    $message = trim($message);
    // Remove DOCTYPE and meta tags
    $message = preg_replace('/<!DOCTYPE[^>]*>/i', '', $message);
    $message = preg_replace('/<meta[^>]*>/i', '', $message);
    // Remove <html>, <head>, <body> and their closing tags
    $message = preg_replace('/<\/?(html|head|body)[^>]*>/i', '', $message);
    // Collapse excess whitespace
    $message = preg_replace('/\s+/', ' ', $message);
    // Convert newlines to <br>
    $message = nl2br($message);
    // Wrap final formatted message
    $from_line = $from_email_raw !== '' ? "<b>" . escapeHtml($from_name_raw) . "</b> &lt;" . escapeHtml($from_email_raw) . "&gt;" : '<b>No sender address</b>';
    $from_line .= $via !== '' ? ' - sent by ' . escapeHtml($via) : '';
    $from_line .= $forward ? ' - forwarded by ' . escapeHtml($forward['agent']['user_name']) : '';
    $message = "<i>Email from: $from_line at $date:-</i> <br><br><div style='line-height:1.5;'>$message</div>";

    $ticket_prefix_esc = mysqli_real_escape_string($mysqli, $config_ticket_prefix);
    $message_esc = mysqli_real_escape_string($mysqli, $message);
    $contact_email_esc = mysqli_real_escape_string($mysqli, $contact_email_raw);
    $from_email_esc = mysqli_real_escape_string($mysqli, $from_email_raw);
    $client_id = intval($client_id);

    $url_key = randomString(32);

    mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$ticket_prefix_esc', ticket_number = $ticket_number, ticket_source = 'Email', ticket_subject = '$subject', ticket_details = '$message_esc', ticket_priority = '$priority_esc', ticket_category = $category_id, ticket_status = $status, ticket_billable = $billable, ticket_created_by = 0, ticket_assigned_to = $assigned_to, ticket_contact_id = $contact_id, ticket_url_key = '$url_key', ticket_client_id = $client_id");
    $id = mysqli_insert_id($mysqli);
    applyTicketSla($id);

    // Routed - its history says by which rule and what it set, and its template's tasks, tags and due time are added
    if ($route) {
        logTicketHistory($id, escapeSql('Routed by the email routing rule for ' . $route['name'] . ' - ' . mailRouteSummary($route)));
        if ($route['template']) {
            ticketTemplateFinish($id, $route['template']['ticket_template_id'], true, true, null,
                'Raised from template ' . $route['template']['ticket_template_name'] . ' by the email routing rule for ' . $route['name']);
        }
    }

    // The email it came from is the first in its conversation - the email saying it is a ticket now answers it
    ticketMailKeepId($id, $message_id);

    // The email's pictures kept as the ticket's files, not inside its text (functions/ticket_pictures.php)
    ticketPicturesSaveTicket($id);

    // Logging
    logAudit("Ticket", "Create", "Email parser: Client contact $from_email_esc created ticket $ticket_prefix_esc$ticket_number ($subject) ($id)"
        . ($forward ? escapeSql(' - from an email ' . $forward['agent']['user_name'] . ' forwarded') : '')
        . ($route ? escapeSql(' - routed by the rule for ' . $route['name']) : ''), $client_id, $id);

    mkdirMissing('../uploads/tickets/');
    $att_dir = "../uploads/tickets/" . $id . "/";
    mkdirMissing($att_dir);

    // Move original .eml into the ticket folder
    rename("../uploads/tmp/{$original_message_file}", "{$att_dir}/{$original_message_file}");
    $original_message_file_esc = mysqli_real_escape_string($mysqli, $original_message_file);
    mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = 'Original-parsed-email.eml', ticket_attachment_reference_name = '$original_message_file_esc', ticket_attachment_ticket_id = $id");

    // Save non-inline attachments
    foreach ($attachments as $attachment) {
        $att_name = $attachment['name'];
        $att_extension = strtolower(pathinfo($att_name, PATHINFO_EXTENSION));

        if (in_array($att_extension, $allowed_extensions)) {
            $att_saved_filename = md5(uniqid(rand(), true)) . '.' . $att_extension;
            $att_saved_path = $att_dir . $att_saved_filename;
            file_put_contents($att_saved_path, $attachment['content']);

            // Escaped once, and cut to the 255 characters the column holds
            $ticket_attachment_name = escapeSql(mb_substr($att_name, 0, 255));
            $ticket_attachment_reference_name = escapeSql($att_saved_filename);

            $ticket_attachment_name_esc = $ticket_attachment_name;
            $ticket_attachment_reference_name_esc = mysqli_real_escape_string($mysqli, $ticket_attachment_reference_name);
            mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = '$ticket_attachment_name_esc', ticket_attachment_reference_name = '$ticket_attachment_reference_name_esc', ticket_attachment_ticket_id = $id");
        } else {
            $ticket_attachment_name_esc = mysqli_real_escape_string($mysqli, $att_name);
            logAudit("Ticket", "Edit", "Email parser: Blocked attachment $ticket_attachment_name_esc from Client contact $from_email_esc for ticket $ticket_prefix_esc$ticket_number", $client_id, $id);
            $dropped[] = ['name' => $att_name, 'why' => ticketMailFileTypeWhy($att_extension)];
        }
    }

    // Found forged by the mail server that took it - said first, before anything else on the ticket
    if ($forged !== '') {
        ticketMailForgedNote($id, $forged, $from_email_raw, $copied);
    }

    // Forwarded by an agent - what they wrote above it, their note on the ticket, and the history saying who
    if ($forward) {
        ticketMailForwardNote($id, $forward['agent'], (string) ($forward['note'] ?? ''), $from_email_raw);
    }

    // From a contact at more than one client - which it went to, and the others
    ticketMailSenderContactNote($id, $contact_email_raw, (array) ($email['picked'] ?? []));

    // The files that weren't added, said on the ticket - not only in the audit log
    ticketMailFilesLeftOut($id, $dropped);

    // The person whose email raised a ticket with no contact is its CC, so its emails reach them - a website form's visitor, at
    // a client's domain or none - not when it was forged, nor when an agent forwarded it: someone who isn't a client's, sent
    // in to be looked at - a phishing email, a vendor's - is only answered once an agent gives the ticket its contact
    // A routed one's sender is only answered as the ticket's contact - a system's address isn't copied in on every reply
    $forward_stranger = $forward && !$contact_id;
    if (!$contact_id && $forged === '' && !$forward_stranger && !$quiet && $contact_email_raw !== '' && !preg_match($bad_pattern, $contact_email_esc)) {
        mysqli_query($mysqli, "INSERT INTO ticket_ccs SET ticket_cc_email = '$contact_email_esc', ticket_cc_ticket_id = $id");
    }

    // The people it was also to or copied to are its CCs - not your own addresses or agents (ticketMailCopiedCcs()), and none
    // from a forged email, whose sender could copy themselves in on every reply. An email an agent forwarded brings the people
    // the client's email went to or copied in, as it would have had it come to the mailbox itself - a name written alone
    // (Outlook's, for someone in its address book) as the client's contact by that name - then anyone the agent copied in on
    // the forward. Not when it is from someone who isn't a contact: nobody on it is answered until it is given its contact
    if ($forged === '') {
        if ($forward && !$forward_stranger) {
            $forwarded_to = array_merge((array) ($forward['copied'] ?? []), ticketMailForwardNamedContacts($client_id, (array) ($forward['copied_names'] ?? [])));
            if ($forwarded_to && ($added_ccs = ticketMailCopiedCcs($id, $forwarded_to, $from_email_raw))) {
                logTicketHistory($id, escapeSql(implode(', ', $added_ccs) . ' added as ' . (count($added_ccs) === 1 ? 'a CC' : 'CCs')
                    . " - copied in on the email from $from_email_raw that " . $forward['agent']['user_name'] . ' forwarded'));
            }
        }
        ticketMailCopiedCcs($id, $copied, $from_email_raw);
    }

    // The sender is told it is a ticket now - unless they asked for replies only (Your account in the client portal), it was
    // sent by a system or a list, whose answer could be answered back, it was forged, or they have had a few answers this hour
    // already. Someone who isn't a contact is told without their own subject or the ticket's link (above)
    $contact_wants = !$contact_id || ticketContactWantsEmail(getFieldById('contacts', intval($contact_id), 'contact_ticket_emails'), 'created');
    if ($config_ticket_client_general_notifications == 1 && $contact_email_raw !== '' && !preg_match($bad_pattern, $contact_email) && $contact_wants && $automatic === '' && $forged === ''
        && !$forward_stranger && !$quiet && ticketMailAnswersLeft($contact_email_raw)) {
        ticketMailCreated($id, [], false, 'email', [['email' => $contact_email_raw, 'name' => $contact_name_raw]], !$contact_id);
    }

    // The new-ticket address (Admin > Ticket), when there is one
    ticketMailNewTicketAddress($id, 'email');

    // The client's primary and technical contacts who asked to hear about new tickets - not of a forged one, whose subject
    // would go to them from your own mailbox, nor of one from someone who isn't a contact (a form on the client's website),
    // nor of one a routing rule sent them that their contact didn't send - a system's alert
    if ($forged === '' && $contact_id && !$quiet) {
        ticketMailColleaguesNew($id);
    }

    triggerCustomAction('ticket_create', $id);

    // The agent a routing rule (or its template) gave it hears about it, as when it is assigned by hand
    if ($assigned_to) {
        $row = ticketRow($id);
        $by = 'The email routing rule for ' . $route['name'];
        mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Ticket', notification = '"
            . escapeSql('Ticket ' . ticketReference($row) . ' - ' . $row['ticket_subject'] . ' has been assigned to you by the email routing rule for ' . $route['name']) . "',
            notification_action = '" . escapeSql('/agent/' . ticketUrl($id, $client_id)) . "', notification_client_id = $client_id, notification_user_id = $assigned_to");
        ticketMailAssigned($assigned_to, [$id], $by);
    }

    return intval($id);
}

/*
 * A mail server's report that an email couldn't be delivered (ticketMailIsBounce()) - never a ticket, never answered.
 * The addresses it failed for are marked on their contacts ("Email bounced", functions/contact_bounce.php), the ticket
 * the email was about gets a note - found by the Message-ID of the email that bounced, as ITFlow keeps each it sends
 * about a ticket, else by the number in its subject - and the agent it is assigned to gets a notice, or the admins when
 * nobody has it or it is about no ticket (ticketNotifyOwner()). The email in the mail queue is marked Bounced
 * (mailQueueBounced(), functions/mail_queue.php) - an agent's reply says so, and an invoice's or quote's history. A report
 * that an email is only delayed is set aside.
 *
 * Whether it was ITFlow's to take: always when $take_all - unknown senders are let in, so everything in the mailbox is.
 * Otherwise only a bounce about a ticket, an email ITFlow sent (its Message-ID, or in the mail queue) or a contact's
 * address. One for an email someone sent from the mailbox by hand is none of those: false, nothing done, and the parser
 * leaves it in the inbox.
 */
function addBounce($message, array $headers, $from_email, $subject, $take_all = true) {
    global $mysqli;
    $parts = [];
    foreach ($message->parse()->getAllParts() as $part) {
        $parts[] = [(string) $part->getContentType(), (string) ($part->getContent() ?? '')];
    }
    $bounce = ticketMailBounceRead($parts, (string) ($headers['x-failed-recipients'] ?? ''), (string) ($message->text() ?? ''));

    // The ticket the email was about
    $ticket_id = ticketMailIdTicket($bounce['message_id']);
    if (!$ticket_id) {
        $numbered = ticketMailSubjectTicket($bounce['subject']) ?: ticketMailSubjectTicket(stripslashes($subject));
        $ticket_id = intval($numbered['ticket_id'] ?? 0);
    }

    // ITFlow's, or someone else's (above)
    if (!$take_all && !$ticket_id && !emailMessageIdOurs($bounce['message_id']) && !mailQueueBounceRow($bounce['message_id'], $bounce['failed'], $bounce['subject'])) {
        $contacts = 0;
        foreach (array_keys($bounce['failed']) as $failed) {
            $contacts += intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM contacts WHERE LOWER(contact_email) = '" . escapeSql(strtolower((string) $failed)) . "' AND contact_archived_at IS NULL"))[0] ?? 0);
        }
        if (!$contacts) {
            // logApp() takes plain text and escapes it itself - the sender and subject come in escaped
            logApp("Cron-Email-Parser", "info", "Email parser left a mail server's report from " . stripslashes($from_email) . " (" . stripslashes($subject) . ") in the inbox - it isn't about a ticket, an email ITFlow sent or a contact");
            return false;
        }
    }

    if ($bounce['delayed']) {
        logApp("Cron-Email-Parser", "info", "Email parser set aside a delivery delay notice from " . stripslashes($from_email) . " (" . stripslashes($subject) . ") - the email is still being tried");
        return true;
    }

    $ticket = $ticket_id ? ticketRow($ticket_id) : null;
    $client_id = intval($ticket['ticket_client_id'] ?? 0);

    // The contacts with each address show "Email bounced" until mail comes from it again
    foreach ($bounce['failed'] as $failed => $why) {
        foreach (contactBounceMark($failed, $why) as $bounced_contact_id => [$bounced_name, $bounced_client_id]) {
            logAudit("Contact", "Edit", "Email parser: mail to " . escapeSql($bounced_name) . " bounced - marked on the contact", $bounced_client_id, $bounced_contact_id);
        }
    }
    $to = $bounce['failed'] ? implode(', ', array_keys($bounce['failed'])) : 'someone it doesn\'t name';
    $why = implode('; ', array_filter($bounce['failed']));

    // The email that bounced, in the mail queue - Bounced, where it said Sent
    mailQueueBounced($bounce['message_id'], $bounce['failed'], $bounce['subject']);

    if ($ticket) {
        $note = '<b>An email about this ticket couldn\'t be delivered</b><br>To: ' . escapeHtml($to) . ($why !== '' ? '<br>The mail server said: ' . escapeHtml($why) : '')
            . '<br><i>From ' . escapeHtml(stripslashes($from_email)) . ' - the report is in the mailbox\'s ITFlow folder</i>';
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '" . mysqli_real_escape_string($mysqli, $note) . "', ticket_reply_type = 'Internal',
            ticket_reply_time_worked = '00:00:00', ticket_reply_by = 0, ticket_reply_ticket_id = $ticket_id");
        logTicketHistory($ticket_id, escapeSql("An email to $to couldn't be delivered - noted"));
    }
    ticketNotifyOwner($ticket, escapeSql("Email parser: an email to $to bounced" . ($ticket ? ' - ' . ticketReference($ticket) . ' has a note' : '')
        . ($why !== '' ? ". The mail server said: " . mb_strimwidth($why, 0, 300, '...') : '') . ". Subject: " . ($bounce['subject'] !== '' ? $bounce['subject'] : stripslashes($subject))));
    return true;
}

/*
 * A new ticket whose subject is almost that of $similar_id - an open ticket of the client's from the last week - raised by
 * someone who isn't its contact or a CC on it: kept as a ticket of its own, linked to that one as related
 * (functions/ticket_link.php), so an agent sees both and can merge them.
 */
function linkSimilarTicket($new_id, $similar_id, $why = '') {
    $session_name = $GLOBALS['session_name'] ?? null;
    $GLOBALS['session_name'] = 'The email parser';
    ticketLinkTogether([intval($new_id), intval($similar_id)]);
    $GLOBALS['session_name'] = $session_name;
    $similar = ticketRow($similar_id);
    if ($similar) {
        $whys = ['forward' => 'and an email an agent forwarded is a ticket of its own', 'route' => 'and an email a routing rule sends is a ticket of its own'];
        logTicketHistory(intval($new_id), escapeSql("Its subject is almost the same as " . ticketReference($similar) . "'s, " . ($whys[$why] ?? 'from someone else at the client')
            . " - linked as related, in case it is the same thing"));
    }
}

/*
 * An email on ticket $ticket_id. $email, about the email:
 *   message_id  its Message-ID, kept with the ticket (functions/ticket_mail_thread.php)
 *   from_name   the name in its From line
 *   copied      the people it was also to or copied to, made CCs when it is from the client or a CC and threaded
 *   had         everyone it was from, to and copied to - a client's reply goes on to the rest (ticketMailRelayClientReply())
 *   threaded    it answers one of the ticket's emails (its In-Reply-To or References) - only then is a client's
 *               reply passed on, as anyone can put a ticket number in a subject
 *   automatic   auto-reply (an out-of-office) or automated (a system, a list) - never answered or passed on
 *               (functions/ticket_mail_auto.php)
 *   via         the address it was sent from, when it is taken as from its Reply-To (ticketMailReplyTo())
 *
 * Who it is from decides what it is: the ticket's contact, another of the client's contacts, or one of its CCs
 * (the person whose email raised a ticket with no contact is one) - a client reply, which reopens the ticket; one
 * of your agents - their own internal note, or their reply to the client when it went to the client too (a reply
 * to all on the client's email), which the client has: public, and the ticket's first response; anyone else, or
 * no sender address at all - an internal note with a warning, which reopens nothing and takes no attachments. An
 * automatic reply is a note that reopens nothing, and an email to a closed ticket is kept on it as a note - it
 * isn't reopened.
 */
function addReply($from_email, $date, $subject, $ticket_id, $message, $attachments, $original_message_file = null, array $email = []) {
    global $mysqli, $allowed_extensions;

    $automatic = (string) ($email['automatic'] ?? '');
    $from_name = trim(stripslashes((string) ($email['from_name'] ?? '')));
    $from_name = $from_name === 'Unknown' ? '' : $from_name;
    $via = (string) ($email['via'] ?? '');
    $no_sender = trim(stripslashes((string) $from_email)) === '';

    // 1) What they wrote, without the email of ours they quote - above the reply line, or below it when
    // that's where they wrote (emailReplyText(), functions/email.php)
    $message = emailReplyText($message);

    // 2) Clean up the remaining message - no DOCTYPE, meta, html, head or body, and its line breaks as <br>
    $message = preg_replace('/<!DOCTYPE[^>]*>/i', '', $message);
    $message = preg_replace('/<meta[^>]*>/i', '', $message);
    $message = preg_replace('/<\/?(html|head|body)[^>]*>/i', '', $message);
    $message = trim($message);
    $message = preg_replace('/\r\n|\r|\n/', ' ', $message);
    $message = nl2br($message);

    // 3) Who it is from and when, above it - by name too, when the email gives one
    $from_line = $no_sender ? '<b>No sender address</b>'
        : ($from_name !== '' ? '<b>' . escapeHtml($from_name) . '</b> &lt;' . escapeHtml(stripslashes($from_email)) . '&gt;' : escapeHtml(stripslashes($from_email)));
    $from_line .= $via !== '' ? ' - sent by ' . escapeHtml($via) : '';
    $message = "<i>Email from: $from_line at $date:-</i><br><br><div style='line-height:1.5;'>$message</div>";

    $from_email_esc = mysqli_real_escape_string($mysqli, $from_email);

    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_status, ticket_contact_id, ticket_client_id, contact_email, " . contactEmailAltColumn() . ", client_name
        FROM tickets
        LEFT JOIN contacts on tickets.ticket_contact_id = contacts.contact_id
        LEFT JOIN clients on tickets.ticket_client_id = clients.client_id
        WHERE ticket_id = " . intval($ticket_id) . " LIMIT 1"));
    if (!$row) {
        return false;
    }

    $ticket_id = intval($row['ticket_id']);
    // Its own reference, with the prefix it was given - for the logs
    $ticket_reference_esc = escapeSql(ticketReference($row));
    $ticket_status = intval($row['ticket_status']);
    $client_id = intval($row['ticket_client_id']);

    // Who wrote it - contact (the ticket's, or another of the client's), CC, agent or stranger. No sender address is a stranger's:
    // matched, it was any contact or agent with no email address
    $who = 'stranger';
    $reply_by = 0;
    if ($no_sender) {
        $who = 'stranger';
    } elseif (intval($row['ticket_contact_id']) && contactHasEmail($row, stripslashes($from_email))) {
        // The ticket's contact - from their email or their alternate one
        $who = 'contact';
        $reply_by = intval($row['ticket_contact_id']);
    } elseif ($client_id && ($contact_row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT contact_id FROM contacts WHERE " . contactEmailSql(stripslashes($from_email)) . " AND contact_client_id = $client_id AND contact_archived_at IS NULL LIMIT 1")))) {
        $who = 'contact';
        $reply_by = intval($contact_row[0]);
    } elseif ($agent_row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT user_id FROM users WHERE user_email = '$from_email_esc' AND user_type = 1 AND user_status = 1 AND user_archived_at IS NULL LIMIT 1"))) {
        $who = 'agent';
        $reply_by = intval($agent_row[0]); // an internal note is by an agent, as on the ticket page
    } elseif ($cc_row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT " . ticketCcVendorColumn() . " FROM ticket_ccs WHERE ticket_cc_ticket_id = $ticket_id AND ticket_cc_email = '$from_email_esc' LIMIT 1"))) {
        // One of its CCs - the client's, or someone at the vendor (functions/ticket_vendor.php)
        $who = intval($cc_row[0]) === 1 ? 'vendor' : 'cc';
    }
    // Found forged by the mail server that took it (ticketMailSenderCheck()) - whoever it says it is from, it is a stranger's
    $forged = (string) ($email['forged'] ?? '');
    if ($forged !== '') {
        $who = 'stranger';
        $reply_by = 0;
    }
    // Someone at the vendor's domain who isn't on the ticket - their support desk's own system, another of their engineers -
    // is the vendor too: copied in as a CC at the vendor, unless it is a no-reply address or the ticket is closed, and their
    // email a note from the vendor (functions/ticket_vendor.php). Not a forged one, nor one with no sender
    if ($who === 'stranger' && !$no_sender && $forged === '' && ticketCcVendorGuess($ticket_id, stripslashes($from_email))) {
        $who = 'vendor';
        if ($ticket_status !== TICKET_STATUS_CLOSED && !preg_match('/do[\W_]*not[\W_]*reply|no[\W_]*reply/i', $from_email) && ticketAddCcs($ticket_id, [stripslashes($from_email)], true)) {
            logTicketHistory($ticket_id, "$from_email_esc added as a CC at the vendor - they emailed the ticket from the vendor's domain");
        }
    }
    $stranger = $who === 'stranger';
    // A stranger's email - from a real address, not forged or automatic - is kept aside with its note, so an agent who knows
    // who it is from can say so on it, and take its files (functions/ticket_stranger.php)
    $stranger_kept = $stranger && !$no_sender && $forged === '' && $automatic !== 'auto-reply' && ticketStrangerReady();
    $closed = $ticket_status === TICKET_STATUS_CLOSED;
    $by_name = $who === 'contact' ? (string) getFieldById('contacts', $reply_by, 'contact_name') : ($from_name !== '' ? $from_name : ($no_sender ? 'Someone with no address' : stripslashes($from_email)));

    // An agent's email that went to the client too - they answered the client's email with reply to all, the ticket's
    // address copied in. The client has it: it is the agent's reply, not a note only your team sees
    $to_client = $who === 'agent' && !$closed && $automatic === ''
        ? ticketMailClientAddresses($ticket_id, array_diff((array) ($email['had'] ?? []), [strtolower(stripslashes($from_email))])) : [];
    // An agent's email that went to the vendor CCs and not the client - their note, marked as to the vendor. Either way, an
    // agent's email to the vendor leaves the ticket waiting on them (ticketVendorWaitStart())
    $had_vendor = $who === 'agent' && array_intersect((array) ($email['had'] ?? []), ticketVendorCcEmails($ticket_id));
    $to_vendor = $had_vendor && !$to_client;

    // What it is on the ticket: a client reply from the client or a CC; an agent's reply when it went to the client; a note
    // from an agent, a stranger, an automatic reply, or anything on a closed ticket - and from someone at the vendor, a note
    // marked as theirs, which the client never sees (functions/ticket_vendor.php)
    $type = in_array($who, ['contact', 'cc'], true) && $automatic !== 'auto-reply' && !$closed ? 'Client' : ($to_client ? 'Public' : 'Internal');
    $notes = [];
    if ($automatic === 'auto-reply') {
        $notes[] = 'An automatic reply - the ticket was not reopened';
    } elseif ($closed) {
        $notes[] = 'A reply to the ticket after it was closed - it was not reopened';
    }
    if ($forged !== '') {
        $notes[] = "Its sender checks failed: $forged - so it may not be from " . stripslashes($from_email) . ($closed || $automatic === 'auto-reply' ? '' : '. The ticket was not reopened')
            . ', nobody it copied in was added' . ($attachments ? ", and the email's " . count($attachments) . " attachment(s) were not added - it is in the mailbox's ITFlow folder" : '');
    } elseif ($stranger) {
        $notes[] = ($no_sender ? 'It has no sender address' : 'From someone who is not a contact, CC or agent') . ($closed || $automatic === 'auto-reply' ? '' : ' - the ticket was not reopened')
            . ($attachments ? ", and the email's " . count($attachments) . " attachment(s) were not added - it is in the mailbox's ITFlow folder" : '');
    }
    if ($notes) {
        $message = '<b>' . escapeHtml(implode('. ', $notes)) . '</b><br>' . $message;
    }
    $message_esc = mysqli_real_escape_string($mysqli, $message);
    if ($type === 'Internal') {
        $reply_by = $who === 'agent' ? $reply_by : 0;
    }

    // Who a client reply from someone who isn't a contact came from - there is no contact to name (4.2.7) - and who at the
    // vendor wrote theirs. To or from the vendor, it says so (4.8.1)
    $from_sql = '';
    if ((($type === 'Client' && $who === 'cc') || $who === 'vendor' || $stranger_kept) && ticketReplyFromReady()) {
        $from_sql = ", ticket_reply_from_name = " . ($from_name !== '' ? "'" . mysqli_real_escape_string($mysqli, mb_substr($from_name, 0, 200)) . "'" : 'NULL')
            . ", ticket_reply_from_email = '" . mysqli_real_escape_string($mysqli, mb_substr(stripslashes($from_email), 0, 255)) . "'";
    }
    if ($who === 'vendor' || $to_vendor) {
        $from_sql .= ticketReplyVendorSet();
    }
    if ($stranger_kept) {
        $from_sql .= ', ticket_reply_stranger = 1';
    }
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$message_esc', ticket_reply_type = '$type', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $reply_by$from_sql, ticket_reply_ticket_id = $ticket_id");
    $reply_id = mysqli_insert_id($mysqli);

    // In the ticket's conversation - the next email about it answers this one (functions/ticket_mail_thread.php)
    ticketMailKeepId($ticket_id, (string) ($email['message_id'] ?? ''));

    // The email's pictures kept as the ticket's files, not inside the reply (functions/ticket_pictures.php)
    ticketPicturesSaveReply($reply_id);

    // A stranger's email kept aside, for its files once an agent says who it is from (functions/ticket_stranger.php)
    if ($stranger_kept && $original_message_file && is_file("../uploads/tmp/$original_message_file")) {
        ticketStrangerHold($reply_id, "../uploads/tmp/$original_message_file");
    }
    // The vendor's own ticket number, from the subject of their email, when the ticket has none yet - their support desk's
    // first answer, often automatic, usually says it (functions/ticket_vendor.php)
    if ($who === 'vendor') {
        ticketVendorCaseFill($ticket_id, stripslashes($subject));
    }

    // Its attachments, and the email as it came - not a stranger's, nor an automatic reply's
    $ticket_dir = "../uploads/tickets/" . $ticket_id . "/";
    mkdirMissing($ticket_dir);
    $take_files = !$stranger && $automatic !== 'auto-reply';
    foreach ($take_files ? $attachments : [] as $attachment) {
        $att_name = $attachment['name'];
        $att_extension = strtolower(pathinfo($att_name, PATHINFO_EXTENSION));

        if (in_array($att_extension, $allowed_extensions)) {
            $att_saved_filename = md5(uniqid(rand(), true)) . '.' . $att_extension;
            $att_saved_path = $ticket_dir . $att_saved_filename;
            file_put_contents($att_saved_path, $attachment['content']);

            // Escaped once, and cut to the 255 characters the column holds
            $ticket_attachment_name_esc = escapeSql(mb_substr($att_name, 0, 255));
            $ticket_attachment_reference_name_esc = mysqli_real_escape_string($mysqli, escapeSql($att_saved_filename));
            mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = '$ticket_attachment_name_esc', ticket_attachment_reference_name = '$ticket_attachment_reference_name_esc', ticket_attachment_reply_id = $reply_id, ticket_attachment_ticket_id = $ticket_id");
        } else {
            $ticket_attachment_name_esc = mysqli_real_escape_string($mysqli, $att_name);
            logAudit("Ticket", "Edit", "Email parser: Blocked attachment $ticket_attachment_name_esc from $from_email_esc for ticket $ticket_reference_esc", $client_id, $ticket_id);
            $email['dropped'][] = ['name' => $att_name, 'why' => ticketMailFileTypeWhy($att_extension)];
        }
    }

    // The email as it came, kept with the reply as a new ticket keeps it - the reply line trims what
    // shows on the ticket, and The email as it arrived shows the rest (agent/modals/ticket/ticket_email_source.php)
    if ($take_files && $original_message_file && is_file("../uploads/tmp/$original_message_file")) {
        rename("../uploads/tmp/$original_message_file", $ticket_dir . $original_message_file);
        $original_message_file_esc = mysqli_real_escape_string($mysqli, $original_message_file);
        mysqli_query($mysqli, "INSERT INTO ticket_attachments SET ticket_attachment_name = 'Original-parsed-email.eml', ticket_attachment_reference_name = '$original_message_file_esc', ticket_attachment_reply_id = $reply_id, ticket_attachment_ticket_id = $ticket_id");
    }

    // The files that weren't added, said on the ticket - a stranger's and an automatic reply's are all left out, as their note says
    if ($take_files) {
        ticketMailFilesLeftOut($ticket_id, (array) ($email['dropped'] ?? []));
    }

    // An automatic reply - an out-of-office - is there to read, and that is all
    if ($automatic === 'auto-reply') {
        logTicketHistory($ticket_id, "$from_email_esc sent an automatic reply - kept as a note");
        return true;
    }

    // A closed ticket isn't reopened. The agent it was assigned to is told it is on it - or the admins, when nobody had it
    // (ticketNotifyOwner()) - and the client or CC that nobody will act on it: not a stranger (a guessed number would tell
    // them the ticket's subject), an agent, or anything automatic, whose answer would only be answered, and not more than
    // a few times an hour (functions/ticket_mail_auto.php)
    if ($closed) {
        $who_esc = $no_sender ? 'An email with no sender address' : $from_email_esc;
        ticketNotifyOwner(ticketRow($ticket_id), "Email parser: $who_esc replied to closed ticket $ticket_reference_esc - it is on the ticket as a note, and the ticket was not reopened");
        logTicketHistory($ticket_id, "$who_esc replied after it was closed - kept as a note");
        if (in_array($who, ['contact', 'cc'], true) && $automatic === '' && ticketMailAnswersLeft(stripslashes($from_email))) {
            ticketMailClosedReply($ticket_id, stripslashes($from_email), (string) ($email['message_id'] ?? ''));
        }
        return true;
    }

    if ($had_vendor && $automatic === '') {
        ticketVendorWaitStart($ticket_id);
    }
    if ($who === 'agent' && $to_client) {
        addReplyAgentToClient($ticket_id, $reply_id, $reply_by, $to_client, $ticket_status, $row);
        logAudit("Ticket", "Edit", "Email parser: Agent $from_email_esc replied to the client on ticket $ticket_reference_esc ($subject) by email", $client_id, $ticket_id);
        return true;
    }
    if ($who === 'agent') {
        logTicketHistory($ticket_id, "$from_email_esc (an agent) emailed" . ($to_vendor ? ' the vendor' : '') . " - added as their internal note");
        logAudit("Ticket", "Edit", "Email parser: Agent $from_email_esc added an internal note to ticket $ticket_reference_esc ($subject)", $client_id, $ticket_id);
        return true;
    }

    // The people the client or a CC also wrote to, or copied in, follow the ticket from now on - as
    // they would have in a conversation by email. Only from an email that answers one of the ticket's own
    // (threaded): anyone can put a number in a subject, and a From line from one of the client's contacts
    // is easily made up - that alone copied an outsider in on every reply after it. Never a stranger's
    // Those someone at the vendor copied in are the vendor's too, unless they are the client's contacts or at its domain (functions/ticket_vendor.php)
    if (!$stranger && !empty($email['threaded']) && ($added_ccs = ticketMailCopiedCcs($ticket_id, (array) ($email['copied'] ?? []), stripslashes($from_email), $who === 'vendor'))) {
        $vendor_ccs = ticketVendorCcEmails($ticket_id);
        foreach ([true, false] as $at_vendor) {
            $these = array_values(array_filter($added_ccs, function ($added) use ($vendor_ccs, $at_vendor) {
                return in_array(strtolower($added), $vendor_ccs, true) === $at_vendor;
            }));
            if ($these) {
                logTicketHistory($ticket_id, escapeSql(implode(', ', $these)) . " added as " . (count($these) === 1 ? 'a CC' : 'CCs') . ($at_vendor ? ' at the vendor' : '') . " - copied in on an email from $from_email_esc");
            }
        }
    }

    // The agent it is assigned to, with what they wrote - a stranger's as plain text
    $mail_reply = (string) getFieldById('ticket_replies', $reply_id, 'ticket_reply');
    if ($stranger) {
        $mail_reply = nl2br(escapeHtml(trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $mail_reply)), ENT_QUOTES, 'UTF-8'))));
    }
    ticketMailAssigneeReplied($ticket_id, 'email', $mail_reply, $who === 'vendor' ? "$by_name at the vendor" : $by_name);

    if ($forged !== '') {
        logTicketHistory($ticket_id, "An email that says it is from $from_email_esc failed its sender checks - kept as an internal note, the ticket was not reopened");
        logAudit("Ticket", "Edit", "Email parser: an email that says it is from $from_email_esc failed its sender checks (" . escapeSql($forged) . ") - kept as an internal note on ticket $ticket_reference_esc ($subject)", $client_id, $ticket_id);
        return true;
    }
    if ($stranger) {
        $stranger_esc = $no_sender ? 'An email with no sender address' : "$from_email_esc (not a contact, CC or agent)";
        logTicketHistory($ticket_id, "$stranger_esc emailed - kept as an internal note, the ticket was not reopened");
        logAudit("Ticket", "Edit", "Email parser: $stranger_esc emailed ticket $ticket_reference_esc ($subject) - kept as an internal note", $client_id, $ticket_id);
        return true;
    }

    // From someone at the vendor - their note, never passed on to the client (functions/ticket_vendor.php). It brings a ticket
    // waiting on someone back to Open, but a resolved one stays resolved (ticketStatusAfterVendorReply())
    if ($who === 'vendor') {
        $new_ticket_status = intval(ticketStatusAfterVendorReply($ticket_status));
        if ($new_ticket_status !== $ticket_status) {
            mysqli_query($mysqli, "UPDATE tickets SET ticket_status = $new_ticket_status WHERE ticket_id = $ticket_id LIMIT 1");
            syncTicketSlaClock($ticket_id);
        }
        // They answered - it no longer waits on them. Not from a no-reply address: that is their system saying it has the
        // email, not someone answering it
        $answered = !preg_match('/do[\W_]*not[\W_]*reply|no[\W_]*reply/i', $from_email) && ticketVendorWaitStop($ticket_id);
        logTicketHistory($ticket_id, "$from_email_esc (at the vendor) emailed - kept as a note from the vendor"
            . ($new_ticket_status !== $ticket_status ? ', moving the ticket to ' . escapeSql(getTicketStatusName($new_ticket_status)) : '')
            . ($answered ? ($new_ticket_status !== $ticket_status ? ', and ' : ', ') . 'no longer waiting on them' : ''));
        logAudit("Ticket", "Edit", "Email parser: Vendor CC $from_email_esc emailed ticket $ticket_reference_esc ($subject) - kept as a note from the vendor", $client_id, $ticket_id);
        triggerCustomAction('ticket_update', $ticket_id);
        return true;
    }

    // A client's reply goes on to the people following the ticket who weren't on the email - only one that answers an
    // email of the ticket's: a ticket number in a subject is all a forged email needs, and this would carry its words
    // to them from your own mailbox (ticketMailRelayClientReply()). Nothing automatic
    if (!empty($email['threaded']) && $automatic === '') {
        ticketMailRelayClientReply($ticket_id, $reply_id, $by_name, stripslashes($from_email), (array) ($email['had'] ?? []), (string) ($email['message_id'] ?? ''));
    }

    // Back to Open - unless it is in a status of your own set to stay put when the client replies (Scheduled, say)
    $new_ticket_status = ticketStatusAfterClientReply($ticket_status);
    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = $new_ticket_status, ticket_resolved_at = NULL WHERE ticket_id = $ticket_id AND ticket_client_id = $client_id LIMIT 1");
    // A resolved ticket's resolution clock runs again - an open one keeps its alerts, so a warning isn't sent twice
    if ($ticket_status === TICKET_STATUS_RESOLVED) {
        resetTicketResolutionSla($ticket_id);
    } else {
        syncTicketSlaClock($ticket_id);
    }

    // Only record the reopen when the ticket was not already open
    if ($ticket_status !== intval($new_ticket_status)) {
        logTicketHistory($ticket_id, "$from_email_esc replied by email, reopening the ticket");
    }

    logAudit("Ticket", "Edit", "Email parser: " . ($who === 'cc' ? 'CC' : 'Client contact') . " $from_email_esc updated ticket $ticket_reference_esc ($subject)", $client_id, $ticket_id);
    triggerCustomAction('ticket_reply_client', $ticket_id);
    return true;
}

/*
 * An agent's email to ticket $ticket_id that went to the client too - $to_client, the client's addresses it was to or
 * copied to (ticketMailClientAddresses()) - saved as their public reply, $reply_id. Nothing is sent: the client has it.
 * Kept with who it went to, as a reply sent from the ticket is; it is the ticket's first response; a New ticket is Open;
 * and one nobody had is theirs, as a reply from the ticket page makes it (Admin > Settings > Tickets).
 */
function addReplyAgentToClient($ticket_id, $reply_id, $user_id, array $to_client, $ticket_status, array $row) {
    global $mysqli;
    $ticket_id = intval($ticket_id);
    $user_id = intval($user_id);
    if (ticketReplyEmailReady()) {
        $to = array_map(function ($email) {
            return ['email' => $email, 'name' => ''];
        }, $to_client);
        mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_emailed = 1, ticket_reply_emailed_to = '" . escapeSql(json_encode($to, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "',
            ticket_reply_updated_at = ticket_reply_updated_at WHERE ticket_reply_id = " . intval($reply_id));
    }
    setTicketFirstResponse($ticket_id);

    $agent_name = (string) getFieldById('users', $user_id, 'user_name');
    logTicketHistory($ticket_id, escapeSql("$agent_name replied to " . implode(', ', $to_client) . " by email, the ticket's address copied in - added as their reply"));

    // As if from the ticket page, by the agent - so the history and audit log name them, and they aren't told of their own doing
    $session = [$GLOBALS['session_name'] ?? null, $GLOBALS['session_user_id'] ?? null];
    $GLOBALS['session_name'] = escapeSql($agent_name);
    $GLOBALS['session_user_id'] = $user_id;
    if (!intval($row['ticket_assigned_to'] ?? 0) && ticketReplyAssigns()) {
        ticketChangeAssignee($ticket_id, $user_id);
    } elseif (intval($ticket_status) === TICKET_STATUS_NEW) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . TICKET_STATUS_OPEN . " WHERE ticket_id = $ticket_id AND ticket_status = " . TICKET_STATUS_NEW);
        syncTicketSlaClock($ticket_id);
        logTicketHistory($ticket_id, escapeSql("$agent_name set the status to " . getTicketStatusName(TICKET_STATUS_OPEN)));
    }
    [$GLOBALS['session_name'], $GLOBALS['session_user_id']] = $session;

    triggerCustomAction('reply_reply_agent_public', $ticket_id);
}

/*
 * An email the parser took but couldn't make a ticket or reply from - kept for agents to sort (mailUnprocessedKeep(),
 * functions/mail_unprocessed.php), $why, and moved to the ITFlow folder ($folder) like the rest. One kept already - an
 * agent's ask that couldn't be done - waits again, saying why. When it can't be kept - before the 4.3.2 update, or the
 * copy can't be written - it is left flagged and unread in the mailbox, as it always was. Email that isn't ITFlow's -
 * from a stranger while unknown senders aren't let in - never gets here: it stays in the inbox, flagged.
 */
function mailUnprocessedLeave($message, $why, $folder) {
    $raw = (string) $message;
    $from = $message->from();
    $text = trim(preg_replace('/\s+/', ' ', (string) ($message->text() ?: strip_tags((string) $message->html()))));
    $date = $message->date();
    $meta = [
        'message_id' => ticketMailIdClean((string) $message->messageId()),
        'from_email' => (string) ($from?->email() ?? ''),
        'from_name' => (string) ($from?->name() ?? ''),
        'subject' => (string) ($message->subject() ?? ''),
        'received_at' => $date ? $date->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s') : '',
        'preview' => mb_substr($text, 0, 300),
    ];
    if ($message instanceof MailUnprocessedMessage) {
        mailUnprocessedKeep($raw, $meta, $why, $message->uid());
        return;
    }
    if (mailUnprocessedKeep($raw, $meta, $why)) {
        emailParserTake($message, $folder);
        return;
    }
    emailParserImap('flagging an email to leave it in the inbox', function () use ($message) {
        $message->markFlagged();
        $message->unmarkSeen();
    });
}

/*
 * The mail server dropped the connection and it couldn't be had again - saying at which step. The run stops taking
 * email from the mailbox: what is left in the inbox is for the next run, as nothing was done with it.
 */
class EmailParserConnectionLost extends \Exception {}

/** Whether an error is the connection to the mail server gone - closed (EOF), timed out, or no longer written to. */
function emailParserConnectionError(\Throwable $e): bool {
    return $e instanceof \DirectoryTree\ImapEngine\Exceptions\ImapConnectionException
        || $e instanceof \DirectoryTree\ImapEngine\Exceptions\ImapStreamException;
}

/**
 * A step on the mailbox, tried once more on a new connection when the mail server dropped this one. Some servers
 * close a connection now and then - DreamHost's, say - and unguarded the run ended with "Server closed the
 * connection (EOF)" and nothing about where, or, between two emails, put every email after it in Unprocessed Email.
 * $step says what it was doing, for the log. What $do gives; EmailParserConnectionLost when it can't connect again
 * or the new connection drops too. Microsoft 365 read through Graph has no connection to lose, and isn't tried again.
 */
function emailParserImap(string $step, callable $do) {
    global $mailbox, $inbox;
    try {
        return $do();
    } catch (\Throwable $e) {
        if (!emailParserConnectionError($e) || !($mailbox instanceof \DirectoryTree\ImapEngine\Mailbox)) {
            throw $e;
        }
        $first = $e->getMessage();
    }
    try {
        $mailbox->reconnect();
        if (isset($inbox)) {
            $mailbox->select($inbox, true);
        }
    } catch (\Throwable $e) {
        throw new EmailParserConnectionLost("The mail server closed the connection while $step ($first), and ITFlow couldn't connect again: " . $e->getMessage());
    }
    try {
        $done = $do();
    } catch (\Throwable $e) {
        if (emailParserConnectionError($e)) {
            throw new EmailParserConnectionLost("The mail server closed the connection while $step ($first), and again once ITFlow had connected again (" . $e->getMessage() . ")");
        }
        throw $e;
    }
    logApp("Cron-Email-Parser", "info", "The mail server closed the connection while $step ($first) - ITFlow connected again and carried on");
    return $done;
}

/** An email taken: marked read and moved to $folder, the ITFlow folder. */
function emailParserTake($message, $folder) {
    emailParserImap("moving an email to the $folder folder", function () use ($message, $folder) {
        $message->markSeen();
        $message->move($folder);
    });
}

/** An email left in the inbox, flagged so it isn't looked at again. */
function emailParserFlag($message) {
    emailParserImap('flagging an email to leave it in the inbox', function () use ($message) {
        $message->markFlagged();
    });
}

/** ------------------------------------------------------------------
 * OAuth helpers + provider guard
 * ------------------------------------------------------------------ */

// returns true if expires_at ('Y-m-d H:i:s') is in the past (or missing)
function tokenExpired(?string $expires_at): bool {
    if (empty($expires_at)) return true;
    $ts = strtotime($expires_at);
    if ($ts === false) return true;
    // refresh a little early (60s) to avoid race
    return ($ts - 60) <= time();
}

// very small form-encoded POST helper using curl
/**
 * Get a valid access token for Google Workspace IMAP via refresh token if needed.
 * Uses settings: config_mail_oauth_client_id / _client_secret / _refresh_token / _access_token / _access_token_expires_at
 * Updates globals if refreshed (so later logging can reflect it if you want to persist).
 */
function getGoogleAccessToken(string $username): ?string {
    // pull from global settings variables you already load
    global $mysqli,
           $config_mail_oauth_client_id,
           $config_mail_oauth_client_secret,
           $config_mail_oauth_refresh_token,
           $config_mail_oauth_access_token,
           $config_mail_oauth_access_token_expires_at;

    // If we have a not-expired token, use it
    if (!empty($config_mail_oauth_access_token) && !tokenExpired($config_mail_oauth_access_token_expires_at)) {
        return $config_mail_oauth_access_token;
    }

    // Need to refresh?
    if (empty($config_mail_oauth_client_id) || empty($config_mail_oauth_client_secret) || empty($config_mail_oauth_refresh_token)) {
        // Nothing we can do
        return null;
    }

    $resp = httpFormPost(
        'https://oauth2.googleapis.com/token',
        [
            'client_id'     => $config_mail_oauth_client_id,
            'client_secret' => $config_mail_oauth_client_secret,
            'refresh_token' => $config_mail_oauth_refresh_token,
            'grant_type'    => 'refresh_token',
        ]
    );

    if (!$resp['ok']) return null;

    $json = json_decode($resp['body'], true);
    if (!is_array($json) || empty($json['access_token'])) return null;

    // Calculate new expiry
    $expires_at = date('Y-m-d H:i:s', time() + (int)($json['expires_in'] ?? 3600));

    // Update in-memory globals (and persist to DB)
    $config_mail_oauth_access_token = $json['access_token'];
    $config_mail_oauth_access_token_expires_at = $expires_at;

    $exp_esc = mysqli_real_escape_string($mysqli, $config_mail_oauth_access_token_expires_at);
    // Sealed (functions/mail_secret.php)
    mysqli_query($mysqli, "UPDATE settings SET
        " . mailSecretSql('config_mail_oauth_access_token', $config_mail_oauth_access_token) . ",
        config_mail_oauth_access_token_expires_at = '{$exp_esc}'
        WHERE company_id = 1
    ");

    return $config_mail_oauth_access_token;
}

/**
 * Get a valid access token for Microsoft 365 IMAP via refresh token if needed.
 * Uses settings: config_mail_oauth_client_id / _client_secret / _tenant_id / _refresh_token / _access_token / _access_token_expires_at
 */
function getMicrosoftAccessToken(string $username): ?string {
    global $mysqli,
           $config_mail_oauth_client_id,
           $config_mail_oauth_client_secret,
           $config_mail_oauth_tenant_id,
           $config_mail_oauth_refresh_token,
           $config_mail_oauth_access_token,
           $config_mail_oauth_access_token_expires_at;

    if (!empty($config_mail_oauth_access_token) && !tokenExpired($config_mail_oauth_access_token_expires_at)) {
        return $config_mail_oauth_access_token;
    }

    if (empty($config_mail_oauth_client_id) || empty($config_mail_oauth_client_secret) || empty($config_mail_oauth_refresh_token) || empty($config_mail_oauth_tenant_id)) {
        return null;
    }

    $url = "https://login.microsoftonline.com/".rawurlencode($config_mail_oauth_tenant_id)."/oauth2/v2.0/token";

    $resp = httpFormPost($url, [
        'client_id'     => $config_mail_oauth_client_id,
        'client_secret' => $config_mail_oauth_client_secret,
        'refresh_token' => $config_mail_oauth_refresh_token,
        'grant_type'    => 'refresh_token',
        // Named, as the refresh token may last have been renewed for Graph (functions/mail_graph.php)
        'scope'         => MAIL_MICROSOFT_EXCHANGE_SCOPE,
    ]);

    if (!$resp['ok']) return null;

    $json = json_decode($resp['body'], true);
    if (!is_array($json) || empty($json['access_token'])) return null;

    $expires_at = date('Y-m-d H:i:s', time() + (int)($json['expires_in'] ?? 3600));

    $config_mail_oauth_access_token = $json['access_token'];
    $config_mail_oauth_access_token_expires_at = $expires_at;

    $exp_esc = mysqli_real_escape_string($mysqli, $config_mail_oauth_access_token_expires_at);
    // Sealed (functions/mail_secret.php)
    mysqli_query($mysqli, "UPDATE settings SET
        " . mailSecretSql('config_mail_oauth_access_token', $config_mail_oauth_access_token) . ",
        config_mail_oauth_access_token_expires_at = '{$exp_esc}'
        WHERE company_id = 1
    ");

    return $config_mail_oauth_access_token;
}

// Provider from settings (may be NULL/empty to disable IMAP polling)
$imap_provider = $config_imap_provider ?? '';
if ($imap_provider === null) $imap_provider = '';

if ($imap_provider === '') {
    // No mailbox to read isn't an error - Maintenance > Cron shows why it stopped, where an
    // App Logs entry every minute only buried the real ones
    cronJobStop("No mailbox is set up to read - see Admin > Settings > Mail");
}

/** ------------------------------------------------------------------
 * ImapEngine setup (supports Standard / Google OAuth / Microsoft OAuth)
 * ------------------------------------------------------------------ */
use DirectoryTree\ImapEngine\Mailbox;

$validate_cert = true;

// Defaults from settings (standard IMAP)
$host = $config_imap_host;
$port = (int)$config_imap_port;
$encr = !empty($config_imap_encryption) ? $config_imap_encryption : 'notls'; // 'ssl'|'tls'|'notls'
$user = $config_imap_username;
$pass = $config_imap_password;
$auth = 'plain'; // 'oauth' for OAuth providers
$graph_token = null; // Microsoft 365 read through Microsoft Graph (functions/mail_graph.php)

if ($imap_provider === 'google_oauth') {
    $host = 'imap.gmail.com';
    $port = 993;
    $encr = 'ssl';
    $auth = 'oauth';
    $pass = getGoogleAccessToken($user);
    if (empty($pass)) {
        logApp("Cron-Email-Parser", "error", "Google OAuth: no usable access token (check refresh token/client credentials).");
        cronJobStop('', 1);
    }
} elseif ($imap_provider === 'microsoft_oauth') {
    // Read through Microsoft Graph when the app has Mail.ReadWrite - no IMAP sign-in then
    try {
        $graph_token = mailGraphToken('Mail.ReadWrite');
    } catch (\Throwable $e) {
        logApp("Cron-Email-Parser", "error", "Microsoft Graph: " . $e->getMessage());
        cronJobStop('', 1);
    }
    if ($graph_token === null) {
        $host = 'outlook.office365.com';
        $port = 993;
        $encr = 'ssl';
        $auth = 'oauth';
        $pass = getMicrosoftAccessToken($user);
        if (empty($pass)) {
            logApp("Cron-Email-Parser", "error", "Microsoft OAuth: no usable access token (check refresh token/client credentials/tenant).");
            cronJobStop('', 1);
        }
    }
} else {
    // standard_imap (username/password)
    if (empty($host) || empty($port) || empty($user)) {
        logApp("Cron-Email-Parser", "error", "Standard IMAP: missing host/port/username.");
        cronJobStop('', 1);
    }
}

// Map Webklex-style encryption values to ImapEngine transports
// Webklex 'tls' = STARTTLS (port 143), ImapEngine 'tls' = implicit TLS, so translate
$encryption = match (strtolower($encr)) {
    'ssl'      => 'ssl',      // implicit TLS (993)
    'tls'      => 'starttls', // STARTTLS upgrade (143) - Webklex semantics
    'starttls' => 'starttls',
    default    => '',         // 'notls' / plain tcp
};

$mailbox = $graph_token !== null ? mailGraphMailbox($graph_token, (string) $user) : new Mailbox([
    'host'           => $host,
    'port'           => $port,
    'encryption'     => $encryption,
    'validate_cert'  => (bool)$validate_cert,
    'username'       => $user,            // full mailbox address (OAuth uses user as principal)
    'password'       => $pass,            // access token when $auth === 'oauth'
    'authentication' => $auth,            // 'oauth' or 'plain'
]);

try {
    $mailbox->connect();
} catch (\Throwable $e) {
    // A connection dropped as it was made, or Microsoft 365 too busy to answer, is tried once more, a moment
    // later - a password turned away isn't
    if (!emailParserConnectionError($e) && !mailGraphBusy($e)) {
        cronJobStop("Error connecting to the mail server: " . $e->getMessage() . "\n", 1);
    }
    sleep(2);
    try {
        $mailbox->disconnect();
        $mailbox->connect();
    } catch (\Throwable $e) {
        cronJobStop("Error connecting to the mail server: " . $e->getMessage() . "\n", 1);
    }
}

try {
    $inbox = emailParserImap('finding the inbox', function () use ($mailbox) {
        return $mailbox->inbox();
    });
} catch (EmailParserConnectionLost $e) {
    cronJobStop($e->getMessage(), 1);
}

// Resolve the processed-mail folder in a namespace-aware way.
// Most servers (Gmail, M365, Dovecot with an empty namespace prefix) allow
// root-level folders, so "ITFlow" is preferred. cPanel-style Dovecot uses a
// Maildir++ layout where the personal namespace prefix is "INBOX." - root
// CREATE fails there with "Client tried to access nonexistent namespace",
// and the folder must be addressed as "INBOX.ITFlow" (clients still display
// it as a top-level folder alongside Inbox).
$targetFolderName = 'ITFlow';
try {
    // INBOX always exists (RFC 3501) - use it to learn the hierarchy delimiter
    // (ImapEngine returns the literal string "NIL" for servers with a flat namespace)
    $delimiter = emailParserImap('finding the inbox', function () use ($mailbox) {
        return $mailbox->folders()->findOrFail('INBOX')->delimiter();
    });
    if ($delimiter === '' || strcasecmp($delimiter, 'NIL') === 0) {
        $delimiter = '.';
    }

    // Candidate paths, in order of preference
    $candidates = [
        $targetFolderName,                              // Root-level (empty namespace prefix)
        'INBOX' . $delimiter . $targetFolderName,       // INBOX-prefixed namespace (e.g. cPanel Dovecot)
    ];

    // Re-use the folder if it already exists at either location
    $targetFolder = null;
    foreach ($candidates as $candidate) {
        if ($targetFolder = emailParserImap("looking for the $candidate folder", function () use ($mailbox, $candidate) {
            return $mailbox->folders()->find($candidate);
        })) {
            $targetFolderPath = $candidate;
            break;
        }
    }

    // Otherwise create it, falling back to the namespace-prefixed path if the
    // server rejects root-level creation
    if (!$targetFolder) {
        $creation_errors = [];
        foreach ($candidates as $candidate) {
            try {
                $targetFolder = $mailbox->folders()->create($candidate);
                $targetFolderPath = $candidate;
                break;
            } catch (\Throwable $e) {
                $creation_errors[] = "[$candidate]: " . $e->getMessage();
            }
        }
        if (!$targetFolder) {
            throw new \Exception("CREATE rejected for all candidate paths - " . implode(' / ', $creation_errors));
        }

        // Subscribe to the newly created folder so it's visible in mail clients
        // that only display subscribed folders (common with Dovecot/Roundcube).
        // Non-fatal - some servers ignore or reject SUBSCRIBE entirely.
        try {
            $mailbox->connection()->subscribe(
                \DirectoryTree\ImapEngine\Support\Str::toImapUtf7($targetFolderPath)
            );
        } catch (\Throwable $e) {
            logApp("Cron-Email-Parser", "warning", "Created folder [$targetFolderPath] but could not subscribe to it: " . $e->getMessage());
        }
    }
} catch (EmailParserConnectionLost $e) {
    cronJobStop($e->getMessage(), 1);
} catch (\Throwable $e) {
    logApp("Cron-Email-Parser", "error", "Unable to find/create target folder [$targetFolderName]: " . $e->getMessage());
    cronJobStop('', 1);
}

// Fetch unseen messages (headers, body & flags; BODY.PEEK so they stay unread)
// unflagged() skips messages a previous run flagged for manual attention,
// so they aren't pointlessly re-processed every run forever
// A connection the mail server drops here is tried again once (emailParserImap()) - if it can't be had, the run stops,
// leaving the inbox as it is for the next one
try {
    $messages = emailParserImap('reading new email in the inbox', function () use ($inbox, $max_emails_per_run) {
        $found = $inbox->messages()
            ->withHeaders()
            ->withBody()
            ->withFlags()
            ->leaveUnread()
            ->unseen()
            ->unflagged()
            ->limit($max_emails_per_run)
            ->get();
        $found = is_array($found) ? $found : iterator_to_array($found, false);
        // Worked in the order they came in - ImapEngine hands back the newest it picked first (Graph's come in order)
        if ($inbox instanceof \DirectoryTree\ImapEngine\Folder) {
            usort($found, fn($a, $b) => $a->uid() <=> $b->uid());
        }
        return $found;
    });
} catch (EmailParserConnectionLost $e) {
    cronJobStop($e->getMessage(), 1);
}

// And mail someone opened before ITFlow got to it - Outlook marks an email read as it shows it, so one opened in
// the minute before this ran was never taken. Only what came in the last $read_mail_minutes: mail read before
// that - in a mailbox used by hand for years, or while this wasn't running - stays where it is. Taken mail leaves
// the inbox for the ITFlow folder, so nothing is taken twice. Newest first, as SINCE goes by whole days, in the mail
// server's time zone - a day besides is asked for, and by its time what is older is left
if (count($messages) < $max_emails_per_run) {
    $read_after = time() - $read_mail_minutes * 60;
    try {
        $read_messages = emailParserImap('reading email opened in the inbox', function () use ($inbox, $read_after, $max_emails_per_run, $messages) {
            $found = $inbox->messages()
                ->withHeaders()
                ->withBody()
                ->withFlags()
                ->leaveUnread()
                ->seen()
                ->unflagged()
                ->since(date('Y-m-d', $read_after - 86400))
                ->newest()
                ->limit($max_emails_per_run - count($messages))
                ->get();
            $found = is_array($found) ? $found : iterator_to_array($found, false);
            if ($inbox instanceof \DirectoryTree\ImapEngine\Folder) {
                usort($found, fn($a, $b) => $a->uid() <=> $b->uid());
            }
            return $found;
        });
    } catch (EmailParserConnectionLost $e) {
        cronJobStop($e->getMessage(), 1);
    }
    foreach ($read_messages as $read_message) {
        $read_date = $read_message->date();
        if ($read_date && $read_date->getTimestamp() >= $read_after) {
            $messages[] = $read_message;
        }
    }
}

// The email kept for agents to sort that one asked about (Tickets > Unprocessed Email, functions/mail_unprocessed.php) - made
// a ticket, added to one or tried again, taken from its copy as an email in the mailbox is
require_once "../functions/mail_unprocessed_message.php";
foreach (mailUnprocessedAsked(20) as $asked_row) {
    $asked_path = mailUnprocessedPath($asked_row['email_unprocessed_file']);
    if ($asked_path === '' || !is_file($asked_path)) {
        mailUnprocessedKeep('', [], 'Its copy is missing, so it can\'t be taken - it is in the mailbox\'s ITFlow folder', $asked_row['email_unprocessed_id']);
        continue;
    }
    $messages[] = new MailUnprocessedMessage($asked_row, (string) file_get_contents($asked_path));
}

// ITFlow's own addresses - mail from one of them is its own come back (emailOwnAddresses())
$own_addresses = emailOwnAddresses();

// Counters
$processed_count = 0;
$unprocessed_count = 0;

// Process messages - once the connection to the mail server is lost for good, only the copies agents asked about,
// which need no mail server; the rest stay in the inbox for the next run
$connection_lost = null;
foreach ($messages as $message) {
    if ($connection_lost && !($message instanceof MailUnprocessedMessage)) {
        continue;
    }
    try {
        $email_processed = false;

        // From - with no address, '': a stranger's, which nobody is answered at. It was itflow-guest@example.com, made the
        // ticket's CC and answered, each email failing in the mail queue
        $from_addr  = $message->from(); // ?Address
        $from_raw   = trim((string) ($from_addr?->email() ?? ''));
        $from_raw   = preg_match('/^[^@\s]+@[^@\s]+$/', $from_raw) ? $from_raw : '';
        $from_email = escapeSql($from_raw);
        $from_name  = escapeSql($from_addr?->name() ?: 'Unknown');

        $from_domain = $from_raw !== '' ? strtolower(substr($from_raw, strrpos($from_raw, "@") + 1)) : '';

        // Subject
        // ticket_subject holds 500 characters - a longer one failed the insert and the email was tried again every run
        $subject = escapeSql(mb_substr((string)$message->subject() ?: 'No Subject', 0, 500));

        // ITFlow's own email come back - a copy to a CC that is this mailbox, a notice sent to it. Taken, it would
        // go on the ticket as a note and reopen it, or raise a ticket that sends another, round and round. Never a ticket,
        // then - and when unknown senders aren't let in, only what ITFlow sent is moved: by its Message-ID
        // (emailMessageIdOurs()), or, where a mail relay gave it another, a ticket's number in its subject or a ticket's
        // email that it answers. A scanner emailing the mailbox as itself, or a note to self, stays in the inbox, flagged
        if (in_array(strtolower(stripslashes($from_email)), $own_addresses, true)) {
            if ($config_ticket_email_parse_unknown_senders || $message instanceof MailUnprocessedMessage || emailMessageIdOurs(ticketMailIdClean((string) $message->messageId()))
                || ticketMailSubjectTicket(stripslashes($subject))
                || ticketMailHeaderTicket((string) ($message->header('In-Reply-To')?->getRawValue() ?? ''), (string) ($message->header('References')?->getRawValue() ?? ''))) {
                // logApp() takes plain text and escapes it itself - $from_raw and the subject without its slashes, here and below
                logApp("Cron-Email-Parser", "info", "Email parser skipped an email from ITFlow's own address $from_raw (" . stripslashes($subject) . ") - mail it sent came back to this mailbox");
                $processed_count++;
                emailParserTake($message, $targetFolderPath);
            } else {
                $unprocessed_count++;
                emailParserFlag($message);
            }
            continue;
        }

        // What kind of email it is - a mail server's bounce, an automatic reply, or one sent by a system or a list - by its
        // headers (functions/ticket_mail_auto.php). A bounce is read now, whatever the settings: it is never a ticket and
        // never answered. It used to be read only with unknown senders on, as the last step, and an address with "mta",
        // "daemon" or "bounce" anywhere in it was taken for a mail server
        $headers = ticketMailHeaderMap($message);
        if (ticketMailIsBounce($headers, stripslashes($from_email))) {
            // With unknown senders not let in, one that isn't about ITFlow's email stays in the inbox, flagged (addBounce())
            if (addBounce($message, $headers, $from_email, $subject, $config_ticket_email_parse_unknown_senders || $message instanceof MailUnprocessedMessage)) {
                $processed_count++;
                emailParserTake($message, $targetFolderPath);
            } else {
                $unprocessed_count++;
                emailParserFlag($message);
            }
            continue;
        }

        // An ignored sender (Admin > Settings > Tickets > Email Rules, functions/mail_ignore.php) - set aside: no ticket, no reply on one, no
        // answer. Not an email an agent asked to make a ticket or add to one (Tickets > Unprocessed Email)
        $ignored = !($message instanceof MailUnprocessedMessage && in_array($message->asked(), ['ticket', 'reply'], true)) ? mailIgnoreFind($from_raw) : null;
        if ($ignored) {
            mailIgnoreHit($ignored['ignored_sender_id']);
            logApp("Cron-Email-Parser", "info", "Email parser set aside an email from $from_raw (" . stripslashes($subject) . ") - " . $ignored['ignored_sender_match'] . " is an ignored sender");
            $processed_count++;
            emailParserTake($message, $targetFolderPath);
            continue;
        }

        $automatic = ticketMailAutomaticKind($headers, stripslashes($subject));

        // Whether the mail server that took it found it forged - by SPF, DKIM and DMARC (ticketMailSenderCheck()). A From line can say
        // anyone: one that fails is a stranger's on a ticket, and makes no contact, adds no CCs and gets no answer
        $forged = ticketMailSenderCheck($headers);

        // Mail from an address that bounced before - it works again (functions/contact_bounce.php). Not when it was forged: it
        // was cleared before the check, so anyone could clear an address's mark by sending as it
        if ($forged === '' && $from_raw !== '') {
            contactBounceClearEmail($from_raw);
        }

        // Its Reply-To (ticketMailReplyTo()) - someone at the domain it is from that it was sent for, taken as from them; or a
        // website form's visitor, From the site: the one answered and made the ticket's CC ($answer), never a contact by it
        $via = '';
        $answer = null;
        $reply_addr = $message->replyTo();
        if ($reply_to = ticketMailReplyTo($reply_addr?->email(), $reply_addr?->name(), $from_raw)) {
            $via = $from_raw;
            if ($reply_to['same_domain']) {
                $from_raw = $reply_to['email'];
                $from_email = escapeSql($from_raw);
                $from_name = escapeSql($reply_to['name'] !== '' ? $reply_to['name'] : 'Unknown');
            } else {
                $answer = ['email' => escapeSql($reply_to['email']), 'name' => escapeSql($reply_to['name'] !== '' ? $reply_to['name'] : 'Unknown')];
            }
        }

        // The same email a second time - sent to two of your addresses that both land in this mailbox, say - is on its
        // ticket already, kept by its Message-ID (functions/ticket_mail_thread.php). Taken again, it was a second ticket
        $email_message_id = ticketMailIdClean((string) $message->messageId());
        if ($email_message_id !== '' && ($seen_ticket_id = ticketMailIdTicket($email_message_id))) {
            logApp("Cron-Email-Parser", "info", "Email parser skipped a second copy of an email from $from_raw (" . stripslashes($subject) . ") - it is on ticket ID $seen_ticket_id already");
            $processed_count++;
            if ($message instanceof MailUnprocessedMessage) {
                $message->ticket_id = intval($seen_ticket_id);
            }
            emailParserTake($message, $targetFolderPath);
            continue;
        }

        // Save original message as .eml (ImapEngine: raw headers + raw body)
        mkdirMissing('../uploads/tmp/');
        $original_message_file = "processed-eml-" . randomString(200) . ".eml";
        $raw_message = (string)$message; // head + body, CRLF separated
        file_put_contents("../uploads/tmp/{$original_message_file}", $raw_message);

        // Who else it was to or copied to (deduplicated, excluding the sender) - and not ITFlow's own addresses: this
        // mailbox CC'd beside a tech, added as one of the ticket's CCs, would get every email about it, each come back as a note
        $copied = array();
        $had = [strtolower(stripslashes($from_email))];
        foreach (array_merge($message->to(), $message->cc()) as $copied_addr) {
            $copied_mail = strtolower((string) $copied_addr->email());
            $had[] = $copied_mail;
            if ($copied_mail && $copied_mail !== strtolower($from_email) && !in_array($copied_mail, $copied) && !in_array($copied_mail, $own_addresses, true)) {
                $copied[] = $copied_mail;
            }
        }

        // Where it is in an email conversation - the Message-IDs it answers
        $in_reply_to = (string) ($message->header('In-Reply-To')?->getRawValue() ?? '');
        $references = (string) ($message->header('References')?->getRawValue() ?? '');
        $email = ['message_id' => $email_message_id, 'from_name' => $from_name, 'copied' => $copied, 'had' => array_values(array_unique(array_filter($had))), 'threaded' => false,
            'automatic' => $automatic, 'forged' => $forged, 'via' => $via];

        // Date (string)
        $dateObj = $message->date(); // ?CarbonInterface
        $date    = escapeSql($dateObj ? $dateObj->setTimezone(date_default_timezone_get())->format('Y-m-d H:i:s') : date('Y-m-d H:i:s'));

        // Body (prefer HTML)
        $message_body_html = $message->html();
        $message_body_text = $message->text();

        if (!empty($message_body_html)) {
            $message_body = $message_body_html;
        } elseif (!empty($message_body_text)) {
            $message_body = nl2br(htmlspecialchars($message_body_text));
        } else {
            // Final fallback - raw body
            $message_body = nl2br(htmlspecialchars($message->body()));
        }

        // Handle attachments (inline vs regular) - the ones too big to take named on the ticket ($dropped)
        $attachments = [];
        $dropped = [];
        foreach ($message->attachments() as $att) {
            $dispo   = strtolower((string)$att->contentDisposition());
            $cid     = $att->contentId();               // Content-ID (without <>)
            $content = $att->contents();                // binary
            $mime    = $att->contentType();
            $name    = $att->filename() ?: 'attachment';
            $size    = strlen($content);

            // Skip oversized attachments entirely
            if ($size > $max_attachment_bytes) {
                logApp("Cron-Email-Parser", "warning", "Email parser skipped oversized attachment $name (" . round($size / 1048576, 1) . " MB) from $from_raw (" . stripslashes($subject) . ")");
                $dropped[] = ['name' => $name, 'why' => round($size / 1048576, 1) . ' MB - over the ' . round($max_attachment_bytes / 1048576) . ' MB an emailed file may be'];
                continue;
            }

            // Embed small inline images as data URIs - made the ticket's files once the reply or ticket is saved
            // (ticketPicturesSaveReply()); oversized inline images fall through and are saved as regular attachments
            $is_inline = false;
            if ($dispo === 'inline' && $cid && $content !== '' && $size <= $max_inline_embed_bytes) {
                $cid_trim  = trim($cid, '<>');
                $dataUri   = "data:$mime;base64,".base64_encode($content);
                $message_body = str_replace(["cid:$cid_trim", "cid:<$cid_trim>"], $dataUri, $message_body);
                $is_inline = true;
            }

            if (!$is_inline && $content !== '') {
                $attachments[] = ['name' => $name, 'content' => $content, 'mime' => strtolower((string) $mime)];
            }
        }

        $email['dropped'] = $dropped;

        // What an agent asked for an email kept for them (Tickets > Unprocessed Email) - a ticket, or a reply on one - is all that
        // is done with it. Tried again, it goes the usual way. One that can't be done waits again, saying why ($asked_failed)
        $asked = $message instanceof MailUnprocessedMessage ? $message->asked() : '';
        $asked_only = in_array($asked, ['reply', 'ticket'], true);
        $asked_failed = '';
        if ($asked === 'reply') {
            $asked_ticket = ticketRow(intval($message->row['email_unprocessed_action_ticket_id']));
            if (!$asked_ticket) {
                $asked_failed = 'The ticket it was to go on is gone';
            } else {
                $asked_from = $answer ? stripslashes($answer['email']) : stripslashes($from_email);
                // The sender made a CC, so it is their reply - else a note from someone who isn't on the ticket
                if (intval($message->row['email_unprocessed_action_add']) && filter_var($asked_from, FILTER_VALIDATE_EMAIL)) {
                    ticketAddCcs(intval($asked_ticket['ticket_id']), [$asked_from]);
                }
                $email_processed = addReply($answer ? $answer['email'] : $from_email, $date, $subject, intval($asked_ticket['ticket_id']), $message_body, $attachments, $original_message_file, $email);
                $message->ticket_id = intval($asked_ticket['ticket_id']);
            }
        } elseif ($asked === 'ticket') {
            $asked_client_id = intval($message->row['email_unprocessed_action_client_id']);
            $asked_contact = intval($message->row['email_unprocessed_action_contact_id'])
                ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_email, contact_client_id FROM contacts WHERE contact_id = " . intval($message->row['email_unprocessed_action_contact_id']) . " AND contact_archived_at IS NULL"))
                : null;
            $asked_name = $answer ? $answer['name'] : $from_name;
            $asked_email = $answer ? $answer['email'] : $from_email;
            if ($asked_client_id && !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM clients WHERE client_id = $asked_client_id AND client_archived_at IS NULL"))) {
                $asked_failed = 'The client it was to go to is gone, or archived';
            } elseif ($asked_contact) {
                $email_processed = addTicket(intval($asked_contact['contact_id']), escapeSql($asked_contact['contact_name']), escapeSql($asked_contact['contact_email']), intval($asked_contact['contact_client_id']),
                    $date, $subject, $message_body, $attachments, $original_message_file, $email);
            } elseif ($asked_client_id && intval($message->row['email_unprocessed_action_add']) && stripslashes($asked_email) !== '') {
                // The sender made a contact at the client first - their name cut to the column's 200 characters, escaped once
                $new_contact_name = mysqli_real_escape_string($mysqli, rtrim(mb_substr(stripslashes($asked_name === 'Unknown' ? $asked_email : $asked_name), 0, 200)));
                mysqli_query($mysqli, "INSERT INTO contacts SET contact_name = '$new_contact_name', contact_email = '" . mysqli_real_escape_string($mysqli, mb_substr(stripslashes($asked_email), 0, 200)) . "',
                    contact_notes = 'Added from Unprocessed Email.', contact_client_id = $asked_client_id");
                $new_contact_id = intval(mysqli_insert_id($mysqli));
                logAudit("Contact", "Create", "Email parser: created contact $new_contact_name from an unprocessed email", $asked_client_id, $new_contact_id);
                triggerCustomAction('contact_create', $new_contact_id);
                $email_processed = addTicket($new_contact_id, $new_contact_name, mysqli_real_escape_string($mysqli, mb_substr(stripslashes($asked_email), 0, 200)), $asked_client_id,
                    $date, $subject, $message_body, $attachments, $original_message_file, $email);
            } else {
                $email_processed = addTicket(0, $asked_name, $asked_email, $asked_client_id, $date, $subject, $message_body, $attachments, $original_message_file, $email);
            }
        }

        // Where it goes - a reply on a ticket, a ticket, set aside or left - decided by ticketMailDecide()
        // (functions/ticket_mail_decide.php), the same steps Try an Email shows, and done here. An agent's email that forwards a
        // client's is read from the forwarded part (functions/ticket_mail_forward.php) and decided again, as the client's: it goes
        // to the client whose email it is, and what the agent wrote above it is their note on the ticket. Not a forged one - anyone
        // can write an agent's address in a From line - nor a reply to a ticket: an agent's email with a ticket's number is their
        // note on it, as always. A colleague's email forwarded is the agent's, as before
        $decision = null;
        $forward = null;
        if (!$asked_only) {
            // An out-of-office that answers an email ITFlow sent is ITFlow's to take, whoever it is from
            $answers_ours = false;
            if ($automatic === 'auto-reply') {
                foreach (ticketMailIdsIn($in_reply_to . ' ' . $references) as $answered_id) {
                    $answers_ours = $answers_ours || emailMessageIdOurs($answered_id);
                }
            }
            $facts = ['from' => $from_raw, 'from_name' => stripslashes($from_name), 'subject' => stripslashes($subject),
                'visitor' => $answer ? ['email' => stripslashes($answer['email']), 'name' => stripslashes($answer['name'])] : null,
                'thread_ticket_id' => ticketMailHeaderTicket($in_reply_to, $references), 'automatic' => $automatic, 'forged' => $forged,
                'answers_ours' => $answers_ours, 'unprocessed' => $message instanceof MailUnprocessedMessage];
            $decision = ticketMailDecide($facts);
            // Why an email that says it's forwarded isn't read as a forward, for whoever wonders why it wasn't the client's ticket
            $looks_forwarded = (bool) preg_match(TICKET_MAIL_FORWARD_ONLY, stripslashes($subject));
            if ($looks_forwarded && $decision['agent_why'] !== '') {
                logApp("Cron-Email-Parser", "warning", "Email parser didn't read an email from $from_raw (" . stripslashes($subject) . ") as a forward: " . $decision['agent_why']);
            }

            if ($decision['agent']) {
                $forward_agent = $decision['agent'];
                $forward = ticketMailForwarded(!empty($message_body_html) ? $message_body : '', (string) $message_body_text, stripslashes($subject), $attachments);
                $from_client = $forward && ticketMailForwardFromClient($forward['email']);
                if ($forward && !$from_client) {
                    logApp("Cron-Email-Parser", "info", "Email parser kept an email " . $forward_agent['user_name'] . " forwarded (" . stripslashes($subject) . ") as theirs - what it forwards is from " . $forward['email'] . ", one of your own addresses or agents, or at your own domain");
                } elseif (!$forward && $looks_forwarded) {
                    logApp("Cron-Email-Parser", "warning", "Email parser found no forwarded email it could read in one " . $forward_agent['user_name'] . " sent (" . stripslashes($subject) . "), so it's theirs - forward from Gmail, Outlook, Apple Mail or Thunderbird, or attach the client's email");
                }
                if ($from_client) {
                    logApp("Cron-Email-Parser", "info", "Email parser took an email " . $forward_agent['user_name'] . " forwarded (" . stripslashes($subject) . ") as from " . $forward['email']);
                    $from_raw = $forward['email'];
                    $from_email = escapeSql($from_raw);
                    $from_name = escapeSql($forward['name'] !== '' ? $forward['name'] : 'Unknown');
                    $from_domain = strtolower(substr($from_raw, strrpos($from_raw, '@') + 1));
                    $subject = escapeSql(mb_substr($forward['subject'], 0, 500));
                    if ($forward['html'] !== '') {
                        $message_body = $forward['html'];
                    }
                    $via = '';
                    $email['via'] = '';
                    $email['from_name'] = $from_name;
                    $email['forward'] = ['agent' => $forward_agent, 'note' => $forward['note'], 'copied' => $forward['copied'], 'copied_names' => $forward['copied_names']];
                    $decision = ticketMailDecide(['from' => $from_raw, 'from_name' => stripslashes($from_name), 'subject' => stripslashes($subject), 'forward' => $forward_agent] + $facts);
                } else {
                    $forward = null;
                }
            }
        }

        $route = $decision['route'] ?? null;
        if ($route && $route['gone']) {
            logApp("Cron-Email-Parser", "warning", "The email routing rule for " . $route['name'] . " names what isn't there any more - " . implode(', ', $route['gone']) . " - fix it in Admin > Settings > Tickets > Email Rules");
        }

        // 1-3. A reply on a ticket - in its conversation, with its number in the subject, or with almost the same subject as an
        // open ticket of theirs from the last week
        if ($decision && $decision['action'] === 'reply') {
            $email['threaded'] = $decision['by'] === 'thread';
            $email_processed = addReply($from_email, $date, $subject, $decision['ticket_id'], $message_body, $attachments, $original_message_file, $email);
        }

        // An out-of-office that answers no ticket - set aside: it isn't a ticket, and isn't answered
        if ($decision && $decision['action'] === 'set_aside') {
            logApp("Cron-Email-Parser", "info", "Email parser set aside an automatic reply from $from_raw (" . stripslashes($subject) . ") - it answers no ticket");
            $email_processed = true;
        }

        // 4-6. A ticket - a contact's, a routed client's, a new contact's at a client's domain, or nobody's - from its sender, or a
        // website form's visitor. Set up by its routing rule, saying on it which client the sender is a contact at as well
        if ($decision && $decision['action'] === 'ticket') {
            $client_id = intval($decision['client_id']);
            $set_up = [];
            if ($route) {
                $set_up['route'] = $route + ['quiet' => $decision['quiet']];
            }
            if ($decision['sender']) {
                $set_up['sender'] = $decision['sender'];
            }
            if ($decision['picked']) {
                $set_up['picked'] = $decision['picked'];
            }
            if ($answer) {
                $email_processed = addTicket(0, $answer['name'], $answer['email'], $client_id, $date, $subject, $message_body, $attachments, $original_message_file, $email + $set_up);
            } elseif ($decision['new_contact']) {
                // A new contact at the client whose domain it is - its name cut to the 200 characters the column holds, and escaped
                // once: $from_name and $from_email come SQL-escaped, and escaped again, an O'Brien was saved as O\'Brien
                $contact_name  = mysqli_real_escape_string($mysqli, rtrim(mb_substr(stripslashes($from_name), 0, 200)));
                $contact_email = $from_email;
                $contact_notes = $forward ? escapeSql('Added from an email ' . $email['forward']['agent']['user_name'] . ' forwarded.') : 'Added automatically via email parsing.';
                mysqli_query($mysqli, "INSERT INTO contacts SET contact_name = '$contact_name', contact_email = '$contact_email', contact_notes = '$contact_notes', contact_client_id = $client_id");
                $contact_id = mysqli_insert_id($mysqli);

                logAudit("Contact", "Create", "Email parser: created contact $contact_name", $client_id, $contact_id);
                triggerCustomAction('contact_create', $contact_id);

                $email_processed = addTicket($contact_id, $contact_name, $contact_email, $client_id, $date, $subject, $message_body, $attachments, $original_message_file, $email + $set_up);
            } elseif ($decision['contact']) {
                $contact = $decision['contact'];
                $email_processed = addTicket(intval($contact['contact_id']), escapeSql($contact['contact_name']), escapeSql($contact['contact_email']), $client_id, $date, $subject, $message_body,
                    $attachments, $original_message_file, $email + $set_up);
            } else {
                $email_processed = addTicket(0, $from_name, $from_email, $client_id, $date, $subject, $message_body, $attachments, $original_message_file, $email + $set_up);
            }

            // Almost the subject of another of the client's tickets, from someone else - linked as related
            if ($decision['similar'] && is_int($email_processed) && $email_processed > 0) {
                linkSimilarTicket($email_processed, intval($decision['similar']['ticket_id']), $decision['link_why']);
            }

            // A routing rule raised it - counted on its rule, with when
            if ($route && is_int($email_processed) && $email_processed > 0) {
                mailRouteHit($route['rule']['routing_rule_id']);
                logApp("Cron-Email-Parser", "info", "Email parser routed an email from $from_raw (" . stripslashes($subject) . ") by the rule for " . $route['name'] . " - " . mailRouteSummary($route));
            }
        }


        // Flag/move based on processing result
        if ($email_processed) {
            $processed_count++; // increment first so a move failure doesn't hide the success
            // One an agent asked about is sorted - on the ticket it went on
            if ($message instanceof MailUnprocessedMessage) {
                $message->ticket_id = intval(($email_message_id !== '' ? ticketMailIdTicket($email_message_id) : 0) ?: (is_int($email_processed) ? $email_processed : $message->ticket_id));
            }
            try {
                // Read, and moved to the top-level "ITFlow" folder
                emailParserTake($message, $targetFolderPath);
            } catch (EmailParserConnectionLost $e) {
                // Its ticket is made - left in the inbox, the next run finds it on its ticket by its Message-ID and moves it
                throw $e;
            } catch (\Throwable $e) {
                $subj = (string)$message->subject();
                $uid  = $message->uid();
                $path = $targetFolder->path();
                logApp(
                    "Cron-Email-Parser",
                    "warning",
                    "Move failed (subject=\"$subj\", uid=$uid) to [$path]: ".$e->getMessage()
                );
            }
        } else {
            // Not taken. From someone who isn't a contact, at a domain no client has (or not who it says) - their out-of-office
            // too - not ITFlow's: left in the inbox as it is, flagged so it isn't looked at again, for whoever reads the mailbox.
            // One that failed - kept for agents to sort (Tickets > Unprocessed Email), and out of the inbox like the rest
            $unprocessed_count++;
            $not_ours = false;
            if ($asked_failed !== '') {
                $why = $asked_failed;
            } elseif ($asked_only) {
                $why = 'It couldn\'t be ' . ($asked === 'reply' ? 'added to the ticket' : 'made a ticket') . ' - try again, or pick something else';
            } elseif ($decision && $decision['action'] === 'leave') {
                // Nobody's - a stranger's, or not who it says (ticketMailDecide())
                $why = $decision['why'];
                $not_ours = $decision['not_ours'];
            } else {
                $why = 'It couldn\'t be made a ticket';
            }
            if ($not_ours && !($message instanceof MailUnprocessedMessage)) {
                emailParserFlag($message);
            } else {
                mailUnprocessedLeave($message, $why, $targetFolderPath);
            }
        }

    } catch (EmailParserConnectionLost $e) {
        // Not the email's doing - it stays as it is in the inbox, not kept as one that couldn't be taken
        $connection_lost = $e;
    } catch (\Throwable $e) {
        // One bad message must not kill the whole run - kept for agents to sort, saying why, and on with the next
        $unprocessed_count++;
        logApp("Cron-Email-Parser", "warning", "Email parser failed to process message UID " . $message->uid() . ": " . $e->getMessage());
        try {
            mailUnprocessedLeave($message, 'It couldn\'t be taken: ' . $e->getMessage(), $targetFolderPath);
        } catch (\Throwable $e2) {
            // ignore
        }
    }

    // Cleanup temp .eml if still present (e.g., reply path)
    if (isset($original_message_file)) {
        $tmp_path = "../uploads/tmp/{$original_message_file}";
        if (file_exists($tmp_path)) { @unlink($tmp_path); }
        unset($original_message_file);
    }
}

// Expunge & disconnect
try {
    $inbox->expunge();
} catch (\Throwable $e) {
    // ignore
}
$mailbox->disconnect();

// Lost for good part way - what was done is done, and the run shows as failed, saying where
if ($connection_lost) {
    cronJobStop($connection_lost->getMessage() . ($processed_count ? " - $processed_count email" . ($processed_count === 1 ? '' : 's') . " taken before it, the rest" : ' - the email') . " left in the inbox for the next run", 1);
}

// Execution timing (optional)
$script_end_time = microtime(true);
$execution_time = $script_end_time - $script_start_time;
$execution_time_formatted = number_format($execution_time, 2);

// What the run did, for whoever runs it by hand - not App Logs, where it was an entry a minute
// while mail came in. Each email processed is a ticket or a reply; one that isn't is kept for agents to sort
// (Tickets > Unprocessed Email) - or left flagged and unread in the inbox before the 4.3.2 update - and one that failed
// outright was logged above
echo "Processed Emails: $processed_count\n";
echo "Unprocessed Emails: $unprocessed_count\n";
echo "Took $execution_time_formatted seconds\n";
