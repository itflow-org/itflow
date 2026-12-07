<?php

/*
 * Add Phase - a stage of the project's work, after the ones it has. Its
 * tickets go in it from the phase's menu, or a ticket's Phase field.
 */

require_once '../../../includes/modal_header.php';

$project = projectForModal($_GET['project_id'] ?? 0, 2);
if (!empty($project['project_archived_at'])) {
    echo json_encode(['error' => 'Project ' . projectReference($project) . ' is archived - restore it to change its phases.']);
    exit;
}
if (!projectPhasesReady()) {
    echo json_encode(['error' => 'Phases need the database update - Admin > Maintenance > Update.']);
    exit;
}
$project_id = intval($project['project_id']);

// A new phase starts the day after the last one is due, when it has a date
$last_due = mysqli_fetch_row(mysqli_query($mysqli, "SELECT MAX(project_phase_due) FROM project_phases WHERE project_phase_project_id = $project_id"))[0] ?? null;
$form = ['project_phase_start' => $last_due ? date('Y-m-d', strtotime("$last_due +1 day")) : ''];
$number = count(projectPhases($project_id)) + 1;

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-layer-group me-2"></i>Add Phase <span class="fw-normal text-white-50 ms-1"><?= escapeHtml(projectReference($project)) ?> &middot; Phase <?= $number ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="project_id" value="<?= $project_id ?>">
    <div class="modal-body">
        <?php require 'project_phase_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_project_phase" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Add</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
