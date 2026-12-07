<?php

/*
 * Project phases - a project's work in stages, in order: Discovery, Build,
 * Cutover. Each phase has its dates, a budget of hours, and its tickets - a
 * ticket is in one phase of its project, or in none (ticket_project_phase_id)
 * - and is marked complete once none of its tickets is open. The work can
 * happen in any order; a phase only groups it. A phase's billable time can be
 * invoiced in one go (projectPhaseBill()), and a project template's phases
 * come with its tickets (projectTemplatePhasesApply()).
 *
 * A ticket's phase only counts while it is one of its own project's: reads
 * join on both (PROJECT_PHASE_TICKET_JOIN), and moving a ticket to another
 * project takes it out of its phase.
 *
 * Database 4.5.4 (projectPhasesReady()).
 */

/** A ticket's phase, joined only while it is one of the ticket's own project's. On tickets, as ph. */
const PROJECT_PHASE_TICKET_JOIN = 'LEFT JOIN project_phases ph ON ph.project_phase_id = tickets.ticket_project_phase_id AND ph.project_phase_project_id = tickets.ticket_project_id AND tickets.ticket_project_id > 0';

/** ", ticket_project_phase_id = 0" for an UPDATE that moves tickets to another project, or none - '' before the 4.5.4 update. */
function projectPhaseResetSql() {
    return projectPhasesReady() ? ', ticket_project_phase_id = 0' : '';
}

/** Whether the 4.5.4 update has run. */
function projectPhasesReady() {
    global $mysqli;
    static $ready = null;
    if ($ready === null) {
        if (defined('CURRENT_DATABASE_VERSION')) {
            $version = CURRENT_DATABASE_VERSION;
        } else {
            $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings WHERE company_id = 1");
            $version = $result && ($row = mysqli_fetch_row($result)) ? (string) $row[0] : '0';
        }
        $ready = version_compare($version, '4.5.4', '>=');
    }
    return $ready;
}

