<?php

/*
 * A project - what it is, who it is for and who runs it, how far along it
 * is, the time logged against the hours budgeted and when it is due, then
 * its tickets, all their tasks, what has been said on them lately and its
 * history. The side shows the scope, the details and the team that has
 * worked on it.
 *
 * Progress and time count every ticket on the project; the lists show the
 * tickets this agent may reach (an internal project can hold any client's).
 * The Tickets tab is a list like the others - a page at a time, under their
 * phases, sorted by its column headers and searched (?q=) - as a big project
 * has hundreds.
 */

// The Tickets tab's sort, open ones first then newest until a column is picked - includes/filter_header.php reads these first
$sort = "ticket_open";
$order = "DESC";

// If client_id is in URI then show client Side Bar and client header
if (isset($_GET['client_id'])) {
    require_once "includes/inc_all_client.php";
    $client_url = "client_id=$client_id&";
} else {
    $agent_banners_later = true; // drawn below, with its client's, once that is known (functions/agent_banner.php)
    require_once "includes/inc_all.php";
    $client_url = '';
}

// Perms
enforceUserPermission('module_support');

$can_edit = projectCan(2);
$can_delete = projectCan(3);

$project = projectRow($_GET['project_id'] ?? 0);
$page_client_id = $client_url ? intval($client_id) : 0;

$not_here = !$project
    || (intval($project['project_client_id']) && !hasClientAccess($project['project_client_id']))
    || ($client_url && intval($project['project_client_id']) !== $page_client_id);

if ($not_here) {
    $not_here_actions = [];
    if ($project && (!intval($project['project_client_id']) || hasClientAccess($project['project_client_id']))) {
        // The right project, the wrong client in the address
        $not_here_actions[] = ['label' => 'Open ' . projectReference($project), 'href' => projectUrl($project['project_id'], $project['project_client_id']), 'icon' => 'fa-project-diagram'];
    }
    $not_here_actions[] = ['label' => 'Back to Projects', 'href' => 'projects.php' . ($client_url ? "?client_id=$page_client_id" : ''), 'icon' => 'fa-arrow-left'];
    echo emptyStateHtml(['thing' => 'projects', 'title' => 'That project is gone', 'text' => "It may have been deleted, or it isn't one you can open.", 'icon' => 'fa-project-diagram', 'filtered' => false, 'actions' => $not_here_actions]);
    require_once "../includes/footer.php";
    exit;
}

$project_id = intval($project['project_id']);
$project_client_id = intval($project['project_client_id']);
$is_open = projectIsOpen($project);
$state = projectState($project);
$reference = escapeHtml(projectReference($project));
$project_name = escapeHtml($project['project_name']);
$stats = projectStats([$project_id])[$project_id];
$flags = projectFlags($project, $stats);
$due = projectDueState($project);
$budget_hours = floatval($project['project_budget_hours'] ?? 0);
$manager = formatAssignee($project['project_manager'], $project['user_name'], $project['user_avatar'], false, 'No manager');

// Override Tab Title // No Sanitizing needed as this var will only be used in the tab title
$tab_title = projectReference($project);
$page_title = $project['project_name'];

// Its tickets this agent may reach - open first, then newest
$ticket_scope = clientScopeSql('ticket_client_id');
$sql = mysqli_query($mysqli, "SELECT tickets.ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_priority, ticket_status, ticket_source,
        ticket_assigned_to, ticket_billable, ticket_invoice_id, ticket_created_at, ticket_updated_at, ticket_resolved_at, ticket_closed_at, ticket_client_id, " . ticketInternalColumnSql() . ",
        ticket_schedule, " . (ticketScheduleEndReady() ? 'ticket_schedule_end' : 'NULL AS ticket_schedule_end') . ", ticket_onsite,
        ticket_due_at, ticket_sla_id, ticket_first_response_at, ticket_response_due_at, ticket_resolution_due_at,
        ticket_response_sla_alert_stage, ticket_resolution_sla_alert_stage, ticket_response_sla_met, ticket_resolution_sla_met,
        ticket_status_name, ticket_status_color, ticket_status_pauses_sla, client_name, user_name, user_avatar, asset_name,
        " . ticketLastSpokeSql() . " AS ticket_last_spoke, " . (projectPhasesReady() ? 'COALESCE(ph.project_phase_id, 0)' : '0') . " AS phase_id
    FROM tickets
    LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
    LEFT JOIN clients ON ticket_client_id = client_id
    LEFT JOIN users ON ticket_assigned_to = user_id
    LEFT JOIN assets ON ticket_asset_id = asset_id
    " . (projectPhasesReady() ? PROJECT_PHASE_TICKET_JOIN : '') . "
    WHERE ticket_project_id = $project_id AND ticket_archived_at IS NULL $ticket_scope
    ORDER BY " . TICKET_OPEN_SQL . " DESC, ticket_number DESC");
$tickets = [];
while ($row = mysqli_fetch_assoc($sql)) {
    $tickets[intval($row['ticket_id'])] = $row;
}
$ticket_ids = array_keys($tickets);

// Its phases in order, with their numbers - and the tickets under each, those in none last (functions/project_phase.php)
$phases = projectPhases($project_id);
$phase_stats = $phases ? projectPhaseStats($project_id) : [];
$current_phase = null;
foreach ($phases as $phase) {
    if (empty($phase['project_phase_completed_at'])) {
        $current_phase = $phase;
        break;
    }
}

// The Tickets tab: a page of them (includes/filter_header.php - $q, $sort, $order, $record_from, $record_to) under their
// phases, in the phases' order and those in none last, and how many in all - the rows themselves are $tickets'
$ticket_sorts = ['ticket_open' => TICKET_OPEN_SQL . " DESC, ticket_number DESC"]
    + array_intersect_key(ticketListSortSql($order), array_flip(['ticket_number', 'client_name', 'ticket_status', 'user_name', 'ticket_sla', 'ticket_updated_at']));
if (!isset($ticket_sorts[$sort])) {
    $sort = 'ticket_open';
}
$ticket_search = $q === '' ? '' : "AND (CONCAT(ticket_prefix, ticket_number) LIKE '%$q%' OR ticket_subject LIKE '%$q%' OR client_name LIKE '%$q%'
    OR ticket_status_name LIKE '%$q%' OR ticket_priority LIKE '%$q%' OR user_name LIKE '%$q%' OR asset_name LIKE '%$q%'
    OR tickets.ticket_id IN (SELECT ticket_assets.ticket_id FROM ticket_assets JOIN assets AS searched_assets ON searched_assets.asset_id = ticket_assets.asset_id WHERE searched_assets.asset_name LIKE '%$q%'))";
