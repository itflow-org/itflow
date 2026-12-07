<?php

/*
 * Edit Phase - its name, dates and budget.
 */

require_once '../../../includes/modal_header.php';

[$form, $project] = projectPhaseForModal($_GET['id'] ?? 0, 2);
if (!empty($project['project_archived_at'])) {
    echo json_encode(['error' => 'Project ' . projectReference($project) . ' is archived - restore it to change its phases.']);
    exit;
}

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-layer-group me-2"></i>Edit Phase <span class="fw-normal text-white-50 ms-1"><?= escapeHtml(projectReference($project)) ?> &middot; Phase <?= intval($form['number']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="phase_id" value="<?= intval($form['project_phase_id']) ?>">
    <div class="modal-body">
        <?php require 'project_phase_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="edit_project_phase" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Save</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
