<?php

/*
 * ITFlow - GET/POST request handler for recurring tickets
 *
 * Every handler loads the recurring ticket through recurringTicketForRequest()
 * or recurringTicketsForBulk() (functions/ticket.php) - it exists, the agent
 * has the support module at the level asked and may reach its client. What a
 * schedule links to (contact, asset, other assets) must be its client's own;
 * priority, frequency, dates, agent, category and template are checked
 * against what exists. Raising a ticket - by hand or by the nightly cron - is
 * recurringTicketRaise() / recurringTicketRunNow(), one copy for both.
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

/**
 * The schedule fields from New / Edit Recurring Ticket, checked, as SQL for
 * a SET clause - or back to the form with what is wrong. $current is the
 * recurring ticket being edited (null for a new one). 'fill_ins': the answers
 * to what its template asks for, raised with every ticket - null with no
 * template, when any it has are kept as they are. 'ahead': the time and visit
 * each ticket is booked for and the days ahead it is made, as SQL to add to
 * the SET - '' before the 3.7.7 update, or from a form without them.
 */
function recurringTicketFromPost($client_id, $current = null) {
    global $mysqli;

    $subject = trim((string) ($_POST['subject'] ?? ''));
    if ($subject === '') {
        flashAlert('A recurring ticket needs a subject', 'error');
        redirect();
    }
    $frequency = recurringTicketFrequency($_POST['frequency'] ?? '');
    if (!$frequency) {
        flashAlert('Pick how often it runs', 'error');
        redirect();
    }

    $template_id = intval($_POST['ticket_template_id'] ?? 0);
    if ($template_id && !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM ticket_templates WHERE ticket_template_id = $template_id"))) {
        $template_id = 0;
    }
    $fill_ins = null;
    if ($template_id) {
        $fill_ins = ticketFillInAnswers(ticketTemplateFillInsFor($template_id), $_POST['fill_ins'] ?? [], $fill_in_error);
        if ($fill_ins === null) {
            flashAlert($fill_in_error, 'error');
            redirect();
        }
    }
    // Billing is the sales module's to change - without it a schedule keeps what it has. Our own work - internal (no client),
    // or your own company's record - never billable
    $billable = lookupUserPermission('module_sales') >= 2 ? (intval($_POST['billable'] ?? 0) ? 1 : 0) : intval($current['recurring_ticket_billable'] ?? 0);
    $billable = intval($client_id) && !clientIsOwn($client_id) ? $billable : 0;

    // Booked at a time, and made ahead (functions/ticket.php) - before the 1st of the month for month-based repeats only
    $ahead = '';
    if (recurringAheadReady() && isset($_POST['lead_days'])) {
        // (book_* - a web application firewall takes a field named sched... for the Unix command; schedule_* is from before)
        $time = trim((string) ($_POST['book_time'] ?? $_POST['schedule_time'] ?? ''));
        $book_minutes = $_POST['book_minutes'] ?? $_POST['schedule_minutes'] ?? null;
        $mode = ($_POST['lead_mode'] ?? '') === 'month' && recurringTicketMonthBased($frequency) ? 'month' : 'days';
        $ahead = ", recurring_ticket_schedule_time = " . (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? "'$time:00'" : 'NULL')
            . ", recurring_ticket_schedule_onsite = " . (intval($_POST['book_onsite'] ?? $_POST['schedule_onsite'] ?? 0) ? 1 : 0)
            . (ticketScheduleEndReady() && $book_minutes !== null ? ", recurring_ticket_schedule_minutes = " . ticketScheduleMinutesValue($book_minutes) : '')
            . ", recurring_ticket_lead_days = " . recurringTicketLeadDays($_POST['lead_days'], $frequency, $mode)
            . ", recurring_ticket_lead_mode = '$mode'";
    }

    // Its assets, one field for one or many - the main one on the schedule, the others beside it.
    // A form without the field keeps what it has.
    $assets = ticketAssetsPosted($client_id);

    return [
        'subject' => escapeSql(mb_substr($subject, 0, 500)),
        'details' => mysqli_real_escape_string($mysqli, (string) ($_POST['details'] ?? '')),
        'priority' => escapeSql(ticketPriority($_POST['priority'] ?? 'Medium')),
        'frequency' => $frequency,
        'billable' => $billable,
        'assigned_to' => ticketAgentId($_POST['assigned_to'] ?? 0),
        'contact_id' => ticketClientOwnedId('contact', $_POST['contact_id'] ?? 0, $client_id),
        'asset_id' => $assets ? $assets[0] : intval($current['recurring_ticket_asset_id'] ?? 0),
        'other_asset_ids' => $assets ? $assets[1] : null,
        'category_id' => ticketCategoryId($_POST['category_id'] ?? 0),
        'template_id' => $template_id,
        'fill_ins' => $fill_ins,
        'ahead' => $ahead,
    ];
}