/** A project's phases in order - [phase id => row], raw. */
function projectPhases($project_id) {
    global $mysqli;
    $project_id = intval($project_id);
    $phases = [];
    if (!$project_id || !projectPhasesReady()) {
        return $phases;
    }
    $sql = mysqli_query($mysqli, "SELECT project_phases.*, user_name AS completed_by_name FROM project_phases
        LEFT JOIN users ON user_id = project_phase_completed_by AND project_phase_completed_by > 0
        WHERE project_phase_project_id = $project_id ORDER BY project_phase_order ASC, project_phase_id ASC");
    $number = 0;
    while ($row = mysqli_fetch_assoc($sql)) {
        $row['number'] = ++$number;
        $phases[intval($row['project_phase_id'])] = $row;
    }
    return $phases;
}

/** One phase, with its project's reference, name, client and state - raw, or null. */
function projectPhaseRow($phase_id) {
    global $mysqli;
    $phase_id = intval($phase_id);
    if (!$phase_id || !projectPhasesReady()) {
        return null;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT project_phases.*, project_id, project_prefix, project_number, project_name, project_client_id,
            project_start, project_due, project_completed_at, project_archived_at, client_name,
            (SELECT COUNT(*) FROM project_phases p2 WHERE p2.project_phase_project_id = project_phases.project_phase_project_id
                AND (p2.project_phase_order < project_phases.project_phase_order OR (p2.project_phase_order = project_phases.project_phase_order AND p2.project_phase_id <= project_phases.project_phase_id))) AS number
        FROM project_phases
        JOIN projects ON project_id = project_phase_project_id
        LEFT JOIN clients ON client_id = project_client_id AND project_client_id > 0
        WHERE project_phase_id = $phase_id LIMIT 1"));
    return $row ?: null;
}

/** For post handlers: the phase a request names and its project, after projectForRequest()'s checks - [phase, project]. */
function projectPhaseForRequest($phase_id, $level) {
    $phase = projectPhaseRow($phase_id);
    if (!$phase) {
        flashAlert('That phase no longer exists.', 'error');
        redirect();
    }
    return [$phase, projectForRequest($phase['project_phase_project_id'], $level)];
}

/** For modals: the same - or the modal's error, and nothing more. */
function projectPhaseForModal($phase_id, $level = 2) {
    $phase = projectPhaseRow($phase_id);
    if (!$phase) {
        echo json_encode(['error' => 'That phase no longer exists.']);
        exit;
    }
    return [$phase, projectForModal($phase['project_phase_project_id'], $level)];
}

/** Its name as the project says it - "Phase 2: Build". */
function projectPhaseLabel($phase) {
    return 'Phase ' . intval($phase['number'] ?? 0) . ': ' . $phase['project_phase_name'];
}

/**
 * The numbers for each phase of a project - [phase id => tickets, open, done,
 * overdue, seconds, billable_seconds, unbilled_seconds] - over all its tickets,
 * whoever's, as projectStats() is. Key 0 is its tickets in no phase.
 */
function projectPhaseStats($project_id) {
    global $mysqli;
    $project_id = intval($project_id);
    $blank = ['tickets' => 0, 'open' => 0, 'done' => 0, 'overdue' => 0, 'seconds' => 0, 'billable_seconds' => 0, 'unbilled_seconds' => 0];
    $stats = [0 => $blank];
    foreach (array_keys(projectPhases($project_id)) as $phase_id) {
        $stats[$phase_id] = $blank;
    }
    if (!$project_id || !projectPhasesReady()) {
        return $stats;
    }
    $sql = mysqli_query($mysqli, "SELECT COALESCE(ph.project_phase_id, 0) AS phase_id, COUNT(*) AS ticket_count,
            SUM(ticket_resolved_at IS NULL AND ticket_closed_at IS NULL) AS open_count,
            SUM(ticket_resolved_at IS NULL AND ticket_closed_at IS NULL AND ticket_due_at IS NOT NULL AND ticket_due_at < NOW()) AS overdue_count
        FROM tickets " . PROJECT_PHASE_TICKET_JOIN . "
        WHERE ticket_project_id = $project_id AND ticket_archived_at IS NULL GROUP BY phase_id");
    while ($row = mysqli_fetch_assoc($sql)) {
        $id = intval($row['phase_id']);
        $stats[$id] = ($stats[$id] ?? $blank);
        $stats[$id]['tickets'] = intval($row['ticket_count']);
        $stats[$id]['open'] = intval($row['open_count']);
        $stats[$id]['done'] = intval($row['ticket_count']) - intval($row['open_count']);
        $stats[$id]['overdue'] = intval($row['overdue_count']);
    }
    $sql = mysqli_query($mysqli, "SELECT COALESCE(ph.project_phase_id, 0) AS phase_id, SUM(TIME_TO_SEC(ticket_reply_time_worked)) AS seconds,
            SUM(IF(ticket_billable = 1, TIME_TO_SEC(ticket_reply_time_worked), 0)) AS billable_seconds,
            SUM(IF(ticket_billable = 1 AND ticket_invoice_id = 0, TIME_TO_SEC(ticket_reply_time_worked), 0)) AS unbilled_seconds
        FROM ticket_replies JOIN tickets ON ticket_id = ticket_reply_ticket_id " . PROJECT_PHASE_TICKET_JOIN . "
        WHERE ticket_project_id = $project_id AND ticket_archived_at IS NULL AND ticket_reply_archived_at IS NULL GROUP BY phase_id");
    while ($row = mysqli_fetch_assoc($sql)) {
        $id = intval($row['phase_id']);
        $stats[$id] = ($stats[$id] ?? $blank);
        $stats[$id]['seconds'] = intval($row['seconds']);
        $stats[$id]['billable_seconds'] = intval($row['billable_seconds']);
        $stats[$id]['unbilled_seconds'] = intval($row['unbilled_seconds']);
    }
    return $stats;
}

/**
 * The phase each of these projects is at - its first not completed - for the
 * projects list: [project id => name, number, count (its phases)]. Projects
 * with no phases, or every one done, aren't in it.
 */
function projectCurrentPhases(array $project_ids) {
    global $mysqli;
    $ids = implode(',', array_filter(array_map('intval', $project_ids)));
    $out = [];
    if ($ids === '' || !projectPhasesReady()) {
        return $out;
    }
    $sql = mysqli_query($mysqli, "SELECT project_phase_project_id, project_phase_name, project_phase_completed_at FROM project_phases
        WHERE project_phase_project_id IN ($ids) ORDER BY project_phase_project_id, project_phase_order ASC, project_phase_id ASC");
    $counts = [];
    while ($row = mysqli_fetch_assoc($sql)) {
        $id = intval($row['project_phase_project_id']);
        $counts[$id] = ($counts[$id] ?? 0) + 1;
        if (!isset($out[$id]) && empty($row['project_phase_completed_at'])) {
            $out[$id] = ['name' => $row['project_phase_name'], 'number' => $counts[$id]];
        }
    }
    foreach ($out as $id => $phase) {
        $out[$id]['count'] = $counts[$id];
    }
    return $out;
}

/** Where a phase stands: done, overdue, soon (due in the next PROJECT_SOON_DAYS), upcoming (starts after today), active. */
function projectPhaseState($phase) {
    if (!empty($phase['project_phase_completed_at'])) {
        return 'done';
    }
    $days = !empty($phase['project_phase_due']) ? projectDaysFromToday($phase['project_phase_due']) : null;
    if ($days !== null && $days < 0) {
        return 'overdue';
    }
    // One that hasn't started yet says so, rather than when it's due
    if (!empty($phase['project_phase_start']) && $phase['project_phase_start'] > date('Y-m-d')) {
        return 'upcoming';
    }
    if ($days !== null && $days <= PROJECT_SOON_DAYS) {
        return 'soon';
    }
    return 'active';
}

/** Its dates in words - "Mar 2 - Mar 20", "From Mar 2", "Due Mar 20", or ''. */
function projectPhaseDatesText($phase) {
    $start = !empty($phase['project_phase_start']) ? strtotime($phase['project_phase_start']) : null;
    $due = !empty($phase['project_phase_due']) ? strtotime($phase['project_phase_due']) : null;
    $year = function ($ts) {
        return date('Y', $ts) === date('Y') ? date('M j', $ts) : date('M j, Y', $ts);
    };
    if ($start && $due) {
        return $year($start) . ' - ' . $year($due);
    }
    if ($start) {
        return 'From ' . $year($start);
    }
    if ($due) {
        return 'Due ' . $year($due);
    }
    return '';
}

/** Where it stands as a pill - '' while it is simply under way. */
function projectPhasePill($phase) {
    switch (projectPhaseState($phase)) {
        case 'done':
            $when = escapeHtml(date('M j, Y', strtotime($phase['project_phase_completed_at'])));
            $late = !empty($phase['project_phase_due']) && substr($phase['project_phase_completed_at'], 0, 10) > $phase['project_phase_due'];
            return '<span class="badge rounded-pill ' . ($late ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis') . ' fw-normal" title="Completed ' . $when
                . (!empty($phase['completed_by_name']) ? ' by ' . escapeHtml($phase['completed_by_name']) : '') . ($late ? ', after its due date' : '') . '"><i class="fas fa-check me-1"></i>Done' . ($late ? ' (late)' : '') . '</span>';
        case 'overdue':
            $late = abs(projectDaysFromToday($phase['project_phase_due']));
            return '<span class="badge rounded-pill text-bg-danger"><i class="far fa-calendar-times me-1"></i>' . $late . ' day' . ($late === 1 ? '' : 's') . ' overdue</span>';
        case 'soon':
            return '<span class="badge rounded-pill text-bg-warning"><i class="far fa-calendar me-1"></i>Due ' . projectDaysText(projectDaysFromToday($phase['project_phase_due'])) . '</span>';
        case 'upcoming':
            return '<span class="badge rounded-pill text-bg-info fw-normal"><i class="far fa-calendar me-1"></i>Not started</span>';
    }
    return '';
}

/** What wants a look on an open phase: every ticket done (ready to mark complete), over its budget. Each [key, tone, text]. */
function projectPhaseFlags($phase, $stats) {
    if (!empty($phase['project_phase_completed_at'])) {
        return [];
    }
    $flags = [];
    if ($stats['tickets'] && !$stats['open']) {
        $flags[] = ['key' => 'ready', 'tone' => 'success', 'text' => 'Every ticket is resolved or closed - ready to mark complete'];
    }
    $budget = floatval($phase['project_phase_budget_hours'] ?? 0);
    if ($budget > 0 && $stats['seconds'] > $budget * 3600) {
        $flags[] = ['key' => 'over_budget', 'tone' => 'danger', 'text' => projectHoursText($stats['seconds'] - $budget * 3600) . ' over its ' . projectHoursText($budget * 3600) . ' budget'];
    }
    return $flags;
}

/** What the Add and Edit Phase forms post, checked - [name, start, due, budget] ready for SQL, or back with an error. */
function projectPhaseFromPost() {
    $name = trim((string) ($_POST['name'] ?? ''));
    if ($name === '') {
        flashAlert('A phase needs a name.', 'error');
        redirect();
    }
    if (mb_strlen($name) > 200) {
        flashAlert('That name is too long - keep it under 200 characters.', 'error');
        redirect();
    }
    $start = projectDateSql($_POST['start'] ?? '');
    $due = projectDateSql($_POST['due_date'] ?? '');
    if ($start !== 'NULL' && $due !== 'NULL' && $due < $start) {
        flashAlert('The phase is due before it starts - check the dates.', 'error');
        redirect();
    }
    $budget = projectBudgetHours($_POST['budget_hours'] ?? '');
    return ['name' => escapeSql($name), 'start' => $start, 'due' => $due, 'budget' => $budget === null ? 'NULL' : $budget];
}

/** Add a phase at the end of a project's. Its id. */
function projectPhaseAdd($project, array $p) {
    global $mysqli, $session_name;
    $project_id = intval($project['project_id']);
    $order = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(project_phase_order), 0) + 1 FROM project_phases WHERE project_phase_project_id = $project_id"))[0]);
    mysqli_query($mysqli, "INSERT INTO project_phases SET project_phase_project_id = $project_id, project_phase_name = '{$p['name']}', project_phase_order = $order,
        project_phase_start = {$p['start']}, project_phase_due = {$p['due']}, project_phase_budget_hours = {$p['budget']}");
    $phase_id = intval(mysqli_insert_id($mysqli));
    logAudit("Project", "Edit", "$session_name added phase {$p['name']} to project " . escapeSql(projectReference($project)), intval($project['project_client_id']), $project_id);
    return $phase_id;
}

/** Put a project's phases in this order of ids, numbering them from 1 - any left out keep their places after. */
function projectPhaseRenumber($project_id, array $ordered_ids = []) {
    global $mysqli;
    $project_id = intval($project_id);
    $ids = array_values(array_unique(array_filter(array_map('intval', $ordered_ids))));
    foreach (array_keys(projectPhases($project_id)) as $id) {
        if (!in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    foreach ($ids as $i => $id) {
        mysqli_query($mysqli, "UPDATE project_phases SET project_phase_order = " . ($i + 1) . " WHERE project_phase_id = $id AND project_phase_project_id = $project_id");
    }
}

/** Move a phase one place earlier (-1) or later (1). False when it is at that end already. */
function projectPhaseMove($phase, $step) {
    $project_id = intval($phase['project_phase_project_id']);
    $ids = array_keys(projectPhases($project_id));
    $at = array_search(intval($phase['project_phase_id']), $ids, true);
    $to = $at + ($step < 0 ? -1 : 1);
    if ($at === false || $to < 0 || $to >= count($ids)) {
        return false;
    }
    [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
    projectPhaseRenumber($project_id, $ids);
    return true;
}

/** Mark it complete - only once none of its tickets is open. '' when done, else why not. */
function projectPhaseComplete($phase) {
    global $mysqli, $session_name, $session_user_id;
    $phase_id = intval($phase['project_phase_id']);
    if (!empty($phase['project_phase_completed_at'])) {
        return 'it is done already';
    }
    $open = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM tickets " . PROJECT_PHASE_TICKET_JOIN . "
        WHERE ph.project_phase_id = $phase_id AND ticket_archived_at IS NULL AND ticket_resolved_at IS NULL AND ticket_closed_at IS NULL"))[0]);
    if ($open) {
        return "$open of its tickets " . ($open === 1 ? 'is' : 'are') . ' still open';
    }
    mysqli_query($mysqli, "UPDATE project_phases SET project_phase_completed_at = NOW(), project_phase_completed_by = " . intval($session_user_id) . " WHERE project_phase_id = $phase_id");
    logAudit("Project", "Edit", "$session_name completed " . escapeSql(projectPhaseLabel($phase)) . " of project " . escapeSql(projectReference($phase)), intval($phase['project_client_id']), intval($phase['project_phase_project_id']));
    return '';
}

/** Open it again. */
function projectPhaseReopen($phase) {
    global $mysqli, $session_name;
    mysqli_query($mysqli, "UPDATE project_phases SET project_phase_completed_at = NULL, project_phase_completed_by = 0 WHERE project_phase_id = " . intval($phase['project_phase_id']));
    logAudit("Project", "Edit", "$session_name reopened " . escapeSql(projectPhaseLabel($phase)) . " of project " . escapeSql(projectReference($phase)), intval($phase['project_client_id']), intval($phase['project_phase_project_id']));
}

/** Delete it - its tickets stay on the project, in no phase. How many tickets it had. */
function projectPhaseDelete($phase) {
    global $mysqli, $session_name;
    $phase_id = intval($phase['project_phase_id']);
    $project_id = intval($phase['project_phase_project_id']);
    $label = escapeSql(projectPhaseLabel($phase));
    $sql = mysqli_query($mysqli, "SELECT ticket_id FROM tickets WHERE ticket_project_phase_id = $phase_id");
    $count = 0;
    while ($row = mysqli_fetch_row($sql)) {
        logTicketHistory(intval($row[0]), "$session_name deleted $label, which the ticket was in - it stays on the project");
        $count++;
    }
    mysqli_query($mysqli, "UPDATE tickets SET ticket_project_phase_id = 0, ticket_updated_at = ticket_updated_at WHERE ticket_project_phase_id = $phase_id");
    mysqli_query($mysqli, "DELETE FROM project_phases WHERE project_phase_id = $phase_id");
    projectPhaseRenumber($project_id);
    logAudit("Project", "Edit", "$session_name deleted $label of project " . escapeSql(projectReference($phase)), intval($phase['project_client_id']), $project_id);
    return $count;
}

/** The phase a ticket on this project may be in - its id when it is one of the project's phases, else 0. */
function ticketPhaseId($phase_id, $project_id) {
    global $mysqli;
    $phase_id = intval($phase_id);
    $project_id = intval($project_id);
    if (!$phase_id || !$project_id || !projectPhasesReady()) {
        return 0;
    }
    return mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM project_phases WHERE project_phase_id = $phase_id AND project_phase_project_id = $project_id")) ? $phase_id : 0;
}

/** Put a ticket in a phase of its project, or none (0) - with a line in its history when that changes. True when it did. */
function ticketSetPhase($ticket_id, $phase_id) {
    global $mysqli, $session_name;
    $ticket_id = intval($ticket_id);
    if (!projectPhasesReady()) {
        return false;
    }
    $row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT ticket_project_id, ticket_project_phase_id, ph.project_phase_id AS current_phase FROM tickets " . PROJECT_PHASE_TICKET_JOIN . " WHERE ticket_id = $ticket_id"));
    if (!$row) {
        return false;
    }
    $phase_id = ticketPhaseId($phase_id, $row['ticket_project_id']);
    if ($phase_id === intval($row['current_phase']) && $phase_id === intval($row['ticket_project_phase_id'])) {
        return false;
    }
    mysqli_query($mysqli, "UPDATE tickets SET ticket_project_phase_id = $phase_id, ticket_updated_at = ticket_updated_at WHERE ticket_id = $ticket_id");
    if ($phase_id === intval($row['current_phase'])) {
        return false; // a phase of another project it had kept, tidied away
    }
    $phase = $phase_id ? projectPhaseRow($phase_id) : null;
    logTicketHistory($ticket_id, $phase ? "$session_name put the ticket in " . escapeSql(projectPhaseLabel($phase)) : "$session_name took the ticket out of its phase");
    return true;
}

/** A Phase picker's options - the project's phases in order, the completed ones saying so. */
function projectPhaseOptionsHtml($project_id, $selected = 0) {
    $html = '';
    foreach (projectPhases($project_id) as $phase_id => $phase) {
        $html .= '<option value="' . $phase_id . '"' . (intval($selected) === $phase_id ? ' selected' : '') . ' data-icon="fas fa-layer-group"'
            . ' data-description="' . escapeHtml(trim(projectPhaseDatesText($phase) . (!empty($phase['project_phase_completed_at']) ? ' - done' : ''), ' -')) . '">'
            . escapeHtml($phase['number'] . '. ' . $phase['project_phase_name']) . '</option>';
    }
    return $html;
}

/*
 * ---------- billing a phase ----------
 */

/** May this agent bill a phase's time - invoicing on, and Sales at Modify? */
function projectPhaseCanBill() {
    return moduleOn('accounting') && lookupUserPermission('module_sales') >= 2;
}

/**
 * A phase's unbilled tickets (billingUnbilledTickets() - billable, resolved
 * or closed, on no invoice, those this agent can reach) by client - [client
 * id => client_name, tickets, hours, value, drafts (its draft invoices)].
 */
function projectPhaseUnbilled($phase) {
    global $mysqli;
    $phase_id = intval($phase['project_phase_id']);
    $ids = [];
    $sql = mysqli_query($mysqli, "SELECT ticket_id FROM tickets " . PROJECT_PHASE_TICKET_JOIN . " WHERE ph.project_phase_id = $phase_id");
    while ($row = mysqli_fetch_row($sql)) {
        $ids[] = intval($row[0]);
    }
    $clients = [];
    foreach ($ids ? billingUnbilledTickets(0, $ids) : [] as $ticket_id => $ticket) {
        $client_id = intval($ticket['ticket_client_id']);
        $clients[$client_id] = $clients[$client_id] ?? ['client_name' => $ticket['client_name'], 'tickets' => [], 'hours' => 0.0, 'value' => 0.0, 'drafts' => []];
        $clients[$client_id]['tickets'][$ticket_id] = $ticket;
        $clients[$client_id]['hours'] += $ticket['hours'];
        $clients[$client_id]['value'] += $ticket['value'];
    }
    if ($clients) {
        $sql = mysqli_query($mysqli, "SELECT invoice_id, invoice_prefix, invoice_number, invoice_scope, invoice_date, invoice_amount, invoice_client_id FROM invoices
            WHERE invoice_status = 'Draft' AND invoice_archived_at IS NULL AND invoice_client_id IN (" . implode(',', array_keys($clients)) . ")
            ORDER BY invoice_date DESC, invoice_id DESC");
        while ($row = mysqli_fetch_assoc($sql)) {
            $clients[intval($row['invoice_client_id'])]['drafts'][intval($row['invoice_id'])] = $row;
        }
    }
    return $clients;
}

/**
 * Bill a phase's unbilled tickets - one invoice for each of their clients
 * (billingTimeInvoice()), each ticket at the hours its time comes to. $opts:
 * lines ('phase' one line named for the phase, 'tickets' one a ticket),
 * invoice_id (one of the client's drafts, when there is one client), date,
 * category_id, tax_id, by. Returns the invoices made or added to - [client id
 * => invoice_id, number, new, hours, tickets] - and $error for those that
 * couldn't be.
 */
function projectPhaseBill($phase, array $opts, &$error = '') {
    $error = '';
    $clients = projectPhaseUnbilled($phase);
    if (!$clients) {
        $error = 'Nothing to bill - its billable tickets are on an invoice already, or none is done yet.';
        return [];
    }
    $one_line = ($opts['lines'] ?? 'phase') !== 'tickets';
    $scope = mb_substr(projectReference($phase) . ' - ' . $phase['project_name'] . ': ' . $phase['project_phase_name'], 0, 255);
    $done = [];
    $errors = [];
    foreach ($clients as $client_id => $client) {
        $hours = array_fill_keys(array_keys($client['tickets']), null);
        $result = billingTimeInvoice($client_id, $hours, [
            'invoice_id' => count($clients) === 1 ? intval($opts['invoice_id'] ?? 0) : 0,
            'date' => (string) ($opts['date'] ?? ''),
            'category_id' => intval($opts['category_id'] ?? 0),
            'scope' => $scope,
            'tax_id' => intval($opts['tax_id'] ?? 0),
            'item_name' => $one_line ? mb_substr($phase['project_phase_name'] . ' - ' . $phase['project_name'], 0, 200) : '',
            'combine' => $one_line,
            'by' => (string) ($opts['by'] ?? 'ITFlow'),
        ], $client_error);
        if ($result) {
            $done[$client_id] = $result + ['client_name' => $client['client_name']];
        } else {
            $errors[] = $client['client_name'] . ': ' . $client_error;
        }
    }
    $error = implode(' ', $errors);
    return $done;
}

/*
 * ---------- a project template's phases ----------
 */

/** A project template's phases in order - [template phase id => row]. */
function projectTemplatePhases($project_template_id) {
    global $mysqli;
    $project_template_id = intval($project_template_id);
    $phases = [];
    if (!$project_template_id || !projectPhasesReady()) {
        return $phases;
    }
    $sql = mysqli_query($mysqli, "SELECT * FROM project_template_phases WHERE project_template_phase_template_id = $project_template_id
        ORDER BY project_template_phase_order ASC, project_template_phase_id ASC");
    $number = 0;
    while ($row = mysqli_fetch_assoc($sql)) {
        $row['number'] = ++$number;
        $phases[intval($row['project_template_phase_id'])] = $row;
    }
    return $phases;
}

/**
 * A template's phases onto a project, after any it has - [template phase id
 * => the project's new phase id]. A phase with a length in days gets its
 * dates: end to end from the day after the project's last dated phase, else
 * from the project's start, else from today.
 */
function projectTemplatePhasesApply($project, $project_template_id) {
    global $mysqli;
    $map = [];
    $template_phases = projectTemplatePhases($project_template_id);
    if (!$template_phases) {
        return $map;
    }
    $project_id = intval($project['project_id']);
    $last_due = mysqli_fetch_row(mysqli_query($mysqli, "SELECT MAX(project_phase_due) FROM project_phases WHERE project_phase_project_id = $project_id"))[0] ?? null;
    $cursor = $last_due ? strtotime("$last_due +1 day") : strtotime(!empty($project['project_start']) ? $project['project_start'] : date('Y-m-d'));
    $order = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COALESCE(MAX(project_phase_order), 0) FROM project_phases WHERE project_phase_project_id = $project_id"))[0]);
    foreach ($template_phases as $template_phase_id => $tp) {
        $days = max(0, intval($tp['project_template_phase_days']));
        $start = $due = 'NULL';
        if ($days) {
            $start = "'" . date('Y-m-d', $cursor) . "'";
            $due = "'" . date('Y-m-d', strtotime(date('Y-m-d', $cursor) . ' +' . ($days - 1) . ' days')) . "'";
            $cursor = strtotime(date('Y-m-d', $cursor) . " +$days days");
        }
        $budget = floatval($tp['project_template_phase_budget_hours'] ?? 0) > 0 ? floatval($tp['project_template_phase_budget_hours']) : 'NULL';
        $order++;
        mysqli_query($mysqli, "INSERT INTO project_phases SET project_phase_project_id = $project_id, project_phase_name = '" . escapeSql($tp['project_template_phase_name']) . "',
            project_phase_order = $order, project_phase_start = $start, project_phase_due = $due, project_phase_budget_hours = $budget");
        $map[$template_phase_id] = intval(mysqli_insert_id($mysqli));
    }
    return $map;
}
