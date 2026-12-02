<?php

/*
 * ITFlow - Try an email (Admin > Settings > Tickets, Email to ticket): what the
 * Ticket Email Parser (cron/ticket_email_parser.php) would do with an email from
 * this address with this subject - without doing any of it. It asks the same
 * questions in the same order, against the same records:
 *
 *   0. ITFlow's own email come back (emailOwnAddresses()) is skipped - anything else from one of those addresses is left
 *      in the inbox when unknown senders aren't let in;
 *   -  a mail server's bounce (ticketMailIsBounce() - here, by its address alone) is read as one,
 *      whatever the settings - never a ticket;
 *   -  an ignored sender (mailIgnoreFind(), functions/mail_ignore.php) is set aside;
 *   1. an automatic reply (out of office) is a note on the ticket it answers, or set aside;
 *   -  an email answering one of a ticket's emails, by its In-Reply-To or
 *      References - a reply on that ticket, whatever its subject. An email
 *      typed in here has no such headers, so this says so and goes on;
 *   2. a ticket number in [brackets] in the subject, with the prefix that
 *      ticket was given (ticketMailSubjectTicket()) - a reply on that ticket,
 *      as whoever sent it is to the ticket (its contact or another of the
 *      client's, an agent, a CC, or a stranger), or a closed one turned away;
 *   -  a client's email an agent forwarded is read as from the client it forwards (ticketMailForwarded()) - only
 *      said here, where there is no email to read;
 *   -  an email routing rule (mailRouteFor(), functions/mail_route.php) sets the ticket up, and the client it is for
 *      over the sender's contact or domain;
 *   3. a subject almost the same as an open ticket of the sender's client from
 *      the last 7 days - a reply on that ticket from its contact or a CC, and
 *      from anyone else at the client a new ticket linked to it as related;
 *   4. a contact's address - a new ticket for their client: at more than one client, the one whose
 *      domain it is, else where they last raised a ticket (ticketMailSenderContact());
 *   5. an address at a client's domain - a new contact, and a ticket;
 *   6. anyone else - a ticket with no client when unknown senders are let in,
 *      else left in the inbox, flagged.
 *
 * Kept in step with the parser by hand - change one, change the other. A Reply-To (ticketMailReplyTo())
 * can't be typed in here.
 */

/*
 * The steps it went through, each [question, answer], and where it ended up:
 * ['steps', 'outcome' => [icon, tone, title, text]]. $auto_reply is the email
 * saying it is an automatic reply (Auto-Submitted: auto-replied, and the others
 * ticketMailAutomaticKind() reads).
 */
