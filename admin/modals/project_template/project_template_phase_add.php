<?php

/*
 * Add Phase to a project template - after the ones it has.
 */

require_once '../../includes/modal_header.php';

$project_template_id = intval($_GET['project_template_id'] ?? 0);
$name = getFieldById('project_templates', $project_template_id, 'project_template_name');
if ($name === null || $name === '') {
    echo json_encode(['error' => 'That project template no longer exists.']);
    exit;
}
if (!projectPhasesReady()) {
    echo json_encode(['error' => 'Phases need the database update - Admin > Maintenance > Update.']);
    exit;
}
$form = [];

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw fa-layer-group me-2"></i>Add Phase <small class="ms-1 opacity-75"><?= escapeHtml($name) ?></small></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="project_template_id" value="<?= $project_template_id ?>">
    <div class="modal-body">
        <?php require 'project_template_phase_form.php'; ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="add_project_template_phase" class="btn btn-primary fw-bold"><i class="fas fa-check me-2"></i>Add</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
