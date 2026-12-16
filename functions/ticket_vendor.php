<?php

/*
 * ITFlow - vendor CCs: someone at a vendor copied in on a ticket (database 4.8.1, ticket_ccs.ticket_cc_vendor).
 *
 * Copied in as the client's people are, a vendor's engineer got every email the client did - opened, booked,
 * resolved, closed - each with the link that opens the ticket without signing in, and the conversation so far; and
 * what they wrote back was the client's reply, passed on to the contact and the other CCs and shown in the portal.
 * A vendor CC is kept apart:
 *
 *   -  none of the client's emails about the ticket go to them (ticketMailSend()), nor a client's reply passed on
 *      (ticketMailRelayClientReply()), nor the link to it (ticketMailCcsAdded());
 *   -  an agent's email reply reaches them only when they are in its To line, where they don't start out
 *      (ticketReplyRecipients(), group 'vendor'), and in an email of its own: the agent's words, without the link to
 *      the ticket or its conversation (ticketEmailContent()'s 'vendor'). One that went to vendor CCs alone is an
 *      internal note, marked as the vendor's (ticket_replies.ticket_reply_vendor) - the client never sees it;
 *   -  what they email back is an internal note from the vendor, with its files - never passed on or shown to the
 *      client - and the agent is told. It moves a ticket waiting on someone back to Open, but doesn't reopen a resolved
 *      one (addReply(), cron/ticket_email_parser.php);
 *   -  the people they copy in are vendor CCs too, unless they are the client's contacts or at the client's domain; and
 *      someone the client copies in at a vendor CC's own domain, or the ticket's vendor's, is one (ticketCcVendorGuess()).
 *
 * An agent moves a CC between the client's people and the vendor's beside it on the ticket page (vendor_ticket_cc,
 * agent/post/ticket.php), and the API's ticket_ccs/create.php takes ticket_cc_vendor.
 */

/** Whether the 4.8.1 update has run - ticket_ccs.ticket_cc_vendor and ticket_replies.ticket_reply_vendor. */
function ticketVendorCcsReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.8.1', '>=');
    }
    return $ready;
}

/** " AND ticket_cc_vendor = 0" - the client's CCs only - for a query on ticket_ccs; nothing before the 4.8.1 update. */
function ticketCcClientSql() {
    return ticketVendorCcsReady() ? ' AND ticket_cc_vendor = 0' : '';
}

/** ticket_cc_vendor for a SELECT on ticket_ccs - 0 for every CC before the 4.8.1 update. */
function ticketCcVendorColumn() {
    return ticketVendorCcsReady() ? 'ticket_cc_vendor' : '0 AS ticket_cc_vendor';
}

/** The vendor CCs on ticket $ticket_id - their addresses, lower case. */
function ticketVendorCcEmails($ticket_id) {
    global $mysqli;
    $emails = [];
    if (!ticketVendorCcsReady()) {
        return $emails;
    }
    $sql = mysqli_query($mysqli, "SELECT ticket_cc_email FROM ticket_ccs WHERE ticket_cc_ticket_id = " . intval($ticket_id) . " AND ticket_cc_vendor = 1 ORDER BY ticket_cc_id");
    while ($sql && ($row = mysqli_fetch_row($sql))) {
        $emails[] = strtolower(trim((string) $row[0]));
    }
    return $emails;
}

/** Whether $email is a vendor CC on ticket $ticket_id. */
function ticketCcIsVendor($ticket_id, $email) {
    return in_array(strtolower(trim((string) $email)), ticketVendorCcEmails($ticket_id), true);
}

/** The domain of an address or a website, lower case - '' for a public one anyone has an address at (EMAIL_PUBLIC_DOMAINS). */
function ticketVendorDomain($value) {
    $value = strtolower(trim((string) $value));
    if ($value === '') {
        return '';
    }
    if (strpos($value, '@') !== false) {
        $domain = substr($value, strrpos($value, '@') + 1);
    } else {
        $domain = (string) parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#', $value) ? $value : "http://$value", PHP_URL_HOST);
        $domain = preg_replace('/^www\./', '', $domain);
    }
    $domain = trim((string) $domain, '. ');
    return $domain !== '' && strpos($domain, '.') !== false && !in_array($domain, EMAIL_PUBLIC_DOMAINS, true) ? $domain : '';
}

/*
 * Whether $email, being added as a CC on ticket $ticket_id, is someone at the vendor: never one of the client's
 * contacts, nor at one of the client's domains (Domains); else copied in by a vendor CC ($by_vendor), or at the domain of
 * one of the ticket's vendor CCs, or of the ticket's vendor (its email address or website). A public domain anyone has an
 * address at says nothing.
 */
