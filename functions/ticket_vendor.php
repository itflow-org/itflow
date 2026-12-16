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

/*
 * ---------- waiting on the vendor (database 4.8.3) ----------
 *
 * A vendor who goes quiet is easy to lose: the ticket sits On Hold and nobody chases them. An email to someone at the
 * vendor - a reply with a CC at the vendor in its To line, or an agent's own email to them with the ticket's mailbox
 * copied in - starts the ticket waiting on them (tickets.ticket_vendor_waiting_at); their next email stops it (addReply(),
 * not an out-of-office). Past how long the vendor says it takes - their SLA, on the vendor, when it reads as hours or days
 * ("4 hours", "Next business day") - or TICKET_VENDOR_WAIT_DAYS business days, the agent the ticket is assigned to is told,
 * in the bell and by email, once a wait (ticketVendorChaseDue(), every minute in the Ticket SLA Monitor job). Another email
 * to them after that - chasing them - starts a new wait. The ticket page and the tickets list say how long it has waited,
 * and an agent can stop it waiting (stop_vendor_wait, agent/post/ticket.php) when they answered another way. Resolving,
 * closing or archiving the ticket ends the wait too.
 */

/** How many business days a vendor is waited on before the agent is told, when their SLA doesn't say. */
const TICKET_VENDOR_WAIT_DAYS = 2;

/** Whether the 4.8.3 update has run - tickets.ticket_vendor_waiting_at and ticket_vendor_chased_at. */
function ticketVendorWaitReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.8.3', '>=');
    }
    return $ready;
}

/** ticket_vendor_waiting_at and ticket_vendor_chased_at for a SELECT on tickets - NULL before the 4.8.3 update. */
function ticketVendorWaitColumns() {
    return ticketVendorWaitReady() ? 'ticket_vendor_waiting_at, ticket_vendor_chased_at' : 'NULL AS ticket_vendor_waiting_at, NULL AS ticket_vendor_chased_at';
}

/*
 * An email went to the vendor on ticket $ticket_id - it waits on them. The first unanswered one keeps the wait; once the
 * agent was told they hadn't answered, this is them being chased, and a new wait starts.
 */
