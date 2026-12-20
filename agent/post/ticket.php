<?php

/*
 * ITFlow - GET/POST request handler for client tickets
 *
 * Every handler loads the ticket through ticketForRequest() (it exists, the
 * agent has the support module at the level asked, and may reach its client
 * - a ticket with no client is internal work any agent can reach). Whatever
 * a form links a ticket to - contact, asset and other assets, site, vendor -
 * must be the ticket's own client's (ticketClientOwnedId() in
 * functions/ticket.php); anything else is dropped, not saved. Its project is
 * the client's own or an internal one, which takes any client's tickets
 * (ticketProjectId()). Priority,
 * category, agent and status are checked against what exists.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

/** Tell an agent about a ticket - an app notification linking to it. Not themselves, not nobody, and not a contact - a ticket raised in the portal was opened by the contact's sign-in. */
function ticketNotifyAgent($user_id, $row, $text) {
    global $mysqli, $session_user_id;
    $user_id = intval($user_id);
    if (!$user_id || $user_id == $session_user_id
        || !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM users WHERE user_id = $user_id AND user_type = 1 AND user_status = 1 AND user_archived_at IS NULL"))) {
        return;
    }
    $client_id = intval($row['ticket_client_id']);
    $action = escapeSql('/agent/' . ticketUrl($row['ticket_id'], $client_id));
    mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Ticket', notification = '" . escapeSql($text) . "', notification_action = '$action', notification_client_id = $client_id, notification_user_id = $user_id");
}

/** The ticket a merge goes into - one the agent may reach, still open. Back with an error otherwise. */
function ticketMergeTarget($ticket_id) {
    $parent = ticketRow($ticket_id);
    if (!$parent || !empty($parent['ticket_closed_at']) || (intval($parent['ticket_client_id']) && !hasClientAccess($parent['ticket_client_id']))) {
        flashAlert('Pick an open ticket you can reach to merge into', 'error');
        redirect();
    }
    return $parent;
}

if (isset($_POST['add_ticket'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $client_id = intval($_POST['client_id'] ?? 0);
    // Internal - our own work, no client (functions/ticket_internal.php)
    $internal = !$client_id && ticketInternalPicked($_POST['client_id'] ?? '');
    if (!$internal && (!$client_id || !getFieldById('clients', $client_id, 'client_name'))) {
        flashAlert('Pick the client this ticket is for', 'error');
        redirect();
    }
    if ($client_id) {
        enforceClientAccess();
    }

    $subject_input = trim((string) ($_POST['subject'] ?? ''));
    if ($subject_input === '') {
        flashAlert('A ticket needs a subject', 'error');
        redirect();
    }
    $subject = escapeSql(mb_substr($subject_input, 0, 500));
    // Raised with Quick ticket, from the top bar (functions/quick_ticket.php) - its details typed as plain text
    $quick_ticket = !empty($_POST['quick_ticket']) && quickTicketCan();
    $details = mysqli_real_escape_string($mysqli, $quick_ticket ? quickTicketDetailsHtml($_POST['details'] ?? '') : (string) ($_POST['details'] ?? ''));
    $priority = escapeSql(ticketPriority($_POST['priority'] ?? ''));
    $category_id = ticketCategoryId($_POST['category_id'] ?? 0);
    $assigned_to = ticketAgentId($_POST['assigned_to'] ?? 0);
    // A status picked from those an agent can set (not New, Resolved or Closed) - else New, or Open once assigned
    $picked_status = intval($_POST['status'] ?? 0);
    $ticket_status = isset(ticketPickableStatuses()[$picked_status]) ? $picked_status : ($assigned_to ? TICKET_STATUS_OPEN : TICKET_STATUS_NEW);
    // Never billable when it's our own work - internal, or on your own company's record (functions/ticket_internal.php)
    $billable = !$internal && !clientIsOwn($client_id) && intval($_POST['billable'] ?? 0) ? 1 : 0;
    $due = ticketDueSql($_POST['due'] ?? '');
    // The work booked as it is made - checked before anything is saved
    // (book_* - a web application firewall takes a field named sched... for the Unix command; schedule is from before)
    $schedule_input = trim((string) ($_POST['book_at'] ?? $_POST['schedule'] ?? ''));
    // Typed on the agent's own clock - kept in the company's (functions/user_timezone.php)
    $schedule = ticketScheduleValue(timezoneFromView(str_replace('T', ' ', $schedule_input)));
    if ($schedule_input !== '' && $schedule === '') {
        flashAlert('The schedule needs a date and a time - or leave it empty to book the work later', 'error');
        redirect();
    }
    $vendor_ticket_number = escapeSql(mb_substr(trim((string) ($_POST['vendor_ticket_number'] ?? '')), 0, 255));
    $ticket_template_id = intval($_POST['ticket_template_id'] ?? 0);

    // What the template asks for, answered - checked before anything is saved
    $fill_in_answers = null;
    if ($ticket_template_id) {
        $fill_in_answers = ticketFillInAnswers(ticketTemplateFillInsFor($ticket_template_id), $_POST['fill_ins'] ?? [], $fill_in_error);
        if ($fill_in_answers === null) {
            flashAlert($fill_in_error, 'error');
            redirect();
        }
    }

    // What it is about - the client's own only
    $contact_id = ticketClientOwnedId('contact', $_POST['contact_id'] ?? 0, $client_id);
    if (intval($_POST['use_primary_contact'] ?? 0)) {
        $primary = mysqli_fetch_row(mysqli_query($mysqli, "SELECT contact_id FROM contacts WHERE contact_client_id = $client_id AND contact_primary = 1 AND contact_archived_at IS NULL LIMIT 1"));
        $contact_id = $primary ? intval($primary[0]) : $contact_id;
    }
    // Its assets, one field for one or many - the main one is kept on the ticket, the others beside it
    [$asset_id, $other_asset_ids] = ticketAssetsPosted($client_id) ?? [0, []];
    $location_id = ticketClientOwnedId('location', $_POST['location_id'] ?? 0, $client_id);
    $vendor_id = ticketClientOwnedId('vendor', $_POST['vendor_id'] ?? 0, $client_id);
    $project_id = ticketProjectId($_POST['project_id'] ?? 0, $client_id);
    $phase_sql = projectPhasesReady() ? ', ticket_project_phase_id = ' . ticketPhaseId($_POST['project_phase_id'] ?? 0, $project_id) : '';

    // Atomically increment and get the new ticket number
    mysqli_query($mysqli, "UPDATE settings SET config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number), config_ticket_next_number = config_ticket_next_number + 1 WHERE company_id = 1");
    $ticket_number = mysqli_insert_id($mysqli);
    $ticket_prefix = escapeSql($config_ticket_prefix);

    // A key for the client's guest link to it
    $url_key = randomString(32);

    mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$ticket_prefix', ticket_number = $ticket_number, ticket_source = 'Agent', ticket_category = $category_id,
        ticket_subject = '$subject', ticket_details = '$details', ticket_priority = '$priority', ticket_billable = $billable, ticket_status = $ticket_status,
        ticket_vendor_ticket_number = '$vendor_ticket_number', ticket_vendor_id = $vendor_id, ticket_location_id = $location_id, ticket_asset_id = $asset_id,
        ticket_created_by = $session_user_id, ticket_assigned_to = $assigned_to, ticket_contact_id = $contact_id, ticket_url_key = '$url_key', ticket_due_at = $due,
        ticket_client_id = $client_id" . ticketInternalSql($client_id, $internal) . ", ticket_invoice_id = 0, ticket_project_id = $project_id$phase_sql");

    $ticket_id = mysqli_insert_id($mysqli);
    applyTicketSla($ticket_id);

    // Tasks come from the editable rows in the modal, which the template pre-fills.
    // Fall back to copying the template directly for a form without that section.
    if (isset($_POST['tasks_submitted'])) {
        foreach (parseSubmittedTasks() as $task) {
            mysqli_query($mysqli, "INSERT INTO tasks SET task_name = '{$task['name']}', task_order = {$task['order']}, task_completion_estimate = {$task['estimate']}, task_ticket_id = $ticket_id");
        }
    }

    // Store any attached files against the ticket itself
    $emailable_attachments = filterEmailableAttachments(saveTicketAttachments($ticket_id, null));

    ticketAddCcs($ticket_id, ticketCcEmails($_POST['ccs'] ?? []));
    ticketSetOtherAssets($ticket_id, $other_asset_ids);
    // The people it's about - the client's own (linkAdd()), never emailed (functions/ticket_link.php)
    if ($client_id && ticketPeopleReady() && !empty($_POST['people'])) {
        linkAdd('ticket', $ticket_id, 'contact', (array) $_POST['people']);
    }
    tagSetForRecord('ticket', $ticket_id, (array) ($_POST['tags'] ?? []));

    // Raised from a template - kept for the template's use, its answers kept and everything in
    // brackets filled in. The form had the template's fields in it already, so nothing more is added.
    if ($ticket_template_id) {
        ticketTemplateFinish($ticket_id, $ticket_template_id, false, !isset($_POST['tasks_submitted']), $fill_in_answers);
    }

    // Pictures pasted into it kept as its files, not inside its text (functions/ticket_pictures.php)
    ticketPicturesSaveTicket($ticket_id, ['fetch' => true, 'adopt' => 'client']);

    // Raised about a service - from the service page's "Report a problem"
    foreach (array_unique(array_map('intval', (array) ($_POST['service_ids'] ?? []))) as $service_id) {
        $service = serviceRow($service_id);
        if ($service && intval($service['service_client_id']) === $client_id && !$service['service_archived_at']) {
            serviceLinkTickets($service_id, $client_id, [$ticket_id]);
            logAudit("Service", "Link", "$session_name raised ticket $ticket_prefix$ticket_number about service " . escapeSql($service['service_name']), $client_id, $service_id);
        }
    }

    // Made from a call (Calls, Add to Ticket) - the call on it, with its talk time (functions/phone.php)
    $phone_call = intval($_POST['phone_call_id'] ?? 0) ? phoneCallRow($_POST['phone_call_id']) : null;
    if ($phone_call && in_array(phoneCallClientFor($phone_call), [0, $client_id], true)) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_source = 'Phone' WHERE ticket_id = $ticket_id");
        phoneCallToTicket($phone_call, ticketRow($ticket_id), intval($session_user_id), true);
        logTicketHistory($ticket_id, escapeSql("Opened from a phone call: " . phoneCallSentence($phone_call)));
    }

    // Made from an error a managed instance sent (Managed Instances, New Ticket) - the error on it
    $managed_error = intval($_POST['managed_error_id'] ?? 0) && function_exists('managedErrorRow') ? managedErrorRow($_POST['managed_error_id']) : null;
    if ($managed_error && in_array(managedInstanceTicketClient($managed_error), [0, $client_id], true)) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_source = 'Managed' WHERE ticket_id = $ticket_id");
        mysqli_query($mysqli, "UPDATE managed_instance_errors SET managed_error_ticket_id = $ticket_id WHERE managed_error_id = " . intval($managed_error['managed_error_id']));
        logTicketHistory($ticket_id, escapeSql("Opened from an error on " . $managed_error['managed_instance_name']));
    }

    // Made from a call popping up (js/phone_pop.js) - remembered, so the call can go on it when it ends
    $phone_pop_call = phonePopKey($_POST['phone_pop_call'] ?? '');
    if ($phone_pop_call !== '') {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_source = 'Phone' WHERE ticket_id = $ticket_id");
        phonePopTicketMade($phone_pop_call, $ticket_id);
    }

    // E-mail the client and the CCs - a quick ticket's contact only when its setting says so
    if (intval($config_ticket_client_general_notifications) === 1) {
        if (!$quick_ticket || quickTicketSettings()['email_client']) {
            ticketMailCreated($ticket_id, $emailable_attachments['send']);
        }
        ticketMailColleaguesNew($ticket_id);
    }
    if ($quick_ticket) {
        quickTicketAfterCreate($ticket_id, $_POST['quick_ticket_timer'] ?? '', $_POST['quick_ticket_paused'] ?? '', !empty($_POST['quick_ticket_call']));
    }

    // Custom action/notif handler
    triggerCustomAction('ticket_create', $ticket_id);

    if ($assigned_to) {
        $row = ticketRow($ticket_id);
        ticketNotifyAgent($assigned_to, $row, "Ticket " . ticketReference($row) . " - Subject: " . $row['ticket_subject'] . " has been assigned to you by $session_name");
        ticketMailAssigned($assigned_to, [$ticket_id], stripslashes($session_name));
    }

    // Made in a status that counts as the first response (Open once assigned, or the one picked) - functions/ticket_status.php
    ticketStatusMovedByAgent($ticket_id, TICKET_STATUS_NEW, $ticket_status);

    logAudit("Ticket", "Create", "$session_name created ticket $ticket_prefix$ticket_number - $subject", $client_id, $ticket_id);

    // The work booked - the same emails, note and history as the ticket's Schedule window
    $created_alert = "Ticket <strong>" . escapeHtml($config_ticket_prefix . $ticket_number) . "</strong> created";
    if ($schedule !== '') {
        $booked = ticketSetSchedule(ticketRow($ticket_id), $schedule, intval($_POST['onsite'] ?? 0) ? 1 : 0,
            date('Y-m-d H:i:s', strtotime($schedule) + ticketScheduleMinutesValue($_POST['book_minutes'] ?? $_POST['schedule_minutes'] ?? 0) * 60));
        $created_alert .= " and scheduled for " . escapeHtml($booked['when_text']);
        if ($booked['conflicts']) {
            $created_alert .= ".<br>The same agent already has work at that time: <br>" . implode(", <br>", array_map('escapeHtml', $booked['conflicts']));
        }
    }

    flashAlert($created_alert, $schedule !== '' && $booked['conflicts'] ? 'warning' : 'success');

    // Tell the agent about anything too large for the mail queue to carry
    if (!empty($emailable_attachments['skipped'])) {
        $skipped_names = [];
        foreach ($emailable_attachments['skipped'] as $skipped_attachment) {
            $skipped_names[] = escapeHtml($skipped_attachment['name']);
        }
        flashAlert("Stored on the ticket but too large to email: <strong>" . implode(', ', $skipped_names) . "</strong>", 'error');
    }

    // Raised from a drag on Dispatch - back to Dispatch, on the day it was booked for
    if (($_POST['return_to'] ?? '') === 'dispatch' && dispatchCan()) {
        redirect('dispatch.php' . ($schedule !== '' ? '?date=' . substr(timezoneToView($schedule), 0, 10) : ''));
    }

    redirect(ticketUrl($ticket_id, $client_id));

}

if (isset($_POST['edit_ticket_fill_ins'])) {

    // What the ticket's template asked for, answered or changed on the ticket
    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);
    $reference = escapeSql(ticketReference($row));

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed - a closed ticket stays as it was", 'error');
        redirect();
    }

    $before = ticketFillInsStored('ticket', $ticket_id);
    $answers = ticketFillInAnswers($before, $_POST['fill_ins'] ?? [], $fill_in_error, false);
    if ($answers === null) {
        flashAlert($fill_in_error, 'error');
        redirect();
    }
    $changed = array_values(array_filter($answers, function ($answer) use ($before) {
        foreach ($before as $old) {
            if ($old['name'] === $answer['name']) {
                return (string) $old['value'] !== (string) $answer['value'];
            }
        }
        return true;
    }));

    if ($changed) {
        ticketFillInsStore('ticket', $ticket_id, $answers);
        // An answer given now goes in wherever its [Name] is still waiting
        ticketPlaceholdersFill($ticket_id);
        mysqli_query($mysqli, "UPDATE tickets SET ticket_updated_at = NOW() WHERE ticket_id = $ticket_id");
        foreach ($changed as $answer) {
            logTicketHistory($ticket_id, "$session_name " . escapeSql($answer['value'] === '' ? "cleared {$answer['name']}" : "set {$answer['name']} to " . ticketFillInText($answer)));
        }
        logAudit("Ticket", "Edit", "$session_name answered the fill-ins on ticket $reference", intval($row['ticket_client_id']), $ticket_id);
    }

    flashAlert($changed ? "Fill-ins on <strong>" . escapeHtml(ticketReference($row)) . "</strong> saved" : "Nothing changed");

    redirect();

}

// The subject, changed in place - a click on it on the ticket page
if (isset($_POST['rename_ticket'])) {

    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed - a closed ticket stays as it was", 'error');
        redirect();
    }

    $subject_input = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST['subject'] ?? ''))), 0, 500);
    if ($subject_input === '') {
        flashAlert('A ticket needs a subject', 'error');
        redirect();
    }
    if ($subject_input === $row['ticket_subject']) {
        redirect();
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_subject = '" . escapeSql($subject_input) . "', ticket_updated_at = NOW() WHERE ticket_id = $ticket_id");

    logTicketHistory($ticket_id, "$session_name changed the subject to " . escapeSql($subject_input));
    logAudit("Ticket", "Edit", "$session_name changed the subject of ticket " . escapeSql(ticketReference($row)) . " to " . escapeSql($subject_input), intval($row['ticket_client_id']), $ticket_id);

    flashAlert("Subject of <strong>" . escapeHtml(ticketReference($row)) . "</strong> changed");

    redirect();

}

