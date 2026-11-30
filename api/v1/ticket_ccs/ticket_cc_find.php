<?php

// The ticket a request names (ticket_id), or the CC (ticket_cc_id) and its ticket - of a client
// the key's user can reach, and client_id's when it is sent - as $ticket and $cc_row (null when
// not found). $client_id becomes the ticket's client. A closed ticket keeps its CCs as they are,
// as on its page - $cc_locked says why.

if (!function_exists('apiDeny')) {
    http_response_code(404);
    exit();
}

require_once '../form_input.php';

$cc_row = !empty($_POST['ticket_cc_id']) ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_cc_id, ticket_cc_name, ticket_cc_email, ticket_cc_ticket_id
    FROM ticket_ccs WHERE ticket_cc_id = " . intval($_POST['ticket_cc_id']))) : null;
$cc_ticket_id = $cc_row ? intval($cc_row['ticket_cc_ticket_id']) : intval($_POST['ticket_id'] ?? 0);
$ticket = $cc_ticket_id ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_status, ticket_client_id, ticket_closed_at
    FROM tickets WHERE ticket_id = $cc_ticket_id " . clientScopeSql('ticket_client_id') . ($client_id ? " AND ticket_client_id = $client_id" : '') . " LIMIT 1")) : null;

$cc_locked = '';
if ($ticket) {
    $client_id = intval($ticket['ticket_client_id']);
    if (!empty($ticket['ticket_closed_at']) || intval($ticket['ticket_status']) === TICKET_STATUS_CLOSED) {
        $cc_locked = 'Ticket ' . ticketReference($ticket) . ' is closed - its CCs stay as they are';
    }
} else {
    $cc_row = null;
}