/** Replace a schedule's other assets with these (already checked) ids. */
function recurringTicketSetOtherAssets($recurring_ticket_id, array $asset_ids) {
    global $mysqli;
    $recurring_ticket_id = intval($recurring_ticket_id);
    mysqli_query($mysqli, "DELETE FROM recurring_ticket_assets WHERE recurring_ticket_id = $recurring_ticket_id");
    foreach ($asset_ids as $asset_id) {
        mysqli_query($mysqli, "INSERT IGNORE INTO recurring_ticket_assets SET recurring_ticket_id = $recurring_ticket_id, asset_id = " . intval($asset_id));
    }
}

/** Replace a schedule's tasks with the ones the form posted. */
function recurringTicketSetTasks($recurring_ticket_id) {
    global $mysqli;
    $recurring_ticket_id = intval($recurring_ticket_id);
    mysqli_query($mysqli, "DELETE FROM recurring_ticket_tasks WHERE recurring_ticket_task_recurring_ticket_id = $recurring_ticket_id");
    foreach (parseSubmittedTasks() as $task) {
        mysqli_query($mysqli, "INSERT INTO recurring_ticket_tasks SET recurring_ticket_task_name = '{$task['name']}', recurring_ticket_task_order = {$task['order']}, recurring_ticket_task_completion_estimate = {$task['estimate']}, recurring_ticket_task_recurring_ticket_id = $recurring_ticket_id");
    }
}

/** Tell an agent some recurring tickets are theirs now - not themselves, not nobody. $subjects are raw. */
function recurringTicketNotifyAgent($user_id, array $subjects) {
    global $mysqli, $session_user_id, $session_name;
    $user_id = intval($user_id);
    if (!$user_id || $user_id == $session_user_id || !$subjects) {
        return;
    }
    $count = count($subjects);
    $what = $count === 1 ? 'Recurring ticket ' . escapeSql($subjects[0]) . ' has' : "$count recurring tickets have";
    mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Recurring Ticket', notification = '$what been assigned to you by " . escapeSql($session_name) . "', notification_action = 'recurring_tickets.php?assigned_agent=$user_id', notification_user_id = $user_id");

    recurringTicketMailAssigned($user_id, $subjects, stripslashes($session_name));
}

