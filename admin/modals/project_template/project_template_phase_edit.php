<?php

/*
 * Edit a project template's phase - its name, length and budget.
 */

require_once '../../includes/modal_header.php';

$phase_id = intval($_GET['id'] ?? 0);
$form = projectPhasesReady() ? mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT project_template_phases.*, project_template_name FROM project_template_phases
    JOIN project_templates ON project_template_id = project_template_phase_template_id WHERE project_template_phase_id = $phase_id")) : null;
if (!$form) {
    echo json_encode(['error' => 'That phase no longer exists.']);
    exit;
}

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-layer-group me-2"></i>Edit Phase <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($form['project_template_name']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="phase_id" value="<?= $phase_id ?>">
    <div class="modal-body">
        <?php require 'project_template_phase_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="edit_project_template_phase" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
