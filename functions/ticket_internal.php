<?php

/*
 * ITFlow - internal tickets
 *
 * A ticket can be our own work, with no client - Internal, as a project can be. It's made so on New
 * Ticket or New Recurring Ticket, or moved there with Move to Another Client; an internal recurring ticket
 * and an internal project's template raise internal ones, and so does the API with no client.
 * tickets.ticket_internal says so (database 4.5.6).
 *
 * A ticket with no client that isn't internal came from someone who isn't a client yet - an email
 * or a text from an unknown sender, a call - and says "No client" until Pick a Client (Move to Another Client) gives it one.
 *
 * Internal tickets are never billable - there's no client to invoice. They have no contact, assets
 * or site; our own vendors (those with no client) and internal projects they can have.
 *
 * Before the 4.5.6 update a ticket with no client shows as Internal, as it did, and none can be made.
 */

/** Has the 4.5.6 update made tickets.ticket_internal? */
function internalTicketsReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.5.6', '>=');
    }
    return $ready;
}

/** The column for a SELECT - tickets.ticket_internal, or 0 before the update. */
function ticketInternalColumnSql() {
    return internalTicketsReady() ? 'tickets.ticket_internal' : '0 AS ticket_internal';
}

/** For an INSERT or UPDATE of a ticket with this client: ", ticket_internal = 1" with no client and $internal, else 0 - '' before the update. */
function ticketInternalSql($client_id, $internal = true) {
    if (!internalTicketsReady()) {
        return '';
    }
    return ', ticket_internal = ' . (!intval($client_id) && $internal ? 1 : 0);
}

/** Is it our own work - no client, and internal (or any with no client, before the update)? */
function ticketIsInternal(array $row) {
    if (intval($row['ticket_client_id'] ?? 0)) {
        return false;
    }
    return !internalTicketsReady() || intval($row['ticket_internal'] ?? 0) === 1;
}

/** No client, and not internal - from someone who isn't a client yet, waiting for a client to be picked. */
function ticketHasNoClient(array $row) {
    return !intval($row['ticket_client_id'] ?? 0) && !ticketIsInternal($row);
}

/** Who it's for in a word - the client's name, Internal, or No client. Raw. */
function ticketClientLabel(array $row) {
    if (intval($row['ticket_client_id'] ?? 0)) {
        return (string) ($row['client_name'] ?? '');
    }
    return ticketIsInternal($row) ? 'Internal' : 'No client';
}

/** Internal or No client as the lists show it - an icon and the word, muted. '' for a client's. */
function ticketNoClientHtml(array $row, $class = 'small text-body-secondary') {
    if (intval($row['ticket_client_id'] ?? 0)) {
        return '';
    }
    return ticketIsInternal($row)
        ? '<span class="' . $class . '" data-ticket-internal><i class="fas fa-building me-1"></i>Internal</span>'
        : '<span class="' . $class . '" data-ticket-no-client title="From someone who isn\'t a client yet - pick one on the ticket"><i class="fas fa-question-circle me-1"></i>No client</span>';
}

/** Internal, the first of a client picker's options - our own work, no client. Only once the update has run. */
function ticketInternalOptionHtml($selected = false) {
    if (!internalTicketsReady()) {
        return '';
    }
    return '<option value="0"' . ($selected ? ' selected' : '') . ' data-icon="fas fa-building" data-description="Our own work - no client">Internal</option>';
}

/** Was Internal picked in a client picker - the value 0 posted, as opposed to nothing picked? */
function ticketInternalPicked($value) {
    return internalTicketsReady() && is_scalar($value) && trim((string) $value) === '0';
}