if (isset($_POST['add_recurring_ticket'])) {

    validateCSRFToken();

    enforceUserPermission('module_support', 2);

    $client_id = intval($_POST['client_id'] ?? 0);
    // Internal - our own work, its tickets internal (functions/ticket_internal.php)
    $internal = !$client_id && ticketInternalPicked($_POST['client_id'] ?? '');
    if (!$internal && (!$client_id || !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM clients WHERE client_id = $client_id")))) {
        flashAlert('Pick the client it is for', 'error');
        redirect();
    }
    if ($client_id) {
        enforceClientAccess();
    }

    $start_date = recurringTicketDate($_POST['start_date'] ?? '');
    if (!$start_date || $start_date < date('Y-m-d')) {
        flashAlert('Pick when it starts - today or later', 'error');
        redirect();
    }

    $f = recurringTicketFromPost($client_id);

    // The weekday it repeats on - the third Wednesday - when the first run falls on it
    $by_day_sql = byDayReady() ? ", recurring_ticket_by_day = " . recurringTicketByDaySql($f['frequency'], $start_date, $_POST['repeat_on'] ?? '') : '';

    mysqli_query($mysqli, "INSERT INTO recurring_tickets SET recurring_ticket_subject = '{$f['subject']}', recurring_ticket_details = '{$f['details']}',
        recurring_ticket_priority = '{$f['priority']}', recurring_ticket_frequency = '{$f['frequency']}', recurring_ticket_billable = {$f['billable']},
        recurring_ticket_start_date = '$start_date', recurring_ticket_next_run = '$start_date', recurring_ticket_assigned_to = {$f['assigned_to']},
        recurring_ticket_created_by = $session_user_id, recurring_ticket_client_id = $client_id, recurring_ticket_contact_id = {$f['contact_id']},
        recurring_ticket_asset_id = {$f['asset_id']}, recurring_ticket_category = {$f['category_id']}, recurring_ticket_ticket_template_id = {$f['template_id']} {$f['ahead']} $by_day_sql");

    $recurring_ticket_id = mysqli_insert_id($mysqli);

    recurringTicketSetOtherAssets($recurring_ticket_id, $f['other_asset_ids'] ?? []);
    recurringTicketSetTasks($recurring_ticket_id);
    if ($f['fill_ins'] !== null) {
        ticketFillInsStore('recurring_ticket', $recurring_ticket_id, $f['fill_ins']);
    }

    if ($f['assigned_to']) {
        recurringTicketNotifyAgent($f['assigned_to'], [trim($_POST['subject'])]);
    }

    logAudit("Recurring Ticket", "Create", "$session_name created recurring ticket {$f['subject']} - {$f['frequency']}", $client_id, $recurring_ticket_id);

    flashAlert("Recurring ticket <strong>" . escapeHtml(trim($_POST['subject'])) . "</strong> created - first run " . escapeHtml(date('M j, Y', strtotime($start_date))));

    redirect();

}

if (isset($_POST['edit_recurring_ticket'])) {

    validateCSRFToken();

    $row = recurringTicketForRequest($_POST['recurring_ticket_id'] ?? 0, 2);
    $recurring_ticket_id = intval($row['recurring_ticket_id']);

    // The next run - a date in the past only when it was already (a missed run stays missed until moved)
    $next_run = recurringTicketDate($_POST['next_date'] ?? '');
    $current_next_run = substr((string) $row['recurring_ticket_next_run'], 0, 10);
    if (!$next_run || ($next_run < date('Y-m-d') && $next_run !== $current_next_run)) {
        flashAlert('Pick when it runs next - today or later', 'error');
        redirect();
    }

    $f = recurringTicketFromPost($client_id, $row);

    // A run moved by hand is the new anchor - monthly ones keep to its day of the month from here
    $anchor_sql = $next_run !== $current_next_run ? ", recurring_ticket_start_date = '$next_run'" : '';

    // The weekday it repeats on, as picked - or, from a form without the field, the one it had, following a moved run
    $by_day_sql = byDayReady() ? ", recurring_ticket_by_day = " . recurringTicketByDaySql($f['frequency'], $next_run, isset($_POST['repeat_on_field']) ? ($_POST['repeat_on'] ?? '') : null, $row['recurring_ticket_by_day'] ?? '') : '';

    mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_subject = '{$f['subject']}', recurring_ticket_details = '{$f['details']}',
        recurring_ticket_priority = '{$f['priority']}', recurring_ticket_frequency = '{$f['frequency']}', recurring_ticket_billable = {$f['billable']},
        recurring_ticket_next_run = '$next_run' $anchor_sql, recurring_ticket_assigned_to = {$f['assigned_to']}, recurring_ticket_asset_id = {$f['asset_id']},
        recurring_ticket_contact_id = {$f['contact_id']}, recurring_ticket_category = {$f['category_id']}, recurring_ticket_ticket_template_id = {$f['template_id']} {$f['ahead']} $by_day_sql
        WHERE recurring_ticket_id = $recurring_ticket_id");

    if ($f['other_asset_ids'] !== null) {
        recurringTicketSetOtherAssets($recurring_ticket_id, $f['other_asset_ids']);
    }
    if (isset($_POST['tasks_submitted'])) {
        recurringTicketSetTasks($recurring_ticket_id);
    }
    if ($f['fill_ins'] !== null) {
        ticketFillInsStore('recurring_ticket', $recurring_ticket_id, $f['fill_ins']);
    }
    if ($f['assigned_to'] && $f['assigned_to'] !== intval($row['recurring_ticket_assigned_to'])) {
        recurringTicketNotifyAgent($f['assigned_to'], [trim($_POST['subject'])]);
    }

    triggerCustomAction('recurring_ticket_update', $recurring_ticket_id);

    logAudit("Recurring Ticket", "Edit", "$session_name edited recurring ticket {$f['subject']}", $client_id, $recurring_ticket_id);

    flashAlert("Recurring ticket <strong>" . escapeHtml(trim($_POST['subject'])) . "</strong> saved");

    redirect();

}

// Raise it now - its next run moves on, so this one takes that one's place
if (isset($_GET['force_recurring_ticket'])) {

    validateCSRFToken();

    $row = recurringTicketForRequest($_GET['force_recurring_ticket'], 2);

    $ticket_id = recurringTicketRunNow($row, $session_name);
    if (!$ticket_id) {
        flashAlert("The ticket could not be raised", 'error');
        redirect();
    }

    $ticket = ticketRow($ticket_id);
    flashAlert("Ticket <strong>" . escapeHtml(ticketReference($ticket)) . "</strong> raised from <strong>" . escapeHtml($row['recurring_ticket_subject']) . "</strong>");

    redirect();

}

if (isset($_POST['bulk_force_recurring_tickets'])) {

    validateCSRFToken();

    $count = 0;
    foreach (recurringTicketsForBulk(2) as $row) {
        if (recurringTicketRunNow($row, $session_name)) {
            $count++;
        }
    }

    flashAlert("Raised <strong>$count</strong> ticket" . ($count === 1 ? '' : 's'));

    redirect();

}

// Pause - kept, raising nothing until resumed
if (isset($_GET['pause_recurring_ticket']) || isset($_GET['resume_recurring_ticket'])) {

    validateCSRFToken();

    $pause = isset($_GET['pause_recurring_ticket']);
    $row = recurringTicketForRequest($pause ? $_GET['pause_recurring_ticket'] : $_GET['resume_recurring_ticket'], 2);
    $recurring_ticket_id = intval($row['recurring_ticket_id']);
    $subject = escapeSql($row['recurring_ticket_subject']);

    if ($pause) {
        mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_paused_at = COALESCE(recurring_ticket_paused_at, NOW()) WHERE recurring_ticket_id = $recurring_ticket_id");
    } else {
        // Runs it missed while paused are not raised now - it picks up from today
        $next_run = substr((string) $row['recurring_ticket_next_run'], 0, 10);
        if ($next_run < date('Y-m-d')) {
            $next_run = recurringTicketNextRun($next_run, $row['recurring_ticket_frequency'], $row['recurring_ticket_start_date'], date('Y-m-d', strtotime('-1 day')), $row['recurring_ticket_by_day'] ?? '');
        }
        mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_paused_at = NULL, recurring_ticket_next_run = '$next_run' WHERE recurring_ticket_id = $recurring_ticket_id");
    }

    logAudit("Recurring Ticket", "Edit", "$session_name " . ($pause ? 'paused' : 'resumed') . " recurring ticket $subject", $client_id, $recurring_ticket_id);

    flashAlert("Recurring ticket <strong>" . escapeHtml($row['recurring_ticket_subject']) . "</strong> " . ($pause ? 'paused' : 'resumed'));

    redirect();

}

if (isset($_POST['bulk_pause_recurring_tickets']) || isset($_POST['bulk_resume_recurring_tickets'])) {

    validateCSRFToken();

    $pause = isset($_POST['bulk_pause_recurring_tickets']);
    $count = 0;
    foreach (recurringTicketsForBulk(2) as $recurring_ticket_id => $row) {
        if ($pause === recurringTicketPaused($row)) {
            continue;
        }
        if ($pause) {
            mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_paused_at = NOW() WHERE recurring_ticket_id = $recurring_ticket_id");
        } else {
            $next_run = substr((string) $row['recurring_ticket_next_run'], 0, 10);
            if ($next_run < date('Y-m-d')) {
                $next_run = recurringTicketNextRun($next_run, $row['recurring_ticket_frequency'], $row['recurring_ticket_start_date'], date('Y-m-d', strtotime('-1 day')), $row['recurring_ticket_by_day'] ?? '');
            }
            mysqli_query($mysqli, "UPDATE recurring_tickets SET recurring_ticket_paused_at = NULL, recurring_ticket_next_run = '$next_run' WHERE recurring_ticket_id = $recurring_ticket_id");
        }
        logAudit("Recurring Ticket", "Edit", "$session_name " . ($pause ? 'paused' : 'resumed') . " recurring ticket " . escapeSql($row['recurring_ticket_subject']), intval($row['recurring_ticket_client_id']), $recurring_ticket_id);
        $count++;
    }

    flashAlert(($pause ? 'Paused' : 'Resumed') . " <strong>$count</strong> recurring ticket" . ($count === 1 ? '' : 's'));

    redirect();

}

if (isset($_GET['delete_recurring_ticket'])) {

    validateCSRFToken();

    $row = recurringTicketForRequest($_GET['delete_recurring_ticket'], 3);
    $recurring_ticket_id = intval($row['recurring_ticket_id']);
    $subject = escapeSql($row['recurring_ticket_subject']);

    // Its tasks and other assets go with it (ON DELETE CASCADE); tickets it raised stay
    mysqli_query($mysqli, "DELETE FROM recurring_tickets WHERE recurring_ticket_id = $recurring_ticket_id");

    logAudit("Recurring Ticket", "Delete", "$session_name deleted recurring ticket $subject", $client_id, $recurring_ticket_id);

    flashAlert("Recurring ticket <strong>" . escapeHtml($row['recurring_ticket_subject']) . "</strong> deleted", 'error');

    redirect();

}

if (isset($_POST['bulk_delete_recurring_tickets'])) {

    validateCSRFToken();

    $count = 0;
    foreach (recurringTicketsForBulk(3) as $recurring_ticket_id => $row) {
        mysqli_query($mysqli, "DELETE FROM recurring_tickets WHERE recurring_ticket_id = $recurring_ticket_id");
        logAudit("Recurring Ticket", "Delete", "$session_name deleted recurring ticket " . escapeSql($row['recurring_ticket_subject']), intval($row['recurring_ticket_client_id']), $recurring_ticket_id);
        $count++;
    }

    logAudit("Recurring Ticket", "Bulk Delete", "$session_name deleted $count recurring ticket(s)");

    flashAlert("Deleted <strong>$count</strong> recurring ticket" . ($count === 1 ? '' : 's'), 'error');

    redirect();

}

if (isset($_POST['bulk_edit_recurring_tickets'])) {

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
        flashAlert('Pick a priority', 'error');
        redirect();
    }
    $set_category = bulkEditPicked('category');
    $category_id = $set_category ? ticketCategoryId($_POST['category']) : 0;
    $set_billable = bulkEditPicked('billable');
    if ($set_billable) {
        enforceUserPermission('module_sales', 2);
    }
    $billable = $set_billable && intval($_POST['billable']) ? 1 : 0;
    $set_next_run = trim((string) ($_POST['next_run_date'] ?? '')) !== '';
    $next_run = $set_next_run ? recurringTicketDate($_POST['next_run_date']) : '';
    if ($set_next_run && (!$next_run || $next_run < date('Y-m-d'))) {
        flashAlert('Pick when they run next - today or later', 'error');
        redirect();
    }
    if (!$set_agent && !$set_priority && !$set_category && !$set_billable && !$set_next_run) {
        flashAlert('Nothing picked to change', 'warning');
        redirect();
    }

    $agent_name = $assign_to ? (string) getFieldById('users', $assign_to, 'user_name') : 'No one';
    $category_name = $category_id ? (string) getFieldById('categories', $category_id, 'category_name') : 'Not categorized';
    $billable_wording = $billable ? 'Billable' : 'Not billable';

    $count = 0;
    $subjects = [];
    foreach (recurringTicketsForBulk(2) as $recurring_ticket_id => $row) {
        $subject = escapeSql($row['recurring_ticket_subject']);
        $client_id = intval($row['recurring_ticket_client_id']);
        $sets = [];
        $what = [];
        if ($set_agent) {
            $sets[] = "recurring_ticket_assigned_to = $assign_to";
            logAudit("Recurring Ticket", "Edit", "$session_name assigned recurring ticket $subject to " . escapeSql($agent_name), $client_id, $recurring_ticket_id);
            if (intval($row['recurring_ticket_assigned_to']) !== $assign_to) {
                $subjects[] = $row['recurring_ticket_subject'];
            }
        }
        if ($set_priority) {
            $sets[] = "recurring_ticket_priority = '$priority'";
            logAudit("Recurring Ticket", "Edit", "$session_name changed the priority of recurring ticket $subject from " . escapeSql($row['recurring_ticket_priority']) . " to $priority", $client_id, $recurring_ticket_id);
        }
        if ($set_category) {
            $sets[] = "recurring_ticket_category = $category_id";
            logAudit("Recurring Ticket", "Edit", "$session_name set the category of recurring ticket $subject to " . escapeSql($category_name), $client_id, $recurring_ticket_id);
        }
        // Our own work's tickets - an internal one's, or your own company's record's - are never billable (functions/ticket_internal.php)
        if ($set_billable && (($client_id && !clientIsOwn($client_id)) || !$billable)) {
            $sets[] = "recurring_ticket_billable = $billable";
            logAudit("Recurring Ticket", "Edit", "$session_name marked recurring ticket $subject $billable_wording", $client_id, $recurring_ticket_id);
        }
        if ($set_next_run) {
            // A run moved by hand is the new anchor for the day of the month - and a weekday rule follows it
            $sets[] = "recurring_ticket_next_run = '$next_run', recurring_ticket_start_date = '$next_run'";
            if (byDayReady()) {
                $sets[] = "recurring_ticket_by_day = " . recurringTicketByDaySql($row['recurring_ticket_frequency'], $next_run, null, $row['recurring_ticket_by_day'] ?? '');
            }
            logAudit("Recurring Ticket", "Edit", "$session_name moved the next run of recurring ticket $subject from " . escapeSql(formatDate($row['recurring_ticket_next_run'])) . " to " . escapeSql(formatDate($next_run)), $client_id, $recurring_ticket_id);
        }
        if (!$sets) {
            continue; // an internal one asked to be billable, and nothing else
        }
        mysqli_query($mysqli, "UPDATE recurring_tickets SET " . implode(', ', $sets) . " WHERE recurring_ticket_id = $recurring_ticket_id");
        triggerCustomAction('recurring_ticket_update', $recurring_ticket_id);
        $count++;
    }

    recurringTicketNotifyAgent($assign_to, $subjects);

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
    if ($set_billable) {
        $parts[] = "<strong>" . strtolower($billable_wording) . "</strong>";
    }
    if ($set_next_run) {
        $parts[] = 'next run <strong>' . escapeHtml(date('M j, Y', strtotime($next_run))) . '</strong>';
    }

    bulkEditFlash($count, 'recurring ticket', 'recurring tickets', $parts);

    redirect();

}