function ticketVendorWaitStart($ticket_id) {
    global $mysqli;
    if (!ticketVendorWaitReady()) {
        return;
    }
    mysqli_query($mysqli, "UPDATE tickets SET ticket_vendor_waiting_at = IF(ticket_vendor_waiting_at IS NULL OR ticket_vendor_chased_at IS NOT NULL, NOW(), ticket_vendor_waiting_at),
        ticket_vendor_chased_at = NULL WHERE ticket_id = " . intval($ticket_id));
}

/** Ticket $ticket_id as ticketVendorWaitState() wants it - its wait, whether it is done, and its vendor. */
function ticketVendorWaitRow($ticket_id) {
    global $mysqli;
    return (array) mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_id, " . ticketVendorWaitColumns() . ", ticket_resolved_at, ticket_closed_at, vendor_name, vendor_sla
        FROM tickets LEFT JOIN vendors ON vendor_id = ticket_vendor_id WHERE ticket_id = " . intval($ticket_id)));
}

/*
 * The vendor wrote back on ticket $ticket_id, or an agent says they did - it no longer waits on them. With $written_at, only
 * a wait that started by then: an email they wrote before the last one went to them doesn't answer it. Whether it was waiting.
 */
function ticketVendorWaitStop($ticket_id, $written_at = null) {
    global $mysqli;
    if (!ticketVendorWaitReady()) {
        return false;
    }
    $since = $written_at !== null && strtotime((string) $written_at) ? " AND ticket_vendor_waiting_at <= '" . date('Y-m-d H:i:s', strtotime((string) $written_at)) . "'" : '';
    mysqli_query($mysqli, "UPDATE tickets SET ticket_vendor_waiting_at = NULL, ticket_vendor_chased_at = NULL WHERE ticket_id = " . intval($ticket_id) . " AND ticket_vendor_waiting_at IS NOT NULL$since");
    return mysqli_affected_rows($mysqli) > 0;
}

/*
 * How long a vendor is waited on, in business minutes (addBusinessMinutes()) - read from their SLA as they wrote it:
 * "4 hours", "4h", "4-hour response", "2 business days", "Next business day", "NBD", "30 minutes". A day or more in hours is
 * days - "24 hours" is a business day, not three of them. Anything else, or nothing, is TICKET_VENDOR_WAIT_DAYS business days. Between
 * an hour and ten business days. A business day is the business hours set for SLAs, or a whole day when there are none.
 */
function ticketVendorWaitMinutes($vendor_sla) {
    $day = slaBusinessDayMinutes() ?: 1440;
    $sla = strtolower(trim((string) $vendor_sla));
    $minutes = 0;
    if (preg_match('/next\s+(?:business\s+|working\s+)?day|\bnbd\b/', $sla)) {
        $minutes = $day;
    } elseif (preg_match('/(\d+(?:\.\d+)?)\s*(?:-|to)?\s*(?:business\s+|working\s+)?(?:h|hr|hrs|hour|hours)\b/', $sla, $m)) {
        $hours = floatval($m[1]);
        $minutes = $hours >= 24 ? (int) round($hours / 24 * $day) : (int) round($hours * 60);
    } elseif (preg_match('/(\d+(?:\.\d+)?)\s*(?:-|to)?\s*(?:business\s+|working\s+)?(?:d|day|days)\b/', $sla, $m)) {
        $minutes = (int) round(floatval($m[1]) * $day);
    } elseif (preg_match('/(\d+)\s*(?:-|to)?\s*(?:m|min|mins|minute|minutes)\b/', $sla, $m)) {
        $minutes = intval($m[1]);
    }
    if ($minutes <= 0) {
        $minutes = TICKET_VENDOR_WAIT_DAYS * $day;
    }
    return max(60, min($minutes, 10 * $day));
}

/*
 * Where ticket $row stands with its vendor - ['since', 'due' => when the agent is told, 'late' => past it, 'takes' => how
 * long they are given, said, 'chased' => when the agent was told, 'vendor' => their name, or "the vendor"] - or null when it
 * doesn't wait on them, or is done. $row has ticket_vendor_waiting_at and chased_at, its resolved and closed times, and
 * vendor_name and vendor_sla when it has a vendor.
 */
function ticketVendorWaitState(array $row) {
    if (empty($row['ticket_vendor_waiting_at']) || !ticketIsOpen($row)) {
        return null;
    }
    $minutes = ticketVendorWaitMinutes($row['vendor_sla'] ?? '');
    $due = addBusinessMinutes($row['ticket_vendor_waiting_at'], $minutes);
    return ['since' => (string) $row['ticket_vendor_waiting_at'], 'due' => $due, 'late' => strtotime($due) <= time(), 'takes' => formatSlaMinutes($minutes),
        'chased' => (string) ($row['ticket_vendor_chased_at'] ?? ''),
        'vendor' => trim((string) ($row['vendor_name'] ?? '')) !== '' ? trim((string) $row['vendor_name']) : 'the vendor'];
}

/** How long since $since, roughly - "40 minutes", "5 hours", "2 days". */
function ticketVendorWaitFor($since) {
    $seconds = max(0, time() - (int) strtotime((string) $since));
    if ($seconds < 3600) {
        $n = max(1, intdiv($seconds, 60));
        return "$n minute" . ($n === 1 ? '' : 's');
    }
    if ($seconds < 172800) {
        $n = intdiv($seconds, 3600);
        return "$n hour" . ($n === 1 ? '' : 's');
    }
    $n = intdiv($seconds, 86400);
    return "$n day" . ($n === 1 ? '' : 's');
}

/*
 * Every open ticket whose vendor hasn't answered in time, its agent told - once a wait (ticketVendorChase()). Every minute
 * in the Ticket SLA Monitor job (cron/ticket_sla.php). How many.
 */
function ticketVendorChaseDue() {
    global $mysqli;
    if (!ticketVendorWaitReady()) {
        return 0;
    }
    // A ticket resolved, closed or archived while it waited waits no more - reopened, it would be told about an old wait
    mysqli_query($mysqli, "UPDATE tickets SET ticket_vendor_waiting_at = NULL, ticket_vendor_chased_at = NULL
        WHERE ticket_vendor_waiting_at IS NOT NULL AND (ticket_resolved_at IS NOT NULL OR ticket_closed_at IS NOT NULL OR ticket_archived_at IS NOT NULL)");
    $told = 0;
    $sql = mysqli_query($mysqli, "SELECT ticket_id, ticket_vendor_waiting_at, ticket_resolved_at, ticket_closed_at, vendor_name, vendor_sla FROM tickets
        LEFT JOIN vendors ON vendor_id = ticket_vendor_id
        WHERE ticket_vendor_waiting_at IS NOT NULL AND ticket_vendor_chased_at IS NULL
            AND ticket_resolved_at IS NULL AND ticket_closed_at IS NULL AND ticket_archived_at IS NULL");
    while ($sql && ($row = mysqli_fetch_assoc($sql))) {
        $state = ticketVendorWaitState($row);
        if (!$state || !$state['late']) {
            continue;
        }
        // Claimed first, so a second run at the same time tells nobody twice
        mysqli_query($mysqli, "UPDATE tickets SET ticket_vendor_chased_at = NOW() WHERE ticket_id = " . intval($row['ticket_id']) . " AND ticket_vendor_chased_at IS NULL");
        if (mysqli_affected_rows($mysqli) > 0) {
            ticketVendorChase(intval($row['ticket_id']), $state);
            $told++;
        }
    }
    return $told;
}

/* Tell ticket $ticket_id's agent its vendor hasn't answered - the bell (the admins', when nobody has it), email, and its history. */
function ticketVendorChase($ticket_id, array $state) {
    $row = ticketRow($ticket_id);
    if (!$row) {
        return;
    }
    $reference = ticketReference($row);
    $for = ticketVendorWaitFor($state['since']);
    $vendor = ucfirst($state['vendor']);
    logTicketHistory(intval($ticket_id), escapeSql("$vendor hasn't answered in $for - " . (intval($row['ticket_assigned_to']) ? 'the agent it is assigned to was told' : 'the admins were told, as nobody has it')));
    ticketNotifyOwner($row, escapeSql("$vendor hasn't answered on $reference - " . $row['ticket_subject'] . " - in $for"));
    ticketMailVendorWaiting($row, $state);
}

/* The email to ticket $row's agent that its vendor hasn't answered ($state, ticketVendorWaitState()). How many went. */
function ticketMailVendorWaiting(array $row, array $state) {
    global $config_app_name;
    $agent = ticketMailAgent($row['ticket_assigned_to']);
    if (!$agent) {
        return 0;
    }
    $reference = ticketReference($row);
    return ticketMailAgents([$agent + ['footnote' => "You get this as the agent $reference is assigned to."]],
        ($config_app_name ?: 'ITFlow') . " - Waiting on the vendor - [$reference] " . $row['ticket_subject'],
        ticketAgentEmailContent($row, 'vendor_waiting', ['vendor' => $state['vendor'], 'since' => $state['since'], 'for' => ticketVendorWaitFor($state['since']), 'takes' => $state['takes']]));
}

/*
 * "Waiting on Dell" for the tickets list's status cell and a kanban card - HTML, '' when ticket $row doesn't wait on its
 * vendor. Amber once they are past how long they take. $pill for a card's badge.
 */
function ticketVendorWaitHtml(array $row, $pill = false) {
    $state = ticketVendorWaitState($row);
    if (!$state) {
        return '';
    }
    $title = escapeHtml('Waiting on ' . $state['vendor'] . ' since ' . date('M j, g:i A', strtotime($state['since'])) . ' - '
        . ($state['late'] ? "they haven't answered in the " . $state['takes'] . ' they take' : 'they should answer by ' . date('M j, g:i A', strtotime($state['due']))));
    $text = 'Waiting on ' . escapeHtml($state['vendor']) . ' &middot; ' . ticketVendorWaitFor($state['since']);
    if ($pill) {
        return '<span class="badge rounded-pill ' . ($state['late'] ? 'text-bg-warning' : 'bg-body-secondary text-body-secondary fw-normal') . '" title="' . $title . '"><i class="fas fa-building me-1"></i>' . $text . '</span>';
    }
    return '<div class="small mt-1 ' . ($state['late'] ? 'text-warning-emphasis' : 'text-body-secondary') . '" title="' . $title . '"><i class="fas fa-building me-1"></i>' . $text . '</div>';
}

/*
 * ---------- the vendor's people, from earlier tickets ----------
 *
 * Add CC (functions/link_picker.php) offers the people at the vendor: the vendor's own email address and its people
 * (vendor_contacts), then those copied in at the vendor before - CCs at the vendor on the agent's other tickets with the same
 * vendor, or at the domain of this ticket's vendor or of one of its CCs at the vendor - the most recent ticket first.
 * Picked, they are CCs at the vendor, named as they were.
 */

/** How many of the vendor's people Add CC offers. */
const TICKET_VENDOR_PEOPLE_LIMIT = 20;

/*
 * The people at ticket $ticket_id's vendor that Add CC offers - [email => ['name', 'description']], not those copied in
 * already, the client's contacts or anyone at its domains (Domains), your agents or ITFlow's own address. Only from tickets of clients this agent can open
 * (clientScopeSql()), and nothing of a vendor the Vendors permission keeps them out of. [] before the 4.8.1 update.
 */
function ticketVendorPeople($ticket_id) {
    global $mysqli;
    if (!ticketVendorCcsReady()) {
        return [];
    }
    $ticket_id = intval($ticket_id);
    $ticket = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_client_id, ticket_vendor_id, vendor_name, vendor_email, vendor_website
        FROM tickets LEFT JOIN vendors ON vendor_id = ticket_vendor_id AND vendor_archived_at IS NULL WHERE ticket_id = $ticket_id"));
    if (!$ticket) {
        return [];
    }
    $vendor_id = intval($ticket['ticket_vendor_id']);
    if ($vendor_id && !vendorCanOpen($vendor_id)) {
        return [];
    }
    $have = ticketVendorCcEmails($ticket_id);
    $copied = [];
    $sql = mysqli_query($mysqli, "SELECT LOWER(ticket_cc_email) FROM ticket_ccs WHERE ticket_cc_ticket_id = $ticket_id");
    while ($sql && ($row = mysqli_fetch_row($sql))) {
        $copied[$row[0]] = true;
    }

    // Where the vendor is - their address and website, and the addresses of this ticket's CCs at the vendor
    $domains = array_values(array_unique(array_filter(array_map('ticketVendorDomain', array_merge($have, $vendor_id ? [(string) $ticket['vendor_email'], (string) $ticket['vendor_website']] : [])))));
    if (!$vendor_id && !$domains) {
        return [];
    }

    $people = [];
    $offer = function ($email, $name, $description) use (&$people, $copied) {
        $email = strtolower(trim((string) $email));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && !isset($copied[$email]) && !isset($people[$email]) && !emailOwnAddress($email)) {
            $people[$email] = ['name' => trim((string) $name), 'description' => $description];
        }
    };
    if ($vendor_id) {
        $offer($ticket['vendor_email'], (string) $ticket['vendor_name'], 'At the vendor - their email address');
        // Their people, kept on the vendor - the primary one first
        $sql = mysqli_query($mysqli, "SELECT vendor_contact_name, vendor_contact_title, vendor_contact_email FROM vendor_contacts
            WHERE vendor_contact_vendor_id = $vendor_id AND vendor_contact_email <> '' ORDER BY vendor_contact_primary DESC, vendor_contact_name");
        while ($sql && ($row = mysqli_fetch_assoc($sql))) {
            $offer($row['vendor_contact_email'], (string) $row['vendor_contact_name'], 'At the vendor' . (trim((string) $row['vendor_contact_title']) !== '' ? ' - ' . trim((string) $row['vendor_contact_title']) : ' - one of their people'));
        }
    }

    $where = [];
    if ($vendor_id) {
        $where[] = "ticket_vendor_id = $vendor_id";
    }
    if ($domains) {
        $where[] = "SUBSTRING_INDEX(LOWER(ticket_cc_email), '@', -1) IN ('" . implode("','", array_map('escapeSql', $domains)) . "')";
    }
    $sql = mysqli_query($mysqli, "SELECT LOWER(ticket_cc_email) AS email, MAX(ticket_cc_name) AS name, MAX(COALESCE(ticket_updated_at, ticket_created_at)) AS last_at FROM ticket_ccs
        JOIN tickets ON ticket_id = ticket_cc_ticket_id
        WHERE ticket_cc_vendor = 1 AND ticket_cc_ticket_id <> $ticket_id AND ticket_archived_at IS NULL AND (" . implode(' OR ', $where) . ")" . clientScopeSql('ticket_client_id') . "
        GROUP BY LOWER(ticket_cc_email) ORDER BY last_at DESC LIMIT " . (TICKET_VENDOR_PEOPLE_LIMIT * 2));
    while ($sql && ($row = mysqli_fetch_assoc($sql))) {
        $offer($row['email'], (string) $row['name'], 'At the vendor - on a ticket last updated ' . timeAgo(date('Y-m-d H:i:s', min(time(), (int) strtotime($row['last_at'])))));
    }
    if (!$people) {
        return [];
    }

    // Never the client's own people - its contacts, or anyone at its domains - nor your agents
    $emails_sql = "'" . implode("','", array_map('escapeSql', array_keys($people))) . "'";
    $client_id = intval($ticket['ticket_client_id']);
    $not = [];
    if ($client_id) {
        $sql = mysqli_query($mysqli, "SELECT LOWER(contact_email) FROM contacts WHERE contact_client_id = $client_id AND contact_archived_at IS NULL AND LOWER(contact_email) IN ($emails_sql)");
        while ($sql && ($row = mysqli_fetch_row($sql))) {
            $not[$row[0]] = true;
        }
        $client_domains = [];
        $sql = mysqli_query($mysqli, "SELECT LOWER(domain_name) FROM domains WHERE domain_client_id = $client_id AND domain_archived_at IS NULL");
        while ($sql && ($row = mysqli_fetch_row($sql))) {
            $client_domains[$row[0]] = true;
        }
        foreach (array_keys($people) as $email) {
            if (isset($client_domains[substr($email, strrpos($email, '@') + 1)])) {
                $not[$email] = true;
            }
        }
    }
    $sql = mysqli_query($mysqli, "SELECT LOWER(user_email) FROM users WHERE user_archived_at IS NULL AND LOWER(user_email) IN ($emails_sql)");
    while ($sql && ($row = mysqli_fetch_row($sql))) {
        $not[$row[0]] = true;
    }
    return array_slice(array_diff_key($people, $not), 0, TICKET_VENDOR_PEOPLE_LIMIT, true);
}