// The vendor's own ticket number - set in place on the ticket's Vendor card, or cleared
if (isset($_POST['set_ticket_vendor_number'])) {

    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed - a closed ticket stays as it was", 'error');
        redirect();
    }

    $number = mb_substr(trim((string) ($_POST['vendor_ticket_number'] ?? '')), 0, 255);
    if ($number === (string) $row['ticket_vendor_ticket_number']) {
        redirect();
    }
    $number_sql = escapeSql($number);

    mysqli_query($mysqli, "UPDATE tickets SET ticket_vendor_ticket_number = '$number_sql' WHERE ticket_id = $ticket_id");

    logTicketHistory($ticket_id, $number !== '' ? "$session_name set the vendor's ticket number to $number_sql" : "$session_name cleared the vendor's ticket number");
    logAudit("Ticket", "Edit", "$session_name changed the vendor's ticket number on ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_id);

    flashAlert($number !== '' ? "Their ticket number is <strong>" . escapeHtml($number) . "</strong>" : 'Their ticket number cleared');

    redirect();

}

// When it's due - set from the Due row on the ticket page, or cleared
if (isset($_POST['set_ticket_due'])) {

    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed - a closed ticket stays as it was", 'error');
        redirect();
    }

    $clear = ($_POST['set_ticket_due'] ?? '') === 'clear';
    $due = $clear ? 'NULL' : ticketDueSql($_POST['due'] ?? '');
    if (!$clear && $due === 'NULL') {
        flashAlert('Pick a date and time it is due - or Clear for none', 'error');
        redirect();
    }
    $due_at = $due === 'NULL' ? null : trim($due, "'");
    if ($due_at === ($row['ticket_due_at'] ?: null)) {
        redirect();
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_due_at = $due WHERE ticket_id = $ticket_id");

    $due_words = $due_at ? date('M j, Y g:i A', strtotime($due_at)) : '';
    logTicketHistory($ticket_id, $due_at ? "$session_name set the due date to $due_words" : "$session_name cleared the due date");
    logAudit("Ticket", "Edit", "$session_name " . ($due_at ? "set ticket " . escapeSql(ticketReference($row)) . " due $due_words" : "cleared the due date on ticket " . escapeSql(ticketReference($row))), $client_id, $ticket_id);

    flashAlert($due_at ? "Due <strong>$due_words</strong>" : 'No due date now');

    redirect();

}

if (isset($_POST['edit_ticket'])) {

    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);
    $reference = escapeSql(ticketReference($row));

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed - a closed ticket stays as it was", 'error');
        redirect();
    }

    $subject_input = trim((string) ($_POST['subject'] ?? ''));
    if ($subject_input === '') {
        flashAlert('A ticket needs a subject', 'error');
        redirect();
    }
    $subject = escapeSql(mb_substr($subject_input, 0, 500));
    $details = mysqli_real_escape_string($mysqli, (string) ($_POST['details'] ?? ''));
    $priority = ticketPriority($_POST['priority'] ?? $row['ticket_priority']);
    $priority_sql = escapeSql($priority);
    $category_id = ticketCategoryId($_POST['category_id'] ?? 0);
    $assigned_to = ticketAgentId($_POST['assigned_to'] ?? 0);
    // Our own work - never billable (functions/ticket_internal.php)
    $billable = !ticketIsOwnWork($row) && intval($_POST['billable'] ?? 0) ? 1 : 0;
    $due = ticketDueSql($_POST['due'] ?? '');
    $notify = intval($_POST['contact_notify'] ?? 0);

    // Another SLA plan picked on Planning - no SLA, or one still in use (or the one it has); the same as before is no change
    $sla_change = null;
    // The same one kept: was it picked by hand (not what the client and priority give)? Then saving the form keeps it,
    // until the priority changes - that gives the new priority's plan, as changing it anywhere else does
    $sla_by_hand = isset($_POST['sla_id']) && intval($row['ticket_sla_id']) !== intval(projectTicketsSlaOff($row) ? 0 : getTicketSlaId($row['ticket_client_id'], $row['ticket_priority']));
    if (isset($_POST['sla_id']) && intval($_POST['sla_id']) !== intval($row['ticket_sla_id'])) {
        $sla_change = intval($_POST['sla_id']);
        if ($sla_change && !mysqli_num_rows(mysqli_query($mysqli, "SELECT sla_id FROM slas WHERE sla_id = $sla_change AND sla_archived_at IS NULL"))) {
            flashAlert('That SLA plan is not available', 'error');
            redirect();
        }
    }

    // A ticket that gets an agent is no longer New
    $ticket_status = intval($row['ticket_status']);
    if ($ticket_status === TICKET_STATUS_NEW && $assigned_to) {
        $ticket_status = TICKET_STATUS_OPEN;
    }

    $set = "ticket_category = $category_id, ticket_subject = '$subject', ticket_priority = '$priority_sql', ticket_billable = $billable, ticket_details = '$details',
        ticket_due_at = $due, ticket_assigned_to = $assigned_to, ticket_status = $ticket_status";

    // The contact and what it is linked to - each only from a form that showed it
    // (a ticket with no client has no contact, asset or site), and only the client's own
    $contact_id = intval($row['ticket_contact_id']);
    if (isset($_POST['contact_id'])) {
        $contact_id = ticketClientOwnedId('contact', $_POST['contact_id'], $client_id);
        $set .= ", ticket_contact_id = $contact_id";
    }
    // Its assets - saved, with what changed noted, once the rest is
    $assets = ticketAssetsPosted($client_id);
    $location_now = intval($row['ticket_location_id']);
    if (isset($_POST['location_id'])) {
        $location_now = ticketClientOwnedId('location', $_POST['location_id'], $client_id);
        $set .= ", ticket_location_id = $location_now";
    }
    if (isset($_POST['vendor_id'])) {
        // Its vendor stays, even one that isn't the client's any more
        $set .= ", ticket_vendor_id = " . ticketClientOwnedId('vendor', $_POST['vendor_id'], $client_id, $row['ticket_vendor_id']);
    }
    if (isset($_POST['vendor_ticket_number'])) {
        $set .= ", ticket_vendor_ticket_number = '" . escapeSql(mb_substr(trim((string) $_POST['vendor_ticket_number']), 0, 255)) . "'";
    }
    if (isset($_POST['project_id'])) {
        $set .= ", ticket_project_id = " . ticketProjectId($_POST['project_id'], $client_id, $row['ticket_project_id']);
    }

    mysqli_query($mysqli, "UPDATE tickets SET $set WHERE ticket_id = $ticket_id");
    // Pictures pasted in kept as its files, and any taken out deleted (functions/ticket_pictures.php)
    ticketPicturesSaveTicket($ticket_id, ['fetch' => true, 'adopt' => 'client', 'prune' => true]);
    // Out of a project, its SLA counts from now (functions/project_tickets.php)
    projectTicketLeft($ticket_id, $row['ticket_project_id']);
    // A plan picked is pinned and its deadlines worked out again, and one picked before stays while the priority and project do;
    // otherwise the plan follows the client and priority, as before
    $sla_pick = $sla_change;
    if ($sla_pick === null && $sla_by_hand && $priority === $row['ticket_priority']
        && intval(getFieldById('tickets', $ticket_id, 'ticket_project_id')) === intval($row['ticket_project_id'])) {
        $sla_pick = intval($row['ticket_sla_id']);
    }
    applyTicketSla($ticket_id, $sla_pick);
    if ($ticket_status !== intval($row['ticket_status'])) {
        syncTicketSlaClock($ticket_id);
    }

    if ($assets !== null) {
        $assets_before = [intval($row['ticket_asset_id']), ticketOtherAssetIds($ticket_id, $row['ticket_asset_id'])];
        ticketAssetsSave($ticket_id, $assets[0], $assets[1], $assets_before);
    }

    // ...and the tags with their marker
    if (isset($_POST['tags_form'])) {
        $tags_before = tagIdsForRecord('ticket', $ticket_id);
        $tags_after = tagSetForRecord('ticket', $ticket_id, (array) ($_POST['tags'] ?? []));
        $tags_text = tagChangeText($tags_before, $tags_after);
        if ($tags_text !== '') {
            logTicketHistory($ticket_id, escapeSql(stripslashes((string) $session_name) . " $tags_text"));
        }
    }

    // The trail for what changed - the same entries the dedicated pickers write
    // What else changed, worded as changing it from the header and Details words it
    if (mb_substr($subject_input, 0, 500) !== (string) $row['ticket_subject']) {
        logTicketHistory($ticket_id, "$session_name changed the subject to $subject");
    }
    if ($category_id !== intval($row['ticket_category'])) {
        $category_before = intval($row['ticket_category']) ? (string) getFieldById('categories', $row['ticket_category'], 'category_name') : 'Not categorized';
        $category_after = $category_id ? (string) getFieldById('categories', $category_id, 'category_name') : 'Not categorized';
        logTicketHistory($ticket_id, "$session_name changed the category from " . escapeSql($category_before) . " to " . escapeSql($category_after));
    }
    if ($billable !== intval($row['ticket_billable'])) {
        logTicketHistory($ticket_id, "$session_name made the ticket " . ($billable ? 'billable' : 'not billable'));
    }
    if ($location_now !== intval($row['ticket_location_id'])) {
        logTicketHistory($ticket_id, $location_now ? "$session_name set the site to " . escapeSql((string) getFieldById('locations', $location_now, 'location_name')) : "$session_name took the site off");
    }
    $due_now = $due === 'NULL' ? null : trim($due, "'");
    if ($due_now !== ($row['ticket_due_at'] ?: null)) {
        logTicketHistory($ticket_id, $due_now ? "$session_name set the due date to " . date('M j, Y g:i A', strtotime($due_now)) : "$session_name cleared the due date");
    }
    if ($row['ticket_priority'] !== $priority) {
        logTicketHistory($ticket_id, "$session_name changed priority from " . escapeSql($row['ticket_priority']) . " to $priority_sql");
    }
    if (intval($row['ticket_assigned_to']) !== $assigned_to) {
        if ($assigned_to) {
            logTicketHistory($ticket_id, ticketAssignHistoryText($assigned_to, escapeSql(getFieldById('users', $assigned_to, 'user_name'))));
            ticketNotifyAgent($assigned_to, $row, "Ticket " . ticketReference($row) . " - Subject: " . $subject_input . " has been assigned to you by $session_name");
            ticketMailAssigned($assigned_to, [$ticket_id], stripslashes($session_name));
        } else {
            logTicketHistory($ticket_id, "$session_name unassigned the ticket");
        }
    }
    if (intval($row['ticket_contact_id']) !== $contact_id) {
        $contact_name = $contact_id ? escapeSql(getFieldById('contacts', $contact_id, 'contact_name')) : 'No one';
        logTicketHistory($ticket_id, "$session_name changed the contact from " . ($row['contact_name'] ? escapeSql($row['contact_name']) : 'No one') . " to $contact_name");
    }
    // Its vendor and project, as the Linked card's windows wrote them
    $vendor_now = intval(getFieldById('tickets', $ticket_id, 'ticket_vendor_id'));
    if ($vendor_now !== intval($row['ticket_vendor_id'])) {
        logTicketHistory($ticket_id, $vendor_now ? "$session_name set the vendor to " . escapeSql((string) getFieldById('vendors', $vendor_now, 'vendor_name')) : "$session_name removed the vendor");
    }
    if ($sla_change !== null && intval(getFieldById('tickets', $ticket_id, 'ticket_sla_id')) === $sla_change) {
        $sla_before = intval($row['ticket_sla_id']) ? (string) getFieldById('slas', $row['ticket_sla_id'], 'sla_name') : 'None';
        $sla_after = $sla_change ? (string) getFieldById('slas', $sla_change, 'sla_name') : 'None';
        logTicketHistory($ticket_id, "$session_name changed SLA from " . escapeSql($sla_before) . " to " . escapeSql($sla_after));
    }
    $project_now = intval(getFieldById('tickets', $ticket_id, 'ticket_project_id'));
    // Its phase - one of its project's, or none; moved to another project, it leaves its old one's (functions/project_phase.php)
    if (projectPhasesReady() && (isset($_POST['project_phase_id']) || $project_now !== intval($row['ticket_project_id']))) {
        ticketSetPhase($ticket_id, $project_now ? intval($_POST['project_phase_id'] ?? 0) : 0);
    }
    if ($project_now !== intval($row['ticket_project_id'])) {
        logTicketHistory($ticket_id, $project_now ? "$session_name added the ticket to project " . escapeSql((string) getFieldById('projects', $project_now, 'project_name')) : "$session_name took the ticket out of its project");
    }

    // Let the contact know about it, when asked
    if ($notify && $contact_id && empty($row['ticket_closed_at'])) {
        ticketMailCreated($ticket_id, [], false);
    }

    // Custom action/notif handler
    triggerCustomAction('ticket_update', $ticket_id);

    logAudit("Ticket", "Edit", "$session_name edited ticket $reference", $client_id, $ticket_id);

    flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> saved");

    redirect();

}

