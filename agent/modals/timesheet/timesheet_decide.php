<?php

/*
 * Approve a timesheet, or send it back saying why (functions/timesheets.php timesheetDecide()) - with its hours,
 * and on California rules its signature and premiums. Posted to decide_timesheet (agent/post/timesheet.php).
 */

require_once '../../../includes/modal_header.php';

$user_id = intval($_GET['user_id'] ?? 0);
$decision = ($_GET['decision'] ?? '') === 'return' ? 'return' : 'approve';
$person = timesheetUsers([$user_id])[$user_id] ?? null;
if (!timesheetSettings()['approval']) {
    exit(json_encode(['error' => "Timesheets aren't approved here (Admin > Settings > Timesheets)."]));
}
if (!$person || !timesheetMayApprove($user_id)) {
    exit(json_encode(['error' => "You can't approve that timesheet."]));
}
$period = timesheetPeriodFromRequest($_GET['start'] ?? '');
$sheet = timesheetSheet($user_id, $period);
$t = timesheetTotals([$user_id], $period['start'], $period['end'])[$user_id];
$settings = timesheetSettings();
$approve = $decision === 'approve';

ob_start();

?>

<div class="modal-header bg-dark">
    <h5 class="modal-title text-truncate"><i class="fas fa-fw <?= $approve ? 'fa-check' : 'fa-undo' ?> me-2"></i><?= $approve ? 'Approve' : 'Send Back' ?> Timesheet <span class="fw-normal text-white-50 ms-1"><?= escapeHtml($person['user_name']) ?></span></h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<form action="post.php" method="post" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <input type="hidden" name="user_id" value="<?= $user_id ?>">
    <input type="hidden" name="start" value="<?= $period['start'] ?>">
    <input type="hidden" name="decision" value="<?= $decision ?>">
    <div class="modal-body">
        <p class="mb-2"><?= escapeHtml($period['label']) ?> · <?= timesheetBadge($sheet['timesheet_status']) ?></p>
        <p class="small text-body-secondary">
            <?= escapeHtml(timesheetHours($t['total'], false) . ' hours: ' . implode(', ', array_filter([
                timesheetHours($t['billable'], false) . ' billable',
                timesheetHours($t['other'], false) . ' other ticket time',
                timesheetHours($t['work'], false) . ' admin and other work',
                timesheetHours($t['lost'], false) . ' lost',
                timesheetHours($t['leave_paid'], false) . ' paid leave',
                $t['unpaid'] ? timesheetHours($t['unpaid']) . ' unpaid' : '',
                $t['break_paid'] ? timesheetHours($t['break_paid']) . ' paid breaks' : '',
                $t['overtime'] ? timesheetHours($t['overtime']) . ' overtime' : '',
            ])) . '.') ?>
        </p>
        <?= timesheetCaApproverNote($user_id, $period, $sheet) ?>
        <?php if ($approve && $sheet['timesheet_status'] !== 'submitted') { ?>
            <div class="alert alert-warning py-2 small">It hasn't been submitted - approving locks it as it is now.</div>
        <?php } ?>
        <label class="form-label"><?= $approve ? 'Note' : 'Why <strong class="text-danger">*</strong> <span class="small text-body-secondary">- they see this on their timesheet</span>' ?></label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw fa-comment"></i></span>
            <input type="text" class="form-control" name="note" maxlength="255" <?= $approve ? '' : 'required' ?> autofocus>
        </div>
        <?php if ($approve) { ?>
            <div class="form-text">Approving locks the period, and keeps its ticket time and unaccounted time as they are now<?= leaveBanksFor($user_id) ? ' - and adds the leave it earns' : '' ?>.</div>
        <?php } ?>
    </div>
    <div class="modal-footer">
        <button type="submit" name="decide_timesheet" class="btn <?= $approve ? 'btn-success' : 'btn-danger' ?> text-bold"><i class="fas <?= $approve ? 'fa-check' : 'fa-undo' ?> me-2"></i><?= $approve ? 'Approve' : 'Send Back' ?></button>
        <button type="button" class="btn btn-light" data-bs-dismiss="modal"><i class="fas fa-times me-2"></i>Cancel</button>
    </div>
</form>

<?php
require_once '../../../includes/modal_footer.php';
