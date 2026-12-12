<?php

/*
 * Managed Instances - Clear Errors: which of an instance's app log entries it clears - errors,
 * errors and warnings, or every entry - older than how long, in one category or any
 * (managedClearLogsOptions(), functions/managed.php). It clears them at its next check-in, in its
 * own audit log, and the errors kept here go once it says it has. Posts managed_clear_errors
 * (agent/post/managed_instances.php).
 */

require_once '../../../includes/modal_header.php';

enforceUserPermission('module_support', 2);

$row = managerEnabled() ? managedInstanceRow(intval($_GET['id'] ?? 0)) : null;
if (!$row || (intval($row['managed_instance_client_id']) && !hasClientAccess($row['managed_instance_client_id']))) {
    echo json_encode(['error' => 'That instance is gone - it may have been deleted.']);
    exit;
}
$instance_id = intval($row['managed_instance_id']);

// The categories its errors were logged under - what's kept here, and what its last report counted
$categories = [];
$sql = mysqli_query($mysqli, "SELECT managed_error_category, COUNT(*) AS logged FROM managed_instance_errors
    WHERE managed_error_instance_id = $instance_id GROUP BY managed_error_category ORDER BY managed_error_category ASC");
while ($category = mysqli_fetch_assoc($sql)) {
    $categories[(string) $category['managed_error_category']] = intval($category['logged']);
}
$report = json_decode((string) $row['managed_instance_report'], true);
foreach (array_keys((array) ($report['errors_by_category'] ?? [])) as $category) {
    $categories[(string) $category] = $categories[(string) $category] ?? 0;
}
unset($categories['']);
ksort($categories, SORT_NATURAL | SORT_FLAG_CASE);
$picked_category = (string) ($_GET['category'] ?? '');

ob_start();

?>
<div class="modal-header bg-dark">
    <h5 class="modal-title"><i class="fas fa-fw fa-broom me-2"></i>Clear Errors</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="modal-body">
        <p class="text-body-secondary small">From <strong><?= escapeHtml($row['managed_instance_name']) ?></strong>'s app log - it clears them at its next check-in, and puts that in its audit log. The errors kept here go too, once it has.</p>

        <div class="mb-3">
            <label class="form-label" for="managedClearWhat">Clear</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-layer-group"></i></span>
                <select class="form-select select2" name="what" id="managedClearWhat">
                    <?php foreach (MANAGED_CLEAR_WHAT as $key => $label) { ?>
                        <option value="<?= $key ?>"<?= selectOptionData(['icon' => ['errors' => 'fas fa-exclamation-circle', 'problems' => 'fas fa-exclamation-triangle', 'all' => 'fas fa-list'][$key]]) ?>><?= escapeHtml($label) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div class="mb-3">
            <label class="form-label" for="managedClearDays">Logged</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-calendar-alt"></i></span>
                <select class="form-select select2" name="days" id="managedClearDays">
                    <?php foreach (MANAGED_CLEAR_DAYS as $days => $label) { ?>
                        <option value="<?= intval($days) ?>"><?= escapeHtml($label) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>

        <div>
            <label class="form-label" for="managedClearCategory">Category</label>
            <div class="input-group">
                <span class="input-group-text"><i class="fas fa-fw fa-list-ul"></i></span>
                <select class="form-select select2" name="category" id="managedClearCategory">
                    <option value="">Any category</option>
                    <?php foreach ($categories as $category => $kept) { ?>
                        <option value="<?= escapeHtml($category) ?>" <?= $category === $picked_category ? 'selected' : '' ?><?= selectOptionData(['description' => $kept ? $kept . ' kept here' : '']) ?>><?= escapeHtml($category) ?></option>
                    <?php } ?>
                </select>
            </div>
        </div>
    </div>
    <div class="modal-footer">
        <button type="submit" name="managed_clear_errors" value="<?= $instance_id ?>" class="btn btn-danger fw-bold"><i class="fas fa-broom me-2"></i>Clear</button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>
<?php
require_once '../../../includes/modal_footer.php';