$page_ticket_ids = [];
$num_rows = [0];
if ($tickets) {
    $sql = mysqli_query($mysqli, "SELECT SQL_CALC_FOUND_ROWS tickets.ticket_id FROM tickets
        LEFT JOIN ticket_statuses ON ticket_status = ticket_status_id
        LEFT JOIN clients ON ticket_client_id = client_id
        LEFT JOIN users ON ticket_assigned_to = user_id
        LEFT JOIN assets ON ticket_asset_id = asset_id
        " . ($phases ? PROJECT_PHASE_TICKET_JOIN : '') . "
        WHERE ticket_project_id = $project_id AND ticket_archived_at IS NULL $ticket_scope $ticket_search
        ORDER BY " . ($phases ? 'ph.project_phase_id IS NULL, ph.project_phase_order, ph.project_phase_id, ' : '') . $ticket_sorts[$sort] . "
        LIMIT $record_from, $record_to");
    while ($row = mysqli_fetch_row($sql)) {
        $page_ticket_ids[] = intval($row[0]);
    }
    $num_rows = mysqli_fetch_row(mysqli_query($mysqli, "SELECT FOUND_ROWS()"));
}
$ticket_groups = [];
foreach ($page_ticket_ids as $ticket_id) {
    if (isset($tickets[$ticket_id])) {
        $row = $tickets[$ticket_id];
        $ticket_groups[isset($phases[intval($row['phase_id'])]) ? intval($row['phase_id']) : 0][$ticket_id] = $row;
    }
}
$can_change_phases = $can_edit && empty($project['project_archived_at']) && projectPhasesReady();
$can_bill = projectPhaseCanBill();
// Each ticket's client shows when they aren't all the project's own - an internal project's, or another client's put on it before
$show_client = !$project_client_id;
foreach ($tickets as $row) {
    $show_client = $show_client || intval($row['ticket_client_id']) !== $project_client_id;
}
$last_replies = ticketLastReplies($page_ticket_ids);
$task_counts = ticketTaskCounts($ticket_ids);
$hidden_tickets = $stats['tickets'] - count($tickets);

// Time on each ticket on the page
$ticket_seconds = [];
if ($page_ticket_ids) {
    $sql = mysqli_query($mysqli, "SELECT ticket_reply_ticket_id, SUM(TIME_TO_SEC(ticket_reply_time_worked)) FROM ticket_replies
        WHERE ticket_reply_ticket_id IN (" . implode(',', $page_ticket_ids) . ") AND ticket_reply_archived_at IS NULL GROUP BY ticket_reply_ticket_id");
    while ($row = mysqli_fetch_row($sql)) {
        $ticket_seconds[intval($row[0])] = intval($row[1]);
    }
}

// Its booked tickets in time - weeks starting on the company language's first day (calendarFirstDay())
$timeline = projectTimeline($project, $tickets, calendarFirstDay(), $phases);

$activity = projectActivity($project_id, 25);
$team = projectTeam($project_id);

// Templates to add tickets from
$has_templates = $can_edit && $is_open && mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM project_templates WHERE project_template_archived_at IS NULL LIMIT 1"));

// Its history, from the audit log
$history = auditLogHistory('Project', $project_id);

$project_tabs = [
    'tickets' => ['label' => 'Tickets', 'icon' => 'fa-life-ring', 'count' => count($tickets), 'badge' => $stats['open']],
    'tasks' => ['label' => 'Tasks', 'icon' => 'fa-tasks', 'count' => $stats['tasks']],
    'timeline' => ['label' => 'Timeline', 'icon' => 'fa-stream', 'count' => count($timeline['rows'])],
    'activity' => ['label' => 'Activity', 'icon' => 'fa-comments', 'count' => count($activity)],
    'history' => ['label' => 'History', 'icon' => 'fa-history', 'count' => $history['count']],
];

$new_ticket_url = "modals/ticket/ticket_add.php?" . ($project_client_id ? "client_id=$project_client_id&" : '') . "project_id=$project_id";
$contact_archived = !empty($project['contact_archived_at']);

// The banners, with the client's when it was opened without the client around it (functions/agent_banner.php)
echo agentBannersHtml($project_client_id);

?>

<ol class="breadcrumb d-print-none">
    <?= navFromCrumb() ?>
    <?php if ($client_url) { ?>
        <li class="breadcrumb-item"><a href="client_overview.php?client_id=<?= $client_id ?>"><?= $client_name ?></a></li>
    <?php } ?>
    <li class="breadcrumb-item"><a href="projects.php<?= $client_url ? "?client_id=$client_id" : '' ?>">Projects</a></li>
    <?php if (!$client_url && $project_client_id) { ?>
        <li class="breadcrumb-item"><a data-client-card="<?= $project_client_id ?>" href="projects.php?client_id=<?= $project_client_id ?>"><?= escapeHtml($project['client_name']) ?></a></li>
    <?php } ?>
    <li class="breadcrumb-item active"><?= $reference ?></li>
</ol>

<!-- What it is -->
<div class="card mb-3">
    <div class="card-body itflow-record-head d-flex flex-wrap align-items-start gap-3">
        <span class="itflow-asset-icon itflow-asset-icon-lg itflow-project-icon <?= $is_open ? '' : 'is-done' ?>" aria-hidden="true"><i class="fas fa-fw fa-<?= $state === 'completed' ? 'flag-checkered' : 'project-diagram' ?>"></i></span>

        <div class="flex-grow-1 min-w-0">
            <h1 class="h4 fw-semibold mb-1 d-flex flex-wrap align-items-center gap-2">
                <span><?= $project_name ?></span>
                <span class="fs-6"><?= projectStatePill($project) ?></span>
                <span class="fs-6"><?= projectDuePill($project) ?></span>
            </h1>
            <div class="text-body-secondary small d-flex flex-wrap align-items-center column-gap-3 row-gap-1">
                <span class="font-monospace"><?= $reference ?></span>
                <?php // The client is in the breadcrumbs above, and the client and contact in Details on the right
                if (!$project_client_id) { ?>
                    <span><i class="fas fa-fw fa-building me-1"></i>Internal</span>
                <?php } ?>
                <?php if ($current_phase) { ?>
                    <a class="text-body-secondary" href="#projectPhases" title="The first phase not yet complete"><i class="fas fa-fw fa-layer-group me-1"></i>Phase <?= intval($current_phase['number']) ?> of <?= count($phases) ?>: <?= escapeHtml($current_phase['project_phase_name']) ?></a>
                <?php } elseif ($phases) { ?>
                    <span class="text-success-emphasis"><i class="fas fa-fw fa-layer-group me-1"></i>All <?= count($phases) ?> phases done</span>
                <?php } ?>
                <span class="d-inline-flex align-items-center" title="Project manager"><i class="fas fa-fw fa-user-tie me-1"></i>
                    <?= $can_edit && $is_open ? quickPick('project_manager', $project_id, (string) intval($project['project_manager']), $manager, 'detail') : $manager ?>
                </span>
            </div>
        </div>

        <div class="itflow-record-actions d-flex flex-wrap gap-2 d-print-none">
            <?php if ($can_edit && $is_open) { ?>
                <button type="button" class="btn btn-primary ajax-modal" data-modal-size="lg" data-modal-url="<?= $new_ticket_url ?>">
                    <i class="fas fa-plus me-2"></i>New Ticket
                </button>
                <div class="dropdown">
                    <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown"><i class="fas fa-link me-2"></i>Add Tickets</button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <?= linkPickerButton('project', $project_id, 'ticket', 'Tickets Already Raised', 'dropdown-item', 'fas fa-fw fa-life-ring text-secondary me-2') ?>
                        <?php if ($has_templates) { ?>
                            <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/project/project_apply_template.php?project_id=<?= $project_id ?>">
                                <i class="fas fa-fw fa-cubes text-secondary me-2"></i>From a Project Template
                            </a>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>
            <?php if ($can_edit && !$project['project_archived_at']) { ?>
                <button type="button" class="btn btn-outline-secondary ajax-modal" data-modal-size="lg" data-modal-url="modals/project/project_edit.php?id=<?= $project_id ?>">
                    <i class="fas fa-edit me-2"></i>Edit
                </button>
            <?php } ?>
            <?php if ($can_edit && $is_open) { ?>
                <?php if ($stats['open']) { ?>
                    <button type="button" class="btn btn-outline-success" disabled title="<?= $stats['open'] ?> of its tickets <?= $stats['open'] === 1 ? 'is' : 'are' ?> still open - resolve or close them first">
                        <i class="fas fa-check me-2"></i>Mark Complete
                    </button>
                <?php } else { ?>
                    <a class="btn <?= $stats['tickets'] ? 'btn-success' : 'btn-outline-success' ?> confirm-link" data-confirm-title="Mark this project complete?" href="post.php?complete_project=<?= $project_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>" data-confirm-text="<?= $reference ?> is marked complete.">
                        <i class="fas fa-check me-2"></i>Mark Complete
                    </a>
                <?php } ?>
            <?php } elseif ($can_edit && $state === 'completed') { ?>
                <a class="btn btn-outline-secondary" href="post.php?reopen_project=<?= $project_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                    <i class="fas fa-redo me-2"></i>Reopen
                </a>
            <?php } ?>
            <?php if ($can_edit) { ?>
                <div class="dropdown dropstart">
                    <button class="btn btn-outline-secondary" title="More actions" type="button" data-bs-toggle="dropdown">
                        <i class="fas fa-fw fa-ellipsis-v"></i>
                    </button>
                    <div class="dropdown-menu">
                        <a class="dropdown-item" href="tickets.php?<?= $project_client_id ? "client_id=$project_client_id&" : '' ?>project=<?= $project_id ?>&show=all">
                            <i class="fas fa-fw fa-life-ring text-secondary me-2"></i>Its Tickets on the Ticket List
                        </a>
                        <div class="dropdown-divider"></div>
                        <?php if ($project['project_archived_at']) { ?>
                            <a class="dropdown-item" href="post.php?restore_project=<?= $project_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                <i class="fas fa-fw fa-redo text-secondary me-2"></i>Restore
                            </a>
                        <?php } else { ?>
                            <a class="dropdown-item text-danger" href="post.php?archive_project=<?= $project_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>">
                                <i class="fas fa-fw fa-archive me-2"></i>Archive
                            </a>
                        <?php } ?>
                        <?php if ($can_delete) { ?>
                            <a class="dropdown-item text-danger fw-bold confirm-link" data-confirm-title="Delete this project?" href="post.php?delete_project=<?= $project_id ?>&csrf_token=<?= $_SESSION['csrf_token'] ?>"
                                data-confirm-text="<?= $reference ?> goes for good. Its tickets stay, no longer part of a project.">
                                <i class="fas fa-fw fa-trash me-2"></i>Delete
                            </a>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
</div>

<?php foreach ($flags as $flag) {
    if ($flag['key'] === 'soon') {
        continue; // the due pill says it
    } ?>
    <div class="alert alert-<?= $flag['tone'] ?> py-2 d-flex align-items-center gap-2 mb-3">
        <i class="fas fa-fw fa-<?= ['overdue' => 'calendar-times', 'over_budget' => 'hourglass-end', 'ready' => 'flag-checkered', 'stalled' => 'hourglass-half'][$flag['key']] ?? 'info-circle' ?>"></i>
        <span class="flex-grow-1"><?= escapeHtml($flag['text']) ?></span>
    </div>
<?php } ?>

<!-- How it stands -->
<div class="row g-3 mb-3">
    <div class="col-sm-6 col-xl-3">
        <div class="card h-100 mb-0 itflow-stat">
            <div class="card-body">
                <div class="itflow-stat-label"><i class="fas fa-fw fa-life-ring me-1"></i>Tickets done</div>
                <div class="itflow-stat-value"><?= $stats['done'] ?><span class="text-body-secondary fs-6 fw-normal"> / <?= $stats['tickets'] ?></span></div>
                <div class="progress mt-2" role="progressbar" aria-label="Tickets done" aria-valuenow="<?= $stats['tickets'] ? round($stats['done'] / $stats['tickets'] * 100) : 0 ?>" aria-valuemin="0" aria-valuemax="100">
                    <div class="progress-bar <?= $stats['tickets'] && $stats['done'] === $stats['tickets'] ? 'bg-success' : 'bg-primary' ?>" style="width: <?= $stats['tickets'] ? round($stats['done'] / $stats['tickets'] * 100) : 0 ?>%"></div>
                </div>
                <div class="small text-body-secondary mt-2">
                    <?= $stats['tickets'] ? $stats['open'] . ' open' : 'No tickets yet' ?>
                    <?php if ($stats['overdue']) { ?><span class="text-danger-emphasis ms-1">· <?= $stats['overdue'] ?> past due</span><?php } ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card h-100 mb-0 itflow-stat">
            <div class="card-body">
                <div class="itflow-stat-label"><i class="fas fa-fw fa-tasks me-1"></i>Tasks done</div>
                <div class="itflow-stat-value"><?= $stats['tasks_done'] ?><span class="text-body-secondary fs-6 fw-normal"> / <?= $stats['tasks'] ?></span></div>
                <div class="progress mt-2" role="progressbar" aria-label="Tasks done" aria-valuenow="<?= $stats['tasks'] ? round($stats['tasks_done'] / $stats['tasks'] * 100) : 0 ?>" aria-valuemin="0" aria-valuemax="100">
                    <div class="progress-bar bg-secondary" style="width: <?= $stats['tasks'] ? round($stats['tasks_done'] / $stats['tasks'] * 100) : 0 ?>%"></div>
                </div>
                <div class="small text-body-secondary mt-2"><?= $stats['tasks'] ? ($stats['tasks'] - $stats['tasks_done']) . ' to do' : 'No tasks on its tickets' ?></div>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card h-100 mb-0 itflow-stat">
            <div class="card-body">
                <div class="itflow-stat-label"><i class="far fa-fw fa-clock me-1"></i>Time logged</div>
                <?php
                $used = $budget_hours > 0 ? $stats['seconds'] / ($budget_hours * 3600) : 0;
                $budget_tone = $used > 1 ? 'bg-danger' : ($used >= .8 ? 'bg-warning' : 'bg-info');
                ?>
                <div class="itflow-stat-value <?= $used > 1 ? 'text-danger-emphasis' : '' ?>"><?= projectHoursText($stats['seconds']) ?>
                    <?php if ($budget_hours > 0) { ?><span class="text-body-secondary fs-6 fw-normal"> / <?= projectHoursText($budget_hours * 3600) ?></span><?php } ?>
                </div>
                <?php if ($budget_hours > 0) { ?>
                    <div class="progress mt-2" role="progressbar" aria-label="Budget used" aria-valuenow="<?= min(100, round($used * 100)) ?>" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar <?= $budget_tone ?>" style="width: <?= min(100, round($used * 100)) ?>%"></div>
                    </div>
                    <div class="small text-body-secondary mt-2">
                        <?= $used > 1 ? projectHoursText($stats['seconds'] - $budget_hours * 3600) . ' over budget' : projectHoursText($budget_hours * 3600 - $stats['seconds']) . ' left of the budget' ?>
                    </div>
                <?php } else { ?>
                    <div class="small text-body-secondary mt-2">No budget set<?= $can_edit && !$project['project_archived_at'] ? ' - add one in Edit' : '' ?></div>
                <?php } ?>
                <?php if ($stats['billable_seconds']) { ?>
                    <div class="small text-body-secondary" title="Time on billable tickets"><?= projectHoursText($stats['billable_seconds']) ?> billable<?= $stats['unbilled_seconds'] ? ', <span class="text-warning-emphasis">' . projectHoursText($stats['unbilled_seconds']) . ' not invoiced</span>' : '' ?></div>
                <?php } ?>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card h-100 mb-0 itflow-stat">
            <div class="card-body">
                <div class="itflow-stat-label"><i class="far fa-fw fa-calendar me-1"></i><?= $due['key'] === 'done' ? 'Completed' : 'Due' ?></div>
                <?php if ($due['key'] === 'done') { ?>
                    <div class="itflow-stat-value"><?= escapeHtml(date('M j, Y', strtotime($project['project_completed_at']))) ?></div>
                    <div class="small mt-2 <?= $due['late'] ? 'text-warning-emphasis' : 'text-body-secondary' ?>">
                        <?= $project['project_due'] ? ($due['late'] ? $due['days_late'] . ' day' . ($due['days_late'] === 1 ? '' : 's') . ' after its due date' : 'On time - due ' . escapeHtml(date('M j', strtotime($project['project_due'])))) : 'It had no due date' ?>
                    </div>
                <?php } elseif ($project['project_due']) { ?>
                    <div class="itflow-stat-value <?= $due['key'] === 'overdue' ? 'text-danger-emphasis' : '' ?>"><?= escapeHtml(date('M j, Y', strtotime($project['project_due']))) ?></div>
                    <div class="small mt-2 <?= ['overdue' => 'text-danger-emphasis', 'soon' => 'text-warning-emphasis'][$due['key']] ?? 'text-body-secondary' ?>">
                        <?= $due['key'] === 'overdue' ? abs($due['days']) . ' day' . (abs($due['days']) === 1 ? '' : 's') . ' overdue' : 'Due ' . projectDaysText($due['days']) ?>
                    </div>
                <?php } else { ?>
                    <div class="itflow-stat-value text-body-secondary">No due date</div>
                <?php } ?>
                <?php if ($project['project_start']) { ?>
                    <div class="small text-body-secondary"><?= $state === 'upcoming' ? 'Starts' : 'Started' ?> <?= escapeHtml(date('M j, Y', strtotime($project['project_start']))) ?></div>
                <?php } ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-3">

    <!-- Its work -->
    <div class="col-xl-8 col-lg-7">
        <?php if ($phases || $can_change_phases) {
            require 'includes/project_phases_card.php';
        } ?>
        <div class="card mb-3 itflow-asset-related">
            <div class="card-header py-2">
                <ul class="nav nav-pills itflow-asset-pills" role="tablist">
                    <?php foreach ($project_tabs as $tab_key => $tab) { ?>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link text-nowrap <?= $tab['count'] ? '' : 'is-empty' ?>" id="project-tab-<?= $tab_key ?>" data-bs-toggle="pill" data-bs-target="#project-pane-<?= $tab_key ?>" data-project-tab="<?= $tab_key ?>" type="button" role="tab">
                                <i class="fas fa-fw <?= $tab['icon'] ?> me-1"></i><?= $tab['label'] ?>
                                <span class="badge rounded-pill ms-1"><?= number_format(intval($tab['count'])) ?></span>
                                <?php if (!empty($tab['badge'])) { ?>
                                    <span class="badge rounded-pill text-bg-danger" title="Open"><?= intval($tab['badge']) ?> open</span>
                                <?php } ?>
                            </button>
                        </li>
                    <?php } ?>
                </ul>
            </div>
            <div class="tab-content">

                <!-- Tickets -->
                <div class="tab-pane fade" id="project-pane-tickets" role="tabpanel"<?= isset($_GET['q']) || isset($_GET['sort']) || isset($_GET['page']) ? ' data-project-start="tickets"' : '' ?>>
                    <div class="itflow-asset-pane-bar">
                        <?php if ($tickets) { ?>
                            <form class="col-lg-5 col-md-7 col-12" action="project.php#tickets" autocomplete="off">
                                <?php if ($client_url) { ?>
                                    <input type="hidden" name="client_id" value="<?= $client_id ?>">
                                <?php } ?>
                                <input type="hidden" name="project_id" value="<?= $project_id ?>">
                                <div class="input-group">
                                    <input type="search" class="form-control" name="q" value="<?= stripslashes(escapeHtml($q)) ?>" placeholder="Search tickets..." title="Number, subject, client, status, priority, who it's assigned to, asset">
                                    <button class="btn btn-dark" title="Search"><i class="fas fa-search"></i></button>
                                </div>
                            </form>
                        <?php } else { ?>
                            <span class="text-body-secondary small">No tickets on it yet.</span>
                        <?php } ?>
                        <?php if ($can_edit && $tickets) { ?>
                            <div class="dropdown" id="bulkActionButton" hidden>
                                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="fas fa-fw fa-layer-group me-2"></i>Bulk Action (<span id="selectedCount">0</span>)
                                </button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_bulk_edit.php" data-bulk="true">
                                        <i class="fas fa-fw fa-edit text-secondary me-2"></i>Edit
                                    </a>
                                    <div class="dropdown-divider"></div>
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_bulk_reply.php" data-modal-size="lg" data-bulk="true">
                                        <i class="fas fa-fw fa-paper-plane text-secondary me-2"></i>Reply or Add a Note
                                    </a>
                                    <a class="dropdown-item ajax-modal" href="#" data-modal-url="modals/ticket/ticket_bulk_resolve.php" data-modal-size="lg" data-bulk="true">
                                        <i class="fas fa-fw fa-check text-secondary me-2"></i>Resolve
                                    </a>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-danger confirm-link" data-confirm-title="Take the ticked tickets off the project?" type="submit" form="bulkActions" name="remove_tickets_from_project"
                                        data-confirm-text="The tickets stay as they are, just no longer part of this project.">
                                        <i class="fas fa-fw fa-unlink me-2"></i>Take Off the Project
                                    </button>
                                </div>
                            </div>
                        <?php } ?>
                    </div>
                    <?php if ($hidden_tickets > 0) { ?>
                        <div class="small text-body-secondary px-3 py-2 border-bottom"><?= $hidden_tickets ?> more belong to clients you can't reach - they still count towards its progress.</div>
                    <?php } ?>
                    <?php if ($ticket_groups) { ?>
                        <form id="bulkActions" action="post.php" method="post">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <input type="hidden" name="project_id" value="<?= $project_id ?>">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0 itflow-ticket-list itflow-ticket-table">
                                    <thead class="text-nowrap table-light">
                                    <tr>
                                        <?php if ($can_edit) { ?>
                                            <th class="checkbox-column border-end">
                                                <div class="form-check">
                                                    <input class="form-check-input" id="selectAllCheckbox" type="checkbox" onclick="checkAll(this)" title="Select all on this page">
                                                </div>
                                            </th>
                                        <?php } ?>
                                        <th><?= sortLink('ticket_number', 'Ticket') ?></th>
                                        <?php if ($show_client) { ?><th><?= sortLink('client_name', 'Client') ?></th><?php } ?>
                                        <th><?= sortLink('ticket_status', 'Status') ?></th>
                                        <th><?= sortLink('user_name', 'Assigned') ?></th>
                                        <th><?= sortLink('ticket_sla', 'Due') ?></th>
                                        <th>Time</th>
                                        <th><?= sortLink('ticket_updated_at', 'Activity') ?></th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($ticket_groups as $group_phase_id => $group_tickets) {
                                        if (!$group_tickets) {
                                            continue;
                                        }
                                        if ($phases) {
                                            $group_phase = $phases[$group_phase_id] ?? null;
                                            $group_stats = $phase_stats[$group_phase_id] ?? ['tickets' => 0, 'done' => 0]; ?>
                                            <tr class="itflow-project-phase-head" data-phase-group="<?= intval($group_phase_id) ?>">
                                                <td colspan="<?= 6 + ($can_edit ? 1 : 0) + ($show_client ? 1 : 0) ?>">
                                                    <div class="d-flex flex-wrap align-items-center column-gap-2 row-gap-1">
                                                        <?php if ($group_phase) { ?>
                                                            <span class="fw-semibold"><i class="fas fa-fw fa-layer-group text-body-secondary me-1"></i><?= escapeHtml(projectPhaseLabel($group_phase)) ?></span>
                                                            <?= projectPhasePill($group_phase) ?>
                                                            <span class="small text-body-secondary"><?= escapeHtml(projectPhaseDatesText($group_phase)) ?></span>
                                                        <?php } else { ?>
                                                            <span class="fw-semibold text-body-secondary"><i class="fas fa-fw fa-inbox me-1"></i>In no phase</span>
                                                        <?php } ?>
                                                        <span class="small text-body-secondary ms-auto"><?= intval($group_stats['done']) ?>/<?= intval($group_stats['tickets']) ?> done</span>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php }
                                        foreach ($group_tickets as $ticket_id => $row) {
                                        $ticket_open = ticketIsOpen($row);
                                        $ticket_closed = !empty($row['ticket_closed_at']);
                                        $ticket_url = escapeHtml(ticketUrl($ticket_id, $row['ticket_client_id']) . navFromOnward('project'));
                                        $move = ticketWhoseMove($row);
                                        $sla = ticketSlaState($row);
                                        $ticket_due = ticketDueState($row);
                                        $attention = $ticket_open ? ticketAttention($sla, $ticket_due) : '';
                                        $assignee = formatAssignee($row['ticket_assigned_to'], $row['user_name'], $row['user_avatar'], $ticket_open);
                                        $due_html = trim(ticketDuePill($ticket_due) . ' ' . ticketSlaPill($sla));
                                        ?>
                                        <tr class="itflow-ticket-row <?= $attention ? "is-$attention" : '' ?> <?= $ticket_open ? '' : 'is-done' ?>">
                                            <?php if ($can_edit) { ?>
                                                <td class="checkbox-column bg-light border-end">
                                                    <div class="form-check">
                                                        <input class="form-check-input bulk-select" type="checkbox" name="ticket_ids[]" value="<?= $ticket_id ?>" aria-label="Select <?= escapeHtml(ticketReference($row)) ?>">
                                                    </div>
                                                </td>
                                            <?php } ?>
                                            <td class="itflow-ticket-main">
                                                <div class="d-flex align-items-start gap-2">
                                                    <span class="itflow-ticket-move <?= $move === 'us' ? 'is-ours' : '' ?>" <?= $move === 'us' ? 'title="Needs a reply from us"' : 'aria-hidden="true"' ?>></span>
                                                    <div class="min-w-0">
                                                        <a class="<?= $ticket_open ? 'fw-semibold text-body' : 'text-body-secondary' ?> itflow-ticket-subject" href="<?= $ticket_url ?>"><?= escapeHtml($row['ticket_subject']) ?></a>
                                                        <div class="itflow-ticket-meta small text-body-secondary">
                                                            <a class="font-monospace text-body-secondary" href="<?= $ticket_url ?>"><?= escapeHtml(ticketReference($row)) ?></a>
                                                            <?= ticketPriorityHtml($row['ticket_priority'], 'detail') ?>
                                                            <?= ticketSourceIcon($row['ticket_source']) ?>
                                                            <?php if (!empty($row['asset_name'])) { ?>
                                                                <span class="text-nowrap text-truncate itflow-ticket-asset" title="Asset"><i class="fas fa-desktop me-1"></i><?= escapeHtml($row['asset_name']) ?></span>
                                                            <?php } ?>
                                                            <?= ticketTasksHtml($task_counts[$ticket_id] ?? null) ?>
                                                            <a class="ajax-modal text-body-secondary" href="#" data-modal-size="lg" data-modal-url="modals/ticket/ticket.php?id=<?= $ticket_id . escapeHtml(navFromOnward('project')) ?>" title="Quick look"><i class="fas fa-eye"></i></a>
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <?php if ($show_client) { ?>
                                                <td class="small text-truncate itflow-ticket-who-cell"><?= intval($row['ticket_client_id']) ? escapeHtml($row['client_name']) : ticketNoClientHtml($row, 'text-body-secondary') ?></td>
                                            <?php } ?>
                                            <td class="text-nowrap">
                                                <?php if ($can_edit && $ticket_open) { ?>
                                                    <?= quickPick('status', $ticket_id, (string) intval($row['ticket_status']), ticketStatusHtml($row['ticket_status_name'], $row['ticket_status_color'], 'detail')) ?>
                                                <?php } else { ?>
                                                    <?= ticketStatusHtml($row['ticket_status_name'], $row['ticket_status_color'], 'detail') ?>
                                                <?php } ?>
                                                <?php if ($move === 'client') { ?>
                                                    <div class="small text-body-secondary mt-1"><i class="fas fa-hourglass-half me-1"></i>With client</div>
                                                <?php } ?>
                                            </td>
                                            <td class="text-nowrap">
                                                <?= $can_edit && !$ticket_closed ? quickPick('assignee', $ticket_id, (string) intval($row['ticket_assigned_to']), $assignee) : $assignee ?>
                                            </td>
                                            <td class="text-nowrap">
                                                <?= $due_html !== '' ? '<div class="d-flex flex-column align-items-start gap-1">' . $due_html . '</div>' : '<span class="text-body-secondary">-</span>' ?>
                                            </td>
                                            <td class="text-nowrap small"><?= !empty($ticket_seconds[$ticket_id]) ? projectHoursText($ticket_seconds[$ticket_id]) : '<span class="text-body-secondary">-</span>' ?></td>
                                            <td class="small itflow-ticket-activity"><?= ticketActivityHtml($last_replies[$ticket_id] ?? null, $row) ?></td>
                                        </tr>
                                    <?php }
                                    } ?>
                                    </tbody>
                                </table>
                            </div>
                        </form>
                    <?php } elseif (!$tickets) { ?>
                        <div class="itflow-asset-empty">
                            <i class="fas fa-life-ring fa-2x mb-2 opacity-50"></i>
                            <div>Raise its tickets here, or add ones already raised.</div>
                            <?php if ($can_edit && $is_open) { ?>
                                <div class="d-flex justify-content-center gap-2 mt-3">
                                    <button type="button" class="btn btn-sm btn-primary ajax-modal" data-modal-size="lg" data-modal-url="<?= $new_ticket_url ?>"><i class="fas fa-plus me-2"></i>New Ticket</button>
                                    <?php if ($has_templates) { ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary ajax-modal" data-modal-url="modals/project/project_apply_template.php?project_id=<?= $project_id ?>"><i class="fas fa-cubes me-2"></i>From a Template</button>
                                    <?php } ?>
                                </div>
                            <?php } ?>
                        </div>
                    <?php } ?>
                    <?php
                    // Its pages, or nothing matching the search (includes/filter_footer.php)
                    $empty_state = ['thing' => 'tickets', 'icon' => 'fa-life-ring', 'filtered' => true,
                        'clear_url' => "project.php?{$client_url}project_id=$project_id#tickets"];
                    $empty_state_skip = !$tickets;
                    require "../includes/filter_footer.php";
                    ?>
                </div>

                <!-- Tasks, ticket by ticket - drawn the first time the tab is opened (includes/project_tasks.php) -->
                <div class="tab-pane fade" id="project-pane-tasks" role="tabpanel"<?= $task_counts ? ' data-project-tasks="' . $project_id . '"' : '' ?>>
                    <?php if ($task_counts) { ?>
                        <div class="itflow-asset-empty">Loading tasks...</div>
                    <?php } else { ?>
                        <div class="itflow-asset-empty">
                            <i class="fas fa-tasks fa-2x mb-2 opacity-50"></i>
                            <div>No tasks on its tickets. Tasks added to a ticket, or brought in by a template, show up here.</div>
                        </div>
                    <?php } ?>
                </div>

                <!-- Its booked tickets in time (projectTimeline()) -->
                <div class="tab-pane fade" id="project-pane-timeline" role="tabpanel">
                    <?php if ($timeline['rows'] || $timeline['phases']) { ?>
                        <div class="itflow-asset-pane-bar">
                            <span class="text-body-secondary small">
                                Its <?= $timeline['phases'] ? 'phases and ' : '' ?>booked tickets, by the <?= $timeline['scale'] ?><?= timezoneShifted() ? ', on your clock' : '' ?>.
                                <?php if ($timeline['clashes']) { ?>
                                    <span data-timeline-clashes><i class="fas fa-exclamation-triangle text-danger me-1"></i><?= $timeline['clashes'] ?> booked at the same time as another of the same agent's.</span>
                                <?php } ?>
                            </span>
                        </div>
                        <div class="itflow-timeline" data-timeline>
                            <div class="itflow-timeline-lines" aria-hidden="true">
                                <?php foreach ($timeline['ticks'] as $tick) { ?>
                                    <span class="itflow-timeline-grid <?= $tick['weekend'] ? 'is-weekend' : '' ?>" style="left: <?= $tick['at'] ?>%; width: <?= $tick['room'] ?>%"></span>
                                <?php } ?>
                                <?php foreach ($timeline['markers'] as $marker) { ?>
                                    <span class="itflow-timeline-marker is-<?= $marker['kind'] ?>" style="left: <?= $marker['at'] ?>%"></span>
                                <?php } ?>
                            </div>
                            <div class="itflow-timeline-row itflow-timeline-scale" aria-hidden="true">
                                <div class="itflow-timeline-label"></div>
                                <div class="itflow-timeline-track">
                                    <?php foreach ($timeline['ticks'] as $tick) {
                                        if ($tick['minor']) {
                                            continue;
                                        } ?>
                                        <span class="itflow-timeline-tick" style="left: <?= $tick['at'] ?>%; max-width: <?= $tick['label_room'] ?>%"><?= escapeHtml($tick['label']) ?></span>
                                    <?php } ?>
                                </div>
                            </div>
                            <?php
                            // Each phase with its band, then its booked tickets - those in no phase last
                            $timeline_groups = [];
                            foreach ($timeline['rows'] as $line) {
                                $timeline_groups[$line['phase_id']][] = $line;
                            }
                            $timeline_order = array_values(array_unique(array_merge(array_keys(array_filter($phases, function ($phase_id) use ($timeline, $timeline_groups) {
                                return isset($timeline['phases'][$phase_id]) || isset($timeline_groups[$phase_id]);
                            }, ARRAY_FILTER_USE_KEY)), isset($timeline_groups[0]) ? [0] : [])));
                            foreach ($timeline_order as $group_phase_id) {
                                if ($phases) {
                                    $group_phase = $phases[$group_phase_id] ?? null;
                                    $band = $timeline['phases'][$group_phase_id] ?? null; ?>
                                    <div class="itflow-timeline-row itflow-timeline-phase" data-timeline-phase="<?= intval($group_phase_id) ?>">
                                        <div class="itflow-timeline-label">
                                            <div class="text-truncate fw-semibold"><i class="fas fa-fw fa-layer-group text-body-secondary me-1"></i><?= $group_phase ? escapeHtml(projectPhaseLabel($group_phase)) : 'In no phase' ?></div>
                                            <?php if ($group_phase) { ?><div class="small text-body-secondary text-truncate"><?= escapeHtml(projectPhaseDatesText($group_phase) ?: 'No dates') ?></div><?php } ?>
                                        </div>
                                        <div class="itflow-timeline-track">
                                            <?php if ($band) { ?>
                                                <span class="itflow-timeline-band is-<?= $band['state'] ?>" style="left: <?= $band['left'] ?>%; width: <?= $band['width'] ?>%" title="<?= escapeHtml(projectPhaseLabel($group_phase) . ' - ' . projectPhaseDatesText($group_phase)) ?>"></span>
                                            <?php } ?>
                                        </div>
                                    </div>
                                <?php }
                                foreach ($timeline_groups[$group_phase_id] ?? [] as $line) {
                                $row = $line['ticket'];
                                $when = ticketScheduleShortText($row['ticket_schedule'], $row['ticket_schedule_end'] ?? null);
                                $state_text = ['done' => ticketIsOpen($row) ? '' : ($row['ticket_status_name'] ?? 'Closed'), 'late' => 'Its booking has passed and it is still open', 'open' => 'Open'][$line['state']]; ?>
                                <div class="itflow-timeline-row" data-timeline-ticket="<?= intval($row['ticket_id']) ?>">
                                    <div class="itflow-timeline-label">
                                        <div class="text-truncate"><?= ticketLink($row) ?></div>
                                        <div class="small text-body-secondary text-truncate">
                                            <?php if (!empty($row['ticket_onsite'])) { ?><i class="fas fa-fw fa-car-side me-1" title="Onsite"></i><?php } ?><?= escapeHtml($row['user_name'] ?: 'Not assigned') ?> · <?= escapeHtml($when) ?>
                                        </div>
                                        <?php if ($line['clashes']) { ?>
                                            <div class="small text-body-secondary text-truncate" data-timeline-clash><i class="fas fa-fw fa-exclamation-triangle text-danger me-1"></i>Same time as <?= escapeHtml(implode(', ', $line['clashes'])) ?></div>
                                        <?php } ?>
                                    </div>
                                    <div class="itflow-timeline-track">
                                        <a class="itflow-timeline-bar is-<?= $line['state'] ?> <?= $line['clashes'] ? 'is-clash' : '' ?>" href="<?= escapeHtml(ticketUrl($row['ticket_id'], $row['ticket_client_id']) . navFromOnward('project')) ?>"
                                            style="left: <?= $line['left'] ?>%; width: <?= $line['width'] ?>%" title="<?= escapeHtml(ticketReference($row) . ' - ' . $when . ($state_text ? " - $state_text" : '')) ?>"
                                            aria-label="<?= escapeHtml(ticketReference($row) . ', ' . $when) ?>"></a>
                                    </div>
                                </div>
                            <?php }
                            } ?>
                        </div>
                        <div class="itflow-asset-pane-bar small text-body-secondary justify-content-start column-gap-3 row-gap-1 border-top border-bottom-0 itflow-timeline-key">
                            <span><span class="itflow-timeline-swatch is-open"></span>Open</span>
                            <span><span class="itflow-timeline-swatch is-late"></span>Booking passed, still open</span>
                            <span><span class="itflow-timeline-swatch is-done"></span>Resolved or closed</span>
                            <?php if ($timeline['clashes']) { ?><span><span class="itflow-timeline-swatch is-open is-clash"></span>Same agent, same time</span><?php } ?>
                            <?php if ($timeline['phases']) { ?><span><span class="itflow-timeline-swatch is-phase"></span>A phase's dates</span><?php } ?>
                            <span><span class="itflow-timeline-swatch is-today"></span>Now</span>
                            <?php if (!empty($project['project_start']) || !empty($project['project_due'])) { ?><span><span class="itflow-timeline-swatch is-dates"></span>Its start and due dates</span><?php } ?>
                        </div>
                    <?php } else { ?>
                        <div class="itflow-asset-empty">
                            <i class="fas fa-stream fa-2x mb-2 opacity-50"></i>
                            <div>None of its tickets is booked yet. Book one from its Scheduled line, or drag it onto the calendar or Dispatch, and it shows here in time.</div>
                        </div>
                    <?php } ?>
                    <?php if ($timeline['unbooked']) { ?>
                        <div class="border-top">
                            <div class="itflow-asset-pane-bar"><span class="small fw-semibold">Open and not booked <span class="badge rounded-pill text-bg-secondary ms-1"><?= count($timeline['unbooked']) ?></span></span></div>
                            <div class="list-group list-group-flush" data-timeline-unbooked>
                                <?php foreach ($timeline['unbooked'] as $row) { ?>
                                    <div class="list-group-item d-flex align-items-center gap-2">
                                        <div class="flex-grow-1 min-w-0 text-truncate"><?= ticketLink($row) ?></div>
                                        <span class="small text-body-secondary text-nowrap"><?= escapeHtml($row['user_name'] ?: 'Not assigned') ?></span>
                                        <?php if ($can_edit) { ?>
                                            <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap ajax-modal" data-modal-url="modals/ticket/ticket_edit_schedule.php?ticket_id=<?= intval($row['ticket_id']) ?>"><i class="fas fa-calendar-plus me-1"></i>Book</button>
                                        <?php } ?>
                                    </div>
                                <?php } ?>
                            </div>
                        </div>
                    <?php } ?>
                </div>

                <!-- History, from the audit log -->
                <div class="tab-pane fade" id="project-pane-history" role="tabpanel">
                    <div class="itflow-asset-pane-bar">
                        <span class="text-body-secondary small">Changes to the project - newest first.</span>
                    </div>
                    <?= auditLogHistoryHtml($history, ['client_id' => $project_client_id]) ?>
                </div>

                <!-- What has been said lately -->
                <div class="tab-pane fade" id="project-pane-activity" role="tabpanel">
                    <?php if ($activity) { ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($activity as $reply) {
                                $type = $reply['ticket_reply_type'];
                                $who = $type === 'Client' ? ($reply['contact_name'] ?? '') : ($reply['user_name'] ?? '');
                                [$icon, $label] = ['Client' => ['fa-reply text-warning', 'The client replied'], 'Public' => ['fa-paper-plane text-primary', 'Reply'], 'Internal' => ['fa-sticky-note text-body-secondary', 'Internal note']][$type] ?? ['fa-sticky-note text-body-secondary', 'Note'];
                                $time = $reply['ticket_reply_time_worked'] && $reply['ticket_reply_time_worked'] !== '00:00:00' ? $reply['ticket_reply_time_worked'] : ''; ?>
                                <div class="list-group-item d-flex gap-3">
                                    <i class="fas fa-fw <?= $icon ?> mt-1" title="<?= $label ?>"></i>
                                    <div class="min-w-0 flex-grow-1">
                                        <div class="d-flex flex-wrap align-items-center column-gap-2 small">
                                            <span class="fw-semibold"><?= escapeHtml($who !== '' ? $who : 'Someone') ?></span>
                                            <span class="text-body-secondary"><?= $type === 'Internal' ? 'noted on' : 'on' ?></span>
                                            <?= ticketLink($reply) ?>
                                            <span class="ms-auto text-body-secondary text-nowrap" title="<?= formatDateTime($reply['ticket_reply_created_at']) ?>">
                                                <?php if ($time) { ?><span class="me-2" title="Time logged"><i class="far fa-clock me-1"></i><?= escapeHtml(substr($time, 0, 5)) ?></span><?php } ?><?= timeAgo($reply['ticket_reply_created_at']) ?>
                                            </span>
                                        </div>
                                        <div class="small text-body-secondary text-truncate"><?= escapeHtml(projectReplySnippet($reply['ticket_reply'])) ?></div>
                                    </div>
                                </div>
                            <?php } ?>
                        </div>
                    <?php } else { ?>
                        <div class="itflow-asset-empty">
                            <i class="fas fa-comments fa-2x mb-2 opacity-50"></i>
                            <div>Nothing said on its tickets yet.</div>
                        </div>
                    <?php } ?>
                </div>

            </div>
        </div>
    </div>

    <!-- What it is for, the details, and who is on it -->
    <div class="col-xl-4 col-lg-5">
        <div class="card mb-3">
            <div class="card-header">
                <h3 class="card-title mb-0"><i class="fas fa-fw fa-align-left text-secondary me-2"></i>Scope</h3>
            </div>
            <div class="card-body itflow-project-scope">
                <?php if (trim((string) $project['project_description']) !== '') { ?>
                    <?= nl2br(escapeHtml($project['project_description'])) ?>
                <?php } else { ?>
                    <span class="text-body-secondary">No description<?= $can_edit && !$project['project_archived_at'] ? ' - what is in and out of the work, and what "done" looks like, goes here.' : '' ?></span>
                <?php } ?>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header">
                <h3 class="card-title mb-0"><i class="fas fa-fw fa-info-circle text-secondary me-2"></i>Details</h3>
            </div>
            <div class="card-body">
                <dl class="itflow-asset-dl mb-0">
                    <dt>Client</dt>
                    <dd><?= $project_client_id ? '<a href="client_overview.php?client_id=' . $project_client_id . '">' . escapeHtml($project['client_name']) . '</a>' : '<span class="text-body-secondary">Internal - our own work</span>' ?></dd>
                    <?php if ($project_client_id) { ?>
                        <dt>Contact</dt>
                        <dd>
                            <?php if (intval($project['project_contact_id']) && $project['contact_name'] !== null) { ?>
                                <?= contactLink($project_client_id, $project['project_contact_id'], $project['contact_name'], $project['contact_photo'] ?? '', ['archived' => $contact_archived]) ?>
                                <?php if ($project['contact_title']) { ?><div class="small text-body-secondary"><?= escapeHtml($project['contact_title']) ?></div><?php } ?>
                                <?php if ($project['contact_email']) { ?>
                                    <div class="small"><a href="mailto:<?= escapeHtml($project['contact_email']) ?>"><?= escapeHtml($project['contact_email']) ?></a></div>
                                <?php } ?>
                                <?php $contact_phone = $project['contact_phone'] ? formatPhoneNumber($project['contact_phone'], $project['contact_phone_country_code']) : ($project['contact_mobile'] ? formatPhoneNumber($project['contact_mobile'], $project['contact_mobile_country_code']) : ''); ?>
                                <?php if ($contact_phone) { ?><div class="small"><?= escapeHtml($contact_phone) ?></div><?php } ?>
                            <?php } else { ?>
                                <span class="text-body-secondary">Nobody named</span>
                            <?php } ?>
                        </dd>
                    <?php } ?>
                    <dt>Manager</dt>
                    <dd><?= $manager ?></dd>
                    <?php if ($project['project_start']) { ?>
                        <dt>Start</dt><dd><?= escapeHtml(date('D, M j, Y', strtotime($project['project_start']))) ?></dd>
                    <?php } ?>
                    <dt>Due</dt><dd><?= $project['project_due'] ? escapeHtml(date('D, M j, Y', strtotime($project['project_due']))) : '<span class="text-body-secondary">-</span>' ?></dd>
                    <dt>Budget</dt><dd><?= $budget_hours > 0 ? projectHoursText($budget_hours * 3600) : '<span class="text-body-secondary">-</span>' ?></dd>
                    <dt>Added</dt><dd title="<?= formatDateTime($project['project_created_at']) ?>"><?= timeAgo($project['project_created_at']) ?></dd>
                    <?php if ($project['project_completed_at']) { ?>
                        <dt>Completed</dt><dd><?= escapeHtml(date('M j, Y', strtotime($project['project_completed_at']))) ?></dd>
                    <?php } ?>
                </dl>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header">
                <h3 class="card-title mb-0"><i class="fas fa-fw fa-users text-secondary me-2"></i>Team</h3>
            </div>
            <?php if ($team) { ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($team as $user_id => $member) { ?>
                        <li class="list-group-item d-flex align-items-center gap-2">
                            <?= formatAssignee($user_id, $member['user_name'], $member['user_avatar'], false) ?>
                            <?php if ($user_id === intval($project['project_manager'])) { ?><span class="small text-body-secondary">manager</span><?php } ?>
                            <span class="ms-auto small text-body-secondary text-nowrap">
                                <?php if ($member['open']) { ?><span class="me-2" title="Open tickets of this project assigned to them"><i class="fas fa-life-ring me-1"></i><?= $member['open'] ?></span><?php } ?>
                                <span title="Time logged on its tickets"><i class="far fa-clock me-1"></i><?= projectHoursText($member['seconds']) ?></span>
                            </span>
                        </li>
                    <?php } ?>
                </ul>
            <?php } else { ?>
                <div class="card-body small text-body-secondary">Agents who work its tickets show up here, with their time.</div>
            <?php } ?>
        </div>
    </div>

</div>

<script>
    /*
     * Which tab is open: the address's (#tickets), then the Tickets tab when the
     * address has its search, sort or page, then the tab last looked at. Bootstrap
     * loads in the footer, so this waits for it.
     */
    document.addEventListener('DOMContentLoaded', function () {
        var key = 'itflow.projectTab';
        var tabs = document.querySelectorAll('[data-project-tab]');
        if (!tabs.length) {
            return;
        }
        function byName(name) {
            return document.querySelector('[data-project-tab="' + name + '"]');
        }
        var remembered = '';
        try { remembered = localStorage.getItem(key) || ''; } catch (e) {}
        // The Tasks tab is drawn the first time it is opened (agent/ajax.php?project_tasks=)
        var tasks = document.querySelector('[data-project-tasks]');
        function loadTasks() {
            if (!tasks || tasks.dataset.loaded) {
                return;
            }
            tasks.dataset.loaded = '1';
            itflowGet('ajax.php', { project_tasks: tasks.dataset.projectTasks }, function (html) {
                tasks.innerHTML = html;
            }, function () {
                delete tasks.dataset.loaded;
                tasks.innerHTML = '<div class="itflow-asset-empty">The tasks couldn\'t be loaded - open the tab again to try.</div>';
            });
        }
        var asked = document.querySelector('[data-project-start]');
        var start = byName(location.hash.replace('#', '')) || (asked && byName(asked.dataset.projectStart)) || byName(remembered) || tabs[0];
        bootstrap.Tab.getOrCreateInstance(start).show();
        if (start.getAttribute('data-project-tab') === 'tasks') {
            loadTasks();
        }
        tabs.forEach(function (tab) {
            tab.addEventListener('shown.bs.tab', function () {
                var name = tab.getAttribute('data-project-tab');
                if (name === 'tasks') {
                    loadTasks();
                }
                try { localStorage.setItem(key, name); } catch (e) {}
                history.replaceState(null, '', location.pathname + location.search + '#' + name);
            });
        });
    });
</script>

<script src="<?= staticFileUrl('/js/bulk_actions.js') ?>"></script>

<?php
require_once "../includes/footer.php";