function ticketMailTry($from_email, $subject, $auto_reply = false) {
    global $mysqli, $config_ticket_email_parse, $config_ticket_email_parse_unknown_senders, $config_ticket_prefix;

    $from_email = strtolower(trim((string) $from_email));
    $subject = mb_substr(trim((string) $subject) !== '' ? trim((string) $subject) : 'No Subject', 0, 500);
    $from_sql = escapeSql($from_email);
    $domain = substr(strrchr($from_email, '@') ?: '', 1);
    $steps = [];
    $end = function ($icon, $tone, $title, $text = '') use (&$steps) {
        return ['steps' => $steps, 'outcome' => [$icon, $tone, $title, $text]];
    };

    if (!$config_ticket_email_parse) {
        return $end('fa-power-off', 'secondary', 'Nothing - the mailbox isn\'t read', 'Email to ticket is off, so the parser leaves the mailbox alone.');
    }

    if (emailOwnAddress($from_email)) {
        $steps[] = ['From one of ITFlow\'s own addresses?', 'Yes'];
        return $end('fa-sync-alt', 'secondary', 'Never a ticket', 'ITFlow\'s own email come back - a copy to this mailbox, or a notice sent to it - is moved to the ITFlow folder: taken, it would reopen the ticket, or raise one that sends another. '
            . ($config_ticket_email_parse_unknown_senders ? 'So is anything else from the address.' : 'Anything else from the address - a scanner emailing the mailbox as itself, a note to self - is left in the inbox, flagged.'));
    }
    $steps[] = ['From one of ITFlow\'s own addresses?', 'No'];

    // A mail server's bounce - here by its address, as an email typed in has no headers or report in it
    if (ticketMailBounceSender($from_email)) {
        $steps[] = ['A mail server saying an email couldn\'t be delivered?', 'Yes - from ' . $from_email];
        return $end('fa-envelope-open-text', 'info', 'Read as a bounce',
            'Never a ticket, and never answered - whatever the settings. The contacts with the address it failed for are marked Email bounced, the ticket the email was about gets a note, and the agent it is assigned to gets a notice - the admins, when nobody has it. A notice that an email is only delayed is set aside.'
            . ($config_ticket_email_parse_unknown_senders ? '' : ' One that isn\'t about a ticket, an email ITFlow sent or a contact - for an email someone sent from the mailbox by hand - is left in the inbox, flagged.'));
    }
    $steps[] = ['A mail server saying an email couldn\'t be delivered?', 'No'];

    // An ignored sender (Admin > Ignored Senders, functions/mail_ignore.php)
    if (mailIgnoreReady()) {
        $ignored = mailIgnoreFind($from_email);
        if ($ignored) {
            $steps[] = ['An ignored sender?', 'Yes - ' . $ignored['ignored_sender_match']];
            return $end('fa-eye-slash', 'secondary', 'Set aside - an ignored sender',
                'No ticket, no reply on one and no answer - it is moved to the ITFlow folder. Admin > Ignored Senders has the rule.');
        }
        $steps[] = ['An ignored sender?', 'No'];
    }

    if ($auto_reply) {
        $steps[] = ['An automatic reply?', 'Yes'];
        $answered = ticketMailSubjectTicket($subject);
        if ($answered) {
            return $end('fa-robot', 'secondary', 'An internal note on ' . $answered['reference'],
                'Out-of-office and other automatic replies go on the ticket they answer as a note, to read - it isn\'t reopened, nothing is passed on, and nobody is answered, so two systems can\'t answer each other forever.');
        }
        // A stranger's, with unknown senders not let in: ITFlow's only when it answers an email ITFlow sent - by its headers
        $auto_known = $config_ticket_email_parse_unknown_senders || ticketMailSenderContact($from_email, $domain)['contact']
            || ($domain !== '' && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM domains WHERE domain_name = '" . escapeSql($domain) . "' AND domain_archived_at IS NULL LIMIT 1")));
        if (!$auto_known) {
            return $end('fa-inbox', 'warning', 'Left in the inbox - unless it answers an email ITFlow sent',
                'It answers no ticket, and is from someone who isn\'t a contact, at a domain no client has. One answering an email ITFlow sent - an invoice, say - is moved to the ITFlow folder; an out-of-office to an email someone sent from the mailbox by hand stays in the inbox, flagged.');
        }
        return $end('fa-forward', 'secondary', 'Set aside',
            'It answers no ticket, so it is moved to the ITFlow folder without one, and isn\'t answered.');
    }
    $steps[] = ['An automatic reply?', 'No'];

    // A reply to one of a ticket's emails - by its headers, which an email typed in here hasn't got
    $steps[] = ['A reply to one of a ticket\'s emails?', 'Not known here - an email answering one is matched by its headers first, whatever its subject says'];

    // 2. A ticket number in the subject, with the prefix that ticket was given
    $numbered = ticketMailSubjectTicket($subject);
    if ($numbered) {
        $steps[] = ['A ticket number in the subject?', 'Yes - ' . $numbered['reference']];
        return ['steps' => $steps, 'outcome' => ticketMailTryReply($from_email, $numbered['ticket_id'])];
    }
    $steps[] = ['A ticket number in the subject?', preg_match('/\[[^\[\]\s]{0,40}\d\]/', $subject)
        ? 'No - there is no ticket with the number in brackets, so it carries on'
        : 'No - it would be [' . $config_ticket_prefix . '123] somewhere in it'];

    // An agent's: a client's email they forward is read as from the client - said, as there is no email here to read
    if ($forward_agent = ticketMailForwardAgent($from_email)) {
        $steps[] = ['From one of your agents?', 'Yes - ' . $forward_agent['user_name'] . '. A client\'s email they forward to the mailbox is read as from the client: its sender, subject and text go the steps below,'
            . ' and what ' . $forward_agent['user_name'] . ' wrote above it is their internal note on the ticket. One from someone who isn\'t a client\'s is a ticket with no client even when tickets from unknown senders are off, and they aren\'t answered or copied in. Anything else from them goes on as from them'];
    }

    // An email routing rule (Admin > Email Routing)
    $route = mailRouteFor($from_email, $subject);
    if (mailRouteReady()) {
        $steps[] = ['An email routing rule?', $route ? 'Yes - ' . $route['name'] . ': ' . mailRouteSummary($route) . ($route['gone'] ? ' - but ' . implode(', ', $route['gone']) : '') : 'No'];
    }

    // The sender: a contact - at the client whose domain it is, when they are one at more than one - or the client whose domain it is
    $picked = ticketMailSenderContact($from_email, $domain);
    $contact = $picked['contact'];
    $domain_row = $domain !== '' ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT domain_client_id, domain_name, client_name FROM domains
        LEFT JOIN clients ON client_id = domain_client_id WHERE domain_name = '" . escapeSql($domain) . "' AND domain_archived_at IS NULL LIMIT 1")) : null;
    if ($domain_row && $domain_row['domain_name'] !== $domain) {
        $domain_row = null;
    }

    // Routed to a client - the rule's contact, else the sender as one of that client's contacts, else none
    $route_client = $route && $route['client'] ? $route['client'] : null;
    if ($route_client) {
        $picked = ['contact' => null, 'others' => [], 'why' => ''];
        $domain_row = null;
        $contact = $route['contact'] ? $route['contact'] + ['client_name' => $route_client['client_name']] : (mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_id, contact_name, contact_email, contact_client_id, client_name
            FROM contacts LEFT JOIN clients ON client_id = contact_client_id WHERE contact_client_id = " . intval($route_client['client_id']) . " AND contact_email = '$from_sql' AND contact_archived_at IS NULL LIMIT 1")) ?: null);
    }
    // Its sender answered only as the ticket's contact
    $route_quiet = $route && !(($contact && strtolower((string) $contact['contact_email']) === $from_email) || $domain_row);
    $route_text = $route ? ticketMailTryRoute($route, $route_quiet) : '';

    // 3. Almost the same subject as an open ticket of theirs from the last week - a reply from its contact or a CC; from
    // anyone else at the client, a ticket of its own linked to it
    $client_id = $route_client ? intval($route_client['client_id']) : ($contact ? intval($contact['contact_client_id']) : ($domain_row ? intval($domain_row['domain_client_id']) : 0));
    $similar = null;
    if (strlen(escapeSql($subject)) > 10 && $client_id) {
        $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_contact_id FROM tickets WHERE ticket_client_id = $client_id AND ticket_resolved_at IS NULL
            AND ticket_created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
        while ($row = mysqli_fetch_assoc($sql)) {
            similar_text(strtolower(escapeSql($subject)), strtolower($row['ticket_subject']), $percent);
            if ($percent >= 95) {
                $similar = $row;
                break;
            }
        }
    }
    $linked = '';
    if ($similar) {
        $theirs = !$route_quiet && (($contact && intval($contact['contact_id']) === intval($similar['ticket_contact_id']))
            || mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM ticket_ccs WHERE ticket_cc_ticket_id = " . intval($similar['ticket_id']) . " AND ticket_cc_email = '$from_sql' LIMIT 1")));
        if ($theirs && ($reply = ticketMailTryReply($from_email, intval($similar['ticket_id'])))) {
            $steps[] = ['The same subject as an open ticket of theirs from the last week?', 'Yes - ' . ticketReference($similar)];
            return ['steps' => $steps, 'outcome' => $reply];
        }
        $steps[] = ['The same subject as an open ticket of theirs from the last week?', 'Yes - ' . ticketReference($similar) . ', but someone else\'s, so it carries on'];
        $linked = ' It is linked to ' . ticketReference($similar) . ' as related, as its subject is almost the same, in case it is the same thing.';
    } else {
        $steps[] = ['The same subject as an open ticket of theirs from the last week?', $client_id ? 'No' : 'No - they aren\'t a client\'s'];
    }

    // Routed to a client: its ticket, whoever the sender is
    if ($route_client) {
        $contact_text = $contact ? (strtolower((string) $contact['contact_email']) === $from_email ? 'From ' . $contact['contact_name'] . ', its contact. ' : 'From ' . $from_email . ', with ' . $contact['contact_name'] . ' as its contact. ')
            : 'From ' . $from_email . ', with no contact - they aren\'t one of ' . $route_client['client_name'] . '\'s. ';
        return ['steps' => $steps, 'outcome' => ['fa-route', 'success', 'A new ticket for ' . $route_client['client_name'],
            $contact_text . 'The subject is its subject and the email its details. ' . $route_text . ($route_quiet ? '' : ' ' . ticketMailTryNoReply($from_email)) . $linked]];
    }

    // 4. A contact
    if ($contact) {
        $others = $picked['others'] ? ' - and at ' . implode(', ', $picked['others']) . ' too, so it goes to ' . ($contact['client_name'] ?? 'no client') . ', ' . $picked['why'] : '';
        $steps[] = ['A contact\'s address?', 'Yes - ' . $contact['contact_name'] . ($contact['client_name'] !== null ? ', ' . $contact['client_name'] : '') . $others];
        return ['steps' => $steps, 'outcome' => ['fa-plus-circle', 'success', 'A new ticket for ' . ($contact['client_name'] ?? 'no client'),
            'From ' . $contact['contact_name'] . ', with the subject as its subject and the email as its details. ' . ($picked['others'] ? 'A note on it names the other clients they are a contact at. ' : '')
            . ($route_text !== '' ? $route_text . ' ' : '') . ticketMailTryNoReply($from_email) . $linked]];
    }
    $steps[] = ['A contact\'s address?', 'No'];

    // 5. A client's domain
    if ($domain_row) {
        $steps[] = ['At a client\'s domain?', 'Yes - ' . $domain . ', ' . $domain_row['client_name']];
        return ['steps' => $steps, 'outcome' => ['fa-plus-circle', 'success', 'A new contact and ticket for ' . $domain_row['client_name'],
            'The sender is added as a contact of ' . $domain_row['client_name'] . ' with the name in their email, and the ticket is theirs. ' . ($route_text !== '' ? $route_text . ' ' : '') . ticketMailTryNoReply($from_email) . $linked]];
    }
    $steps[] = ['At a client\'s domain?', $domain !== '' ? 'No - no client has ' . $domain : 'No'];

    // 6. Anyone else - a routing rule takes theirs whatever the setting
    if ($route) {
        return ['steps' => $steps, 'outcome' => ['fa-route', 'success', 'A new ticket with no client',
            'The routing rule takes it even with tickets from unknown senders ' . ($config_ticket_email_parse_unknown_senders ? 'on' : 'off') . ' - open for an agent to give it a client. ' . $route_text]];
    }
    if (!$config_ticket_email_parse_unknown_senders) {
        $steps[] = ['Tickets from unknown senders?', 'Off'];
        return ['steps' => $steps, 'outcome' => ['fa-inbox', 'warning', 'Left in the inbox',
            'ITFlow leaves it in the mailbox\'s inbox, flagged, and doesn\'t look at it again. Make the sender a contact, add their domain to a client, or turn on From unknown senders too, to have email like it taken - and clear the flag on one already there to have it taken as well.']];
    }
    $steps[] = ['Tickets from unknown senders?', 'On'];
    return ['steps' => $steps, 'outcome' => ['fa-plus-circle', 'success', 'A new ticket with no client',
        'Open for an agent to give it a client. The sender is added as a CC, so replies reach them. ' . ticketMailTryNoReply($from_email, true)]];
}

/*
 * What a routing rule does to the ticket, as sentences - how it is set up (its own, else its template's), and with $quiet
 * that nobody at the client is emailed. Raw text.
 */
function ticketMailTryRoute(array $route, $quiet) {
    global $config_ticket_default_billable;
    [$priority, $category_id, $assigned_to] = mailRouteTicketFields($route, $config_ticket_default_billable);
    $agent = $assigned_to ? (string) (getFieldById('users', $assigned_to, 'user_name') ?? '') : '';
    $category = $category_id ? (string) (getFieldById('categories', $category_id, 'category_name') ?? '') : '';
    $text = 'The routing rule makes it ' . $priority . ' priority' . ($category !== '' ? ", in $category" : '') . ($agent !== '' ? ", and assigns it to $agent, who is told - so it starts Open" : '') . '.';
    if ($route['template']) {
        $text .= ' Template ' . $route['template']['ticket_template_name'] . ' adds its tasks, tags and due time.';
    }
    if ($quiet) {
        $text .= ' The sender isn\'t its contact, so nobody at the client is emailed that it is a ticket, and the sender isn\'t copied in on its replies.';
    }
    return $text;
}

/*
 * What a reply by email to ticket $ticket_id from $from_email would do (addReply()
 * in the parser) - [icon, tone, title, text] - or null when there is no such ticket.
 */
function ticketMailTryReply($from_email, $ticket_id) {
    global $mysqli;
    $from_sql = escapeSql($from_email);
    $ticket = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_status, ticket_client_id, contact_email, contact_name, client_name
        FROM tickets LEFT JOIN contacts ON contact_id = ticket_contact_id LEFT JOIN clients ON client_id = ticket_client_id
        WHERE ticket_id = " . intval($ticket_id) . " LIMIT 1"));
    if (!$ticket) {
        return null;
    }
    $reference = ticketReference($ticket);
    $on = $reference . ' - ' . $ticket['ticket_subject'] . ($ticket['client_name'] !== null ? ' (' . $ticket['client_name'] . ')' : '');
    $client_id = intval($ticket['ticket_client_id']);
    $known = (strtolower((string) $ticket['contact_email']) === $from_email && $from_email !== '')
        || ($client_id && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM contacts WHERE contact_email = '$from_sql' AND contact_client_id = $client_id AND contact_archived_at IS NULL LIMIT 1")))
        || mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM ticket_ccs WHERE ticket_cc_ticket_id = " . intval($ticket['ticket_id']) . " AND ticket_cc_email = '$from_sql' LIMIT 1"));
    if (intval($ticket['ticket_status']) === TICKET_STATUS_CLOSED) {
        return ['fa-ban', 'warning', "A note on $reference - it is closed",
            'Closed tickets aren\'t reopened by email: it is kept on the ticket as an internal note, and the agent it was assigned to gets a notice - the admins, when nobody had it'
            . ($known ? '. The sender is told it is closed, and how to raise a new ticket.' : '. The sender isn\'t a contact or CC, so nobody is told - a guessed number would tell them its subject.')];
    }
    $reopens = ticketMailTryReopens($ticket['ticket_status']);
    if (strtolower((string) $ticket['contact_email']) === $from_email && $from_email !== '') {
        return ['fa-reply', 'success', "A reply on $on", 'From its contact, ' . $ticket['contact_name'] . ', as the client\'s reply. ' . $reopens];
    }
    $other = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT contact_name FROM contacts WHERE contact_email = '$from_sql' AND contact_client_id = $client_id LIMIT 1"));
    if ($other) {
        return ['fa-reply', 'success', "A reply on $on", 'From ' . $other['contact_name'] . ', another of the client\'s contacts, as the client\'s reply. ' . $reopens];
    }
    $agent = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_name FROM users WHERE user_email = '$from_sql' AND user_type = 1 AND user_status = 1 AND user_archived_at IS NULL LIMIT 1"));
    if ($agent) {
        return ['fa-sticky-note', 'info', "An internal note on $on", 'From ' . $agent['user_name'] . ', one of your agents - as their own note. Nothing is reopened. When the email went to the client too - a reply to all on their email - it is their reply to the client instead, and the ticket\'s first response.'];
    }
    $cc = mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM ticket_ccs WHERE ticket_cc_ticket_id = " . intval($ticket['ticket_id']) . " AND ticket_cc_email = '$from_sql' LIMIT 1"));
    if ($cc) {
        return ['fa-reply', 'success', "A reply on $on", 'From one of its CCs, as the client\'s reply. ' . $reopens];
    }
    return ['fa-user-secret', 'warning', "An internal note on $on, with a warning",
        'From someone who isn\'t a contact, a CC or an agent - anyone can put a ticket number in a subject - so it is kept as a note marked as from a stranger, the ticket isn\'t reopened, and its attachments aren\'t added.'];
}

/** What a client's reply by email does to the ticket's status, as a sentence. */
function ticketMailTryReopens($status) {
    global $mysqli;
    $status = intval($status);
    $after = intval(ticketStatusAfterClientReply($status));
    if ($after === $status) {
        return 'It stays ' . ticketMailTryStatusName($status) . '.';
    }
    return 'It goes from ' . ticketMailTryStatusName($status) . ' to ' . ticketMailTryStatusName($after) . ($status === TICKET_STATUS_RESOLVED ? ', and its resolution clock runs again' : '') . '.';
}

function ticketMailTryStatusName($status_id) {
    global $mysqli;
    $row = mysqli_fetch_row(mysqli_query($mysqli, "SELECT ticket_status_name FROM ticket_statuses WHERE ticket_status_id = " . intval($status_id)));
    return $row ? $row[0] : 'status ' . intval($status_id);
}

/*
 * Whether the sender is emailed the new ticket - not a no-reply address, and only while that email is on. $stranger:
 * not a contact, so without their own subject or the ticket's link.
 */
function ticketMailTryNoReply($from_email, $stranger = false) {
    global $config_ticket_client_general_notifications;
    if (preg_match("/do[\W_]*not[\W_]*reply|no[\W_]*reply/i", $from_email)) {
        return 'It\'s a no-reply address, so nobody is emailed back.';
    }
    if (intval($config_ticket_client_general_notifications) !== 1) {
        return 'Emails to clients about new tickets are off, so they aren\'t emailed.';
    }
    return $stranger ? 'They\'re emailed its number - not its subject or a link to it, as anyone can send an email as someone else.' : 'They\'re emailed its number.';
}