// A link to the ticket emailed to one who is copied in - the email Add CC sent when asked, now from the paper plane beside them
if (isset($_GET['email_ticket_cc'])) {

    validateCSRFToken();

    $cc_id = intval($_GET['email_ticket_cc']);
    $cc = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_cc_email, ticket_cc_ticket_id, " . ticketCcVendorColumn() . " FROM ticket_ccs WHERE ticket_cc_id = $cc_id"));
    if (!$cc) {
        flashAlert('They are no longer copied in', 'error');
        redirect();
    }
    $row = ticketForRequest($cc['ticket_cc_ticket_id'], 2);
    $ticket_id = intval($row['ticket_id']);

    // Never someone at the vendor - the link opens the client's ticket and its conversation (functions/ticket_vendor.php)
    if (intval($cc['ticket_cc_vendor']) === 1) {
        flashAlert("<strong>" . escapeHtml($cc['ticket_cc_email']) . "</strong> is at the vendor, so isn't sent the link to the ticket - email them a reply instead", 'error');
        redirect();
    }

    if (empty($config_smtp_provider) || !ticketMailCcsAdded($ticket_id, [$cc['ticket_cc_email']], stripslashes($session_name))) {
        flashAlert('That email could not be queued - check the mail settings', 'error');
        redirect();
    }

    logTicketHistory($ticket_id, "$session_name emailed " . escapeSql($cc['ticket_cc_email']) . " a link to the ticket");
    logAudit("Ticket", "Edit", "$session_name emailed CC " . escapeSql($cc['ticket_cc_email']) . " a link to ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_id);

    flashAlert("Emailed <strong>" . escapeHtml($cc['ticket_cc_email']) . "</strong> a link to the ticket");

    redirect();

}

/*
 * A CC moved between the client's people and the vendor's (functions/ticket_vendor.php) - vendor=1 for the vendor's, 0
 * for the client's. A vendor CC gets none of the client's emails, only the replies sent to them, and what they write
 * back stays an internal note.
 */
if (isset($_GET['vendor_ticket_cc'])) {

    validateCSRFToken();

    $cc_id = intval($_GET['vendor_ticket_cc']);
    $vendor = intval($_GET['vendor'] ?? 0) === 1;
    $cc = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_cc_email, ticket_cc_ticket_id FROM ticket_ccs WHERE ticket_cc_id = $cc_id"));
    if (!$cc) {
        flashAlert('They are no longer copied in', 'error');
        redirect();
    }
    $row = ticketForRequest($cc['ticket_cc_ticket_id'], 2);
    $ticket_id = intval($row['ticket_id']);
    $cc_email = escapeSql($cc['ticket_cc_email']);

    if (!ticketVendorCcsReady()) {
        flashAlert('Run the database update first (Admin > Update)', 'error');
        redirect();
    }
    if (ticketCcSetVendor($ticket_id, $cc['ticket_cc_email'], $vendor)) {
        logTicketHistory($ticket_id, "$session_name made $cc_email " . ($vendor ? "a CC at the vendor" : "one of the client's CCs"));
        logAudit("Ticket", "Edit", "$session_name made $cc_email " . ($vendor ? 'a vendor CC' : "a client CC") . " on ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_id);
    }

    flashAlert("<strong>" . escapeHtml($cc['ticket_cc_email']) . "</strong> " . ($vendor
        ? "is a CC at the vendor now - they only get the replies you send them, and what they write back stays an internal note"
        : "is one of the client's CCs now - they get the client's emails about the ticket, and their replies count as the client's"));

    redirect();

}

/*
 * Waiting on the vendor, by hand (functions/ticket_vendor.php): wait=0 stops it - they answered by phone or in their portal -
 * and wait=1 starts it, for a case opened with them another way. Either way it is a fresh wait, from now
 */
if (isset($_GET['vendor_wait'])) {

    validateCSRFToken();

    $row = ticketForRequest($_GET['vendor_wait'], 2);
    $ticket_id = intval($row['ticket_id']);
    $wait = intval($_GET['wait'] ?? 0) === 1;

    if (!ticketVendorWaitReady()) {
        flashAlert('Run the database update first (Admin > Update)', 'error');
        redirect();
    }
    if (!ticketIsOpen($row)) {
        flashAlert('The ticket is ' . (empty($row['ticket_closed_at']) ? 'resolved' : 'closed') . ' - it waits on nobody', 'error');
        redirect();
    }

    $vendor = trim((string) getFieldById('vendors', intval($row['ticket_vendor_id']), 'vendor_name'));
    $vendor = $vendor !== '' ? $vendor : 'the vendor';
    if ($wait) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_vendor_waiting_at = NOW(), ticket_vendor_chased_at = NULL WHERE ticket_id = $ticket_id");
        $state = ticketVendorWaitState(ticketVendorWaitRow($ticket_id));
        logTicketHistory($ticket_id, "$session_name set it waiting on " . escapeSql($vendor));
        flashAlert('Waiting on ' . escapeHtml($vendor) . ($state ? ' - if they haven\'t answered by ' . escapeHtml(date('D, M j, g:i A', strtotime($state['due']))) . ', '
            . (intval($row['ticket_assigned_to']) ? escapeHtml((string) $row['user_name']) . ' is told' : 'the admins are told, as nobody has it') : ''));
    } else {
        if (ticketVendorWaitStop($ticket_id)) {
            logTicketHistory($ticket_id, "$session_name stopped it waiting on " . escapeSql($vendor));
        }
        flashAlert('No longer waiting on ' . escapeHtml($vendor));
    }

    redirect();

}

if (isset($_GET['delete_ticket_cc'])) {

    validateCSRFToken();

    $cc_id = intval($_GET['delete_ticket_cc']);
    $cc = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_cc_email, ticket_cc_ticket_id FROM ticket_ccs WHERE ticket_cc_id = $cc_id"));
    if (!$cc) {
        flashAlert('That CC was already removed', 'error');
        redirect();
    }
    $row = ticketForRequest($cc['ticket_cc_ticket_id'], 2);
    $ticket_id = intval($row['ticket_id']);
    $cc_email = escapeSql($cc['ticket_cc_email']);

    mysqli_query($mysqli, "DELETE FROM ticket_ccs WHERE ticket_cc_id = $cc_id");

    logTicketHistory($ticket_id, "$session_name removed $cc_email as a CC");

    logAudit("Ticket", "Edit", "$session_name removed $cc_email as a CC on ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_id);

    flashAlert("Removed CC <strong>" . escapeHtml($cc['ticket_cc_email']) . "</strong>", 'error');

    redirect();

}

// Takes one asset off a ticket (the x beside it on the ticket page) - its main one too, the first
// of the others by name taking its place. delete_ticket_additional_asset is the name from before.
if (isset($_GET['remove_ticket_asset']) || isset($_GET['delete_ticket_additional_asset'])) {

    validateCSRFToken();

    $row = ticketForRequest($_GET['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);
    $asset_id = intval($_GET['remove_ticket_asset'] ?? $_GET['delete_ticket_additional_asset']);
    $main_asset_id = intval($row['ticket_asset_id']);
    $other_asset_ids = ticketOtherAssetIds($ticket_id, $main_asset_id);

    // Named only when it was on this ticket - any other id would say another client's asset name back
    if ($asset_id && ($asset_id === $main_asset_id || in_array($asset_id, $other_asset_ids, true))) {
        $asset_name = (string) getFieldById('assets', $asset_id, 'asset_name');
        $left = array_values(array_diff($other_asset_ids, [$asset_id]));
        $new_main = $asset_id === $main_asset_id ? intval(array_shift($left)) : $main_asset_id;
        ticketAssetsSave($ticket_id, $new_main, $left, [$main_asset_id, $other_asset_ids]);
        logAudit("Ticket", "Edit", "$session_name removed asset " . escapeSql($asset_name) . " from ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_id);
        flashAlert("Removed asset <strong>" . escapeHtml($asset_name) . "</strong> from the ticket", 'error');
    } else {
        flashAlert("That asset isn't on this ticket any more", 'error');
    }

    redirect();

}

// Closed tickets are the record of work done - kept, not deleted
if (isset($_GET['delete_ticket'])) {

    validateCSRFToken();

    $row = ticketForRequest($_GET['delete_ticket'], 3);
    $ticket_id = intval($row['ticket_id']);
    $reference = escapeSql(ticketReference($row));

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed - closed tickets are kept, not deleted", 'error');
        redirect();
    }
    // Not while its time is on a timesheet waiting for approval (functions/timesheets.php)
    if (($timesheet_held = timesheetDeleteBlocked($ticket_id)) !== '') {
        flashAlert(escapeHtml($timesheet_held), 'error');
        redirect();
    }

    ticketDeleteForGood($ticket_id);

    logAudit("Ticket", "Delete", "$session_name deleted $reference - " . escapeSql($row['ticket_subject']) . " along with all replies", $client_id);

    flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> along with all replies deleted", 'error');

    triggerCustomAction('ticket_delete', $ticket_id);

    redirect("tickets.php");

}

if (isset($_POST['bulk_delete_tickets'])) {

    validateCSRFToken();

    $count = $kept = $held = 0;
    foreach (ticketsForBulk(3) as $ticket_id => $row) {
        if (!empty($row['ticket_closed_at'])) {
            $kept++;
            continue;
        }
        // Its time is on a timesheet waiting for approval (functions/timesheets.php)
        if (timesheetDeleteBlocked($ticket_id) !== '') {
            $held++;
            continue;
        }
        ticketDeleteForGood($ticket_id);
        logAudit("Ticket", "Delete", "$session_name deleted ticket " . escapeSql(ticketReference($row)) . " - " . escapeSql($row['ticket_subject']), intval($row['ticket_client_id']));
        triggerCustomAction('ticket_delete', $ticket_id);
        $count++;
    }

    logAudit("Ticket", "Bulk Delete", "$session_name deleted $count ticket(s)");

    flashAlert("Deleted <strong>$count</strong> ticket" . ($count === 1 ? '' : 's') . ($kept ? ", kept <strong>$kept</strong> closed - closed tickets are not deleted" : '')
        . ($held ? ", kept <strong>$held</strong> with time on a timesheet waiting for approval" : ''), 'error');

    redirect();

}

// Seen, without opening each one - only this agent's bold goes (functions/ticket_read.php)
if (isset($_POST['bulk_mark_tickets_read'])) {

    validateCSRFToken();

    $ticket_ids = array_keys(ticketsForBulk(1));
    ticketMarkRead($ticket_ids, $session_user_id);

    $count = count($ticket_ids);
    flashAlert("Marked <strong>$count</strong> ticket" . ($count === 1 ? '' : 's') . " as read");

    redirect();

}

if (isset($_POST['bulk_edit_tickets'])) {

    validateCSRFToken();

    // Each field only when one was picked - "No change" leaves it as it is (functions/bulk_edit.php)
    $set_agent = bulkEditPicked('assign_to');
    $assign_to = $set_agent ? ticketAgentId($_POST['assign_to']) : 0;
    if ($set_agent && intval($_POST['assign_to']) && !$assign_to) {
        flashAlert('Pick an active agent', 'error');
        redirect();
    }
    $set_priority = bulkEditPicked('priority');
    $priority = $set_priority ? (string) $_POST['priority'] : '';
    if ($set_priority && !in_array($priority, TICKET_PRIORITIES, true)) {
        flashAlert('That is not a priority', 'error');
        redirect();
    }
    $set_category = bulkEditPicked('category');
    $category_id = $set_category ? ticketCategoryId($_POST['category']) : 0;
    // A project goes on the tickets of its own client, or on any for an internal one - the others are skipped
    $set_project = bulkEditPicked('project_id');
    $project_input = $set_project ? intval($_POST['project_id']) : 0;
    $project_name = $project_input ? (string) getFieldById('projects', $project_input, 'project_name') : '';
    // A phase of the project they're on - a ticket moved to another project leaves its old one's
    $set_phase = projectPhasesReady() && bulkEditPicked('project_phase_id');
    $phase_input = $set_phase ? intval($_POST['project_phase_id']) : 0;
    $phase_row = $phase_input ? projectPhaseRow($phase_input) : null;
    if ($set_phase && $phase_input && !$phase_row) {
        flashAlert('That phase no longer exists', 'error');
        redirect();
    }
    if (!$set_agent && !$set_priority && !$set_category && !$set_project && !$set_phase) {
        flashAlert('Nothing picked to change', 'warning');
        redirect();
    }

    $agent_name = $assign_to ? (string) getFieldById('users', $assign_to, 'user_name') : 'No One';
    $agent_name_sql = escapeSql($agent_name);
    $category_name = $category_id ? (string) getFieldById('categories', $category_id, 'category_name') : 'Not categorized';

    // for Undo on the message - the priority and category go back through their own steps; who it's assigned to stays
    $undo = [];
    if ($set_priority) {
        $undo[] = [undoSnapshot('tickets', 'ticket_id', $_POST['ticket_ids'] ?? [], ['ticket_priority'], 'ticket_client_id'), 'ticket_priority'];
    }
    if ($set_category) {
        $undo[] = [undoSnapshot('tickets', 'ticket_id', $_POST['ticket_ids'] ?? [], ['ticket_category'], 'ticket_client_id'), 'ticket_category'];
    }
    if ($set_project) {
        $undo[] = [undoSnapshot('tickets', 'ticket_id', $_POST['ticket_ids'] ?? [], ['ticket_project_id'], 'ticket_client_id'), 'ticket_project'];
    }

    $count = $closed = $skipped = $phase_skipped = 0;
    $assigned_ids = [];
    foreach (ticketsForBulk(2) as $ticket_id => $row) {
        $changed = false;

        // A closed ticket keeps who closed it
        if ($set_agent && !empty($row['ticket_closed_at'])) {
            $closed++;
        } elseif ($set_agent) {
            $ticket_status = intval($row['ticket_status']);
            if ($ticket_status === TICKET_STATUS_NEW && $assign_to) {
                $ticket_status = TICKET_STATUS_OPEN;
            }
            mysqli_query($mysqli, "UPDATE tickets SET ticket_assigned_to = $assign_to, ticket_status = $ticket_status WHERE ticket_id = $ticket_id");
            syncTicketSlaClock($ticket_id);
            // New to Open, when Open counts as the first response (functions/ticket_status.php)
            ticketStatusMovedByAgent($ticket_id, $row['ticket_status'], $ticket_status);

            logTicketHistory($ticket_id, ticketAssignHistoryText($assign_to, $agent_name_sql));

            logAudit("Ticket", "Edit", "$session_name reassigned ticket " . escapeSql(ticketReference($row)) . " to $agent_name_sql", intval($row['ticket_client_id']), $ticket_id);

            triggerCustomAction('ticket_assign', $ticket_id);

            $assigned_ids[] = $ticket_id;
            $changed = true;
        }

        // The same change the priority picker makes - history, SLA, audit and the custom action
        if ($set_priority) {
            [$ok] = ticketChangePriority($ticket_id, $priority);
            $changed = $changed || $ok;
        }

        if ($set_category) {
            $previous = intval($row['ticket_category']) ? (string) getFieldById('categories', intval($row['ticket_category']), 'category_name') : 'Not categorized';

            mysqli_query($mysqli, "UPDATE tickets SET ticket_category = $category_id WHERE ticket_id = $ticket_id");

            if (intval($row['ticket_category']) !== $category_id) {
                logTicketHistory($ticket_id, "$session_name changed the category from " . escapeSql($previous) . " to " . escapeSql($category_name));
            }
            logAudit("Ticket", "Edit", "$session_name updated the category on ticket " . escapeSql(ticketReference($row)) . " from " . escapeSql($previous) . " to " . escapeSql($category_name), intval($row['ticket_client_id']), $ticket_id);

            triggerCustomAction('ticket_update', $ticket_id);
            $changed = true;
        }

        if ($set_project) {
            $project_id = ticketProjectId($project_input, $row['ticket_client_id']);
            if ($project_input && !$project_id) {
                $skipped++;
            } elseif (intval($row['ticket_project_id']) !== $project_id) {
                mysqli_query($mysqli, "UPDATE tickets SET ticket_project_id = $project_id WHERE ticket_id = $ticket_id");
                projectTicketMoved($ticket_id, $row['ticket_project_id']);
                logTicketHistory($ticket_id, $project_id ? "$session_name added the ticket to project " . escapeSql($project_name) : "$session_name took the ticket out of its project");
                logAudit("Ticket", "Edit", "$session_name " . ($project_id ? "added ticket " . escapeSql(ticketReference($row)) . " to project " . escapeSql($project_name) : "took ticket " . escapeSql(ticketReference($row)) . " out of its project"), intval($row['ticket_client_id']), $ticket_id);
                $changed = true;
                if (projectPhasesReady() && !$set_phase) {
                    ticketSetPhase($ticket_id, 0);
                }
            }
        }

        if ($set_phase) {
            $project_now = intval(getFieldById('tickets', $ticket_id, 'ticket_project_id'));
            if ($phase_input && !ticketPhaseId($phase_input, $project_now)) {
                $phase_skipped++;
            } elseif (ticketSetPhase($ticket_id, $phase_input)) {
                $changed = true;
            }
        }

        $count += $changed ? 1 : 0;
    }

    // One notification and one email for the lot
    $assigned = count($assigned_ids);
    if ($assigned && $assign_to && $assign_to != $session_user_id) {
        // In the bell
        mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Ticket', notification = '$assigned ticket" . ($assigned === 1 ? ' has' : 's have') . " been assigned to you by $session_name', notification_action = '/agent/tickets.php?assigned=$assign_to', notification_user_id = $assign_to");

        ticketMailAssigned($assign_to, $assigned_ids, stripslashes($session_name));
    }

    $parts = [];
    if ($set_agent) {
        $parts[] = $assign_to ? 'assigned to <strong>' . escapeHtml($agent_name) . '</strong>' : '<strong>unassigned</strong>';
    }
    if ($set_priority) {
        $parts[] = "priority <strong>$priority</strong>";
    }
    if ($set_category) {
        $parts[] = 'category <strong>' . escapeHtml($category_name) . '</strong>';
    }
    if ($set_project) {
        $parts[] = $project_input ? 'project <strong>' . escapeHtml($project_name) . '</strong>' : '<strong>no project</strong>';
    }
    if ($set_phase) {
        $parts[] = $phase_row ? 'phase <strong>' . escapeHtml($phase_row['project_phase_name']) . '</strong>' : '<strong>no phase</strong>';
    }
    logAudit("Ticket", "Bulk Edit", "$session_name edited $count ticket(s) - " . escapeSql(strip_tags(implode(', ', $parts))));

    $notes = [];
    if ($closed) {
        $notes[] = "<strong>$closed</strong> closed " . ($closed === 1 ? 'one keeps its' : 'ones keep their') . ' agent';
    }
    if ($skipped) {
        $notes[] = "<strong>$skipped</strong> skipped for the project - it is another client's";
    }
    if ($phase_skipped) {
        $notes[] = "<strong>$phase_skipped</strong> skipped for the phase - not on its project";
    }
    bulkEditFlash($count, 'ticket', 'tickets', $parts, $notes);
    $undo_names = array_keys(array_filter(['priority' => $set_priority, 'category' => $set_category, 'project' => $set_project]));
    if ($undo_names) {
        $undo_label = count($undo_names) > 1 ? implode(', ', array_slice($undo_names, 0, -1)) . ' and ' . end($undo_names) : $undo_names[0];
        undoOfferChangesOf($undo, ucfirst($undo_label) . " put back on <strong>{n}</strong> ticket{s}", 'module_support');
    }

    redirect();

}

if (isset($_POST['merge_tickets'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $parent = ticketMergeTarget($_POST['merge_into_ticket_id'] ?? 0);
    $comment = escapeSql($_POST['merge_comment'] ?? '');
    $move_replies = intval($_POST['merge_move_replies'] ?? 0) === 1;

    // A ticket only merges into one of its own client's - another client's would see the conversation
    $merged = [];
    $skipped = $other_client = 0;
    foreach (ticketsForBulk(2) as $ticket_id => $row) {
        if ($ticket_id === intval($parent['ticket_id']) || !empty($row['ticket_closed_at'])) {
            $skipped++;
            continue;
        }
        if (intval($row['ticket_client_id']) !== intval($parent['ticket_client_id'])) {
            $other_client++;
            continue;
        }
        ticketMergeInto($row, $parent, $comment, $move_replies);
        $merged[] = $row;
    }
    $count = count($merged);

    // One ticket merged - on to the one it went into
    if ($count === 1 && !$skipped && !$other_client) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($merged[0])) . "</strong> merged into <strong>" . escapeHtml(ticketReference($parent)) . "</strong>");
        redirect(ticketUrl($parent['ticket_id'], $parent['ticket_client_id']));
    }

    flashAlert("<strong>$count</strong> ticket" . ($count === 1 ? '' : 's') . " merged into <strong>" . escapeHtml(ticketReference($parent)) . "</strong>"
        . ($skipped ? ", <strong>$skipped</strong> left - closed already, or the ticket itself" : '')
        . ($other_client ? ", <strong>$other_client</strong> left - another client's" : ''), $count ? 'success' : 'error');

    redirect();

}

if (isset($_POST['bulk_resolve_tickets'])) {

    validateCSRFToken();

    $details = mysqli_real_escape_string($mysqli, (string) ($_POST['bulk_details'] ?? ''));
    $time_worked = escapeSql(ticketTimeWorked($_POST['time'] ?? ''));
    $private_note = intval($_POST['bulk_private_note'] ?? 0);
    $reply_type = $private_note ? 'Internal' : 'Public';

    $count = $skipped_tasks = $skipped_done = 0;
    foreach (ticketsForBulk(2) as $ticket_id => $row) {
        if (!ticketIsOpen($row)) {
            $skipped_done++;
            continue;
        }
        // Tasks have to be finished first
        if (ticketOpenTaskCount($ticket_id)) {
            $skipped_tasks++;
            continue;
        }

        ticketResolve($row);

        $resolve_reply_id = 0;
        if ($details !== '' || $time_worked !== '00:00:00') {
            mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$details', ticket_reply_type = '$reply_type', ticket_reply_time_worked = '$time_worked', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");
            $resolve_reply_id = mysqli_insert_id($mysqli);
        }

        // Client notification email - it carries the details, so their reply keeps who it went to
        if (intval($config_ticket_client_general_notifications) === 1 && !$private_note) {
            ticketMailResolved($ticket_id, (string) ($_POST['bulk_details'] ?? ''), $resolve_reply_id);
        } else {
            ticketReplyEmailed($resolve_reply_id, false);
        }
        $count++;
    }

    flashAlert("Resolved <strong>$count</strong> ticket" . ($count === 1 ? '' : 's')
        . ($skipped_tasks ? ", <strong>$skipped_tasks</strong> not resolved - they have open tasks" : '')
        . ($skipped_done ? ", <strong>$skipped_done</strong> resolved or closed already" : ''), $skipped_tasks ? 'warning' : 'success');

    redirect();

}

if (isset($_POST['bulk_ticket_reply'])) {

    validateCSRFToken();

    // The placeholders are filled in for each ticket, below
    $reply_raw = ticketHtmlTrimEnd((string) ($_POST['bulk_reply_details'] ?? ''));
    $canned_response_ids = (array) ($_POST['canned_response_ids'] ?? []);
    $canned_response_file_ids = (array) ($_POST['canned_response_file_ids'] ?? []);
    $status_input = intval($_POST['bulk_status'] ?? 0);
    $time_worked = escapeSql(ticketTimeWorked($_POST['time'] ?? ''));
    $private_note = intval($_POST['bulk_private_reply'] ?? 0);
    $reply_type = $private_note ? 'Internal' : 'Public';

    $count = $skipped = 0;
    foreach (ticketsForBulk(2) as $ticket_id => $row) {
        // A closed ticket takes no more replies
        if (!empty($row['ticket_closed_at'])) {
            $skipped++;
            continue;
        }
        $original_status = intval($row['ticket_status']);
        $ticket_status = in_array($status_input, ticketReplyStatuses($original_status), true) ? $status_input : $original_status;
        // Left as it is, a New ticket becomes Open - as a reply on the ticket makes it
        if ($ticket_status === TICKET_STATUS_NEW) {
            $ticket_status = TICKET_STATUS_OPEN;
        }
        // Resolving waits for the tasks
        if ($ticket_status === TICKET_STATUS_RESOLVED && $original_status !== TICKET_STATUS_RESOLVED && ticketOpenTaskCount($ticket_id)) {
            $ticket_status = $original_status;
        }
        $reference = escapeSql(ticketReference($row));
        $subject = escapeSql($row['ticket_subject']);

        // Mark FR time if required - internal notes don't count as a response
        if (empty($row['ticket_first_response_at']) && $reply_type === 'Public') {
            setTicketFirstResponse($ticket_id);
        }

        // No @mentions here - one note to many tickets tells nobody, so any are left as text
        $reply_text = ticketMentionsFromHtml(cannedResponsePlaceholders($reply_raw, $ticket_id, stripslashes($session_name)), 0, false)[0];
        $reply = mysqli_real_escape_string($mysqli, $reply_text);
        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$reply', ticket_reply_time_worked = '$time_worked', ticket_reply_type = '$reply_type', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");
        $bulk_reply_id = mysqli_insert_id($mysqli);
        // Its pictures each ticket's own files (functions/ticket_pictures.php)
        ticketPicturesSaveReply($bulk_reply_id, ['fetch' => true, 'adopt' => 'client']);
        cannedResponseRecordUses($canned_response_ids, $ticket_id, $session_user_id);
        // The files of the canned responses that went into it, on each ticket and in its email
        $bulk_attachments = filterEmailableAttachments(cannedResponseAttachFiles($canned_response_file_ids, $ticket_id, $bulk_reply_id, $session_user_id));

        // Out of Resolved into a working status is a reopen - the resolved time goes and the resolution clock runs again
        $reopen = $original_status === TICKET_STATUS_RESOLVED && $ticket_status !== TICKET_STATUS_RESOLVED && $ticket_status !== TICKET_STATUS_CLOSED;
        mysqli_query($mysqli, "UPDATE tickets SET ticket_status = $ticket_status, ticket_updated_at = NOW()" . ($reopen ? ", ticket_resolved_at = NULL" : "") . " WHERE ticket_id = $ticket_id");
        syncTicketSlaClock($ticket_id);
        if ($reopen) {
            resetTicketResolutionSla($ticket_id);
        }

        if ($ticket_status !== $original_status && $ticket_status !== TICKET_STATUS_RESOLVED) {
            logTicketHistory($ticket_id, "$session_name set the status to " . escapeSql(getTicketStatusName($ticket_status)));
            // A status that counts as the first response, for a ticket nobody has answered yet
            ticketStatusMovedByAgent($ticket_id, $original_status, $ticket_status);
        }

        logAudit("Ticket", "Reply", "$session_name replied to ticket $reference - $subject and was a $reply_type reply", intval($row['ticket_client_id']), $ticket_id);

        triggerCustomAction($reply_type === 'Internal' ? 'ticket_reply_agent_internal' : 'reply_reply_agent_public', $ticket_id);

        // Resolve the ticket, if it is actually moving into Resolved
        if ($ticket_status === TICKET_STATUS_RESOLVED && $original_status !== TICKET_STATUS_RESOLVED) {
            mysqli_query($mysqli, "UPDATE tickets SET ticket_resolved_at = NOW() WHERE ticket_id = $ticket_id");
            setTicketResolutionSlaMet($ticket_id);
            logTicketHistory($ticket_id, "$session_name resolved the ticket");
            logAudit("Ticket", "Resolve", "$session_name resolved ticket $reference", intval($row['ticket_client_id']), $ticket_id);
            triggerCustomAction('ticket_resolve', $ticket_id);
        }

        // Email the client and CCs about a public update - the reply keeps who it went to
        if (!$private_note) {
            ticketMailReply($ticket_id, $reply_text, stripslashes($session_name), false, $bulk_attachments['send'], $bulk_reply_id);
        } else {
            ticketReplyEmailed($bulk_reply_id, false);
        }

        // Tell the agent it is assigned to, and whoever opened it
        ticketNotifyAgent($row['ticket_assigned_to'], $row, "$session_name updated Ticket " . ticketReference($row) . " - Subject: " . $row['ticket_subject'] . " that is assigned to you");
        if (intval($row['ticket_created_by']) !== intval($row['ticket_assigned_to'])) {
            ticketNotifyAgent($row['ticket_created_by'], $row, "$session_name updated Ticket " . ticketReference($row) . " - Subject: " . $row['ticket_subject'] . " that you opened");
        }
        $count++;
    }

    flashAlert("Updated <strong>$count</strong> ticket" . ($count === 1 ? '' : 's') . ($skipped ? ", <strong>$skipped</strong> closed left as they were" : ''));

    redirect();

}

// New ticket for each asset picked on the assets list
if (isset($_POST['bulk_add_asset_ticket'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $assigned_to = ticketAgentId($_POST['bulk_assigned_to'] ?? 0);
    $ticket_status = $assigned_to ? TICKET_STATUS_OPEN : TICKET_STATUS_NEW;
    $subject_input = trim((string) ($_POST['bulk_subject'] ?? ''));
    $priority = escapeSql(ticketPriority($_POST['bulk_priority'] ?? ''));
    $category_id = ticketCategoryId($_POST['bulk_category'] ?? 0);
    $details = mysqli_real_escape_string($mysqli, (string) ($_POST['bulk_details'] ?? ''));
    $project_input = intval($_POST['bulk_project'] ?? 0);
    $ticket_template_id = intval($_POST['bulk_ticket_template_id'] ?? 0);
    $billable = intval($_POST['bulk_billable'] ?? 0) ? 1 : 0;
    $ticket_prefix = escapeSql($config_ticket_prefix);

    // A template fills in what was left empty, and what it asks for is answered once for them all
    $template = ticketTemplateRow($ticket_template_id);
    $fill_in_answers = null;
    if ($template) {
        $subject_input = $subject_input !== '' ? $subject_input : (string) $template['ticket_template_subject'];
        $details = $details !== '' ? $details : mysqli_real_escape_string($mysqli, (string) $template['ticket_template_details']);
        $fill_in_answers = ticketFillInAnswers(ticketTemplateFillInsFor($ticket_template_id), $_POST['fill_ins'] ?? [], $fill_in_error);
        if ($fill_in_answers === null) {
            flashAlert($fill_in_error, 'error');
            redirect();
        }
    }

    $ticket_ids = [];
    foreach (array_unique(array_map('intval', (array) ($_POST['asset_ids'] ?? []))) as $asset_id) {
        $asset = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT asset_client_id, asset_name, asset_location_id,
            (SELECT IF(COUNT(*) = 1, MIN(ca.contact_id), 0) FROM contact_assets ca JOIN contacts c ON c.contact_id = ca.contact_id AND c.contact_archived_at IS NULL WHERE ca.asset_id = assets.asset_id) AS contact_id FROM assets WHERE asset_id = $asset_id"));
        if (!$asset) {
            continue;
        }
        $client_id = intval($asset['asset_client_id']);
        enforceClientAccess();

        // The person using it - when it is just one - and where it is
        $contact_id = ticketClientOwnedId('contact', $asset['contact_id'], $client_id);
        $location_id = ticketClientOwnedId('location', $asset['asset_location_id'], $client_id);
        $project_id = ticketProjectId($project_input, $client_id);
        // The asset's name goes in front - unless the subject says where, with [Asset]
        $subject = escapeSql(mb_substr(stripos($subject_input, '[asset]') !== false ? $subject_input : $asset['asset_name'] . ' - ' . $subject_input, 0, 500));

        mysqli_query($mysqli, "UPDATE settings SET config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number), config_ticket_next_number = config_ticket_next_number + 1 WHERE company_id = 1");
        $ticket_number = mysqli_insert_id($mysqli);
        $url_key = randomString(32);

        mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$ticket_prefix', ticket_number = $ticket_number, ticket_source = 'Agent', ticket_category = $category_id,
            ticket_subject = '$subject', ticket_details = '$details', ticket_priority = '$priority', ticket_billable = " . (clientIsOwn($client_id) ? 0 : $billable) . ", ticket_status = $ticket_status,
            ticket_asset_id = $asset_id, ticket_contact_id = $contact_id, ticket_location_id = $location_id, ticket_created_by = $session_user_id,
            ticket_assigned_to = $assigned_to, ticket_url_key = '$url_key', ticket_client_id = $client_id, ticket_project_id = $project_id");
        $ticket_id = mysqli_insert_id($mysqli);
        applyTicketSla($ticket_id);

        // Tasks from the modal, then the template's - its tags and due time too, and [Asset] filled in
        foreach ((array) ($_POST['tasks'] ?? []) as $task) {
            $task_name = escapeSql(mb_substr(trim((string) $task), 0, 255));
            if ($task_name !== '') {
                mysqli_query($mysqli, "INSERT INTO tasks SET task_name = '$task_name', task_ticket_id = $ticket_id");
            }
        }
        if ($template) {
            ticketTemplateFinish($ticket_id, $ticket_template_id, true, true, $fill_in_answers);
        }
        ticketPicturesSaveTicket($ticket_id, ['fetch' => true, 'adopt' => 'client']);

        logAudit("Ticket", "Create", "$session_name created ticket $ticket_prefix$ticket_number - $subject", $client_id, $ticket_id);
        triggerCustomAction('ticket_create', $ticket_id);
        $ticket_ids[] = $ticket_id;
    }
    $count = count($ticket_ids);

    // The agent they went to hears once, about all of them
    if ($ticket_ids && $assigned_to) {
        ticketMailAssigned($assigned_to, $ticket_ids, stripslashes($session_name));
    }

    logAudit("Ticket", "Bulk Create", "$session_name created $count ticket(s) for the assets picked");

    flashAlert("Created <strong>$count</strong> ticket" . ($count === 1 ? '' : 's') . " for the assets picked");

    redirect();

}

if (isset($_POST['add_ticket_reply'])) {

    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);
    $reference = escapeSql(ticketReference($row));
    $subject = escapeSql($row['ticket_subject']);

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed - start a new ticket instead", 'error');
        redirect();
    }

    $ticket_reply = ticketHtmlTrimEnd((string) ($_POST['ticket_reply'] ?? '')); // SQL escaped below
    $original_ticket_status = intval($row['ticket_status']);
    $ticket_status = intval($_POST['status'] ?? $original_ticket_status);

    // Only a status a reply may set; Resolved waits for the tasks
    if (!in_array($ticket_status, ticketReplyStatuses($original_ticket_status), true)) {
        $ticket_status = $original_ticket_status;
    }
    if ($ticket_status === TICKET_STATUS_RESOLVED && $original_ticket_status !== TICKET_STATUS_RESOLVED && ticketOpenTaskCount($ticket_id)) {
        flashAlert('Finish the open tasks before resolving this ticket', 'error');
        $ticket_status = $original_ticket_status;
    }

    // Time tracking, inputs & combine into string
    $ticket_reply_time_worked = escapeSql(sprintf("%02d:%02d:%02d", max(0, intval($_POST['hours'] ?? 0)), max(0, min(59, intval($_POST['minutes'] ?? 0))), max(0, min(59, intval($_POST['seconds'] ?? 0)))));
    // When it was worked - typed times set the time worked; without them it ended as it was posted (functions/ticket.php)
    $work_sql = '';
    if (ticketWorkTimesReady() && ticketTimeSeconds($ticket_reply_time_worked) > 0
        && ($work = ticketWorkRange($_POST['work_date'] ?? '', $_POST['work_start'] ?? '', $_POST['work_end'] ?? ''))) {
        $ticket_reply_time_worked = ticketWorkTimeWorked($work, $ticket_reply_time_worked);
        $work_sql = ", ticket_reply_work_start = '{$work[0]}', ticket_reply_work_end = '{$work[1]}'";
    }

    // Who sees it: internal note, public note, or public and emailed - or texted (functions/sms.php)
    $send_email = 0;
    $send_text = 0;
    $ticket_reply_id = 0;
    $public_reply_type = intval($_POST['public_reply_type'] ?? 0);
    $ticket_reply_type = $public_reply_type ? 'Public' : 'Internal';
    if ($public_reply_type === 2) {
        $send_email = 1;
    } elseif ($public_reply_type === 3) {
        $send_text = 1;
    }
    // Who an email reply goes to - only the people in its To line, when the reply box had one, kept for the ticket
    // (functions/ticket_reply_recipients.php). With the vendor CCs alone in it, it is for the vendor: an internal note marked
    // as theirs, which the client never sees and which doesn't count as answering them (functions/ticket_vendor.php)
    $email_to = null;
    $to_vendor_only = false;
    if ($send_email && $ticket_reply !== '' && !empty($_POST['email_to_shown']) && ticketReplyRecipientsReady()) {
        $email_to = ticketReplyRecipientsPick($ticket_id, (array) ($_POST['email_to'] ?? []));
        $to_vendor_only = $email_to && ticketVendorCcsReady() && !array_filter($email_to, function ($recipient) {
            return ($recipient['group'] ?? '') !== 'vendor';
        });
        if ($to_vendor_only) {
            $ticket_reply_type = 'Internal';
        }
    }
    // Its @mentions put right - each one an agent who can open the ticket, in an internal note only (functions/ticket_mention.php) -
    // never one going to the vendor
    [$ticket_reply, $mentioned] = ticketMentionsFromHtml($ticket_reply, $row['ticket_client_id'], $ticket_reply_type === 'Internal' && !$to_vendor_only);
    $ticket_reply_html = $ticket_reply;
    // Add Signature to the end of the ticket reply if not Internal and if there is reply - its {title}, {phone} and the like
    // filled in from their contact (functions/user_contact.php)
    if ($ticket_reply !== '' && $send_email) {
        $ticket_reply .= userSignatureHtml($session_user_id);
    }
    $ticket_reply = mysqli_real_escape_string($mysqli, $ticket_reply);

    // Update Ticket Status & updated at (in case status didn't change). Out of Resolved into a working
    // status is a reopen - the resolved time goes and the resolution clock runs again
    $reopen = $original_ticket_status === TICKET_STATUS_RESOLVED && $ticket_status !== TICKET_STATUS_RESOLVED && $ticket_status !== TICKET_STATUS_CLOSED;
    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = $ticket_status, ticket_updated_at = NOW()" . ($reopen ? ", ticket_resolved_at = NULL" : "") . " WHERE ticket_id = $ticket_id");
    syncTicketSlaClock($ticket_id);
    if ($reopen) {
        resetTicketResolutionSla($ticket_id);
    }

    // Resolve the ticket, if it is actually moving into Resolved - replying on an
    // already-resolved ticket must not restamp resolved_at or re-log the resolve
    if ($ticket_status === TICKET_STATUS_RESOLVED && $original_ticket_status !== TICKET_STATUS_RESOLVED) {
        mysqli_query($mysqli, "UPDATE tickets SET ticket_resolved_at = NOW() WHERE ticket_id = $ticket_id");
        setTicketResolutionSlaMet($ticket_id);
        logTicketHistory($ticket_id, "$session_name resolved the ticket");
        logAudit("Ticket", "Resolve", "$session_name resolved ticket $reference", $client_id, $ticket_id);
        triggerCustomAction('ticket_resolve', $ticket_id);
    }

    $emailable_attachments = ['send' => [], 'skipped' => []];

    // Process reply actions, if we have a reply to work with (e.g. we're not just editing the status)
    if ($ticket_reply !== '') {

        mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$ticket_reply', ticket_reply_time_worked = '$ticket_reply_time_worked' $work_sql, ticket_reply_type = '$ticket_reply_type', ticket_reply_by = $session_user_id"
            . ($to_vendor_only ? ticketReplyVendorSet() : '') . ", ticket_reply_ticket_id = $ticket_id");
        $ticket_reply_id = mysqli_insert_id($mysqli);

        // Pictures pasted into it kept as the ticket's files, not inside the reply - and the reply as it
        // now is for the mentions (functions/ticket_pictures.php)
        if (ticketPicturesSaveReply($ticket_reply_id, ['fetch' => true, 'adopt' => 'client']) && $ticket_reply_type === 'Internal') {
            $ticket_reply_html = (string) getFieldById('ticket_replies', $ticket_reply_id, 'ticket_reply');
        }

        // Store any attached files against this reply before the email is built, so
        // a public reply can carry them - the canned responses' that went into it too
        $emailable_attachments = filterEmailableAttachments(array_merge(saveTicketAttachments($ticket_id, $ticket_reply_id),
            cannedResponseAttachFiles((array) ($_POST['canned_response_file_ids'] ?? []), $ticket_id, $ticket_reply_id, $session_user_id)));

        // The canned responses picked into it, for how often each is used
        cannedResponseRecordUses((array) ($_POST['canned_response_ids'] ?? []), $ticket_id, $session_user_id);

        // Tell the agents it mentions - in ITFlow and by email
        $told = [];
        if ($mentioned) {
            ticketMentionsSync($ticket_reply_id, $mentioned);
            $told = ticketMentionsTell($row, $ticket_reply_id, $ticket_reply_html, $mentioned);
            if ($told) {
                logTicketHistory($ticket_id, "$session_name mentioned " . escapeSql(ticketMentionNames($told)) . " in an internal note");
            }
        }

        // Email the client and the CCs - the people in its To line (above) - the reply keeps who it went to, for the conversation
        $emailed_to = 0;
        if ($send_email) {
            // The reply as saved - with the signature - read back
            $emailed_to = ticketMailReply($ticket_id, (string) getFieldById('ticket_replies', $ticket_reply_id, 'ticket_reply'), stripslashes($session_name),
                $ticket_status === TICKET_STATUS_RESOLVED, $emailable_attachments['send'], $ticket_reply_id, $email_to);
            // And a text saying so, to a contact who agreed to texts - when Texts to clients says each reply (functions/sms.php) -
            // not for one to the vendor
            if ($emailed_to && !$to_vendor_only) {
                smsTicketReplyNotify($row);
            }
        } else {
            ticketReplyEmailed($ticket_reply_id, false);
        }

        // Text it to the contact's mobile, or the number texting on the ticket - as it reads, without the formatting
        $texted = $send_text ? smsTicketReplySend($row, $ticket_reply_id, $ticket_reply_html, intval($session_user_id)) : null;

        // Tell the agent it is assigned to, and whoever opened it - unless it mentions them, which told them already
        if (!isset($told[intval($row['ticket_assigned_to'])])) {
            ticketNotifyAgent($row['ticket_assigned_to'], $row, "$session_name updated Ticket " . ticketReference($row) . " - Subject: " . $row['ticket_subject'] . " that is assigned to you");
        }
        if (intval($row['ticket_created_by']) !== intval($row['ticket_assigned_to']) && !isset($told[intval($row['ticket_created_by'])])) {
            ticketNotifyAgent($row['ticket_created_by'], $row, "$session_name updated Ticket " . ticketReference($row) . " - Subject: " . $row['ticket_subject'] . " that you opened");
        }

        // Handle first response
        if (empty($row['ticket_first_response_at']) && $ticket_reply_type === 'Public') {
            setTicketFirstResponse($ticket_id);
        }

        // Nobody had it - a reply the client sees makes it this agent's, as Assign to me
        // would (Admin > Settings > Tickets). Not an internal note: a ticket can be
        // triaged, or someone @mentioned on it, without taking it
        $taken = false;
        if ($ticket_reply_type === 'Public' && !intval($row['ticket_assigned_to']) && ticketReplyAssigns()) {
            [$taken] = ticketChangeAssignee($ticket_id, $session_user_id);
        }

        triggerCustomAction($ticket_reply_type === 'Internal' ? 'ticket_reply_agent_internal' : 'reply_reply_agent_public', $ticket_id);

        $reference_html = "<strong>" . escapeHtml(ticketReference($row)) . "</strong>" . ($taken ? ' (now assigned to you)' : '');
        if ($to_vendor_only) {
            flashAlert($emailed_to ? "Emailed to the vendor - kept on ticket $reference_html as an internal note"
                : "Kept on ticket $reference_html as an internal note but not emailed to the vendor - " . (!emailReady() ? 'mail isn\'t set up' : 'it couldn\'t be queued'), $emailed_to ? 'success' : 'warning');
        } elseif ($ticket_reply_type === 'Internal') {
            flashAlert("Internal note added to ticket $reference_html" . ($told ? " - <strong>" . escapeHtml(ticketMentionNames($told)) . "</strong> " . (count($told) === 1 ? 'was' : 'were') . " told" : ''));
        } elseif ($texted) {
            if ($texted['ok']) {
                flashAlert("Reply added to ticket $reference_html and texted to <strong>" . escapeHtml($texted['to']) . "</strong>");
            } elseif ($texted['queued']) {
                flashAlert("Reply added to ticket $reference_html - the text to <strong>" . escapeHtml($texted['to']) . "</strong> is waiting to go: " . escapeHtml($texted['error']), 'warning');
            } else {
                flashAlert("Reply added to ticket $reference_html but not texted - " . escapeHtml($texted['error']), 'error');
            }
        } elseif (!$send_email) {
            flashAlert("Public note added to ticket $reference_html - not emailed");
        } elseif ($emailed_to) {
            flashAlert("Reply added to ticket $reference_html and emailed to <strong>$emailed_to</strong> " . ($emailed_to === 1 ? 'person' : 'people'));
        } else {
            // They chose to email it - say plainly that it didn't go
            flashAlert("Reply added to ticket $reference_html but not emailed - " . (!emailReady() ? 'mail isn\'t set up' : ($email_to === [] ? 'nobody was in To' : 'there\'s no contact or CC with an email address to send it to')), 'warning');
        }

    } else {
        // A file uploaded without any accompanying text has no reply to hang off,
        // so it attaches to the ticket itself
        $emailable_attachments = filterEmailableAttachments(array_merge(saveTicketAttachments($ticket_id, null),
            cannedResponseAttachFiles((array) ($_POST['canned_response_file_ids'] ?? []), $ticket_id, null, $session_user_id)));
        flashAlert("Files attached to ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong>");
    }

    // A status that counts as the first response, for a ticket the reply didn't answer (functions/ticket_status.php)
    ticketStatusMovedByAgent($ticket_id, $original_ticket_status, $ticket_status);

    // Tell the agent about anything too large for the mail queue to carry, rather
    // than letting them assume the recipient got it
    if (!empty($emailable_attachments['skipped'])) {
        $skipped_names = [];
        foreach ($emailable_attachments['skipped'] as $skipped_attachment) {
            $skipped_names[] = escapeHtml($skipped_attachment['name']);
        }
        flashAlert("Stored on the ticket but too large to email: <strong>" . implode(', ', $skipped_names) . "</strong>", 'error');
    }

    /*
     * The reply form preselects the ticket's current status, so most replies post
     * it straight back - only record a status change when it actually changed.
     * Resolved is left out because the resolve block above already logged it
     */
    if ($ticket_status !== $original_ticket_status && $ticket_status !== TICKET_STATUS_RESOLVED) {
        logTicketHistory($ticket_id, "$session_name set the status to " . escapeSql(getTicketStatusName($ticket_status)));
    }

    // Sent - the draft of it goes (functions/ticket_reply_draft.php)
    ticketReplyDraftDelete($ticket_id, $session_user_id);

    logAudit("Ticket", "Reply", "$session_name replied to ticket $reference - $subject and was a $ticket_reply_type reply" . (!empty($texted['ok']) ? ', texted' : ''), $client_id, $ticket_id);

    redirect();

}

if (isset($_GET['delete_ticket_attachment'])) {

    validateCSRFToken();

    $attachment_id = intval($_GET['delete_ticket_attachment']);
    $attachment = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_attachment_name, ticket_attachment_reference_name, ticket_attachment_ticket_id FROM ticket_attachments WHERE ticket_attachment_id = $attachment_id LIMIT 1"));
    if (!$attachment) {
        flashAlert('That attachment no longer exists', 'error');
        redirect();
    }

    $row = ticketForRequest($attachment['ticket_attachment_ticket_id'], 3);
    $ticket_id = intval($row['ticket_id']);
    $attachment_name = escapeSql($attachment['ticket_attachment_name']);

    // Resolve the path and confirm it is still inside uploads before unlinking,
    // the same guard the download endpoint applies
    $uploads_base = realpath(__DIR__ . "/../../uploads");
    $file_path = realpath(__DIR__ . "/../../uploads/tickets/$ticket_id/" . $attachment['ticket_attachment_reference_name']);
    if ($file_path !== false && $uploads_base !== false && strpos($file_path, $uploads_base) === 0) {
        unlink($file_path);
    }

    mysqli_query($mysqli, "DELETE FROM ticket_attachments WHERE ticket_attachment_id = $attachment_id");

    logAudit("Ticket", "Delete", "$session_name deleted ticket attachment $attachment_name", $client_id, $ticket_id);

    flashAlert("Attachment <strong>" . escapeHtml($attachment['ticket_attachment_name']) . "</strong> deleted", 'error');

    redirect();

}

/*
 * Save to Files - a copy of an attachment in the client's Files (modals/ticket/ticket_attachment_save.php,
 * functions/ticket_attachment_files.php). Files need Support at Modify, as uploading does.
 */
if (isset($_POST['save_ticket_attachment_file'])) {

    validateCSRFToken();

    $attachment_id = intval($_POST['attachment_id'] ?? 0);
    $attachment = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_attachment_id, ticket_attachment_name, ticket_attachment_reference_name, ticket_attachment_ticket_id
        FROM ticket_attachments WHERE ticket_attachment_id = $attachment_id LIMIT 1"));
    if (!$attachment) {
        flashAlert('That attachment no longer exists', 'error');
        redirect();
    }

    $row = ticketForRequest($attachment['ticket_attachment_ticket_id'], 2);
    $client_id = intval($row['ticket_client_id']);
    $folder_id = folderOwnedId($_POST['folder_id'] ?? 0, $client_id);

    $error = '';
    $file_id = ticketAttachmentSaveToFiles($attachment, $row, [
        'name' => $_POST['file_name'] ?? '',
        'folder_id' => $folder_id,
        'description' => $_POST['file_description'] ?? '',
        'contact_id' => $_POST['contact_id'] ?? 0,
        'asset_ids' => (array) ($_POST['asset_ids'] ?? []),
    ], $error);

    if (!$file_id) {
        flashAlert(escapeHtml($error), 'error');
        redirect();
    }

    // The next one starts in the same folder
    $_SESSION['ticket_attachment_folder'][$client_id] = $folder_id;

    $file_name = (string) getFieldById('files', $file_id, 'file_name');
    flashAlert('Saved <strong>' . escapeHtml($file_name) . '</strong> to Files, in <strong>' . escapeHtml(folderDisplayName($folder_id)) . '</strong>');

    redirect();

}

/** The reply a request names and its ticket, after the checks - [reply, ticket]. */
function ticketReplyForRequest($ticket_reply_id, $level) {
    global $mysqli;
    $ticket_reply_id = intval($ticket_reply_id);
    $reply = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply_id, ticket_reply_type, ticket_reply_by, " . ticketReplyVendorColumn() . ", ticket_reply_ticket_id FROM ticket_replies WHERE ticket_reply_id = $ticket_reply_id LIMIT 1"));
    if (!$reply) {
        flashAlert('That reply no longer exists', 'error');
        redirect();
    }
    return [$reply, ticketForRequest($reply['ticket_reply_ticket_id'], $level)];
}

if (isset($_POST['edit_ticket_reply'])) {

    validateCSRFToken();

    [$reply, $row] = ticketReplyForRequest($_POST['ticket_reply_id'] ?? 0, 2);
    $ticket_reply_id = intval($reply['ticket_reply_id']);

    // What the client wrote stays as they wrote it
    if ($reply['ticket_reply_type'] === 'Client') {
        flashAlert("A client's reply can't be edited - redact it instead", 'error');
        redirect();
    }
    // So does what the vendor wrote - and it is never made public or emailed on to the client from here (functions/ticket_vendor.php)
    if (intval($reply['ticket_reply_vendor']) === 1 && !intval($reply['ticket_reply_by'])) {
        flashAlert("The vendor's email can't be edited or made public - redact it, or quote it in a reply", 'error');
        redirect();
    }

    // Internal or public - or Email: public, and emailed now as the reply box would (ticket_reply_edit.php). Anything else
    // keeps what it was
    $ticket_id = intval($row['ticket_id']);
    $picked_type = (string) ($_POST['ticket_reply_type'] ?? '');
    $send_email = $picked_type === 'Email';
    $ticket_reply_type = $send_email ? 'Public' : (in_array($picked_type, ['Public', 'Internal'], true) ? $picked_type : $reply['ticket_reply_type']);
    $was_type = (string) $reply['ticket_reply_type'];

    // Who wrote it - the email is from them by name, with their signature - and whether it went by email before
    $written = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply_by, user_name, user_status, user_archived_at" . (ticketReplyEmailReady() ? ', ticket_reply_emailed' : ', 0 AS ticket_reply_emailed') . "
        FROM ticket_replies LEFT JOIN users ON user_id = ticket_reply_by AND user_type = 1 WHERE ticket_reply_id = $ticket_reply_id"));
    $writer_id = $written['user_name'] !== null ? intval($written['ticket_reply_by']) : 0;
    $writer_name = $written['user_name'] !== null ? (string) $written['user_name'] : stripslashes((string) $session_name);

    // Emailed only as the reply box can: not on a closed ticket, not a second time, with mail set up and a contact to email
    $email_refused = '';
    if ($send_email) {
        $contact_email = (string) (mysqli_fetch_row(mysqli_query($mysqli, "SELECT contact_email FROM contacts WHERE contact_id = " . intval($row['ticket_contact_id'])))[0] ?? '');
        if (!empty($row['ticket_closed_at'])) {
            $email_refused = 'the ticket is closed';
        } elseif (intval($written['ticket_reply_emailed']) === 1) {
            $email_refused = 'it was emailed already';
        } elseif (empty($config_smtp_provider)) {
            $email_refused = 'mail isn\'t set up';
        } elseif ($contact_email === '') {
            $email_refused = 'the ticket has no contact with an email address';
        }
        $send_email = $email_refused === '';
    }

    // Its @mentions put right - made public, it mentions nobody
    [$ticket_reply_html, $mentioned] = ticketMentionsFromHtml(ticketHtmlTrimEnd((string) ($_POST['ticket_reply'] ?? '')), $row['ticket_client_id'], $ticket_reply_type === 'Internal');
    // Emailed, it ends with its writer's signature, as one sent from the reply box does (functions/user_contact.php)
    if ($send_email && trim($ticket_reply_html) !== '') {
        $ticket_reply_html .= userSignatureHtml($writer_id ?: intval($session_user_id));
    }
    $ticket_reply = mysqli_real_escape_string($mysqli, $ticket_reply_html);
    $ticket_reply_time_worked = escapeSql(ticketTimeWorked($_POST['time'] ?? ''));

    /*
     * When it was worked (functions/ticket.php). Changed times set the time worked; the
     * same times with a new time worked move the start, and the end stays. A note without
     * times keeps having none unless they are changed from what the window showed (ending
     * when it was posted). No time worked, no times.
     */
    $work_sql = '';
    if (ticketWorkTimesReady() && isset($_POST['work_date'])) {
        $was = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply_created_at, ticket_reply_time_worked, ticket_reply_work_start, ticket_reply_work_end FROM ticket_replies WHERE ticket_reply_id = $ticket_reply_id"));
        $seconds = ticketTimeSeconds($ticket_reply_time_worked);
        $work = $seconds > 0 ? ticketWorkRange($_POST['work_date'], $_POST['work_start'] ?? '', $_POST['work_end'] ?? '') : null;
        $minute = function (array $range) {
            return substr($range[0], 0, 16) . substr($range[1], 0, 16);
        };
        if ($work && empty($was['ticket_reply_work_start']) && $minute($work) === $minute(ticketWorkTimesShown($was))) {
            $work = null;
        } elseif ($work && !empty($was['ticket_reply_work_start']) && $minute($work) === $minute([$was['ticket_reply_work_start'], $was['ticket_reply_work_end']])
            && $seconds !== ticketTimeSeconds($was['ticket_reply_time_worked'])) {
            $work[0] = date('Y-m-d H:i:s', strtotime($work[1]) - $seconds);
        } elseif ($work) {
            $ticket_reply_time_worked = ticketWorkTimeWorked($work, $ticket_reply_time_worked);
        }
        if ($work) {
            $work_sql = ", ticket_reply_work_start = '{$work[0]}', ticket_reply_work_end = '{$work[1]}'";
        } elseif ($seconds <= 0) {
            $work_sql = ", ticket_reply_work_start = NULL, ticket_reply_work_end = NULL";
        }
    }

    // Its time stays as it was once its day is on a timesheet that is handed in (functions/timesheets.php)
    $timesheet_lock = timesheetReplyTimeLock($ticket_reply_id, $ticket_reply_time_worked, isset($work) ? ($work[0] ?? null) : null);
    if ($timesheet_lock !== '') {
        flashAlert(escapeHtml($timesheet_lock), 'error');
        redirect();
    }

    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply = '$ticket_reply', ticket_reply_type = '$ticket_reply_type', ticket_reply_time_worked = '$ticket_reply_time_worked' $work_sql WHERE ticket_reply_id = $ticket_reply_id");
    // Pictures pasted in kept as the ticket's files, and any taken out deleted (functions/ticket_pictures.php)
    if (ticketPicturesSaveReply($ticket_reply_id, ['fetch' => true, 'adopt' => 'client', 'prune' => true])) {
        $ticket_reply_html = (string) getFieldById('ticket_replies', $ticket_reply_id, 'ticket_reply');
    }

    // Only the agents it mentions now that it didn't before are told
    $told = ticketMentionsTell($row, $ticket_reply_id, $ticket_reply_html, ticketMentionsSync($ticket_reply_id, $mentioned));
    if ($told) {
        logTicketHistory(intval($row['ticket_id']), "$session_name mentioned " . escapeSql(ticketMentionNames($told)) . " in an internal note");
    }

    // Emailed now - to the people in To, from its writer by name, with its files - and a text saying so, when Texts to clients
    // says each reply (functions/sms.php)
    $emailed_to = 0;
    $email_to = null;
    $files_skipped = [];
    if ($send_email) {
        if (!empty($_POST['email_to_shown']) && ticketReplyRecipientsReady()) {
            $email_to = ticketReplyRecipientsPick($ticket_id, (array) ($_POST['email_to'] ?? []));
        }
        $files = filterEmailableAttachments(ticketReplyFiles($ticket_id, $ticket_reply_id));
        $files_skipped = $files['skipped'];
        $emailed_to = ticketMailReply($ticket_id, (string) getFieldById('ticket_replies', $ticket_reply_id, 'ticket_reply'), $writer_name, false, $files['send'], $ticket_reply_id, $email_to);
        if ($emailed_to) {
            smsTicketReplyNotify($row);
        }
    }

    // The client sees it now - as a reply from the reply box: the ticket's first response, and its writer's when nobody had it
    $taken = false;
    if ($ticket_reply_type === 'Public' && ($was_type !== 'Public' || $emailed_to)) {
        if (empty($row['ticket_first_response_at'])) {
            setTicketFirstResponse($ticket_id);
        }
        if (!intval($row['ticket_assigned_to']) && ticketReplyAssigns()) {
            $assign_to = $writer_id && intval($written['user_status']) === 1 && $written['user_archived_at'] === null ? $writer_id : intval($session_user_id);
            [$taken] = ticketChangeAssignee($ticket_id, $assign_to);
        }
    }

    // Its history says who changed who sees it
    $whose = $writer_id && $writer_id === intval($session_user_id) ? 'their' : escapeSql($writer_name) . "'s";
    $kind_words = ['Internal' => 'internal note', 'Public' => 'public note'];
    if ($emailed_to) {
        logTicketHistory($ticket_id, "$session_name " . ($was_type === 'Internal' ? "made $whose internal note public and emailed it" : "emailed $whose public note") . " to $emailed_to " . ($emailed_to === 1 ? 'person' : 'people'));
    } elseif ($ticket_reply_type !== $was_type && isset($kind_words[$was_type])) {
        logTicketHistory($ticket_id, "$session_name made $whose " . $kind_words[$was_type] . ' ' . ($ticket_reply_type === 'Public' ? 'public' : 'internal'));
    }

    logAudit("Ticket", "Reply", "$session_name edited a reply on ticket " . escapeSql(ticketReference($row)) . ($emailed_to ? " and emailed it to $emailed_to" : ''), $client_id, intval($row['ticket_id']));

    $told_words = $told ? " - <strong>" . escapeHtml(ticketMentionNames($told)) . "</strong> " . (count($told) === 1 ? 'was' : 'were') . " told" : '';
    // Files too big for the email stay on the ticket - said with the rest, not in place of it
    $skipped_words = $files_skipped ? ' - too large to email, so only on the ticket: <strong>' . implode(', ', array_map(function ($file) {
        return escapeHtml($file['name']);
    }, $files_skipped)) . '</strong>' : '';
    $taken_words = $taken ? ' - the ticket is now assigned to ' . escapeHtml($writer_id && $assign_to === $writer_id ? $writer_name : 'you') : '';
    if ($email_refused !== '') {
        flashAlert("Reply saved and made public, but not emailed - $email_refused" . $taken_words, 'warning');
    } elseif ($picked_type === 'Email' && !$emailed_to) {
        flashAlert("Reply saved and made public, but not emailed - " . (!emailReady() ? 'mail isn\'t set up' : ($email_to === [] ? 'nobody was in To' : 'there\'s no contact or CC with an email address to send it to')) . $taken_words, 'warning');
    } elseif ($emailed_to) {
        flashAlert("Reply saved and emailed to <strong>$emailed_to</strong> " . ($emailed_to === 1 ? 'person' : 'people') . $taken_words . $told_words . $skipped_words, $skipped_words !== '' ? 'warning' : 'success');
    } else {
        flashAlert("Reply saved" . ($ticket_reply_type !== $was_type ? ($ticket_reply_type === 'Public' ? ' - the client can see it now, not emailed' : ' - only your team can see it now') : '') . $taken_words . $told_words);
    }

    redirect();

}

if (isset($_POST['redact_ticket_reply'])) {

    validateCSRFToken();

    [$reply, $row] = ticketReplyForRequest($_POST['ticket_reply_id'] ?? 0, 2);
    $ticket_reply_id = intval($reply['ticket_reply_id']);
    // A mention redacted away is taken off; redacting tells nobody
    [$ticket_reply_html, $mentioned] = ticketMentionsFromHtml((string) ($_POST['ticket_reply'] ?? ''), $row['ticket_client_id'], $reply['ticket_reply_type'] === 'Internal');
    $ticket_reply = mysqli_real_escape_string($mysqli, $ticket_reply_html);

    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply = '$ticket_reply' WHERE ticket_reply_id = $ticket_reply_id");
    ticketMentionsSync($ticket_reply_id, $mentioned);
    // A picture redacted away is gone, file and all (functions/ticket_pictures.php)
    ticketPicturesSaveReply($ticket_reply_id, ['prune' => true]);

    logAudit("Ticket", "Reply", "$session_name redacted a reply on ticket " . escapeSql(ticketReference($row)), $client_id, intval($row['ticket_id']));

    flashAlert("Ticket reply redacted");

    redirect();

}

/*
 * An email from someone who wasn't on the ticket, said to be from one of the client's CCs (as=cc) - copied in, the note
 * their reply - or a CC at the vendor (as=vendor) - the note the vendor's - with the email's files (functions/ticket_stranger.php).
 * Nothing is passed on, and the ticket isn't reopened.
 */
if (isset($_GET['promote_ticket_reply'])) {

    validateCSRFToken();

    [$reply, $row] = ticketReplyForRequest($_GET['promote_ticket_reply'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);
    $as = ($_GET['as'] ?? '') === 'vendor' ? 'vendor' : 'cc';

    $taken = ticketStrangerTake($reply['ticket_reply_id'], $as);
    if (isset($taken['error'])) {
        flashAlert(escapeHtml($taken['error']), 'error');
        redirect();
    }

    $email_sql = escapeSql($taken['email']);
    $files = $taken['files'] ? ", with its " . $taken['files'] . " file" . ($taken['files'] === 1 ? '' : 's') : '';
    logTicketHistory($ticket_id, "$session_name added $email_sql as " . ($as === 'vendor' ? 'a CC at the vendor - their email is a note from the vendor' : 'a CC - their email is their reply') . $files
        . (!empty($taken['answered']) ? ' - no longer waiting on the vendor' : ''));
    logAudit("Ticket", "Edit", "$session_name added $email_sql as " . ($as === 'vendor' ? 'a vendor CC' : 'a CC') . " from their email on ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_id);

    $said = $as === 'vendor' ? 'a note from the vendor' : 'their reply - the client can see it';
    flashAlert("Copied in <strong>" . escapeHtml($taken['email']) . "</strong>" . ($as === 'vendor' ? ' at the vendor' : '') . " - their email is $said"
        . ($taken['files'] ? ", with its " . $taken['files'] . " file" . ($taken['files'] === 1 ? '' : 's') : '')
        . ($taken['left_out'] ? '. Not added: ' . escapeHtml(implode(', ', $taken['left_out'])) : '')
        . (!$taken['kept'] ? '. Their email is no longer kept, so its files couldn\'t be added' : '')
        . '. It wasn\'t passed on to anyone' . (!empty($taken['answered']) ? ', and the ticket no longer waits on the vendor' : ''));

    redirect();

}

if (isset($_GET['archive_ticket_reply'])) {

    validateCSRFToken();

    [$reply, $row] = ticketReplyForRequest($_GET['archive_ticket_reply'], 2);
    $ticket_reply_id = intval($reply['ticket_reply_id']);

    // Not while its time is on a timesheet that is handed in (functions/timesheets.php)
    $timesheet_lock = timesheetReplyTimeLock($ticket_reply_id, '00:00:00');
    if ($timesheet_lock !== '') {
        flashAlert(escapeHtml($timesheet_lock), 'error');
        redirect();
    }

    $undo = undoArchivedBefore('ticket_replies', 'ticket_reply_id', [$ticket_reply_id]); // for Undo on the message
    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_archived_at = NOW() WHERE ticket_reply_id = $ticket_reply_id");

    logAudit("Ticket Reply", "Archive", "$session_name archived a reply on ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_reply_id);

    flashAlert("Ticket reply archived", 'error');
    undoOfferArchived($undo, 'repl', '', [], 'y|ies', 'module_support', 2);

    redirect();

}

// A reply pinned to the top of its ticket - a handover note, how the client wants to be reached - or taken off it
if (isset($_GET['pin_ticket_reply']) || isset($_GET['unpin_ticket_reply'])) {

    validateCSRFToken();

    $pin = isset($_GET['pin_ticket_reply']);
    [$reply, $row] = ticketReplyForRequest($pin ? $_GET['pin_ticket_reply'] : $_GET['unpin_ticket_reply'], 2);
    $ticket_reply_id = intval($reply['ticket_reply_id']);
    $ticket_id = intval($row['ticket_id']);

    if (!ticketPinsReady()) {
        flashAlert('Pinning replies needs the database update', 'error');
        redirect();
    }

    // Its updated time kept as it was - that column moves on any change (ON UPDATE), and a pin is no edit
    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_pinned_at = " . ($pin ? 'NOW()' : 'NULL') . ", ticket_reply_updated_at = ticket_reply_updated_at WHERE ticket_reply_id = $ticket_reply_id");

    $whose = ($reply['ticket_reply_type'] ?? '') === 'Client' ? "the client's reply" : (($reply['ticket_reply_type'] ?? '') === 'Internal' ? 'an internal note' : 'a reply');
    logTicketHistory($ticket_id, "$session_name " . ($pin ? "pinned $whose to the top" : "unpinned $whose"));
    logAudit("Ticket Reply", $pin ? "Pin" : "Unpin", "$session_name " . ($pin ? 'pinned' : 'unpinned') . " a reply on ticket " . escapeSql(ticketReference($row)), $client_id, $ticket_reply_id);

    flashAlert($pin ? "Pinned to the top of <strong>" . escapeHtml(ticketReference($row)) . "</strong>" : "Unpinned");

    redirect();

}

/*
 * A client's reply split off into a ticket of its own - for a second problem raised in a reply.
 * The new ticket is for the same client and the person who wrote it, with what they wrote as its
 * details and their attachments; the reply leaves this ticket (archived), which gets a note
 * saying where it went. Client replies only: they carry no time.
 */
if (isset($_POST['split_ticket_reply'])) {

    validateCSRFToken();

    $ticket_reply_id = intval($_POST['ticket_reply_id'] ?? 0);
    $reply = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_reply, ticket_reply_type, ticket_reply_by, ticket_reply_ticket_id, ticket_reply_created_at
        FROM ticket_replies WHERE ticket_reply_id = $ticket_reply_id AND ticket_reply_archived_at IS NULL"));
    if (!$reply) {
        flashAlert('That reply no longer exists', 'error');
        redirect();
    }
    $row = ticketForRequest($reply['ticket_reply_ticket_id'], 2);
    $ticket_id = intval($row['ticket_id']);
    if ($reply['ticket_reply_type'] !== 'Client') {
        flashAlert("Only a client's reply can be split off", 'error');
        redirect();
    }
    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed", 'error');
        redirect();
    }
    $client_id = intval($row['ticket_client_id']);

    $subject_input = trim((string) ($_POST['subject'] ?? ''));
    if ($subject_input === '') {
        flashAlert('The new ticket needs a subject', 'error');
        redirect();
    }
    $subject = escapeSql(mb_substr($subject_input, 0, 500));
    $priority = escapeSql(ticketPriority($_POST['priority'] ?? $row['ticket_priority']));
    $assigned_to = ticketAgentId($_POST['assigned_to'] ?? 0);
    $ticket_status = $assigned_to ? TICKET_STATUS_OPEN : TICKET_STATUS_NEW;
    $category_id = intval($row['ticket_category']);
    $billable = !ticketIsOwnWork($row) && intval($row['ticket_billable']) ? 1 : 0;
    // The person who wrote it, when they are one of this client's contacts
    $contact_id = ticketClientOwnedId('contact', $reply['ticket_reply_by'], $client_id);
    $details = mysqli_real_escape_string($mysqli, (string) $reply['ticket_reply']);

    mysqli_query($mysqli, "UPDATE settings SET config_ticket_next_number = LAST_INSERT_ID(config_ticket_next_number), config_ticket_next_number = config_ticket_next_number + 1 WHERE company_id = 1");
    $ticket_number = mysqli_insert_id($mysqli);
    $ticket_prefix = escapeSql($config_ticket_prefix);
    $url_key = randomString(32);

    mysqli_query($mysqli, "INSERT INTO tickets SET ticket_prefix = '$ticket_prefix', ticket_number = $ticket_number, ticket_source = 'Agent', ticket_category = $category_id,
        ticket_subject = '$subject', ticket_details = '$details', ticket_priority = '$priority', ticket_billable = $billable, ticket_status = $ticket_status,
        ticket_created_by = $session_user_id, ticket_assigned_to = $assigned_to, ticket_contact_id = $contact_id, ticket_url_key = '$url_key',
        ticket_client_id = $client_id" . ticketInternalSql($client_id, ticketIsInternal($row)) . ", ticket_invoice_id = 0, ticket_project_id = 0, ticket_location_id = 0, ticket_asset_id = 0, ticket_vendor_id = 0");
    $new_id = mysqli_insert_id($mysqli);
    applyTicketSla($new_id);
    $new = ticketRow($new_id);
    $new_reference = escapeSql(ticketReference($new));
    $old_reference = escapeSql(ticketReference($row));

    // Its attachments go with it, files and all (uploads/tickets/<ticket id>/), as the new ticket's own
    $sql_attachments = mysqli_query($mysqli, "SELECT ticket_attachment_id, ticket_attachment_reference_name FROM ticket_attachments
        WHERE ticket_attachment_reply_id = $ticket_reply_id AND ticket_attachment_ticket_id = $ticket_id");
    if (mysqli_num_rows($sql_attachments)) {
        $from_dir = dirname(__DIR__, 2) . "/uploads/tickets/$ticket_id/";
        $to_dir = dirname(__DIR__, 2) . "/uploads/tickets/$new_id/";
        mkdirMissing(dirname(__DIR__, 2) . "/uploads/tickets/");
        mkdirMissing($to_dir);
        while ($attachment = mysqli_fetch_assoc($sql_attachments)) {
            $from_name = basename((string) $attachment['ticket_attachment_reference_name']);
            if ($from_name !== '' && is_file($from_dir . $from_name)) {
                rename($from_dir . $from_name, $to_dir . $from_name);
            }
            mysqli_query($mysqli, "UPDATE ticket_attachments SET ticket_attachment_ticket_id = $new_id, ticket_attachment_reply_id = NULL
                WHERE ticket_attachment_id = " . intval($attachment['ticket_attachment_id']));
        }
    }

    // Its pictures went with it - any still kept as data in it made the new ticket's files (functions/ticket_pictures.php)
    ticketPicturesSaveTicket($new_id);

    // The reply leaves this ticket, and a note says where it went
    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_archived_at = NOW() WHERE ticket_reply_id = $ticket_reply_id");
    $new_url = escapeSql(ticketUrl($new_id, $client_id));
    $old_url = escapeSql(ticketUrl($ticket_id, $client_id));
    // The subject as the ticket has it (escapeSql() takes tags out), as text in the note's HTML
    $subject_html = escapeSql(escapeHtml(trim(strip_tags(mb_substr($subject_input, 0, 500)))));
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'A reply from the client was split off into <a href=\"$new_url\">$new_reference</a> - $subject_html', ticket_reply_type = 'Internal', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Split off from a reply on <a href=\"$old_url\">$old_reference</a>.', ticket_reply_type = 'Internal', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $new_id");
    mysqli_query($mysqli, "UPDATE tickets SET ticket_updated_at = NOW() WHERE ticket_id = $ticket_id");
    logTicketHistory($ticket_id, "$session_name split a reply off into $new_reference");
    logTicketHistory($new_id, "$session_name made this ticket from a reply on $old_reference");
    logAudit("Ticket", "Create", "$session_name split a reply on ticket $old_reference into ticket $new_reference - $subject", $client_id, $new_id);

    // The client is told about the new ticket, as for any other
    if (intval($config_ticket_client_general_notifications) === 1) {
        ticketMailCreated($new_id, []);
    }
    triggerCustomAction('ticket_create', $new_id);
    if ($assigned_to) {
        ticketNotifyAgent($assigned_to, $new, "Ticket " . ticketReference($new) . " - Subject: " . $new['ticket_subject'] . " has been assigned to you by $session_name");
        ticketMailAssigned($assigned_to, [$new_id], stripslashes($session_name));
    }
    ticketStatusMovedByAgent($new_id, TICKET_STATUS_NEW, $ticket_status);

    flashAlert("The reply is now ticket <strong>" . escapeHtml(ticketReference($new)) . "</strong>");

    redirect(ticketUrl($new_id, $client_id));

}

/*
 * A ticket template applied to a ticket already open - its tasks (as edited in the window), the
 * answers to what it asks, and its tags and due time where the ticket has none. The ticket's
 * subject, details, category and the rest stay as they are.
 */
if (isset($_POST['apply_ticket_template'])) {

    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);
    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed", 'error');
        redirect();
    }
    $ticket_template_id = intval($_POST['ticket_template_id'] ?? 0);
    $template = $ticket_template_id ? ticketTemplateRow($ticket_template_id) : null;
    if (!$template || !empty($template['ticket_template_archived_at'])) {
        flashAlert('Pick a template to apply', 'error');
        redirect();
    }
    $answers = ticketFillInAnswers(ticketTemplateFillInsFor($ticket_template_id), $_POST['fill_ins'] ?? [], $fill_in_error);
    if ($answers === null) {
        flashAlert($fill_in_error, 'error');
        redirect();
    }

    // The tasks as the window left them, after the ticket's own
    $added = 0;
    if (isset($_POST['tasks_submitted'])) {
        $last = mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(task_order), 0) FROM tasks WHERE task_ticket_id = $ticket_id"));
        $offset = intval($last[0] ?? 0);
        foreach (parseSubmittedTasks() as $task) {
            $order = $offset + intval($task['order']) + 1;
            mysqli_query($mysqli, "INSERT INTO tasks SET task_name = '{$task['name']}', task_order = $order, task_completion_estimate = {$task['estimate']}, task_ticket_id = $ticket_id");
            $added++;
        }
    }

    $template_name = escapeSql($template['ticket_template_name']);
    ticketTemplateFinish($ticket_id, $ticket_template_id, intval($_POST['template_defaults'] ?? 0) === 1, !isset($_POST['tasks_submitted']), $answers,
        "$session_name applied template $template_name");
    mysqli_query($mysqli, "UPDATE tickets SET ticket_updated_at = NOW() WHERE ticket_id = $ticket_id");
    logAudit("Ticket", "Edit", "$session_name applied template $template_name to ticket " . escapeSql(ticketReference($row)), intval($row['ticket_client_id']), $ticket_id);

    flashAlert("Template <strong>" . escapeHtml($template['ticket_template_name']) . "</strong> applied" . ($added ? " - $added task" . ($added === 1 ? '' : 's') . " added" : ''));

    redirect();

}

if (isset($_POST['change_client_ticket'])) {

    validateCSRFToken();

    // The ticket as it is - its current client has to be reachable too
    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);
    $old_client_id = intval($row['ticket_client_id']);

    $client_id = intval($_POST['new_client_id'] ?? 0);
    // Internal - our own work, no client (functions/ticket_internal.php)
    $internal = !$client_id && ticketInternalPicked($_POST['new_client_id'] ?? '');
    if (!$internal && (!$client_id || !getFieldById('clients', $client_id, 'client_name'))) {
        flashAlert('Pick the client to move it to', 'error');
        redirect();
    }
    if ($internal && ticketIsInternal($row)) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is internal already");
        redirect();
    }
    if ($client_id) {
        enforceClientAccess();
    }

    $contact_id = ticketClientOwnedId('contact', $_POST['new_contact_id'] ?? 0, $client_id);
    // What was the old client's can't come along - our own vendor and an internal project can
    $vendor_id = ticketClientOwnedId('vendor', $row['ticket_vendor_id'], 0) ?: ticketClientOwnedId('vendor', $row['ticket_vendor_id'], $client_id);
    $project_id = ticketProjectId($row['ticket_project_id'], $client_id);

    // Nobody at the new client sees the old conversation - the public replies, and the old client's own, become internal
    // notes. A client's keeps who wrote it by name, as a reply from someone who isn't a contact does (ticketReplyAuthorSql()),
    // as its writer is a contact - an agent's id would name an agent
    mysqli_query($mysqli, "UPDATE ticket_replies LEFT JOIN contacts ON contact_id = ticket_reply_by
        SET ticket_reply_from_name = COALESCE(NULLIF(ticket_reply_from_name, ''), contact_name), ticket_reply_from_email = COALESCE(NULLIF(ticket_reply_from_email, ''), contact_email),
            ticket_reply_by = 0, ticket_reply_type = 'Internal'
        WHERE ticket_reply_ticket_id = $ticket_id AND ticket_reply_type = 'Client'");
    mysqli_query($mysqli, "UPDATE ticket_replies SET ticket_reply_type = 'Internal' WHERE ticket_reply_ticket_id = $ticket_id AND ticket_reply_type = 'Public'");

    mysqli_query($mysqli, "UPDATE tickets SET ticket_client_id = $client_id" . ticketInternalSql($client_id, $internal) . ($internal || clientIsOwn($client_id) ? ', ticket_billable = 0' : '') . ", ticket_contact_id = $contact_id, ticket_asset_id = 0, ticket_location_id = 0,
        ticket_vendor_id = $vendor_id, ticket_project_id = $project_id" . ($project_id !== intval($row['ticket_project_id']) ? projectPhaseResetSql() : '') . " WHERE ticket_id = $ticket_id LIMIT 1");
    mysqli_query($mysqli, "DELETE FROM ticket_assets WHERE ticket_id = $ticket_id");
    // Its people, documents, files and logins from the old client come off (functions/ticket_link.php)
    ticketLinkedKeepOwnClient($ticket_id);
    // The links emailed to the old client stop working - the ticket's own and its tasks' approvals (to whoever wrote in, when it's made internal)
    if ($client_id !== $old_client_id || $internal) {
        ticketNewGuestKeys($ticket_id);
    }
    // Nobody at the old client hears about it any more: its CCs come off - all but our own
    // agents and the new client's contacts - and its email replies' To line starts again. The CCs at the vendor stay: they
    // are about the problem, not the client, and are sent nothing of the client's (functions/ticket_vendor.php)
    mysqli_query($mysqli, "DELETE FROM ticket_ccs WHERE ticket_cc_ticket_id = $ticket_id" . ticketCcClientSql() . "
        AND ticket_cc_email NOT IN (SELECT user_email FROM users WHERE user_type = 1 AND user_archived_at IS NULL AND user_email IS NOT NULL)
        AND ticket_cc_email NOT IN (SELECT contact_email FROM contacts WHERE contact_client_id = $client_id AND contact_archived_at IS NULL AND contact_email IS NOT NULL)");
    $ccs_off = max(0, mysqli_affected_rows($mysqli));
    ticketReplyRecipientsForget($ticket_id);
    // The driving for it goes with it - not to the old client's site
    mysqli_query($mysqli, "UPDATE trips SET trip_client_id = $client_id, trip_location_id = 0 WHERE trip_ticket_id = $ticket_id");
    // Its parts still to bill go too, billed to the new client - not into the old client's assets
    if (ticketPartsReady()) {
        mysqli_query($mysqli, "UPDATE ticket_parts SET ticket_part_asset_id = 0 WHERE ticket_part_ticket_id = $ticket_id AND ticket_part_invoice_id = 0");
    }
    applyTicketSla($ticket_id);

    $old_client_name = $old_client_id ? (string) getFieldById('clients', $old_client_id, 'client_name') : (ticketIsInternal($row) ? 'Internal' : 'no client');
    $new_client_name = $internal ? 'Internal' : (string) getFieldById('clients', $client_id, 'client_name');

    logTicketHistory($ticket_id, "$session_name moved the ticket from " . escapeSql($old_client_name) . " to " . escapeSql($new_client_name)
        . ($ccs_off ? " - $ccs_off CC" . ($ccs_off === 1 ? '' : 's') . " of the old client taken off" : ''));

    logAudit("Ticket", "Change", "$session_name moved ticket " . escapeSql(ticketReference($row)) . " from " . escapeSql($old_client_name) . " to " . escapeSql($new_client_name), $client_id, $ticket_id);

    triggerCustomAction('ticket_update', $ticket_id);

    flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> moved to <strong>" . escapeHtml($new_client_name) . "</strong>"
        . ($ccs_off ? " - $ccs_off CC" . ($ccs_off === 1 ? '' : 's') . " of the old client taken off" : ''));

    redirect(ticketUrl($ticket_id, $client_id));

}

// The board's Sort menu - by priority, or in the order tickets were dragged into (each agent's own, database 4.5.1)
if (isset($_GET['board_by_hand'])) {

    validateCSRFToken();

    enforceUserPermission('module_support');

    if (!userSetBoardByHand($session_user_id, intval($_GET['board_by_hand']) === 1)) {
        flashAlert('The board can be sorted once the database update has run - Admin &gt; Maintenance &gt; Update', 'error');
    }

    redirect();

}

// Take it - the list's and the board's "Assign to me"
if (isset($_GET['assign_ticket_to_me'])) {

    validateCSRFToken();

    $row = ticketForRequest($_GET['assign_ticket_to_me'], 2);

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed", 'error');
        redirect();
    }
    if (intval($row['ticket_assigned_to']) === intval($session_user_id)) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is yours already");
        redirect();
    }

    [$ok, $message] = ticketChangeAssignee($row['ticket_id'], $session_user_id);

    flashAlert($message, $ok ? 'success' : 'error');

    redirect();

}

if (isset($_GET['resolve_ticket'])) {

    validateCSRFToken();

    $row = ticketForRequest($_GET['resolve_ticket'], 2);
    $ticket_id = intval($row['ticket_id']);

    if (!ticketIsOpen($row)) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is resolved or closed already", 'error');
        redirect();
    }
    $open_tasks = ticketOpenTaskCount($ticket_id);
    if ($open_tasks) {
        flashAlert("Finish the <strong>$open_tasks</strong> open task" . ($open_tasks === 1 ? '' : 's') . " before resolving this ticket", 'error');
        redirect();
    }

    ticketResolve($row);

    // Client notification email
    if (intval($config_ticket_client_general_notifications) === 1) {
        ticketMailResolved($ticket_id);
    }

    flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> resolved");

    redirect();

}