function ticketCcVendorGuess($ticket_id, $email, $by_vendor = false) {
    global $mysqli;
    if (!ticketVendorCcsReady()) {
        return false;
    }
    $ticket_id = intval($ticket_id);
    $email = strtolower(trim((string) $email));
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id, vendor_email, vendor_website FROM tickets
        LEFT JOIN vendors ON vendor_id = ticket_vendor_id AND vendor_archived_at IS NULL WHERE ticket_id = $ticket_id"));
    if (!$row || $email === '') {
        return false;
    }
    $client_id = intval($row['ticket_client_id']);
    if ($client_id && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM contacts WHERE " . contactEmailSql($email) . " AND contact_client_id = $client_id AND contact_archived_at IS NULL LIMIT 1"))) {
        return false;
    }
    $domain = ticketVendorDomain($email);
    if ($client_id && $domain !== '' && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM domains WHERE domain_client_id = $client_id AND domain_name = '" . escapeSql($domain) . "'
        AND domain_archived_at IS NULL LIMIT 1"))) {
        return false;
    }
    if ($by_vendor) {
        return true;
    }
    if ($domain === '') {
        return false;
    }
    $theirs = array_map('ticketVendorDomain', array_merge(ticketVendorCcEmails($ticket_id), [(string) $row['vendor_email'], (string) $row['vendor_website']]));
    return in_array($domain, $theirs, true);
}

/*
 * Move a CC on ticket $ticket_id between the client's people ($vendor false) and the vendor's - by their address.
 * Whether it changed. The To line's kept choice for them goes, so they start where their kind starts: a vendor CC out
 * of To, one of the client's in it.
 */
function ticketCcSetVendor($ticket_id, $email, $vendor) {
    global $mysqli;
    if (!ticketVendorCcsReady()) {
        return false;
    }
    $ticket_id = intval($ticket_id);
    $email_sql = escapeSql(strtolower(trim((string) $email)));
    mysqli_query($mysqli, "UPDATE ticket_ccs SET ticket_cc_vendor = " . ($vendor ? 1 : 0) . " WHERE ticket_cc_ticket_id = $ticket_id AND ticket_cc_email = '$email_sql'");
    $changed = mysqli_affected_rows($mysqli) > 0;
    if ($changed && ticketReplyRecipientsReady()) {
        mysqli_query($mysqli, "DELETE FROM ticket_mail_choices WHERE mail_choice_ticket_id = $ticket_id AND mail_choice_email = '$email_sql'");
    }
    return $changed;
}

/** ticket_reply_vendor for a SELECT on ticket_replies - 0 for every reply before the 4.8.1 update. */
function ticketReplyVendorColumn() {
    return ticketVendorCcsReady() ? 'ticket_reply_vendor' : '0 AS ticket_reply_vendor';
}

/** ", ticket_reply_vendor = 1" for an INSERT or UPDATE of a reply to or from the vendor - nothing before the 4.8.1 update. */
function ticketReplyVendorSet() {
    return ticketVendorCcsReady() ? ', ticket_reply_vendor = 1' : '';
}

/*
 * The status a ticket goes to when someone at the vendor emails it - Open, so whoever has it sees the vendor answered. Not a
 * resolved ticket, which stays resolved: a vendor closing their own case isn't the client saying it isn't fixed. Nor one in
 * one of your own statuses set to stay put when the client replies (Scheduled, say). Never a status a client's reply is sent
 * to, such as "Client responded" - it wasn't the client (ticketStatusAfterClientReply()).
 */
function ticketStatusAfterVendorReply($current_status_id) {
    $current_status_id = intval($current_status_id);
    if ($current_status_id === TICKET_STATUS_RESOLVED || $current_status_id === TICKET_STATUS_CLOSED) {
        return $current_status_id;
    }
    if (ticketStatusIsBuiltIn($current_status_id)) {
        return TICKET_STATUS_OPEN;
    }
    $row = ticketStatusesAll()[$current_status_id] ?? null;
    if ($row && intval($row['ticket_status_active']) === 1 && intval($row['ticket_status_client_reply']) === 0) {
        return $current_status_id;
    }
    return TICKET_STATUS_OPEN;
}

/*
 * ---------- the vendor's own emails, by their domain and their case number ----------
 *
 * A vendor's support desk answers from its own system - support@, with its own case number in the subject - not from the
 * engineer copied in, and often without the headers that keep an email in a ticket's conversation. Those were a stranger's
 * note, their files left out, or left in the inbox. Now someone at the vendor's domain who emails a ticket is a CC at the
 * vendor (addReply(), cron/ticket_email_parser.php), and an email from the vendor's domain with the ticket's vendor
 * ticket number (Their ticket, tickets.ticket_vendor_ticket_number) in its subject finds the ticket by it
 * (ticketVendorCaseTicket(), a step of ticketMailDecide()). Their ticket is filled in from the vendor's first email, when
 * it is empty (ticketVendorCaseFromSubject()).
 */

/** The shortest vendor ticket number an email is matched by - a shorter one is too easily something else in a subject. */
const TICKET_VENDOR_CASE_SHORTEST = 4;

