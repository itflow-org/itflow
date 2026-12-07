<?php

/*
 * ITFlow - GET/POST request handler for a project's phases
 *
 * Every handler loads the phase through projectPhaseForRequest(), or the
 * project through projectForRequest() (functions/project_phase.php,
 * functions/project.php): it exists, the agent has the support module at the
 * level asked, and may reach the project's client. An archived project's
 * phases stay as they are until it is restored. Billing a phase takes Sales
 * at Modify, with invoicing on (projectPhaseCanBill()).
 */

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

/** Back with an error when the project is archived - its phases stay as they are. */
function projectPhaseRefuseArchived($project) {
    if (!empty($project['project_archived_at'])) {
        flashAlert('Project <strong>' . escapeHtml(projectReference($project)) . '</strong> is archived - restore it to change its phases.', 'error');
        redirect();
    }
    if (!projectPhasesReady()) {
        flashAlert('Phases need the database update - Admin > Maintenance > Update.', 'error');
        redirect();
    }
}

if (isset($_POST['add_project_phase'])) {

    validateCSRFToken();

    $project = projectForRequest($_POST['project_id'] ?? 0, 2);
    projectPhaseRefuseArchived($project);

    $p = projectPhaseFromPost();
    $phase_id = projectPhaseAdd($project, $p);

    flashAlert('Phase <strong>' . escapeHtml(stripslashes($p['name'])) . '</strong> added');

    redirect();

}

if (isset($_POST['edit_project_phase'])) {

    validateCSRFToken();

    [$phase, $project] = projectPhaseForRequest($_POST['phase_id'] ?? 0, 2);
    projectPhaseRefuseArchived($project);
    $phase_id = intval($phase['project_phase_id']);

    $p = projectPhaseFromPost();
    mysqli_query($mysqli, "UPDATE project_phases SET project_phase_name = '{$p['name']}', project_phase_start = {$p['start']}, project_phase_due = {$p['due']},
        project_phase_budget_hours = {$p['budget']} WHERE project_phase_id = $phase_id");

    logAudit("Project", "Edit", "$session_name edited " . escapeSql(projectPhaseLabel($phase)) . " of project " . escapeSql(projectReference($project)) . ($p['name'] !== escapeSql($phase['project_phase_name']) ? " - now {$p['name']}" : ''),
        intval($project['project_client_id']), intval($project['project_id']));

    flashAlert('Phase <strong>' . escapeHtml(stripslashes($p['name'])) . '</strong> saved');

    redirect();

}

if (isset($_GET['move_project_phase'])) {

    validateCSRFToken();

    [$phase, $project] = projectPhaseForRequest($_GET['move_project_phase'], 2);
    projectPhaseRefuseArchived($project);

    $step = intval($_GET['step'] ?? 1) < 0 ? -1 : 1;
    if (projectPhaseMove($phase, $step)) {
        logAudit("Project", "Edit", "$session_name moved " . escapeSql(projectPhaseLabel($phase)) . " of project " . escapeSql(projectReference($project)) . ($step < 0 ? ' earlier' : ' later'),
            intval($project['project_client_id']), intval($project['project_id']));
    }

    redirect();

}

if (isset($_GET['complete_project_phase'])) {

    validateCSRFToken();

    [$phase, $project] = projectPhaseForRequest($_GET['complete_project_phase'], 2);
    projectPhaseRefuseArchived($project);

    $why = projectPhaseComplete($phase);
    if ($why !== '') {
        flashAlert(escapeHtml(projectPhaseLabel($phase)) . " can't be marked complete - $why.", 'error');
        redirect();
    }

    // Its billable time waiting for an invoice is the next thing to see to
    $unbilled = projectPhaseCanBill() ? projectPhaseStats($project['project_id'])[intval($phase['project_phase_id'])]['unbilled_seconds'] ?? 0 : 0;
    flashAlert('<strong>' . escapeHtml(projectPhaseLabel($phase)) . '</strong> marked complete' . ($unbilled ? ' - ' . projectHoursText($unbilled) . ' of its billable time is waiting for an invoice: <strong>Bill</strong> in its menu' : ''));

    redirect();

}

if (isset($_GET['reopen_project_phase'])) {

    validateCSRFToken();

    [$phase, $project] = projectPhaseForRequest($_GET['reopen_project_phase'], 2);
    projectPhaseRefuseArchived($project);

    if (empty($phase['project_phase_completed_at'])) {
        flashAlert(escapeHtml(projectPhaseLabel($phase)) . " isn't completed.", 'error');
        redirect();
    }
    projectPhaseReopen($phase);

    flashAlert('<strong>' . escapeHtml(projectPhaseLabel($phase)) . '</strong> reopened');

    redirect();

}

if (isset($_GET['delete_project_phase'])) {

    validateCSRFToken();

    [$phase, $project] = projectPhaseForRequest($_GET['delete_project_phase'], 2);
    projectPhaseRefuseArchived($project);

    $count = projectPhaseDelete($phase);

    flashAlert('<strong>' . escapeHtml(projectPhaseLabel($phase)) . '</strong> deleted' . ($count ? " - its $count ticket" . ($count === 1 ? ' stays' : 's stay') . ' on the project, in no phase' : ''), 'error');

    redirect();

}

/*
 * Bill a phase: its billable tickets that are done and on no invoice, at the
 * hours their time comes to - one invoice a client (an internal project's
 * phase can have several), one line for the phase or one a ticket.
 */
if (isset($_POST['bill_project_phase'])) {

    validateCSRFToken();

    [$phase, $project] = projectPhaseForRequest($_POST['phase_id'] ?? 0, 1);
    if (!projectPhaseCanBill()) {
        flashAlert('Billing a phase takes Sales at Modify, with invoicing switched on.', 'error');
        redirect();
    }

    $done = projectPhaseBill($phase, [
        'lines' => (string) ($_POST['lines'] ?? 'phase'),
        'invoice_id' => intval($_POST['invoice_id'] ?? 0),
        'date' => (string) ($_POST['date'] ?? ''),
        'category_id' => intval($_POST['category'] ?? 0),
        'tax_id' => intval($_POST['tax_id'] ?? 0),
        'by' => stripslashes($session_name),
    ], $error);
    if (!$done) {
        flashAlert(escapeHtml($error), 'error');
        redirect();
    }

    $hours = array_sum(array_column($done, 'hours'));
    logAudit("Project", "Edit", "$session_name billed " . escapeSql(projectPhaseLabel($phase)) . " of project " . escapeSql(projectReference($project)) . " - " . billingQuantity($hours) . " h on "
        . escapeSql(implode(', ', array_column($done, 'number'))), intval($project['project_client_id']), intval($project['project_id']));

    $links = array_map(function ($result) {
        return '<strong>' . escapeHtml($result['number']) . '</strong>';
    }, $done);
    flashAlert('<strong>' . escapeHtml(projectPhaseLabel($phase)) . '</strong> billed - ' . billingQuantity($hours) . ' h on ' . implode(', ', $links) . ($error !== '' ? '. Not billed: ' . escapeHtml($error) : ''),
        $error !== '' ? 'warning' : 'success');

    // One invoice - open it; several - back to the project
    if (count($done) === 1) {
        redirect('invoice.php?invoice_id=' . intval(reset($done)['invoice_id']));
    }
    redirect();

}