if (isset($_POST['resolve_ticket_no_response'])) {

    validateCSRFToken();

    // For a client who never answered - functions/ticket.php, ticketResolveNoResponse()
    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);

    if (!ticketIsOpen($row)) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is resolved or closed already", 'error');
        redirect();
    }
    $open_tasks = ticketOpenTaskCount($ticket_id);
    if ($open_tasks) {
        flashAlert("Finish the <strong>$open_tasks</strong> open task" . ($open_tasks === 1 ? '' : 's') . " before resolving this ticket", 'error');
        redirect();
    }
    $message = mb_substr(trim(str_replace("\r\n", "\n", (string) ($_POST['message'] ?? ''))), 0, 5000);
    if ($message === '') {
        flashAlert('Write the message to the client first', 'error');
        redirect();
    }

    $sent = ticketResolveNoResponse($row, $message);

    flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> resolved - no response" . ($sent ? ", and the message emailed to <strong>$sent</strong> " . ($sent === 1 ? 'person' : 'people') : ' - the message is on the ticket, not emailed'));

    redirect();

}

if (isset($_GET['ticket_reply_order'])) {

    validateCSRFToken();

    // A ticket's conversation newest or oldest first - the agent's own, kept for every ticket (functions/user.php)
    if (!userSetTicketOldestFirst($session_user_id, $_GET['ticket_reply_order'] === 'oldest')) {
        flashAlert('Update the database first - Maintenance > Update', 'error');
    }

    redirect();

}