/** Whether $number is in $subject as a whole word - not inside a longer number or word. */
function ticketVendorCaseIn($subject, $number) {
    $number = trim((string) $number);
    return $number !== '' && (bool) preg_match('/(?<![A-Za-z0-9])' . preg_quote($number, '/') . '(?![A-Za-z0-9])/i', (string) $subject);
}

/*
 * The ticket an email from $from is about by the vendor's ticket number in its $subject (Their ticket): one open, or
 * closed in the last 30 days, whose vendor - its email address or website - or one of whose CCs at the vendor has the
 * sender's domain, with that number in the subject as a whole word. A number of TICKET_VENDOR_CASE_SHORTEST characters
 * or more, with a digit in it. A public domain anyone has an address at matches nothing. ['ticket_id', 'reference',
 * 'number'] - the newest, an open one first - or null.
 */
function ticketVendorCaseTicket($from, $subject) {
    global $mysqli;
    $domain = ticketVendorDomain($from);
    if ($domain === '' || trim((string) $subject) === '') {
        return null;
    }
    $like = escapeSql(addcslashes($domain, '%_\\'));
    $vendor_ccs = ticketVendorCcsReady()
        ? " OR ticket_id IN (SELECT ticket_cc_ticket_id FROM ticket_ccs WHERE ticket_cc_vendor = 1 AND ticket_cc_email LIKE '%@$like')" : '';
    $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_vendor_ticket_number, vendor_email, vendor_website FROM tickets
        LEFT JOIN vendors ON vendor_id = ticket_vendor_id
        WHERE CHAR_LENGTH(TRIM(COALESCE(ticket_vendor_ticket_number, ''))) >= " . TICKET_VENDOR_CASE_SHORTEST . "
            AND (ticket_closed_at IS NULL OR ticket_closed_at > NOW() - INTERVAL 30 DAY)
            AND (vendor_email LIKE '%@$like' OR vendor_website LIKE '%$like%'$vendor_ccs)
        ORDER BY ticket_closed_at IS NULL DESC, ticket_id DESC LIMIT 200");
    while ($sql && ($row = mysqli_fetch_assoc($sql))) {
        $number = trim((string) $row['ticket_vendor_ticket_number']);
        if (!preg_match('/\d/', $number) || !ticketVendorCaseIn($subject, $number)) {
            continue;
        }
        // The vendor's domain exactly - not one that only ends the same way
        $theirs = array_map('ticketVendorDomain', array_merge(ticketVendorCcEmails($row['ticket_id']), [(string) $row['vendor_email'], (string) $row['vendor_website']]));
        if (in_array($domain, $theirs, true)) {
            return ['ticket_id' => intval($row['ticket_id']), 'reference' => ticketReference($row), 'number' => $number];
        }
    }
    return null;
}

/*
 * The vendor's own ticket number in the subject of their email - "Case 01234567", "[Case #555123]", "SR 1-2345678",
 * "Incident INC0012345", "Ticket#: 98765", "Request ID 4567", "Ref: ABC-1234" - or ''. Never ticket $ticket's own number
 * (ticketReference()), and only one of TICKET_VENDOR_CASE_SHORTEST characters or more, with a digit.
 */
function ticketVendorCaseFromSubject($subject, array $ticket) {
    $ours = [strtolower(ticketReference($ticket)), strtolower((string) intval($ticket['ticket_number'] ?? 0))];
    preg_match_all('/(?<![A-Za-z0-9])(?:case|ticket|incident|request|service request|sr|ref|reference|support id)\s*(?:number|no\.?|num|id)?\s*[:#]?\s*#?\s*:?\s*([A-Za-z]{0,6}[-_]?\d[A-Za-z0-9-]*)/iu',
        (string) $subject, $found);
    foreach ($found[1] ?? [] as $number) {
        $number = rtrim($number, '-');
        if (strlen($number) >= TICKET_VENDOR_CASE_SHORTEST && strlen($number) <= 60 && preg_match('/\d/', $number) && !in_array(strtolower($number), $ours, true)) {
            return $number;
        }
    }
    return '';
}

/*
 * Ticket $ticket_id's vendor ticket number (Their ticket) taken from the subject of the vendor's email ($subject), when it
 * has none yet - said in its history. What it was set to, or ''.
 */
function ticketVendorCaseFill($ticket_id, $subject) {
    global $mysqli;
    $row = ticketRow($ticket_id);
    if (!$row || trim((string) $row['ticket_vendor_ticket_number']) !== '' || !empty($row['ticket_closed_at'])) {
        return '';
    }
    $number = ticketVendorCaseFromSubject($subject, $row);
    if ($number === '') {
        return '';
    }
    $number_sql = escapeSql($number);
    mysqli_query($mysqli, "UPDATE tickets SET ticket_vendor_ticket_number = '$number_sql' WHERE ticket_id = " . intval($ticket_id) . " AND COALESCE(ticket_vendor_ticket_number, '') = ''");
    if (mysqli_affected_rows($mysqli) < 1) {
        return '';
    }
    logTicketHistory(intval($ticket_id), "The vendor's ticket number set to $number_sql - from the subject of their email");
    return $number;
}
