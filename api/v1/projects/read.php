<?php
/*
 * API - Projects - Read
 * GET /api/v1/projects/read.php
 *
 * Projects - open, completed and archived - each with its reference (PRJ-12).
 * A project with no client (0) is internal work. One project, by project_id,
 * also has its tickets (of the clients the key's user can see) and its numbers
 * (projectStats()): tickets, open, done, overdue, tasks, tasks_done, and the
 * seconds logged on its tickets - all, billable, and billable but not yet invoiced -
 * and its phases in order, each with the same numbers for its tickets; each
 * ticket says its phase (ticket_project_phase_id, 0 for none).
 *
 *   project_id     optional - Just this project, with its tickets and numbers
 *   client_id      optional - Just this client's; 0 for internal projects
 *   changed_since  optional - Just those added or changed since (api/v1/read_list.php)
 *   order          optional - newest for the last one added first
 *   limit, offset  optional - Paging
 */

require_once '../validate_api_key.php';
require_once '../require_get_method.php';

$columns = "projects.*, CONCAT(project_prefix, project_number) AS project_reference";

if (isset($_GET['project_id'])) {
    $id = intval($_GET['project_id']);
    $sql = mysqli_query($mysqli, "SELECT $columns FROM projects WHERE project_id = $id " . apiClientScopeSql('project_client_id'));
    if ($sql && ($row = mysqli_fetch_assoc($sql))) {
        $row['tickets'] = [];
        $phases_ready = projectPhasesReady();
        $tickets = mysqli_query($mysqli, "SELECT ticket_id, ticket_prefix, ticket_number, ticket_subject, ticket_status, ticket_status_name, ticket_priority,
                ticket_assigned_to, ticket_due_at, ticket_resolved_at, ticket_closed_at, ticket_client_id" . ($phases_ready ? ', COALESCE(ph.project_phase_id, 0) AS ticket_project_phase_id' : '') . "
            FROM tickets LEFT JOIN ticket_statuses ON ticket_status_id = ticket_status " . ($phases_ready ? PROJECT_PHASE_TICKET_JOIN : '') . "
            WHERE ticket_project_id = $id AND ticket_archived_at IS NULL " . clientScopeSql('ticket_client_id') . "
            ORDER BY ticket_id");
        while ($ticket = mysqli_fetch_assoc($tickets)) {
            $row['tickets'][] = $ticket;
        }
        $row['stats'] = projectStats([$id])[$id];
        $row['phases'] = [];
        $phase_stats = projectPhaseStats($id);
        foreach (projectPhases($id) as $phase_id => $phase) {
            $row['phases'][] = ['project_phase_id' => $phase_id, 'project_phase_number' => $phase['number'], 'project_phase_name' => $phase['project_phase_name'],
                'project_phase_start' => $phase['project_phase_start'], 'project_phase_due' => $phase['project_phase_due'], 'project_phase_budget_hours' => $phase['project_phase_budget_hours'],
                'project_phase_completed_at' => $phase['project_phase_completed_at'], 'stats' => $phase_stats[$phase_id] ?? null];
        }
        echo json_encode(['success' => 'True', 'count' => 1, 'data' => [$row]]);
        exit();
    }
} else {
    $sql = apiList($columns, 'projects', '1=1' . apiChangedSql('project') . apiClientScopeSql('project_client_id'), 'project_id');
}

// Output
require_once "../read_output.php";