if (isset($_GET['close_ticket'])) {

    validateCSRFToken();

    $row = ticketForRequest($_GET['close_ticket'], 2);
    $ticket_id = intval($row['ticket_id']);
    $reference = escapeSql(ticketReference($row));

    if (!empty($row['ticket_closed_at'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed already", 'error');
        redirect();
    }

    mysqli_query($mysqli, "UPDATE tickets SET ticket_status = " . TICKET_STATUS_CLOSED . ", ticket_resolved_at = COALESCE(ticket_resolved_at, NOW()), ticket_closed_at = NOW(), ticket_closed_by = $session_user_id WHERE ticket_id = $ticket_id");
    syncTicketSlaClock($ticket_id);
    setTicketResolutionSlaMet($ticket_id);

    logTicketHistory($ticket_id, "$session_name closed the ticket");

    logAudit("Ticket", "Close", "$session_name closed ticket $reference", $client_id, $ticket_id);

    triggerCustomAction('ticket_close', $ticket_id);

    // Client notification email
    if (intval($config_ticket_client_general_notifications) === 1) {
        ticketMailClosed($ticket_id);
    }

    flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> closed - for more work on it, start a new ticket");

    redirect();

}

if (isset($_GET['reopen_ticket'])) {

    validateCSRFToken();

    $row = ticketForRequest($_GET['reopen_ticket'], 2);
    $ticket_id = intval($row['ticket_id']);

    // Only a resolved ticket comes back - a closed one is final
    if (!empty($row['ticket_closed_at']) || empty($row['ticket_resolved_at'])) {
        flashAlert(!empty($row['ticket_closed_at']) ? "Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is closed - closed tickets can't be reopened. Start a new one instead." : "Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is open already.", 'error');
        redirect();
    }

    ticketReopen($row);

    flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> reopened");

    redirect();

}

/*
 * Invoice a ticket - its time, at the hours and rate in the window, and the
 * parts ticked, at their prices, on a new draft or one of the client's drafts.
 * billingTimeInvoice() and ticketPartsBillInvoice() do it, the same as
 * Unbilled Time; a ticket that isn't done yet can be billed from here.
 */
if (isset($_POST['add_invoice_from_ticket'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);

    if (!$client_id) {
        flashAlert('Move the ticket to a client before invoicing it', 'error');
        redirect();
    }
    enforceClientBilled($client_id); // not your own company's - it isn't billed (functions/auth.php)

    // The parts ticked - this ticket's, still to bill
    $part_prices = [];
    $ticket_parts = ticketPartsFor($ticket_id);
    foreach (array_unique(array_filter(array_map('intval', (array) ($_POST['part_ids'] ?? [])))) as $part_id) {
        if (isset($ticket_parts[$part_id]) && ticketPartState($ticket_parts[$part_id]) === 'to_bill') {
            $part_prices[$part_id] = $_POST['part_price'][$part_id] ?? null;
        }
    }
    $bill_time = !empty($_POST['bill_time']);
    if (!$bill_time && !$part_prices) {
        flashAlert('Nothing to bill - tick the parts to bill', 'error');
        redirect();
    }

    $opts = [
        'invoice_id' => intval($_POST['invoice_id'] ?? 0),
        'date' => (string) ($_POST['date'] ?? ''),
        'category_id' => intval($_POST['category'] ?? 0),
        'scope' => (string) ($_POST['scope'] ?? ''),
        'include_open' => true,
        'by' => stripslashes($session_name),
    ];
    $result = null;
    if ($bill_time) {
        // Its hours, and those after hours at its after-hours rate - on a line of their own
        $result = billingTimeInvoice($client_id, [$ticket_id => (string) ($_POST['qty'] ?? '')], $opts + [
            'after_hours' => [$ticket_id => isset($_POST['after_qty']) ? (string) $_POST['after_qty'] : null],
            'item_name' => (string) ($_POST['item_name'] ?? ''),
            'description' => isset($_POST['item_description']) ? (string) $_POST['item_description'] : null,
            'price' => (string) ($_POST['price'] ?? ''),
            'tax_id' => intval($_POST['tax_id'] ?? 0),
        ], $error);
        if (!$result) {
            flashAlert(escapeHtml($error), 'error');
            redirect();
        }
        $opts['invoice_id'] = $result['invoice_id'];
    }
    $parts = null;
    $part_error = '';
    if ($part_prices) {
        $parts = ticketPartsBillInvoice($client_id, $part_prices, $opts, $part_error);
        if (!$parts && !$result) {
            flashAlert(escapeHtml($part_error), 'error');
            redirect();
        }
    }
    $first = $result ?: $parts;

    $billed = [];
    if ($result) {
        $billed[] = billingQuantity($result['hours']) . ' h' . ($result['lines'] ? '' : ' with no charge');
    }
    if ($parts) {
        $billed[] = $parts['parts'] . ' part' . ($parts['parts'] === 1 ? '' : 's');
    }
    // A part that didn't go on - not enough on the shelf, say - waits to be billed
    $not_billed = $part_prices ? ($parts ? $parts['error'] : $part_error) : '';
    flashAlert(($result ? '<strong>' . escapeHtml(ticketReference($row)) . '</strong> billed' : escapeHtml(implode('', $billed)) . ' from <strong>' . escapeHtml(ticketReference($row)) . '</strong> billed')
        . ' on <strong>' . escapeHtml($first['number']) . '</strong>' . ($result ? ' - ' . escapeHtml(implode(' and ', $billed)) : '')
        . ($not_billed !== '' ? '. Not billed: ' . escapeHtml($not_billed) : ''), $not_billed !== '' ? 'warning' : 'success');

    redirect("invoice.php?invoice_id={$first['invoice_id']}");

}

/*
 * A part used on a ticket - added, or changed while it is still to bill (ticketPartSave()). Anyone who
 * can work the ticket; only someone with Sales access sets its price.
 */
if (isset($_POST['ticket_part_save'])) {

    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);

    $part_id = ticketPartSave($ticket_id, [
        'product_id' => intval($_POST['product_id'] ?? 0),
        'name' => (string) ($_POST['name'] ?? ''),
        'description' => (string) ($_POST['description'] ?? ''),
        'quantity' => (string) ($_POST['quantity'] ?? ''),
        'price' => (string) ($_POST['price'] ?? ''),
        'asset_id' => intval($_POST['asset_id'] ?? 0),
    ], intval($_POST['ticket_part_id'] ?? 0), $error);
    if (!$part_id) {
        flashAlert(escapeHtml($error), 'error');
        redirect();
    }

    flashAlert(intval($_POST['ticket_part_id'] ?? 0) ? 'Part saved' : 'Part added to <strong>' . escapeHtml(ticketReference($row)) . '</strong>');

    redirect("ticket.php?ticket_id=$ticket_id#parts");

}

/* Take a part off a ticket - one still to bill, or left off the bill (ticketPartDelete()). */
if (isset($_GET['ticket_part_delete'])) {

    validateCSRFToken();

    $part = ticketPartRow(intval($_GET['ticket_part_delete']));
    if (!$part) {
        flashAlert('That part is no longer on the ticket', 'error');
        redirect();
    }
    $row = ticketForRequest($part['ticket_part_ticket_id'], 2);

    if (!ticketPartDelete($part['ticket_part_id'], $error)) {
        flashAlert(escapeHtml($error), 'error');
        redirect();
    }

    flashAlert('Part removed from <strong>' . escapeHtml(ticketReference($row)) . '</strong>');

    redirect('ticket.php?ticket_id=' . intval($row['ticket_id']) . '#parts');

}

if (isset($_POST['add_quote_from_ticket'])) {

    validateCSRFToken();

    enforceUserPermission('module_sales', 2);

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    $ticket_id = intval($row['ticket_id']);
    $reference = escapeSql(ticketReference($row));

    if (!$client_id) {
        flashAlert('Move the ticket to a client before quoting it', 'error');
        redirect();
    }
    enforceClientBilled($client_id); // not your own company's - it isn't billed (functions/auth.php)

    require_once 'quote_model.php';

    $item_name = escapeSql($_POST['item_name'] ?? '');
    $item_description = escapeSql($_POST['item_description'] ?? '');
    $qty = floatval($_POST['qty'] ?? 0);
    $price = floatval($_POST['price'] ?? 0);
    $tax_id = intval($_POST['tax_id'] ?? 0);

    // Totals - at the rate's parts, each to the cent
    if ($tax_id && !taxRow($tax_id)) {
        $tax_id = 0;
    }
    [$subtotal, $tax_amount, $total] = billingLineTax($qty, $price, $tax_id);

    // Atomically increment and get the new quote number
    mysqli_query($mysqli, "UPDATE settings SET config_quote_next_number = LAST_INSERT_ID(config_quote_next_number), config_quote_next_number = config_quote_next_number + 1 WHERE company_id = 1");
    $quote_number = mysqli_insert_id($mysqli);

    // A key for the client's guest link to it
    $quote_url_key = randomString(32);

    mysqli_query($mysqli, "INSERT INTO quotes SET quote_prefix = '$config_quote_prefix', quote_number = $quote_number, quote_scope = '$scope', quote_date = '$date', quote_expire = '$expire', quote_amount = $total, quote_currency_code = '$session_company_currency', quote_category_id = $category, quote_status = 'Draft', quote_url_key = '$quote_url_key', quote_client_id = $client_id");
    $quote_id = mysqli_insert_id($mysqli);

    mysqli_query($mysqli, "INSERT INTO quote_items SET item_name = '$item_name', item_description = '$item_description', item_quantity = $qty, item_price = $price, item_subtotal = $subtotal, item_tax = $tax_amount, item_total = $total, item_order = 1, item_tax_id = $tax_id, item_quote_id = $quote_id");
    billingRecalc('quote', $quote_id);

    // Add internal note to ticket, and link to quote in database
    mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Created quote <a href=\"quote.php?quote_id=$quote_id\">$config_quote_prefix$quote_number</a> for this ticket.', ticket_reply_type = 'Internal', ticket_reply_time_worked = '00:00:00', ticket_reply_by = $session_user_id, ticket_reply_ticket_id = $ticket_id");
    mysqli_query($mysqli, "UPDATE tickets SET ticket_quote_id = $quote_id WHERE ticket_id = $ticket_id LIMIT 1");

    mysqli_query($mysqli, "INSERT INTO history SET history_status = 'Draft', history_description = 'Quote created from Ticket $reference', history_quote_id = $quote_id");
    logAudit("Quote", "Create", "$session_name created quote $config_quote_prefix$quote_number from ticket $reference", $client_id, $quote_id);

    triggerCustomAction('quote_create', $quote_id);

    flashAlert("Quote <strong>" . escapeHtml($config_quote_prefix . $quote_number) . "</strong> created");
    redirect("quote.php?quote_id=$quote_id");

}

if (isExportRequest('export_tickets')) {

    validateCSRFToken();

    // Exports are reads - see CONTRIBUTING.md
    enforceUserPermission('module_support');

    $format = resolveExportFormat($_POST['export_tickets']);

    // Filters inherited from the tickets page - mirrors agent/tickets.php
    $filter_summary = [];

    if (!empty($_POST['client_id'])) {
        $client_id = intval($_POST['client_id']);
        $client_query = "AND ticket_client_id = $client_id";
        $client_name = getFieldById('clients', $client_id, 'client_name');
        $file_name_prepend = "$client_name-";
        $filter_summary['Client'] = $client_name;

        enforceClientAccess();
    } else {
        $client_query = '';
        $client_id = 0; // for Logging
        $file_name_prepend = "$session_company_name-";

        // Client Filter - the global ticket list can be narrowed to one client, or Internal or No client (functions/ticket_internal.php)
        if (internalTicketsReady() && in_array($_POST['client'] ?? '', ['internal', 'none'], true)) {
            $client_query = $_POST['client'] === 'internal' ? 'AND ' . ticketOwnWorkSql() : 'AND ticket_client_id = 0 AND tickets.ticket_internal = 0';
            $filter_summary['Client'] = $_POST['client'] === 'internal' ? 'Internal' : 'No client';
        } elseif (!empty($_POST['client'])) {
            $filter_client_id = intval($_POST['client']);
            $client_query = "AND ticket_client_id = $filter_client_id";
            $filter_summary['Client'] = exportClientName($filter_client_id);
        }
    }

    // Status Filter - a set of status IDs, or the Open / Closed shorthand
    if (isset($_POST['status']) && is_array($_POST['status']) && !empty($_POST['status'])) {
        $status_ids = implode(",", array_map('intval', $_POST['status']));
        $ticket_status_snippet = "ticket_status IN ($status_ids)";

        $status_names = [];
        $sql_statuses = mysqli_query($mysqli, "SELECT ticket_status_name FROM ticket_statuses WHERE ticket_status_id IN ($status_ids) ORDER BY ticket_status_name ASC");
        while ($status_row = mysqli_fetch_assoc($sql_statuses)) {
            $status_names[] = $status_row['ticket_status_name'];
        }
        $filter_summary['Status'] = implode(', ', $status_names);
    } elseif (!empty($_POST['resolution']) && $_POST['resolution'] == 'Closed') {
        $ticket_status_snippet = "ticket_resolved_at IS NOT NULL";
        $filter_summary['Status'] = 'Closed';
    } elseif (!empty($_POST['resolution']) && $_POST['resolution'] == 'All') {
        $ticket_status_snippet = "1 = 1";
        $filter_summary['Status'] = 'Open and closed';
    } else {
        // Default - open tickets
        $ticket_status_snippet = "ticket_resolved_at IS NULL";
        $filter_summary['Status'] = 'Open';
    }

    // Billing Filter - same values the tickets page offers
    $ticket_billable_snippet = '';
    if (!empty($_POST['billing'])) {
        if ($_POST['billing'] == 'unbilled') {
            $ticket_billable_snippet = "AND ticket_billable = 1 AND ticket_invoice_id = 0";
            $filter_summary['Billing'] = 'Billable, not invoiced';
        } elseif ($_POST['billing'] == 'invoiced') {
            $ticket_billable_snippet = "AND ticket_invoice_id > 0";
            $filter_summary['Billing'] = 'Invoiced';
        } elseif ($_POST['billing'] == 'nonbillable') {
            $ticket_billable_snippet = "AND ticket_billable = 0";
            $filter_summary['Billing'] = 'Not billable';
        }
    }

    // Category Filter
    if (!empty($_POST['category'])) {
        $filter_category_id = intval($_POST['category']);
        $category_query = "AND (ticket_category = $filter_category_id)";
        $filter_summary['Category'] = getFieldById('categories', $filter_category_id, 'category_name');
    } else {
        // Default - any
        $category_query = '';
    }

    // Assignment Filter
    if (!empty($_POST['assigned'])) {
        if ($_POST['assigned'] == 'unassigned') {
            $ticket_assigned_query = 'AND ticket_assigned_to = 0';
            $filter_summary['Assigned'] = 'Unassigned';
        } else {
            $filter_user_id = intval($_POST['assigned']);
            $ticket_assigned_query = "AND ticket_assigned_to = $filter_user_id";
            $filter_summary['Assigned'] = getFieldById('users', $filter_user_id, 'user_name');
        }
    } else {
        // Default - any
        $ticket_assigned_query = '';
    }

    // SLA State Filter
    $ticket_sla_query = '';
    if (!empty($_POST['sla'])) {
        $sla_filter = $_POST['sla'];
        if ($sla_filter == 'breached') {
            $ticket_sla_query = 'AND ' . ticketSlaBreachedSql();
            $filter_summary['SLA'] = 'SLA breached';
        } elseif ($sla_filter == 'response_missed') {
            $ticket_sla_query = 'AND ' . ticketSlaResponseMissedSql();
            $filter_summary['SLA'] = 'Response missed';
        } elseif ($sla_filter == 'at_risk') {
            $ticket_sla_query = 'AND ' . ticketSlaAtRiskSql();
            $filter_summary['SLA'] = 'SLA at risk';
        } elseif ($sla_filter == 'paused') {
            // Mirrors agent/tickets.php - finished tickets have a verdict, not a pause
            $ticket_sla_query = 'AND ticket_sla_id > 0 AND ticket_status_pauses_sla = 1 AND ticket_resolved_at IS NULL AND ticket_closed_at IS NULL';
            $filter_summary['SLA'] = 'SLA paused';
        } elseif ($sla_filter == 'met') {
            $ticket_sla_query = 'AND ticket_sla_id > 0 AND ticket_response_sla_met = 1 AND (ticket_resolution_sla_met = 1 OR ticket_resolution_due_at IS NULL)';
            $filter_summary['SLA'] = 'SLA met';
        } elseif ($sla_filter == 'none') {
            $ticket_sla_query = 'AND ticket_sla_id = 0';
            $filter_summary['SLA'] = 'No SLA';
        }
    }

    // Project Filter
    if (!empty($_POST['project']) && $_POST['project'] > '0') {
        $filter_project_id = intval($_POST['project']);
        $ticket_project_snippet = "AND ticket_project_id = $filter_project_id";
        $filter_summary['Project'] = exportRecordName('projects', $filter_project_id, 'project_name', 'project_client_id');
    } else {
        // Default - any, including tickets without a project
        $ticket_project_snippet = '';
    }

    // Tickets with no client stay visible to restricted agents - clientScopeSql() includes 0
    $access_permission_query_overide = clientScopeSql('ticket_client_id');

    // Date Filter
    $dtf = escapeSql(!empty($_POST['dtf']) ? $_POST['dtf'] : '1970-01-01');
    $dtt = escapeSql(!empty($_POST['dtt']) ? $_POST['dtt'] : '2099-12-31');
    $date_range = formatExportDateRange($dtf, $dtt);
    if ($date_range) {
        $filter_summary['Opened'] = $date_range;
    }

    // Search Filter
    $q = escapeSql($_POST['q'] ?? '');
    if (!empty($q)) {
        $filter_summary['Search'] = $_POST['q'];
    }

    // Tags - a ticket with any of them
    $ticket_tag_query = tagExportFilterSql('ticket', $_POST['tags'] ?? [], $filter_summary, 'tickets.ticket_id');

    // Get records from database - same shape as the tickets page list query
    $sql = mysqli_query(
        $mysqli,
        "SELECT category_name, client_name, contact_name, ticket_billable, ticket_closed_at,
        ticket_created_at, ticket_number, ticket_prefix, ticket_priority, ticket_resolved_at,
        ticket_status_name, ticket_subject, user_name, " . tagNamesSql('ticket', 'tickets.ticket_id') . " AS ticket_tags FROM tickets
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN contacts ON ticket_contact_id = contact_id
        LEFT JOIN users ON ticket_assigned_to = user_id
        LEFT JOIN assets ON ticket_asset_id = asset_id
        LEFT JOIN locations ON ticket_location_id = location_id
        LEFT JOIN vendors ON ticket_vendor_id = vendor_id
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        LEFT JOIN categories ON ticket_category = category_id
        WHERE $ticket_status_snippet
        $ticket_assigned_query
        $category_query
        AND DATE(ticket_created_at) BETWEEN '$dtf' AND '$dtt'
        AND (CONCAT(ticket_prefix,ticket_number) LIKE '%$q%' OR client_name LIKE '%$q%' OR ticket_subject LIKE '%$q%' OR ticket_status_name LIKE '%$q%' OR ticket_priority LIKE '%$q%' OR user_name LIKE '%$q%' OR contact_name LIKE '%$q%' OR asset_name LIKE '%$q%' OR vendor_name LIKE '%$q%'
            " . tagSearchSql('ticket', $q, 'tickets.ticket_id') . ")
        $ticket_tag_query
        $ticket_sla_query
        $ticket_billable_snippet
        $ticket_project_snippet
        $access_permission_query_overide
        $client_query
        ORDER BY ticket_number ASC"
    );

    $num_rows = mysqli_num_rows($sql);

    guardExportHasRows($num_rows, 'tickets');

    if ($num_rows > 0) {

        guardExportPdfRowCount($format, $num_rows);

        $export = beginExport('tickets', $format, $file_name_prepend . 'Tickets', 'Tickets', summarizeExportFilters($filter_summary));

        while ($row = mysqli_fetch_assoc($sql)) {
            // Per-ticket prefix where the row carries one, config default otherwise
            $row['ticket_number_display'] = ($row['ticket_prefix'] ?: $config_ticket_prefix) . $row['ticket_number'];
            $row['ticket_category_name'] = $row['category_name'];
            $row['ticket_assigned_to'] = $row['user_name'];
            $row['ticket_billable'] = $row['ticket_billable'] ? 'Yes' : 'No';
            $row['ticket_tags'] = (string) $row['ticket_tags'];
            addExportRow($export, $row);
        }

        finishExport($export);
    }

    logAudit("Ticket", "Export", "$session_name exported $num_rows ticket(s) to a " . strtoupper($format) . " file", $client_id);

    exit;

}

if (isset($_POST['edit_ticket_schedule'])) {

    validateCSRFToken();

    $row = ticketForRequest($_POST['ticket_id'] ?? 0, 2);
    // Typed on the agent's own clock - kept in the company's (functions/user_timezone.php)
    $schedule = ticketScheduleValue(timezoneFromView(str_replace('T', ' ', trim((string) ($_POST['book_at'] ?? $_POST['scheduled_date_time'] ?? '')))));

    if ($schedule === '') {
        flashAlert('Pick the date and time for the work', 'error');
        redirect();
    }
    if (!ticketIsOpen($row)) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> is resolved or closed - reopen it to schedule work", 'error');
        redirect();
    }

    // Who does it - given to them first when it's someone new, one who can open the client's tickets - and for how long
    $schedule_tech = intval($_POST['book_agent'] ?? $_POST['schedule_tech'] ?? $row['ticket_assigned_to']);
    if ($schedule_tech && $schedule_tech !== intval($row['ticket_assigned_to'])) {
        if (!isset(ticketMentionAgents($row['ticket_client_id'])[$schedule_tech])) {
            flashAlert('That agent can\'t open this client\'s tickets', 'error');
            redirect();
        }
        [$assigned_ok, $assigned_message] = ticketChangeAssignee($row['ticket_id'], $schedule_tech);
        if (!$assigned_ok) {
            flashAlert($assigned_message, 'error');
            redirect();
        }
        // The agent who had the booking has it taken off their calendar
        ticketMailScheduleAgentCancelled($row);
        $row = ticketForRequest($row['ticket_id'], 2);
    }
    $schedule_end = date('Y-m-d H:i:s', strtotime($schedule) + ticketScheduleMinutesValue($_POST['book_minutes'] ?? $_POST['schedule_minutes'] ?? 0) * 60);

    $result = ticketSetSchedule($row, $schedule, intval($_POST['onsite'] ?? 0) ? 1 : 0, $schedule_end);

    $scheduled = "Ticket scheduled for " . escapeHtml(timezoneWhenFor($schedule, $schedule_end, $session_user_id)) . (!empty($row['user_name']) ? " with <strong>" . escapeHtml($row['user_name']) . "</strong>" : '');
    if ($result['conflicts']) {
        flashAlert("$scheduled.<br>Already booked at that time - the agent, or those helping: <br>" . implode(", <br>", array_map('escapeHtml', $result['conflicts'])), 'warning');
    } else {
        flashAlert($scheduled);
    }

    redirect();

}

if (isset($_GET['cancel_ticket_schedule'])) {

    validateCSRFToken();

    $row = ticketForRequest($_GET['cancel_ticket_schedule'], 2);

    if (empty($row['ticket_schedule'])) {
        flashAlert("Ticket <strong>" . escapeHtml(ticketReference($row)) . "</strong> has no work scheduled", 'error');
        redirect();
    }

    ticketCancelSchedule($row);

    flashAlert("Ticket schedule cancelled", 'error');

    redirect();

}
