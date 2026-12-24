<?php

require_once '../validate_api_key.php';

require_once '../require_get_method.php';


// Specific ticket via ID (single)
if (isset($_GET['ticket_id'])) {
    $id = intval($_GET['ticket_id']);
    $sql = mysqli_query(
        $mysqli,
        "SELECT * FROM tickets
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        WHERE ticket_id = '$id' AND 1=1 " . apiClientScopeSql('ticket_client_id') . ""
    );

} else {
    // All tickets (by client ID if given, or all in general if key permits), narrowed to those asked for.
    // Open is neither resolved nor closed, as on the tickets page, and a new reply counts as a change
    $where = '1=1' . apiIdsSql(['ticket_status', 'ticket_assigned_to', 'ticket_contact_id', 'ticket_asset_id', 'ticket_project_id'])
        . apiWordsSql('ticket_priority', TICKET_PRIORITIES)
        . apiYesNoSql('open', TICKET_OPEN_SQL)
        . apiChangedSql('ticket', 'ticket_id IN (SELECT ticket_reply_ticket_id FROM ticket_replies WHERE ticket_reply_created_at >= :since)');
    $sql = apiList('*', 'tickets', $where . apiClientScopeSql('ticket_client_id'), 'ticket_id');
}

// Output
$api_tag_entity = 'ticket'; // each one's tags
$api_ticket_ccs = true; // and its CCs
$api_links = ticketPeopleReady() ? [['ticket', 'contact', 'ticket_people']] : []; // and the people it's about, as contact ids
require_once "../read_output.php";

